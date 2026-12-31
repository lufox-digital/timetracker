<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Tracking;

use App\Controller\Tracking\SaveEntryAction;
use App\Entity\SyncRun;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\EventSubscriber\EntryEventSubscriber;
use App\Mcp\Tool\UpdateEntryTool;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Sync\SyncWorklogsService;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AbstractWebTestCase;
use Tests\Fixtures\Jira\FileJira;
use Tests\Fixtures\Jira\FileJiraApiFactory;
use Tests\Traits\BooksAgentWork;
use Tests\Traits\SavesTrackingEntries;

use function array_map;
use function array_replace;
use function is_array;
use function sprintf;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * An entry whose ticket is removed books nothing any more, so its worklog goes, or the time stays
 * counted on that ticket.
 *
 * @internal
 */
#[CoversClass(SaveEntryAction::class)]
#[CoversClass(EntryEventSubscriber::class)]
final class SaveEntryRemovedTicketTest extends AbstractWebTestCase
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

    /**
     * @return iterable<string, array{array<string, string|int>}>
     */
    public static function removedTicketProvider(): iterable
    {
        yield 'the ticket only' => [['ticket' => '']];
        yield 'zero is no ticket either' => [['ticket' => '0']];
        yield 'with other times' => [['ticket' => '', 'end' => '11:00:00']];
        yield 'with a project that has no ticket system' => [['ticket' => '', 'project_id' => 2]];
        yield 'with a project of another customer' => [['ticket' => '', 'project_id' => 2, 'customer_id' => 2]];
    }

    /**
     * @param array<string, string|int> $values
     */
    #[DataProvider('removedTicketProvider')]
    public function testTheWorklogOfARemovedTicketIsDeletedOnce(array $values): void
    {
        $this->projectTwoHasNoTicketSystem((int) ($values['customer_id'] ?? 1));
        $saved = $this->saved(['ticket' => 'SA-1']);
        $worklogId = $this->worklogIdOf($saved['id']);

        $answer = $this->save($saved + $values);

        $this->assertStatusCode(200);
        self::assertArrayNotHasKey('worklogNotBooked', $answer);
        $this->assertUnlinked($saved['id']);
        $this->save(['id' => $saved['id'], 'description' => 'another text'] + $values);
        self::assertSame(['POST issue/SA-1/worklog', sprintf('DELETE issue/SA-1/worklog/%d', $worklogId)], $this->jira->requests());
    }

    /**
     * Jira refuses the deletion: the ticket goes back to the entry, with the project it belongs to, and the
     * next save that removes it deletes the worklog. What else the save changed stays changed.
     *
     * @param array<string, string|int> $values
     */
    #[DataProvider('removedTicketProvider')]
    public function testTheTicketStaysUntilItsWorklogIsDeleted(array $values): void
    {
        $this->projectTwoHasNoTicketSystem((int) ($values['customer_id'] ?? 1));
        $saved = $this->saved(['ticket' => 'SA-1']);
        $worklogId = $this->worklogIdOf($saved['id']);
        $this->jira->refuse(sprintf('DELETE issue/SA-1/worklog/%d', $worklogId));

        $answer = $this->save($saved + $values + ['description' => 'another text']);

        $this->assertStatusCode(200);
        self::assertSame([$this->notice($saved['id'], 'ticket_kept')], $answer['worklogNotBooked'] ?? null);
        self::assertArrayNotHasKey('jiraAuthorization', $answer);
        $row = $this->storedRow($saved['id']);
        self::assertSame(['SA-1', 1, 1, $worklogId, 'another text'], [$row['ticket'], $row['project_id'], $row['customer_id'], $row['worklog_id'], $row['description']]);
        self::assertSame($values['end'] ?? '10:00:00', $row['end']);
        self::assertIsArray($answer['result']);
        self::assertSame(['SA-1', 1, 1, $row['version']], [$answer['result']['ticket'] ?? null, $answer['result']['project'], $answer['result']['customer'], $answer['result']['version']]);

        $this->jira->refuse();
        $answer = $this->save(['id' => $saved['id']] + $values);

        self::assertArrayNotHasKey('worklogNotBooked', $answer);
        self::assertIsArray($answer['result']);
        self::assertArrayNotHasKey('ticket', $answer['result']);
        self::assertSame([], $this->jira->worklogs());
        $this->assertUnlinked($saved['id']);
    }

    /**
     * The new project books on another Jira, which knows nothing of the worklog. Also when the first
     * deletion is refused, only the Jira of the project before is asked.
     */
    public function testTheWorklogIsDeletedOnTheJiraOfTheProjectBefore(): void
    {
        $otherFile = (string) tempnam(sys_get_temp_dir(), 'jira');
        try {
            $other = new FileJira($otherFile);
            $this->projectTwoHasNoTicketSystem();
            $this->database()->executeStatement("INSERT INTO ticket_systems (id, name, type, book_time, url, login, password, public_key, private_key, ticketurl) VALUES (2, 'other Jira', 'JIRA', 1, 'https://other.example.com', '', '', '', '', '') ON DUPLICATE KEY UPDATE type = VALUES(type), book_time = VALUES(book_time)");
            $this->database()->executeStatement('UPDATE projects SET ticket_system = 2 WHERE id = 2');
            $this->entityManager()->clear();
            $factory = self::getContainer()->get(JiraOAuthApiFactory::class);
            self::assertInstanceOf(FileJiraApiFactory::class, $factory);
            $factory->setJiraOf(2, $other);
            $saved = $this->saved(['ticket' => 'SA-1']);
            $this->jira->refuse(sprintf('DELETE issue/SA-1/worklog/%d', $this->worklogIdOf($saved['id'])));

            $answer = $this->save($saved + ['ticket' => '', 'project_id' => 2]);

            self::assertSame([['entryId' => $saved['id'], 'reason' => 'ticket_kept', 'ticket' => 'SA-1', 'ticketSystemId' => 1, 'ticketSystemName' => 'testSystem']], $answer['worklogNotBooked'] ?? null);

            $this->jira->refuse();
            $this->save(['id' => $saved['id'], 'ticket' => '', 'project_id' => 2]);

            self::assertSame([], $this->jira->worklogs());
            $this->assertUnlinked($saved['id']);
            self::assertSame(0, $other->calls());
        } finally {
            unlink($otherFile);
        }
    }

    public function testAWorklogThatJiraNoLongerHasIsUnlinked(): void
    {
        $saved = $this->saved(['ticket' => 'SA-1']);
        $this->jira->request('DELETE', sprintf('issue/SA-1/worklog/%d', $this->worklogIdOf($saved['id'])), []);

        $answer = $this->save($saved + ['ticket' => '']);

        self::assertArrayNotHasKey('worklogNotBooked', $answer);
        $this->assertUnlinked($saved['id']);
    }

    /**
     * @return iterable<string, array{list<string>, array{ticketSystemId: int|null, ticketSystemName: string}}>
     */
    public static function nobodyDeletesProvider(): iterable
    {
        $known = ['ticketSystemId' => 1, 'ticketSystemName' => 'testSystem'];
        yield 'the user denied the connection' => [['DELETE FROM users_ticket_systems WHERE user_id = 1 AND ticket_system_id = 1', "INSERT INTO users_ticket_systems (user_id, ticket_system_id, accesstoken, tokensecret, avoidconnection) VALUES (1, 1, '', '', 1)"], $known];
        yield 'time booking is off' => [['UPDATE ticket_systems SET book_time = 0 WHERE id = 1'], $known];
        yield 'the project has no ticket system any more' => [['UPDATE projects SET ticket_system = NULL WHERE id = 1'], $known];
        yield 'and nothing names the ticket system' => [['UPDATE projects SET ticket_system = NULL WHERE id = 1', 'DELETE FROM worklog_sync_state'], ['ticketSystemId' => null, 'ticketSystemName' => '']];
        yield 'time booking is off, without a sync state' => [['UPDATE ticket_systems SET book_time = 0 WHERE id = 1', 'DELETE FROM worklog_sync_state'], $known];
    }

    /**
     * TimeTracker cannot delete the worklog at all: the ticket is removed, and the answer names once what stays.
     *
     * @param list<string>                                              $settings
     * @param array{ticketSystemId: int|null, ticketSystemName: string} $ticketSystem
     */
    #[DataProvider('nobodyDeletesProvider')]
    public function testAWorklogThatNobodyCanDeleteIsNamedOnce(array $settings, array $ticketSystem): void
    {
        $saved = $this->saved(['ticket' => 'SA-1']);
        foreach ($settings as $setting) {
            $this->database()->executeStatement($setting);
        }

        $this->entityManager()->clear();
        $calls = $this->jira->calls();

        $answer = $this->save($saved + ['ticket' => '']);

        $this->assertStatusCode(200);
        self::assertSame([array_replace($this->notice($saved['id'], 'worklog_left'), $ticketSystem)], $answer['worklogNotBooked'] ?? null);
        self::assertSame('', $this->storedRow($saved['id'])['ticket']);

        $answer = $this->save(['id' => $saved['id'], 'ticket' => '', 'description' => 'another text']);

        self::assertArrayNotHasKey('worklogNotBooked', $answer);
        self::assertSame($calls, $this->jira->calls());
    }

    /** "Keep remote" on a conflict about a deleted worklog would delete the entry. */
    public function testAParkedConflictGoesWithTheWorklog(): void
    {
        $saved = $this->saved(['ticket' => 'SA-1']);
        $this->jira->editWorklog($this->worklogIdOf($saved['id']), 'by somebody in Jira', 60);
        $this->save($saved + ['ticket' => 'SA-1', 'end' => '11:00:00']);
        self::assertSame('1', $this->number("SELECT COUNT(*) FROM worklog_sync_state WHERE status = 'conflict' AND entry_id = ?", $saved['id']));

        $this->save(['id' => $saved['id'], 'ticket' => '']);

        self::assertSame([], $this->jira->worklogs());
        $this->assertUnlinked($saved['id']);
    }

    public function testAnEntryWithoutAWorklogAsksNobody(): void
    {
        $this->projectTwoHasNoTicketSystem();
        $saved = $this->saved(['ticket' => 'XY-9', 'project_id' => 2]);

        $answer = $this->save($saved + ['ticket' => '', 'project_id' => 2]);

        $this->assertStatusCode(200);
        self::assertArrayNotHasKey('worklogNotBooked', $answer);
        self::assertSame(0, $this->jira->calls());
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function mirroredProvider(): iterable
    {
        yield 'the API clears the external key too' => [['ticket' => '']];
        yield 'the page sends the external key back' => [['ticket' => '', 'extTicket' => 'EXT-1']];
    }

    /**
     * The worklog of a mirrored project is in the internal Jira.
     *
     * @param array<string, string> $values
     */
    #[DataProvider('mirroredProvider')]
    public function testTheWorklogOfAMirroredEntryIsDeletedInTheInternalJira(array $values): void
    {
        $this->mirrorProjectOne();
        $saved = $this->saved(['ticket' => 'EXT-1']);
        self::assertSame('INT-7', $this->storedRow($saved['id'])['ticket']);
        self::assertCount(1, $this->jira->worklogs());

        $answer = $this->save(['id' => $saved['id']] + $values);

        $this->assertStatusCode(200);
        self::assertArrayNotHasKey('worklogNotBooked', $answer);
        self::assertSame([], $this->jira->worklogs());
        $this->assertUnlinked($saved['id']);
    }

    /**
     * @param array<string, string> $values
     */
    #[DataProvider('mirroredProvider')]
    public function testAMirroredEntryKeepsBothItsTickets(array $values): void
    {
        $this->mirrorProjectOne();
        $saved = $this->saved(['ticket' => 'EXT-1']);
        $this->jira->refuse(sprintf('DELETE issue/INT-7/worklog/%d', $this->worklogIdOf($saved['id'])));

        $answer = $this->save(['id' => $saved['id']] + $values);

        self::assertIsArray($answer['worklogNotBooked'] ?? null);
        self::assertSame([['ticket_kept', 'INT-7']], array_map(static fn (mixed $notice): array => is_array($notice) ? [$notice['reason'], $notice['ticket']] : [], $answer['worklogNotBooked']));
        $row = $this->storedRow($saved['id']);
        self::assertSame(['INT-7', 'EXT-1'], [$row['ticket'], $row['internal_jira_ticket_original_key']]);
    }

    /** ADR-031: the worklog is the one of the human entry, which follows its agent entry. */
    public function testTheWorklogOfAnAgentUnitIsDeleted(): void
    {
        $this->setBookingRule();
        $unit = $this->book(['start' => '10:05', 'ticket' => 'SA-1', 'description' => 'one']);
        self::assertCount(1, $this->jira->worklogs());

        $this->entityManager()->clear();
        $this->useToken(['entries:write', 'reporting:read']);
        $tool = self::getContainer()->get(UpdateEntryTool::class);
        self::assertInstanceOf(UpdateEntryTool::class, $tool);
        $answer = $tool->updateEntry($unit['agent'], ticket: '');

        self::assertArrayNotHasKey('worklogNotBooked', $answer);
        self::assertSame([], $this->jira->worklogs());
        $human = $this->storedRow($unit['human']);
        self::assertSame(['', null, 0], [$human['ticket'], $human['worklog_id'], $human['synced_to_ticketsystem']]);
        self::assertSame($human['version'], $human['rule_version'], 'the rule still owns the entry');
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function unitProjectProvider(): iterable
    {
        yield 'the ticket only' => [null];
        yield 'with another project' => ['2'];
    }

    /** ADR-031: the entries of a unit are on one ticket, so all of them get it back. */
    #[DataProvider('unitProjectProvider')]
    public function testAnAgentUnitKeepsItsTicketTogether(?string $project): void
    {
        $this->projectTwoHasNoTicketSystem();
        $this->setBookingRule();
        $unit = $this->book(['start' => '10:05', 'ticket' => 'SA-1', 'description' => 'one']);
        $this->jira->refuse(sprintf('DELETE issue/SA-1/worklog/%d', $this->worklogIdOf($unit['human'])));
        $this->entityManager()->clear();
        $this->useToken(['entries:write', 'reporting:read']);
        $tool = self::getContainer()->get(UpdateEntryTool::class);
        self::assertInstanceOf(UpdateEntryTool::class, $tool);

        $answer = $tool->updateEntry($unit['agent'], project: $project, ticket: '');

        self::assertEquals([$this->notice($unit['human'], 'ticket_kept')], $answer['worklogNotBooked'] ?? null);
        self::assertIsArray($answer['result']);
        self::assertSame(['SA-1', 1], [$answer['result']['ticket'] ?? null, $answer['result']['project']]);
        [$agent, $human] = [$this->storedRow($unit['agent']), $this->storedRow($unit['human'])];
        self::assertSame([['SA-1', 1, 1], ['SA-1', 1, 1]], [[$agent['ticket'], $agent['project_id'], $agent['customer_id']], [$human['ticket'], $human['project_id'], $human['customer_id']]]);
        self::assertSame($human['version'], $human['rule_version'], 'the rule still owns the entry');

        $this->jira->refuse();
        $tool->updateEntry($unit['agent'], ticket: '');

        self::assertSame([], $this->jira->worklogs());
        self::assertSame(['', ''], [$this->storedRow($unit['agent'])['ticket'], $this->storedRow($unit['human'])['ticket']]);
    }

    /** The rule is off, and an agent entry got another ticket: only what the save moved goes back. */
    public function testAnAgentEntryOnAnotherTicketStaysThere(): void
    {
        $unit = $this->storeUnit();
        $this->saved(['id' => $unit['human'], 'ticket' => 'SA-1']);
        $this->database()->executeStatement("UPDATE entries SET ticket = 'SA-2' WHERE id = ?", [$unit['first']]);
        $this->jira->refuse(sprintf('DELETE issue/SA-1/worklog/%d', $this->worklogIdOf($unit['human'])));
        $this->entityManager()->clear();

        $answer = $this->save(['id' => $unit['human'], 'ticket' => '']);

        self::assertSame([$this->notice($unit['human'], 'ticket_kept')], $answer['worklogNotBooked'] ?? null);
        self::assertSame(['SA-1', 'SA-2'], [$this->storedRow($unit['human'])['ticket'], $this->storedRow($unit['first'])['ticket']]);
    }

    /** A sync run neither books the entry again nor misses its worklog. */
    public function testALaterSyncRunLeavesTheEntryAlone(): void
    {
        $saved = $this->saved(['ticket' => 'SA-1']);
        $this->save($saved + ['ticket' => '']);
        $requests = $this->jira->requests();

        $run = $this->syncRun();

        self::assertSame('completed', $run->getStatus()->value);
        self::assertSame($requests, $this->jira->requests());
        self::assertSame([], $this->jira->worklogs());
        self::assertSame(0, (int) $this->number('SELECT COUNT(*) FROM sync_run_items WHERE entry_id = ?', $saved['id']));
        $this->assertUnlinked($saved['id']);
    }

    /** Syncs the day of the entries of save(). */
    private function syncRun(): SyncRun
    {
        $this->entityManager()->clear();
        $user = $this->entityManager()->find(User::class, 1);
        $ticketSystem = $this->entityManager()->find(TicketSystem::class, 1);
        $sync = self::getContainer()->get(SyncWorklogsService::class);
        self::assertInstanceOf(User::class, $user);
        self::assertInstanceOf(TicketSystem::class, $ticketSystem);
        self::assertInstanceOf(SyncWorklogsService::class, $sync);

        return $sync->syncUser($user, $user, $ticketSystem, new DateTimeImmutable('2024-03-13'), new DateTimeImmutable('2024-03-13'));
    }

    /**
     * @return array<string, int|string>
     */
    private function notice(int $entryId, string $reason): array
    {
        return ['entryId' => $entryId, 'reason' => $reason, 'ticket' => 'SA-1', 'ticketSystemId' => 1, 'ticketSystemName' => 'testSystem'];
    }

    /** Project 2 belongs to the customer of project 1 unless another one is given, so an entry can change to it. */
    private function projectTwoHasNoTicketSystem(int $customerId = 1): void
    {
        $this->database()->executeStatement("INSERT IGNORE INTO customers (id, name, active, global) VALUES (2, 'another customer', 1, 1)");
        $this->database()->executeStatement("UPDATE projects SET customer_id = ?, jira_id = 'XY', active = 1, ticket_system = NULL, internal_jira_project_key = NULL WHERE id = 2", [$customerId]);
        $this->entityManager()->clear();
    }

    private function worklogIdOf(int $entryId): int
    {
        $worklogId = $this->storedRow($entryId)['worklog_id'];
        self::assertIsInt($worklogId);

        return $worklogId;
    }

    private function assertUnlinked(int $entryId): void
    {
        $row = $this->storedRow($entryId);
        self::assertSame([null, 0], [$row['worklog_id'], $row['synced_to_ticketsystem']]);
        self::assertSame(0, (int) $this->number('SELECT COUNT(*) FROM worklog_sync_state WHERE entry_id = ?', $entryId), 'nothing is left to compare with Jira');
    }

    private function number(string $sql, int $entryId): string
    {
        $number = $this->database()->fetchOne($sql, [$entryId]);
        self::assertIsNumeric($number);

        return (string) $number;
    }
}
