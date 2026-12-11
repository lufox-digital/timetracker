<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Tracking;

use App\Entity\Entry;
use App\Enum\EntryClass;
use App\Exception\Integration\Jira\JiraApiException;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use stdClass;
use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;

use function json_decode;
use function sprintf;

/**
 * The ticket remap of an internal Jira (#1118) runs after the save committed,
 * after Jira network calls. An entry another writer changed meanwhile keeps
 * that change: the remap is left for the next save, and the save still answers
 * with the row it stored instead of failing.
 *
 * @internal
 *
 * @coversNothing
 */
final class SaveEntryRemapRaceTest extends AbstractWebTestCase
{
    private ?int $changeDuringSearch = null;

    private bool $mirrorIssueGone = false;

    private int $worklogWrites = 0;

    public function testAnEntryChangedDuringTheRemapKeepsThatChangeAndTheSaveAnswersWithTheStoredRow(): void
    {
        $this->logInSession('unittest');
        $this->stubJiraFindingTheMirrorIssue();
        $created = $this->saved(['description' => 'A']);
        $this->mirrorProjectOneToAnInternalJira();
        $this->changeDuringSearch = $created['id'];

        $data = $this->save(['id' => $created['id'], 'version' => $created['version'], 'ticket' => 'EXT-1', 'description' => 'B']);

        $this->assertStatusCode(200);
        self::assertIsArray($data['result'] ?? null);
        self::assertSame($created['version'] + 1, $data['result']['version'] ?? null);
        self::assertSame('EXT-1', $data['result']['ticket'] ?? null);
        $entry = $this->storedEntry($created['id']);
        self::assertSame('C', $entry->getDescription(), 'the other writer keeps its change');
        self::assertSame('EXT-1', $entry->getTicket(), 'the remap is left for the next save');
        self::assertFalse($entry->hasInternalJiraTicketOriginalKey());
        self::assertSame($created['version'] + 2, $entry->getVersion());
        self::assertSame(0, $this->worklogWrites, 'no worklog is booked on the internal Jira under the external key');
    }

    /**
     * A remap left for the next save books nowhere: not on the internal Jira,
     * and not on the project's own Jira either, where the external key would
     * book the time a second time once the entry is mirrored (#937).
     */
    public function testAnEntryChangedDuringTheRemapIsNotBookedOnTheOwnJiraEither(): void
    {
        $this->logInSession('unittest');
        $this->stubJiraFindingTheMirrorIssue();
        $created = $this->saved(['description' => 'A']);
        $this->mirrorProjectOneToAnInternalJira();
        $this->connection()->executeStatement('UPDATE projects SET ticket_system = 1 WHERE id = 1');
        $this->changeDuringSearch = $created['id'];

        $this->save(['id' => $created['id'], 'version' => $created['version'], 'ticket' => 'EXT-1', 'description' => 'B']);

        $this->assertStatusCode(200);
        self::assertSame('EXT-1', $this->storedEntry($created['id'])->getTicket());
        self::assertSame(0, $this->worklogWrites, 'no worklog is booked on the own Jira under the external key');
    }

    /**
     * The earlier entry makes the save move the day classes: they are stored
     * after the remap, and must still find a working entity manager.
     */
    public function testAnEntryChangedDuringTheRemapStillHasTheDayClassesOfItsDayStored(): void
    {
        $this->logInSession('unittest');
        $this->stubJiraFindingTheMirrorIssue();
        $this->saved(['start' => '08:00:00', 'end' => '08:30:00']);
        $created = $this->saved(['description' => 'A']);
        $this->mirrorProjectOneToAnInternalJira();
        $this->changeDuringSearch = $created['id'];

        $data = $this->save(['id' => $created['id'], 'version' => $created['version'], 'ticket' => 'EXT-1', 'start' => '08:30:00', 'description' => 'B']);

        $this->assertStatusCode(200);
        self::assertIsArray($data['result'] ?? null);
        self::assertSame($created['version'] + 1, $data['result']['version'] ?? null);
        self::assertSame('C', $this->storedEntry($created['id'])->getDescription());
    }

    public function testAnUnchangedEntryIsRemappedAndAnsweredWithTheRemappedVersion(): void
    {
        $this->logInSession('unittest');
        $this->stubJiraFindingTheMirrorIssue();
        $created = $this->saved(['description' => 'A']);
        $this->mirrorProjectOneToAnInternalJira();

        $data = $this->save(['id' => $created['id'], 'version' => $created['version'], 'ticket' => 'EXT-1', 'description' => 'B']);

        $this->assertStatusCode(200);
        self::assertIsArray($data['result'] ?? null);
        $entry = $this->storedEntry($created['id']);
        self::assertSame('INT-7', $entry->getTicket());
        self::assertSame('EXT-1', $entry->getInternalJiraTicketOriginalKey());
        self::assertSame('B', $entry->getDescription());
        self::assertSame($entry->getVersion(), $data['result']['version'] ?? null, 'the answer names the version the remap stored');
        self::assertSame(1, $this->worklogWrites);
    }

    /**
     * The mirror issue of a mirrored entry is gone, and Jira refuses to create
     * it again: the entry keeps its stored ticket, also where the day classes
     * are stored after the remap gave up.
     */
    public function testAMirrorIssueThatCannotBeCreatedAgainLeavesTheStoredTicket(): void
    {
        $this->logInSession('unittest');
        $this->stubJiraFindingTheMirrorIssue();
        $this->saved(['start' => '08:00:00', 'end' => '08:30:00']);
        $created = $this->saved(['description' => 'A']);
        $this->mirrorProjectOneToAnInternalJira();
        $mirrored = $this->saved(['id' => $created['id'], 'version' => $created['version'], 'ticket' => 'EXT-1', 'description' => 'B']);
        $this->mirrorIssueGone = true;

        $data = $this->save(['id' => $created['id'], 'version' => $mirrored['version'], 'ticket' => 'INT-7', 'extTicket' => 'EXT-1', 'start' => '08:30:00', 'description' => 'B']);

        $this->assertStatusCode(200);
        self::assertIsArray($data['result'] ?? null);
        self::assertSame('INT-7', $data['result']['ticket'] ?? null);
        $entry = $this->storedEntry($created['id']);
        self::assertSame('INT-7', $entry->getTicket());
        self::assertSame('EXT-1', $entry->getInternalJiraTicketOriginalKey());
        self::assertSame($entry->getVersion(), $data['result']['version'] ?? null);
    }

    /**
     * The first save stored the entry and stopped before its Jira step (the
     * process died, the answer was lost). Its resend names the version it was
     * made from, with the content now stored: the worklog is booked then.
     */
    public function testAResentSaveWhoseFirstAttemptStoppedBeforeItsJiraStepBooksTheWorklog(): void
    {
        $this->logInSession('unittest');
        $this->stubJiraFindingTheMirrorIssue();
        $this->connection()->executeStatement("UPDATE projects SET jira_id = 'EXT' WHERE id = 1");
        $created = $this->saved(['ticket' => 'EXT-1', 'description' => 'A']);
        $this->connection()->executeStatement("UPDATE ticket_systems SET type = 'JIRA', book_time = 1 WHERE id = 1");
        $this->connection()->executeStatement('UPDATE projects SET ticket_system = 1 WHERE id = 1');
        $this->storeWithoutItsJiraStep($created['id'], ['description' => 'B']);

        $data = $this->save(['id' => $created['id'], 'version' => $created['version'], 'ticket' => 'EXT-1', 'description' => 'B']);

        $this->assertStatusCode(200);
        self::assertIsArray($data['result'] ?? null);
        self::assertSame(1, $this->worklogWrites, 'the resend books the worklog');
        $entry = $this->storedEntry($created['id']);
        self::assertSame(42, $entry->getWorklogId());
        self::assertSame($entry->getVersion(), $data['result']['version'] ?? null);
    }

    /**
     * The answer to a save of a mirrored project was lost after the remap stored
     * the internal ticket. The resend still names the external key the user typed:
     * that is the stored content, not a change made since, and the resend keeps the
     * remap.
     */
    public function testAResentSaveOfARemappedEntryIsNoConflict(): void
    {
        $this->logInSession('unittest');
        $this->stubJiraFindingTheMirrorIssue();
        $created = $this->saved(['description' => 'A']);
        $this->mirrorProjectOneToAnInternalJira();
        $payload = ['id' => $created['id'], 'version' => $created['version'], 'ticket' => 'EXT-1', 'description' => 'B'];
        $this->save($payload);
        $this->assertStatusCode(200);
        $remapped = $this->storedEntry($created['id']);
        self::assertSame('INT-7', $remapped->getTicket());

        $data = $this->save($payload);

        $this->assertStatusCode(200);
        self::assertIsArray($data['result'] ?? null);
        self::assertSame('INT-7', $data['result']['ticket'] ?? null);
        $entry = $this->storedEntry($created['id']);
        self::assertSame('INT-7', $entry->getTicket());
        self::assertSame('EXT-1', $entry->getInternalJiraTicketOriginalKey());
        self::assertSame($remapped->getVersion(), $entry->getVersion());
        self::assertSame(42, $entry->getWorklogId(), 'the resend updates the worklog it booked');
    }

    /** The resend keeps the remap also when the mirror issue is gone by then. */
    public function testAResentSaveOfARemappedEntryKeepsTheRemapWhenTheMirrorIssueIsGone(): void
    {
        $this->logInSession('unittest');
        $this->stubJiraFindingTheMirrorIssue();
        $created = $this->saved(['description' => 'A']);
        $this->mirrorProjectOneToAnInternalJira();
        $payload = ['id' => $created['id'], 'version' => $created['version'], 'ticket' => 'EXT-1', 'description' => 'B'];
        $this->save($payload);
        $this->mirrorIssueGone = true;

        $data = $this->save($payload);

        $this->assertStatusCode(200);
        self::assertIsArray($data['result'] ?? null);
        self::assertSame('INT-7', $data['result']['ticket'] ?? null, 'the answer names the stored ticket');
        $entry = $this->storedEntry($created['id']);
        self::assertSame('INT-7', $entry->getTicket());
        self::assertSame('EXT-1', $entry->getInternalJiraTicketOriginalKey());
    }

    /** A save naming the typed key with other content changed is a change, and the version guards it. */
    public function testASaveOfARemappedEntryWithOtherContentIsAConflict(): void
    {
        $this->logInSession('unittest');
        $this->stubJiraFindingTheMirrorIssue();
        $created = $this->saved(['description' => 'A']);
        $this->mirrorProjectOneToAnInternalJira();
        $this->save(['id' => $created['id'], 'version' => $created['version'], 'ticket' => 'EXT-1', 'description' => 'B']);

        $this->save(['id' => $created['id'], 'version' => $created['version'], 'ticket' => 'EXT-1', 'description' => 'C']);

        $this->assertStatusCode(409);
        self::assertSame('B', $this->storedEntry($created['id'])->getDescription());
    }

    /** A resend naming another external key than the remapped one is a change, and the version guards it. */
    public function testASaveOfARemappedEntryWithAnotherExternalKeyIsAConflict(): void
    {
        $this->logInSession('unittest');
        $this->stubJiraFindingTheMirrorIssue();
        $created = $this->saved(['description' => 'A']);
        $this->mirrorProjectOneToAnInternalJira();
        $this->save(['id' => $created['id'], 'version' => $created['version'], 'ticket' => 'EXT-1', 'description' => 'B']);

        $this->save(['id' => $created['id'], 'version' => $created['version'], 'ticket' => 'EXT-2', 'description' => 'B']);

        $this->assertStatusCode(409);
        self::assertSame('INT-7', $this->storedEntry($created['id'])->getTicket());
    }

    public function testAResentSaveWhoseFirstAttemptStoppedBeforeTheDayClassesStoresThem(): void
    {
        $this->logInSession('unittest');
        $this->stubJiraFindingTheMirrorIssue();
        $this->saved(['start' => '08:00:00', 'end' => '08:30:00']);
        $created = $this->saved(['description' => 'A']);
        $this->storeWithoutItsJiraStep($created['id'], ['start' => '08:15:00', 'duration' => '105']);

        $this->save(['id' => $created['id'], 'version' => $created['version'], 'start' => '08:15:00', 'description' => 'A']);

        $this->assertStatusCode(200);
        self::assertSame(EntryClass::OVERLAP, $this->storedEntry($created['id'])->getClass());
    }

    public function testAResentSaveWhoseFirstAttemptStoppedBeforeTheRemapIsRemapped(): void
    {
        $this->logInSession('unittest');
        $this->stubJiraFindingTheMirrorIssue();
        $created = $this->saved(['description' => 'A']);
        $this->mirrorProjectOneToAnInternalJira();
        $this->storeWithoutItsJiraStep($created['id'], ['ticket' => 'EXT-1', 'description' => 'B']);

        $data = $this->save(['id' => $created['id'], 'version' => $created['version'], 'ticket' => 'EXT-1', 'description' => 'B']);

        $this->assertStatusCode(200);
        self::assertIsArray($data['result'] ?? null);
        $entry = $this->storedEntry($created['id']);
        self::assertSame('INT-7', $entry->getTicket(), 'the resend remaps the entry');
        self::assertSame('EXT-1', $entry->getInternalJiraTicketOriginalKey());
        self::assertSame(1, $this->worklogWrites);
        self::assertSame($entry->getVersion(), $data['result']['version'] ?? null);
    }

    /**
     * What a save leaves when it commits and stops before the entry event.
     *
     * @param array<string, string> $content
     */
    private function storeWithoutItsJiraStep(int $id, array $content): void
    {
        foreach ($content as $column => $value) {
            $this->connection()->executeStatement(sprintf('UPDATE entries SET %s = ? WHERE id = ?', $column), [$value, $id]);
        }

        $this->connection()->executeStatement('UPDATE entries SET version = version + 1 WHERE id = ?', [$id]);
    }

    /**
     * From now on, project 1 books on the internal Jira (ticket system 1) only.
     */
    private function mirrorProjectOneToAnInternalJira(): void
    {
        $connection = $this->connection();
        $connection->executeStatement("UPDATE ticket_systems SET type = 'JIRA', book_time = 1 WHERE id = 1");
        $connection->executeStatement("UPDATE projects SET internal_jira_project_key = 'INT', internal_jira_ticket_system = 1, ticket_system = NULL, jira_id = 'EXT' WHERE id = 1");
    }

    /**
     * Jira finds the mirror issue INT-7. While it searches, another writer may
     * change the entry.
     */
    private function stubJiraFindingTheMirrorIssue(): void
    {
        $connection = $this->connection();
        $issue = new stdClass();
        $issue->key = 'INT-7';
        $found = new stdClass();
        $found->issues = [$issue];
        $none = new stdClass();
        $none->issues = [];
        $api = self::createStub(JiraOAuthApiService::class);
        $api->method('searchTicket')->willReturnCallback(function () use ($connection, $found, $none): stdClass {
            if (null !== $this->changeDuringSearch) {
                $connection->executeStatement("UPDATE entries SET description = 'C', version = version + 1 WHERE id = ?", [$this->changeDuringSearch]);
                $this->changeDuringSearch = null;
            }

            return $this->mirrorIssueGone ? $none : $found;
        });
        $api->method('updateEntryJiraWorkLog')->willReturnCallback(function (Entry $entry): void {
            ++$this->worklogWrites;
            $entry->setWorklogId(42);
            $entry->setSyncedToTicketsystem(true);
        });
        $api->method('createTicket')->willThrowException(new JiraApiException('Jira refused to create the issue', 400));
        $factory = self::createStub(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturn($api);
        self::getContainer()->set(JiraOAuthApiFactory::class, $factory);
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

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
        $doctrine = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);
        $manager = $doctrine->getManager();
        $manager->clear();
        $entry = $manager->getRepository(Entry::class)->find($id);
        self::assertInstanceOf(Entry::class, $entry);

        return $entry;
    }
}
