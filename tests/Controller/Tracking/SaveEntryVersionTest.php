<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Tracking;

use App\Dto\Jira\JiraWorkLog;
use App\Entity\Entry;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;

use function is_numeric;
use function json_decode;

/**
 * Optimistic locking of /tracking/save (#1118): a save that names the version
 * of the entry it was edited from is refused with a 409 once the entry changed
 * since, so a delayed save of an old edit cannot overwrite a newer one. A save
 * without a version (an older client, API v2, MCP) is not compared with a
 * client version, but still refused when another writer committed between its
 * load and its write.
 *
 * @internal
 *
 * @coversNothing
 */
final class SaveEntryVersionTest extends AbstractWebTestCase
{
    /** @var list<string> descriptions the Jira double received */
    private array $pushed = [];

    /** whether the other request commits at the resend's next Jira call */
    private bool $commitAtJira = false;

    /**
     * @param array<string, string|int> $overrides
     *
     * @return array<mixed>
     */
    private function save(array $overrides): array
    {
        $this->client->request(Request::METHOD_POST, '/tracking/save', $overrides + [
            'date' => '2024-03-13',
            'start' => '09:00:00',
            'end' => '10:00:00',
            'project_id' => 1,
            'customer_id' => 1,
            'activity_id' => 1,
        ], [], ['HTTP_ACCEPT' => 'application/json']);

        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($data);

        return $data;
    }

    /**
     * @param array<string, string|int> $overrides
     *
     * @return array{id: int, version: int}
     */
    private function saved(array $overrides): array
    {
        $data = $this->save($overrides);
        $this->assertStatusCode(200);
        self::assertIsArray($data['result']);
        $id = $data['result']['id'];
        $version = $data['result']['version'];
        self::assertIsInt($id);
        self::assertIsInt($version);

        return ['id' => $id, 'version' => $version];
    }

    private function storedEntry(int $id): Entry
    {
        /** @var \Doctrine\Bundle\DoctrineBundle\Registry $doctrine */
        $doctrine = $this->client->getContainer()->get('doctrine');
        $manager = $doctrine->getManager();
        $manager->clear(); // the row as stored, not the unit-of-work copy
        $entry = $manager->getRepository(Entry::class)->find($id);
        self::assertInstanceOf(Entry::class, $entry);

        return $entry;
    }

    public function testSaveWithStaleVersionIsRefusedWith409AndLeavesTheEntryUnchanged(): void
    {
        $this->logInSession('unittest');
        $created = $this->saved(['description' => 'A']);
        $newer = $this->saved(['id' => $created['id'], 'version' => $created['version'], 'description' => 'C']);

        $data = $this->save(['id' => $created['id'], 'version' => $created['version'], 'description' => 'B', 'end' => '10:30:00']);

        $this->assertStatusCode(409);
        self::assertIsString($data['message'] ?? null);
        self::assertNotSame('', $data['message']);
        $entry = $this->storedEntry($created['id']);
        self::assertSame('C', $entry->getDescription());
        self::assertSame('10:00', $entry->getEnd()->format('H:i'));
        self::assertSame($newer['version'], $entry->getVersion());
    }

    /**
     * Two saves naming the same version: the other one is written after this
     * one loaded the entry and passed the first check, before it writes. The
     * check made under the row lock refuses it instead of overwriting.
     */
    public function testSaveRacingAnotherSaveOfTheSameVersionIsRefusedWith409(): void
    {
        $this->logInSession('unittest');
        $created = $this->saved(['description' => 'A']);
        $this->bumpOnLoad($created['id']);

        $data = $this->save(['id' => $created['id'], 'version' => $created['version'], 'description' => 'B']);

        $this->assertStatusCode(409);
        self::assertIsString($data['message'] ?? null);
        $entry = $this->storedEntry($created['id']);
        self::assertSame('C', $entry->getDescription());
        self::assertSame($created['version'] + 1, $entry->getVersion());
    }

    /**
     * Another writer commits after the next request loads the entry and before
     * it writes: it sets the description to 'C' and moves the version on.
     */
    private function bumpOnLoad(int $id): void
    {
        $this->onLoad($id, "UPDATE entries SET version = version + 1, description = 'C' WHERE id = ?");
    }

    /** Runs $statement once, right after the next request loads the entry. */
    private function onLoad(int $id, string $statement): void
    {
        /** @var \Doctrine\Bundle\DoctrineBundle\Registry $doctrine */
        $doctrine = $this->client->getContainer()->get('doctrine');
        $manager = $doctrine->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        $manager->clear();
        $manager->getEventManager()->addEventListener(Events::postLoad, new class($manager->getConnection(), $id, $statement) {
            private bool $done = false;

            public function __construct(private readonly Connection $connection, private readonly int $id, private readonly string $statement)
            {
            }

            public function postLoad(PostLoadEventArgs $postLoadEventArgs): void
            {
                $entity = $postLoadEventArgs->getObject();
                if ($this->done || !$entity instanceof Entry || $entity->getId() !== $this->id) {
                    return;
                }

                $this->done = true;
                $this->connection->executeStatement($this->statement, [$this->id]);
            }
        });
    }

    /**
     * A save that names no version (the API v2 and MCP update path) is still
     * refused when the entry changed between its load and its write, instead of
     * writing its stale content and the other writer's version number.
     */
    public function testSaveWithoutVersionRacingAnotherWriterIsRefusedWith409(): void
    {
        $this->logInSession('unittest');
        $created = $this->saved(['description' => 'A']);
        $this->bumpOnLoad($created['id']);

        $data = $this->save(['id' => $created['id'], 'description' => 'B']);

        $this->assertStatusCode(409);
        self::assertIsString($data['message'] ?? null);
        $entry = $this->storedEntry($created['id']);
        self::assertSame('C', $entry->getDescription());
        self::assertSame($created['version'] + 1, $entry->getVersion());
    }

    /**
     * A row deleted elsewhere (another tab, the Jira pull) while the grid still
     * held it: its save must not come back as a new entry.
     */
    public function testSaveOfAnEntryDeletedElsewhereIsRefusedWith404AndCreatesNothing(): void
    {
        $this->logInSession('unittest');
        $created = $this->saved(['description' => 'gone']);
        $this->entriesTable()->executeStatement('DELETE FROM entries WHERE id = ?', [$created['id']]);

        $data = $this->save(['id' => $created['id'], 'version' => $created['version'], 'description' => 'stale draft']);

        $this->assertStatusCode(404);
        self::assertIsString($data['message'] ?? null);
        self::assertNotSame('', $data['message']);
        self::assertEquals(0, $this->entriesTable()->fetchOne("SELECT COUNT(*) FROM entries WHERE description = 'stale draft'"));
    }

    /**
     * The entry is deleted after the request loaded it and before the locked
     * version check: still the deletion answer, not a version conflict.
     */
    public function testSaveOfAnEntryDeletedAfterItsLoadIsRefusedWith404(): void
    {
        $this->logInSession('unittest');
        $created = $this->saved(['description' => 'gone']);
        $this->onLoad($created['id'], 'DELETE FROM entries WHERE id = ?');

        $data = $this->save(['id' => $created['id'], 'version' => $created['version'], 'description' => 'stale draft']);

        $this->assertStatusCode(404);
        self::assertIsString($data['message'] ?? null);
        self::assertEquals(0, $this->entriesTable()->fetchOne("SELECT COUNT(*) FROM entries WHERE description = 'stale draft'"));
    }

    public function testSaveWithoutVersionOfAnEntryDeletedAfterItsLoadIsRefusedWith404(): void
    {
        $this->logInSession('unittest');
        $created = $this->saved(['description' => 'gone']);
        $this->onLoad($created['id'], 'DELETE FROM entries WHERE id = ?');

        $this->save(['id' => $created['id'], 'description' => 'stale draft']);

        $this->assertStatusCode(404);
        self::assertEquals(0, $this->entriesTable()->fetchOne("SELECT COUNT(*) FROM entries WHERE description = 'stale draft'"));
    }

    /** Clients send no id, or 0, for a row that is not saved yet. */
    public function testSaveWithIdZeroCreatesAnEntry(): void
    {
        $this->logInSession('unittest');

        $created = $this->saved(['id' => 0, 'description' => 'new']);

        self::assertGreaterThan(0, $created['id']);
        self::assertSame('new', $this->storedEntry($created['id'])->getDescription());
    }

    private function entriesTable(): Connection
    {
        /** @var \Doctrine\Bundle\DoctrineBundle\Registry $doctrine */
        $doctrine = $this->client->getContainer()->get('doctrine');
        $connection = $doctrine->getConnection();
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    /**
     * The save committed, but its answer was lost (a proxy timeout while the
     * Jira sync ran): the client sends the same edit again with the version it
     * still holds. That is no conflict, the stored row is what it sent.
     */
    public function testResentSaveWhoseAnswerWasLostIsAnsweredWithTheStoredRow(): void
    {
        $this->logInSession('unittest');
        $created = $this->saved(['description' => 'A']);
        $edit = ['id' => $created['id'], 'version' => $created['version'], 'description' => 'B', 'end' => '10:30:00'];
        $first = $this->saved($edit); // its answer is what the client never saw

        $resent = $this->save($edit);

        $this->assertStatusCode(200);
        self::assertIsArray($resent['result']);
        self::assertSame($first['version'], $resent['result']['version']);
        self::assertSame('B', $resent['result']['description']);

        // Nothing of the resent request is left to be written by a later flush.
        $this->saved(['description' => 'unrelated']);
        $entry = $this->storedEntry($created['id']);
        self::assertSame('B', $entry->getDescription());
        self::assertSame('10:30', $entry->getEnd()->format('H:i'));
        self::assertSame($first['version'], $entry->getVersion());
    }

    /**
     * A resend whose first attempt committed B, while another writer stores C
     * after this request loaded B: the resend is no replay of the stored row any
     * more, so it does not run the Jira sync for B again.
     */
    public function testResentSaveRacingAnotherWriterIsRefused(): void
    {
        $this->logInSession('unittest');
        $created = $this->saved(['description' => 'A']);
        $edit = ['id' => $created['id'], 'version' => $created['version'], 'description' => 'B'];
        $first = $this->saved($edit);
        $this->bumpOnLoad($created['id']);

        $data = $this->save($edit);

        $this->assertStatusCode(409);
        self::assertIsString($data['message'] ?? null);
        $entry = $this->storedEntry($created['id']);
        self::assertSame('C', $entry->getDescription());
        self::assertSame($first['version'] + 1, $entry->getVersion());
    }

    /**
     * A resend of the stored row while another request is still writing the entry
     * (its transaction holds the row, uncommitted): the replay's version check waits
     * for that write, as the check of a save does, instead of reading the version
     * from before it and running the Jira sync for B over the other request's C.
     */
    public function testResentSaveWhileAnotherWriterHoldsTheRowIsRefused(): void
    {
        $this->assertResendWhileAnotherWriterHoldsTheRow(true, 409);
    }

    /** The control: the same resend without the other writer is replayed. */
    public function testResentSaveOfACommittedRowIsReplayed(): void
    {
        $this->assertResendWhileAnotherWriterHoldsTheRow(false, 200);
    }

    /**
     * A second connection cannot write a row the test's own transaction holds or has
     * not committed: this leaves that transaction, saves a committed fixture row, and
     * restores the row at the end.
     */
    private function assertResendWhileAnotherWriterHoldsTheRow(bool $otherWriter, int $expectedStatus): void
    {
        $connection = $this->entriesTable();
        $connection->rollBack();
        $id = 4;
        $fixture = $connection->fetchAssociative('SELECT * FROM entries WHERE id = ?', [$id]);
        self::assertIsArray($fixture);
        $other = $this->otherConnection();

        try {
            $this->logInSession('unittest');
            self::assertIsNumeric($fixture['version']);
            $edit = ['id' => $id, 'version' => (int) $fixture['version'], 'description' => 'B', 'ticket' => ''];
            $this->saved($edit); // committed; its answer counts as lost
            if ($otherWriter) {
                $other->beginTransaction();
                $other->executeStatement("UPDATE entries SET description = 'C', version = version + 1 WHERE id = ?", [$id]);
            }

            $connection->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
            $this->save($edit);
            $status = $this->client->getResponse()->getStatusCode();
        } finally {
            $connection->executeStatement('SET SESSION innodb_lock_wait_timeout = DEFAULT');
            if ($other->isTransactionActive()) {
                $other->rollBack();
            }

            $other->close();
            $connection->update('entries', $fixture, ['id' => $id]);
            $connection->beginTransaction();
        }

        self::assertSame($expectedStatus, $status);
    }

    /**
     * A resend whose version check passed, while another request commits the entry
     * before the resend's Jira write: the resend writes none of its own copy over the
     * other request's row (no version bump, no refused flush, no 500). It still pushes
     * the content its check read, which the PR lists as a known limit: Jira takes no
     * conditional write.
     */
    public function testAResendWhoseEntryAnotherRequestCommitsBeforeItsJiraUpdateKeepsThatRequestsRow(): void
    {
        $result = $this->resendWithAnotherCommitBeforeItsJiraWrite(booked: true, otherPushLanded: false);

        self::assertSame(['B', 'B'], $result['pushed'], 'known limit: the resend pushes the content its check read');
        self::assertSame(42, $result['worklogId']);
    }

    /** The same while the resend books the worklog its first attempt never booked. */
    public function testAResendWhoseEntryAnotherRequestCommitsBeforeItsJiraBookingKeepsThatRequestsRow(): void
    {
        $result = $this->resendWithAnotherCommitBeforeItsJiraWrite(booked: false, otherPushLanded: false);

        self::assertSame(['B'], $result['pushed']);
        self::assertSame(42, $result['worklogId'], 'the booked worklog is linked');
    }

    /** When the other request's Jira update landed first, the resend's push is parked as a conflict. */
    public function testAResendAfterTheOtherRequestsJiraUpdatePushesNothing(): void
    {
        $result = $this->resendWithAnotherCommitBeforeItsJiraWrite(booked: true, otherPushLanded: true);

        self::assertSame(['B'], $result['pushed'], 'only the first attempt pushed');
    }

    /**
     * Saves fixture entry 4 with description B on a Jira project, then resends that save
     * (its answer counts as lost) while a second connection commits description C at the
     * resend's first Jira call. Leaves the test transaction for that and restores the rows.
     *
     * @return array{pushed: list<string>, worklogId: mixed}
     */
    private function resendWithAnotherCommitBeforeItsJiraWrite(bool $booked, bool $otherPushLanded): array
    {
        $connection = $this->entriesTable();
        $connection->rollBack();
        $id = 4;
        $fixture = $connection->fetchAssociative('SELECT * FROM entries WHERE id = ?', [$id]);
        $ticketSystem = $connection->fetchAssociative('SELECT * FROM ticket_systems WHERE id = 1');
        $project = $connection->fetchAssociative('SELECT * FROM projects WHERE id = 1');
        self::assertIsArray($fixture);
        self::assertIsArray($ticketSystem);
        self::assertIsArray($project);
        $other = $this->otherConnection();
        $this->pushed = [];
        $this->commitAtJira = false;
        $commit = function () use ($other, $id): void {
            if ($this->commitAtJira) {
                $this->commitAtJira = false;
                $other->executeStatement("UPDATE entries SET description = 'C', version = version + 1 WHERE id = ?", [$id]);
            }
        };

        try {
            $connection->executeStatement("UPDATE projects SET ticket_system = 1, jira_id = 'EXT' WHERE id = 1");
            $this->bookOnJira($connection, $booked);
            $this->logInSession('unittest');
            $api = self::createStub(JiraOAuthApiService::class);
            $api->method('getIssueWorklog')->willReturnCallback(function () use ($commit, $otherPushLanded): JiraWorkLog {
                $landed = $otherPushLanded && $this->commitAtJira;
                $commit();

                return new JiraWorkLog(id: 42, comment: '#4: B', started: '2023-10-24T13:00:00.000+0200', timeSpentSeconds: 1500, updated: $landed ? 'U-2' : 'U-1');
            });
            $api->method('updateEntryJiraWorkLog')->willReturnCallback(function (Entry $entry) use ($commit): void {
                $commit();
                $this->pushed[] = $entry->getDescription();
                $entry->setWorklogId(42);
                $entry->setSyncedToTicketsystem(true);
            });
            $factory = self::createStub(JiraOAuthApiFactory::class);
            $factory->method('create')->willReturn($api);
            self::getContainer()->set(JiraOAuthApiFactory::class, $factory);
            self::assertIsNumeric($fixture['version']);
            $edit = ['id' => $id, 'version' => (int) $fixture['version'], 'description' => 'B', 'ticket' => 'EXT-1'];
            $this->saved($edit); // committed; its answer counts as lost
            $this->bookOnJira($connection, true);
            $this->commitAtJira = true;

            $this->save($edit);
            $status = $this->client->getResponse()->getStatusCode();
            $stored = $connection->fetchAssociative('SELECT description, version, worklog_id FROM entries WHERE id = ?', [$id]);
        } finally {
            $other->close();
            $connection->executeStatement('DELETE FROM worklog_sync_state WHERE entry_id = ?', [$id]);
            $connection->update('entries', $fixture, ['id' => $id]);
            $connection->update('ticket_systems', $ticketSystem, ['id' => 1]);
            $connection->update('projects', $project, ['id' => 1]);
            $connection->beginTransaction();
        }

        self::assertFalse($this->commitAtJira, 'the other request committed during the resend');
        self::assertSame(200, $status);
        self::assertIsArray($stored);
        self::assertSame('C', $stored['description'], "the other request's content stays");
        self::assertIsNumeric($stored['version']);
        self::assertSame((int) $fixture['version'] + 2, (int) $stored['version'], 'the resend bumped no version');

        return ['pushed' => $this->pushed, 'worklogId' => is_numeric($stored['worklog_id']) ? (int) $stored['worklog_id'] : null];
    }

    private function bookOnJira(Connection $connection, bool $on): void
    {
        $connection->executeStatement("UPDATE ticket_systems SET type = 'JIRA', book_time = ? WHERE id = 1", [$on ? 1 : 0]);
    }

    /** A connection of another request: its own session, its own transactions. */
    private function otherConnection(): Connection
    {
        $url = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? null;
        self::assertIsString($url);

        return DriverManager::getConnection(new DsnParser(['mysql' => 'pdo_mysql', 'mariadb' => 'pdo_mysql'])->parse($url));
    }

    public function testResentSaveWithOtherContentThanStoredIsStillRefused(): void
    {
        $this->logInSession('unittest');
        $created = $this->saved(['description' => 'A']);
        $first = $this->saved(['id' => $created['id'], 'version' => $created['version'], 'description' => 'B']);

        $data = $this->save(['id' => $created['id'], 'version' => $created['version'], 'description' => 'B2']);

        $this->assertStatusCode(409);
        self::assertIsString($data['message'] ?? null);
        // The message names no other writer, which cannot be known (the
        // unittest user reads German).
        self::assertStringContainsString('seit er geladen wurde', $data['message']);

        $this->saved(['description' => 'unrelated']);
        $entry = $this->storedEntry($created['id']);
        self::assertSame('B', $entry->getDescription());
        self::assertSame($first['version'], $entry->getVersion());
    }

    public function testSaveWithCurrentVersionSucceedsAndReturnsTheNextVersion(): void
    {
        $this->logInSession('unittest');
        $created = $this->saved(['description' => 'A']);

        $updated = $this->saved(['id' => $created['id'], 'version' => $created['version'], 'description' => 'B']);

        self::assertSame($created['id'], $updated['id']);
        self::assertGreaterThan($created['version'], $updated['version']);
        $entry = $this->storedEntry($created['id']);
        self::assertSame('B', $entry->getDescription());
        self::assertSame($updated['version'], $entry->getVersion());
    }

    public function testSaveWithoutVersionIsNotChecked(): void
    {
        $this->logInSession('unittest');
        $created = $this->saved(['description' => 'A']);
        $this->saved(['id' => $created['id'], 'version' => $created['version'], 'description' => 'B']);

        $this->saved(['id' => $created['id'], 'description' => 'C']);

        self::assertSame('C', $this->storedEntry($created['id'])->getDescription());
    }

    public function testDayClassChangeOfANeighbourKeepsItsVersion(): void
    {
        $this->logInSession('unittest');
        $first = $this->saved(['start' => '09:00:00', 'end' => '10:00:00']);
        $second = $this->saved(['start' => '10:00:00', 'end' => '11:00:00']);

        // The first entry now ends after the second starts: the second becomes
        // an overlap, which is no edit of the second entry.
        $this->saved(['id' => $first['id'], 'version' => $first['version'], 'end' => '10:30:00']);

        $this->saved(['id' => $second['id'], 'version' => $second['version'], 'start' => '10:00:00', 'end' => '11:00:00', 'description' => 'still mine']);
        self::assertSame('still mine', $this->storedEntry($second['id'])->getDescription());
    }

    public function testListedEntryCarriesItsVersion(): void
    {
        $this->logInSession('unittest');
        $created = $this->saved(['description' => 'A']);

        self::assertSame($created['version'], $this->storedEntry($created['id'])->toArray()['version']);
    }
}
