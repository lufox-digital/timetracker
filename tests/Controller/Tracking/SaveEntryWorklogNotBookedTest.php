<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Tracking;

use App\Controller\Tracking\SaveEntryAction;
use App\EventSubscriber\EntryEventSubscriber;
use App\Service\ClockInterface;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraRequestDeadline;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;
use Tests\Fixtures\Jira\FileJira;
use Tests\Fixtures\Jira\FileJiraApiFactory;
use Tests\Traits\BooksAgentWork;
use Tests\Traits\SavesTrackingEntries;

use function array_column;
use function array_keys;
use function array_replace;
use function array_values;
use function json_decode;
use function sprintf;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * #1251: the entry is saved whatever the ticket system answers, and the answer of the save names the
 * worklog that was not booked.
 *
 * @internal
 */
#[CoversClass(SaveEntryAction::class)]
#[CoversClass(EntryEventSubscriber::class)]
final class SaveEntryWorklogNotBookedTest extends AbstractWebTestCase
{
    use BooksAgentWork;
    use SavesTrackingEntries;

    private FileJira $jira;

    protected function setUp(): void
    {
        parent::setUp();

        $this->jira = $this->useFileJira();
        $this->bookProjectOneOnJira();
        $this->logInSession('unittest');
        // One container for every request of a test: it holds the Jira of the test.
        $this->client->disableReboot();
    }

    protected function tearDown(): void
    {
        $this->forgetAgentWork();

        parent::tearDown();
    }

    public function testATicketJiraDoesNotHaveIsNamedAndTheEntryIsSaved(): void
    {
        $this->jira->lacks('SA-404');

        $answer = $this->save(['ticket' => 'SA-404']);

        $this->assertStatusCode(200);
        $id = $this->idIn($answer);
        self::assertSame([$this->notBooked($id, 'ticket_not_found', 'SA-404')], $answer['worklogNotBooked'] ?? null);
        self::assertSame(['SA-404', null, 0], $this->linkOf($id));
        self::assertSame([], $this->jira->worklogs());
    }

    /** Any other failure of the push is named too, without what the ticket system said. */
    public function testAJiraThatRefusesTheRequestIsNamedWithoutItsWords(): void
    {
        $this->jira->refuse('GET issue/SA-1');

        $answer = $this->save(['ticket' => 'SA-1']);

        $this->assertStatusCode(200);
        $id = $this->idIn($answer);
        self::assertSame([$this->notBooked($id, 'failed', 'SA-1')], $answer['worklogNotBooked'] ?? null);
        self::assertSame(['SA-1', null, 0], $this->linkOf($id));
    }

    /** The worklog of the first ticket is gone, so the row must not look sent any more. */
    public function testAChangeFromABookedToAMissingTicketIsNamedAndLeavesTheEntryToTheSync(): void
    {
        $this->jira->lacks('SA-404');
        $saved = $this->saved(['ticket' => 'SA-1']);
        self::assertCount(1, $this->jira->worklogs());

        $answer = $this->save($saved + ['ticket' => 'SA-404']);

        $this->assertStatusCode(200);
        self::assertSame([$this->notBooked($saved['id'], 'ticket_not_found', 'SA-404')], $answer['worklogNotBooked'] ?? null);
        self::assertSame([], $this->jira->worklogs());
        self::assertSame(['SA-404', null, 0], $this->linkOf($saved['id']));
    }

    /**
     * The worklog of the first ticket is deleted, then the booking on the second one fails. The row must
     * not name the deleted worklog, or the next save parks it as missing in Jira, books nothing, and has
     * nothing to tell.
     */
    public function testTheSaveAfterAFailedTicketChangeBooksTheWorklog(): void
    {
        $saved = $this->saved(['ticket' => 'SA-1']);
        $this->jira->refuse('GET issue/SA-2');
        $answer = $this->save($saved + ['ticket' => 'SA-2']);
        self::assertSame([$this->notBooked($saved['id'], 'failed', 'SA-2')], $answer['worklogNotBooked'] ?? null);
        self::assertSame(['SA-2', null, 0], $this->linkOf($saved['id']));
        self::assertSame([], $this->jira->worklogs());

        $this->jira->refuse();
        $answer = $this->save(['id' => $saved['id'], 'ticket' => 'SA-2']);

        self::assertArrayNotHasKey('worklogNotBooked', $answer);
        self::assertSame(['SA-2'], array_values(array_column($this->jira->worklogs(), 'issue')));
    }

    /**
     * The worklog of the first ticket was gone before the change. Jira does not tell whether it is on
     * another ticket system, so the row keeps its id, and the next save parks the entry and says so.
     */
    public function testAWorklogGoneBeforeAFailedTicketChangeIsParkedByTheNextSave(): void
    {
        $saved = $this->saved(['ticket' => 'SA-1']);
        $this->jira->request('DELETE', $this->worklogOf($saved['id'], 'SA-1'), []);
        $this->jira->refuse('GET issue/SA-2');
        $answer = $this->save($saved + ['ticket' => 'SA-2']);
        self::assertSame([$this->notBooked($saved['id'], 'failed', 'SA-2')], $answer['worklogNotBooked'] ?? null);

        $this->jira->refuse();
        $answer = $this->save(['id' => $saved['id'], 'ticket' => 'SA-2']);

        self::assertSame([$this->notBooked($saved['id'], 'parked', 'SA-2')], $answer['worklogNotBooked'] ?? null);
        self::assertSame([], $this->jira->worklogs());
    }

    /** The answer to a create can differ from what Jira stores; the next save compares with what it stores. */
    public function testTheSaveAfterTheBookingWritesTheWorklog(): void
    {
        $saved = $this->saved(['ticket' => 'SA-1']);

        $answer = $this->save($saved + ['ticket' => 'SA-1', 'end' => '11:00:00']);

        self::assertArrayNotHasKey('worklogNotBooked', $answer);
        self::assertSame([7200], array_values(array_column($this->jira->worklogs(), 'timeSpentSeconds')));
    }

    /** The worklog is booked, but its state in Jira is not known: the next save writes it and parks nothing. */
    public function testTheSaveAfterABookingThatCouldNotBeReadWritesTheWorklog(): void
    {
        $this->jira->refuse('GET issue/SA-1/worklog/1');
        $answer = $this->save(['ticket' => 'SA-1']);
        $id = $this->idIn($answer);
        self::assertSame([$this->notBooked($id, 'failed', 'SA-1')], $answer['worklogNotBooked'] ?? null);
        self::assertSame(['SA-1', 1, 1], $this->linkOf($id));
        self::assertFalse($this->syncStatusOf($id), 'no state is stored');

        $this->jira->refuse();
        $answer = $this->save(['id' => $id, 'ticket' => 'SA-1', 'end' => '11:00:00']);

        self::assertArrayNotHasKey('worklogNotBooked', $answer);
        self::assertSame([7200], array_values(array_column($this->jira->worklogs(), 'timeSpentSeconds')));
    }

    /** A state from before the booking must not stay either, or the next save compares with it. */
    public function testTheSaveAfterATicketChangeThatCouldNotBeReadWritesTheWorklog(): void
    {
        $saved = $this->saved(['ticket' => 'SA-1']);
        $this->jira->refuse('GET issue/SA-2/worklog/2');
        $answer = $this->save($saved + ['ticket' => 'SA-2']);
        self::assertSame([$this->notBooked($saved['id'], 'failed', 'SA-2')], $answer['worklogNotBooked'] ?? null);
        self::assertSame(['SA-2', 2, 1], $this->linkOf($saved['id']));
        self::assertFalse($this->syncStatusOf($saved['id']), 'the state of the worklog before is gone');

        $this->jira->refuse();
        $answer = $this->save(['id' => $saved['id'], 'ticket' => 'SA-2', 'end' => '11:00:00']);

        self::assertArrayNotHasKey('worklogNotBooked', $answer);
        self::assertSame([7200], array_values(array_column($this->jira->worklogs(), 'timeSpentSeconds')));
    }

    /**
     * The ticket changes to one of the internal Jira, which does not have it yet. The worklog is deleted on
     * the own Jira, so the row names it no more, and a later save books the entry in the internal Jira.
     */
    public function testAMissingInternalTicketIsBookedOnceItExists(): void
    {
        $internalFile = (string) tempnam(sys_get_temp_dir(), 'jira');
        try {
            $internal = new FileJira($internalFile);
            $internal->lacks('INT-404');
            $saved = $this->saved(['ticket' => 'SA-1']);
            $this->mirrorProjectOneInto($internal);

            $answer = $this->save($saved + ['ticket' => 'INT-404']);

            $this->assertStatusCode(200);
            self::assertSame([$this->notBookedOnTwo($saved['id'], 'ticket_not_found', 'INT-404')], $answer['worklogNotBooked'] ?? null);
            self::assertSame([], $this->jira->worklogs());
            self::assertSame(['INT-404', null, 0], $this->linkOf($saved['id']));

            $internal->lacks();
            $answer = $this->save(['id' => $saved['id'], 'ticket' => 'INT-404']);

            self::assertArrayNotHasKey('worklogNotBooked', $answer);
            self::assertSame(['INT-404'], array_values(array_column($internal->worklogs(), 'issue')));
            self::assertSame([], $this->jira->worklogs());
        } finally {
            unlink($internalFile);
        }
    }

    /**
     * The internal Jira books the entry, and the own one deletes the worklog of the ticket before. Two Jiras
     * can give the same id, as here: the entry keeps the link to the new worklog.
     */
    public function testTheLinkToTheInternalJiraStaysWhenBothWorklogsHaveTheSameId(): void
    {
        $internalFile = (string) tempnam(sys_get_temp_dir(), 'jira');
        try {
            $internal = new FileJira($internalFile);
            $saved = $this->saved(['ticket' => 'SA-1']);
            $this->mirrorProjectOneInto($internal);

            $answer = $this->save($saved + ['ticket' => 'INT-5']);

            self::assertArrayNotHasKey('worklogNotBooked', $answer);
            self::assertSame([], $this->jira->worklogs());
            self::assertSame([1], array_keys($internal->worklogs()));
            self::assertSame(['INT-5', 1, 1], $this->linkOf($saved['id']));
        } finally {
            unlink($internalFile);
        }
    }

    /** The own Jira does not have the worklog either, and does not tell where it is: the row keeps the id. */
    public function testAWorklogThatNoJiraFindsStaysInTheRowOfAMissingInternalTicket(): void
    {
        $internalFile = (string) tempnam(sys_get_temp_dir(), 'jira');
        try {
            $internal = new FileJira($internalFile);
            $internal->lacks('INT-404');
            $saved = $this->saved(['ticket' => 'SA-1']);
            $this->jira->request('DELETE', $this->worklogOf($saved['id'], 'SA-1'), []);
            $this->mirrorProjectOneInto($internal);

            $answer = $this->save($saved + ['ticket' => 'INT-404']);

            self::assertSame([$this->notBookedOnTwo($saved['id'], 'ticket_not_found', 'INT-404')], $answer['worklogNotBooked'] ?? null);
            self::assertSame(['INT-404', 1, 1], $this->linkOf($saved['id']));
        } finally {
            unlink($internalFile);
        }
    }

    /**
     * The project before books on another Jira, which still has the worklog. The Jira of the new project
     * has neither the worklog nor the ticket: the row keeps the id, or the way back books the time twice.
     */
    public function testAMissingTicketOnAnotherJiraKeepsTheWorklogOfTheProjectBefore(): void
    {
        $otherFile = (string) tempnam(sys_get_temp_dir(), 'jira');
        try {
            $other = new FileJira($otherFile);
            $other->lacks('TIM-404');
            $this->setUpTicketSystemTwo($other);
            $this->database()->executeStatement("UPDATE projects SET customer_id = 1, jira_id = 'TIM', active = 1, ticket_system = 2 WHERE id = 2");
            $this->entityManager()->clear();
            $saved = $this->saved(['ticket' => 'SA-1']);
            [, $worklogId] = $this->linkOf($saved['id']);

            $answer = $this->save($saved + ['ticket' => 'TIM-404', 'project_id' => 2]);

            $this->assertStatusCode(200);
            self::assertSame([$this->notBookedOnTwo($saved['id'], 'ticket_not_found', 'TIM-404')], $answer['worklogNotBooked'] ?? null);
            self::assertSame(['TIM-404', $worklogId, 1], $this->linkOf($saved['id']));

            $answer = $this->save(['id' => $saved['id'], 'ticket' => 'SA-1']);

            self::assertArrayNotHasKey('worklogNotBooked', $answer);
            self::assertSame([3600], array_values(array_column($this->jira->worklogs(), 'timeSpentSeconds')));
            self::assertSame([], $other->worklogs());
        } finally {
            unlink($otherFile);
        }
    }

    /**
     * A save that parks the entry for a decision writes nothing to Jira, so the answer says so and the
     * notice of an earlier save does not disappear.
     */
    public function testASaveThatParksTheEntryIsNamed(): void
    {
        $saved = $this->saved(['ticket' => 'SA-1']);
        $worklogId = $this->linkOf($saved['id'])[1];
        self::assertIsInt($worklogId);
        $this->jira->editWorklog($worklogId, 'by somebody in Jira', 60);

        $answer = $this->save($saved + ['ticket' => 'SA-1', 'end' => '11:00:00']);

        self::assertSame([$this->notBooked($saved['id'], 'parked', 'SA-1')], $answer['worklogNotBooked'] ?? null);
        self::assertSame('conflict', $this->syncStatusOf($saved['id']));
        self::assertSame([60], array_values(array_column($this->jira->worklogs(), 'timeSpentSeconds')));
    }

    public function testASaveOnATicketThatVanishedAfterTheBookingIsNamed(): void
    {
        $saved = $this->saved(['ticket' => 'SA-1']);
        $this->jira->lacks('SA-1');

        $answer = $this->save($saved + ['ticket' => 'SA-1', 'end' => '11:00:00']);

        self::assertSame([$this->notBooked($saved['id'], 'parked', 'SA-1')], $answer['worklogNotBooked'] ?? null);
        self::assertSame('orphaned', $this->syncStatusOf($saved['id']));
    }

    /** Jira refuses to delete the worklog of the first ticket, and the second one is missing: every save says so. */
    public function testEverySaveIsNamedWhileTheWorklogStaysOnTheFirstTicket(): void
    {
        $saved = $this->saved(['ticket' => 'SA-1']);
        $this->jira->lacks('SA-404');
        $this->jira->refuse('DELETE ' . $this->worklogOf($saved['id'], 'SA-1'));
        $answer = $this->save($saved + ['ticket' => 'SA-404']);
        self::assertSame([$this->notBooked($saved['id'], 'failed', 'SA-404')], $answer['worklogNotBooked'] ?? null);

        $this->jira->refuse();
        $answer = $this->save(['id' => $saved['id'], 'ticket' => 'SA-404', 'description' => 'another text']);

        self::assertSame([$this->notBooked($saved['id'], 'parked', 'SA-404')], $answer['worklogNotBooked'] ?? null);
        self::assertSame(['SA-1'], array_values(array_column($this->jira->worklogs(), 'issue')));
    }

    /** A lookup without an answer says nothing about the worklog: the entry is not parked, and the next save moves it. */
    public function testALookupThatFailsDoesNotParkTheEntry(): void
    {
        $saved = $this->saved(['ticket' => 'SA-1']);
        $delete = 'DELETE ' . $this->worklogOf($saved['id'], 'SA-1');
        $this->jira->refuse($delete);
        $this->save($saved + ['ticket' => 'SA-2']);

        $this->jira->refuse('POST worklog/list');
        $answer = $this->save(['id' => $saved['id'], 'ticket' => 'SA-2']);
        self::assertSame([$this->notBooked($saved['id'], 'failed', 'SA-2')], $answer['worklogNotBooked'] ?? null);
        self::assertSame('in_sync', $this->syncStatusOf($saved['id']));

        $this->jira->refuse();
        $answer = $this->save(['id' => $saved['id'], 'ticket' => 'SA-2']);
        self::assertArrayNotHasKey('worklogNotBooked', $answer);
        self::assertSame(['SA-2'], array_values(array_column($this->jira->worklogs(), 'issue')));
    }

    /** The internal Jira of a mirrored project fails before the entry has a ticket there. */
    public function testAFailedRemapIsNamedForTheInternalTicketSystem(): void
    {
        $this->mirrorProjectOne();
        $this->jira->refuse('POST search/');

        $answer = $this->save(['ticket' => 'EXT-1']);

        $this->assertStatusCode(200);
        self::assertSame([$this->notBooked($this->idIn($answer), 'failed', 'EXT-1')], $answer['worklogNotBooked'] ?? null);
    }

    /** The time limit counts from the start of the save, whatever client asks Jira. */
    public function testASaveStartsTheTimeItHasForJira(): void
    {
        $this->save(['ticket' => 'SA-1']);

        $deadline = self::getContainer()->get(JiraRequestDeadline::class);
        self::assertInstanceOf(JiraRequestDeadline::class, $deadline);
        self::assertSame(JiraRequestDeadline::REQUEST_SECONDS, $deadline->requestSeconds());
    }

    /** A second request of the same login waits for the session until the first one is answered. */
    public function testASaveThatWaitedTooLongForTheSessionStoresTheEntryAndAsksNothing(): void
    {
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(ClockInterface::class, $clock);
        $this->client->setServerParameters(['REQUEST_TIME_FLOAT' => $clock->now()->getTimestamp() - 24.0]);

        $answer = $this->save(['ticket' => 'SA-1']);

        $this->assertStatusCode(200);
        $id = $this->idIn($answer);
        self::assertSame([$this->notBooked($id, 'failed', 'SA-1')], $answer['worklogNotBooked'] ?? null);
        self::assertSame([], $this->jira->worklogs());

        $this->client->setServerParameters([]);
        $answer = $this->save(['id' => $id, 'ticket' => 'SA-1']);
        self::assertArrayNotHasKey('worklogNotBooked', $answer);
        self::assertCount(1, $this->jira->worklogs());
    }

    public function testACorrectedTicketIsBookedAndNamedNoMore(): void
    {
        $this->jira->lacks('SA-404');
        $saved = $this->saved(['ticket' => 'SA-404']);

        $answer = $this->save($saved + ['ticket' => 'SA-1']);

        $this->assertStatusCode(200);
        self::assertArrayNotHasKey('worklogNotBooked', $answer);
        self::assertSame(['SA-1'], array_values(array_column($this->jira->worklogs(), 'issue')));
    }

    /** The partial update of the API passes the answer of the save on. */
    public function testAPartialUpdateNamesItToo(): void
    {
        $this->jira->lacks('SA-404');
        $saved = $this->saved(['ticket' => 'SA-1']);

        $this->client->request(Request::METHOD_PATCH, sprintf('/api/v2/entries/%d', $saved['id']), [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], '{"ticket":"SA-404"}');

        $this->assertStatusCode(200);
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($answer);
        self::assertSame([$this->notBooked($saved['id'], 'ticket_not_found', 'SA-404')], $answer['worklogNotBooked'] ?? null);
    }

    /**
     * @return iterable<string, array{array<string, string>, list<string>, int}>
     */
    public static function silentProvider(): iterable
    {
        yield 'the ticket exists' => [['ticket' => 'SA-1'], [], 1];
        yield 'no ticket' => [['ticket' => ''], [], 0];
        yield 'the ticket system books no time' => [['ticket' => 'SA-404'], ['UPDATE ticket_systems SET book_time = 0 WHERE id = 1'], 0];
        yield 'the user denied the connection' => [['ticket' => 'SA-404'], [
            'DELETE FROM users_ticket_systems WHERE user_id = 1 AND ticket_system_id = 1',
            "INSERT INTO users_ticket_systems (user_id, ticket_system_id, accesstoken, tokensecret, avoidconnection) VALUES (1, 1, '', '', 1)",
        ], 0];
    }

    /**
     * @param array<string, string> $values
     * @param list<string>          $settings
     */
    #[DataProvider('silentProvider')]
    public function testNothingIsNamedWhen(array $values, array $settings, int $worklogs): void
    {
        $this->jira->lacks('SA-404');
        foreach ($settings as $setting) {
            $this->database()->executeStatement($setting);
        }

        $answer = $this->save($values);

        $this->assertStatusCode(200);
        self::assertArrayNotHasKey('worklogNotBooked', $answer);
        self::assertCount($worklogs, $this->jira->worklogs());
        self::assertSame($worklogs > 0, $this->jira->calls() > 0);
    }

    /** The external key of a mirrored project is no ticket of the internal Jira, where the worklog goes. */
    public function testTheExternalKeyOfAMirroredProjectIsNotAsked(): void
    {
        $this->mirrorProjectOne();
        $this->jira->lacks('EXT-1');

        $answer = $this->save(['ticket' => 'EXT-1']);

        $this->assertStatusCode(200);
        self::assertArrayNotHasKey('worklogNotBooked', $answer);
        self::assertCount(1, $this->jira->worklogs());
    }

    /**
     * @return array<string, int|string>
     */
    private function notBooked(int $entryId, string $reason, string $ticket): array
    {
        return ['entryId' => $entryId, 'reason' => $reason, 'ticket' => $ticket, 'ticketSystemId' => 1, 'ticketSystemName' => 'testSystem'];
    }

    /** From now on, project 1 still books on its own Jira and mirrors into ticket system 2. */
    private function mirrorProjectOneInto(FileJira $internal): void
    {
        $this->setUpTicketSystemTwo($internal);
        $this->database()->executeStatement("UPDATE projects SET internal_jira_project_key = 'INT', internal_jira_ticket_system = 2 WHERE id = 1");
        $this->entityManager()->clear();
    }

    /** Ticket system 2 is another Jira that books time. */
    private function setUpTicketSystemTwo(FileJira $other): void
    {
        $this->database()->executeStatement("INSERT INTO ticket_systems (id, name, type, book_time, url, login, password, public_key, private_key, ticketurl) VALUES (2, 'other Jira', 'JIRA', 1, 'https://other.example.com', '', '', '', '', '') ON DUPLICATE KEY UPDATE name = VALUES(name), type = VALUES(type), book_time = VALUES(book_time)");
        $this->database()->executeStatement("INSERT INTO users_ticket_systems (user_id, ticket_system_id, accesstoken, tokensecret, avoidconnection) VALUES (1, 2, 'token', 'secret', 0)");
        $this->entityManager()->clear();
        $factory = self::getContainer()->get(JiraOAuthApiFactory::class);
        self::assertInstanceOf(FileJiraApiFactory::class, $factory);
        $factory->setJiraOf(2, $other);
    }

    /** The path of the entry's worklog in Jira. */
    private function worklogOf(int $entryId, string $issue): string
    {
        $worklogId = $this->linkOf($entryId)[1];
        self::assertIsInt($worklogId);

        return sprintf('issue/%s/worklog/%d', $issue, $worklogId);
    }

    private function syncStatusOf(int $entryId): mixed
    {
        return $this->database()->fetchOne('SELECT status FROM worklog_sync_state WHERE entry_id = ?', [$entryId]);
    }

    /**
     * @return array<string, int|string>
     */
    private function notBookedOnTwo(int $entryId, string $reason, string $ticket): array
    {
        return array_replace($this->notBooked($entryId, $reason, $ticket), ['ticketSystemId' => 2, 'ticketSystemName' => 'other Jira']);
    }

    /**
     * @return array{mixed, mixed, mixed} the ticket, the worklog and whether it counts as sent
     */
    private function linkOf(int $entryId): array
    {
        $row = $this->storedRow($entryId);

        return [$row['ticket'], $row['worklog_id'], $row['synced_to_ticketsystem']];
    }
}
