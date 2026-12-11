<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Mcp\Tool;

use App\Entity\Entry;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Enum\EntrySource;
use App\Event\EntryEvent;
use App\Mcp\Tool\LogTimeTool;
use App\Repository\EntryRepository;
use ArrayObject;
use Doctrine\DBAL\Connection;
use Mcp\Exception\ToolCallException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Tests\AbstractWebTestCase;
use Tests\Traits\ActsAsApiTokenUser;

use function array_unique;
use function array_values;
use function assert;

/**
 * ADR-025 Task 7: under its PAT the agent dual-writes BOTH streams — a
 * source=agent wall-clock entry and a delegated source=human, estimated=true
 * entry — with the token owner as the responsible user (derived in
 * SaveEntryAction, never passed by the client). Without the agent args the tool
 * keeps its single human write.
 *
 * @internal
 *
 * @coversNothing
 */
final class LogTimeToolSourceTest extends AbstractWebTestCase
{
    use ActsAsApiTokenUser;

    /**
     * @return list<Entry>
     */
    private function entriesForDay(string $day): array
    {
        $manager = self::getContainer()->get('doctrine')->getManager();
        $manager->clear();
        $repository = $manager->getRepository(Entry::class);
        assert($repository instanceof EntryRepository);

        /** @var list<Entry> */
        return $repository->findBy(['user' => 1, 'day' => $day]);
    }

    /**
     * #1110: the entry events of the pair are dispatched after its transaction committed. An
     * entry event pushes the worklog, and a worklog create first commits its outbox row; inside
     * the pair's transaction that row would not be durable before the create is sent.
     */
    public function testTheEntryEventsOfADualWriteAreDispatchedAfterItsTransaction(): void
    {
        $this->useToken(['entries:write', 'reporting:read']);
        [$levels, $outside] = $this->recordEntryEventNesting();

        self::getContainer()->get(LogTimeTool::class)->logTime(
            project: '1',
            activity: '1',
            ticket: 'SA-300',
            date: '2024-05-23',
            description: 'deferred events',
            agentWalltimeMinutes: 60,
            humanMinutes: 30,
        );

        self::assertNotSame([], $levels->getArrayCopy());
        self::assertSame([$outside], array_values(array_unique($levels->getArrayCopy())));
    }

    /** A pair rolled back dispatches no entry event: nothing of it may reach Jira. */
    public function testARolledBackDualWriteDispatchesNoEntryEvent(): void
    {
        $this->useToken(['entries:write', 'reporting:read']);
        [$levels] = $this->recordEntryEventNesting();

        try {
            self::getContainer()->get(LogTimeTool::class)->logTime(
                project: '1',
                activity: '1',
                ticket: 'SA-400',
                start: '23:00',
                date: '2024-05-24',
                description: 'rolled back',
                agentWalltimeMinutes: 30,
                humanMinutes: 180,
            );
            self::fail('expected the overrunning human write to raise a ToolCallException');
        } catch (ToolCallException) {
            // Expected: what follows asserts that nothing was logged.
        }

        self::assertSame([], $levels->getArrayCopy());
    }

    /**
     * #1110 review (#911): Jira refuses the user's token while the pair's held-back entry
     * events push its worklogs. The tool's answer still says where to connect Jira, once per
     * ticket system.
     */
    public function testADualWriteTellsWhereToConnectAJiraThatRefusedTheToken(): void
    {
        $this->useToken(['entries:write', 'reporting:read']);
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(EntryEvent::CREATED, static function (EntryEvent $entryEvent): void {
            $ticketSystem = self::getContainer()->get('doctrine')->getRepository(TicketSystem::class)->find(1);
            self::assertInstanceOf(TicketSystem::class, $ticketSystem);
            $entryEvent->requireJiraAuthorization($ticketSystem);
        });

        $result = self::getContainer()->get(LogTimeTool::class)->logTime(
            project: '1',
            activity: '1',
            ticket: 'SA-500',
            date: '2024-05-25',
            description: 'refused token',
            agentWalltimeMinutes: 30,
            humanMinutes: 20,
        );

        self::assertSame([[
            'ticketSystemId' => 1,
            'ticketSystemName' => 'testSystem',
            'url' => '/jira/connect/1',
        ]], $result['jiraAuthorization'] ?? null);
    }

    /** A dual write Jira took without a refusal carries no connect notice. */
    public function testADualWriteWithoutARefusalCarriesNoConnectNotice(): void
    {
        $this->useToken(['entries:write', 'reporting:read']);

        $result = self::getContainer()->get(LogTimeTool::class)->logTime(
            project: '1',
            activity: '1',
            ticket: 'SA-600',
            date: '2024-05-26',
            description: 'no refusal',
            agentWalltimeMinutes: 30,
            humanMinutes: 20,
        );

        self::assertArrayNotHasKey('jiraAuthorization', $result);
    }

    /**
     * Records the transaction nesting level at each entry event.
     *
     * @return array{ArrayObject<int, int>, int} the levels, and the level outside the tool
     */
    private function recordEntryEventNesting(): array
    {
        $connection = self::getContainer()->get('doctrine')->getConnection();
        self::assertInstanceOf(Connection::class, $connection);
        /** @var ArrayObject<int, int> $levels */
        $levels = new ArrayObject();
        $record = static function () use ($levels, $connection): void {
            $levels[] = $connection->getTransactionNestingLevel();
        };
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(EntryEvent::CREATED, $record);
        $dispatcher->addListener(EntryEvent::UPDATED, $record);

        return [$levels, $connection->getTransactionNestingLevel()];
    }

    public function testDualWritePersistsAgentAndDelegatedHumanEntries(): void
    {
        $this->useToken(['entries:write', 'reporting:read']);

        self::getContainer()->get(LogTimeTool::class)->logTime(
            project: '1',
            activity: '1',
            ticket: 'SA-100',
            date: '2024-05-20',
            description: 'agent session',
            agentWalltimeMinutes: 120,
            humanMinutes: 45,
            touchpoints: ['prompts' => 7, 'reviews' => 2],
        );

        $entries = $this->entriesForDay('2024-05-20');
        self::assertCount(2, $entries);

        $bySource = [];
        foreach ($entries as $entry) {
            $bySource[$entry->getSource()->value] = $entry;
        }

        self::assertArrayHasKey('agent', $bySource);
        self::assertArrayHasKey('human', $bySource);

        $agent = $bySource['agent'];
        self::assertSame(120, $agent->getDuration());
        self::assertFalse($agent->isEstimated());
        self::assertInstanceOf(User::class, $agent->getResponsibleUser());
        self::assertSame(1, $agent->getResponsibleUser()->getId());

        $human = $bySource['human'];
        self::assertSame(45, $human->getDuration());
        self::assertTrue($human->isEstimated());
        self::assertSame(['prompts' => 7, 'reviews' => 2], $human->getTouchpoints());
        self::assertInstanceOf(User::class, $human->getResponsibleUser());
        self::assertSame(1, $human->getResponsibleUser()->getId());

        // The two halves are linked symmetrically, so either side finds its partner.
        self::assertSame($human->getId(), $agent->getPairedEntryId());
        self::assertSame($agent->getId(), $human->getPairedEntryId());
        self::assertSame($human->getId(), $agent->toArray()['pairedEntry']);
    }

    public function testDualWriteRollsBackAgentEntryWhenHumanWriteFails(): void
    {
        $this->useToken(['entries:write', 'reporting:read']);

        // start=23:00: the agent 30-min write fits (23:30) and persists, but the
        // human 180-min write overruns midnight and throws AFTER it. The pair must
        // be atomic, so the already-persisted agent entry has to roll back too.
        try {
            self::getContainer()->get(LogTimeTool::class)->logTime(
                project: '1',
                activity: '1',
                ticket: 'SA-200',
                start: '23:00',
                date: '2024-05-22',
                description: 'atomic dual-write',
                agentWalltimeMinutes: 30,
                humanMinutes: 180,
            );
            self::fail('expected the overrunning human write to raise a ToolCallException');
        } catch (ToolCallException) {
            // expected: the human write overruns midnight and fails
        }

        // Count via the shared DBAL connection the test harness holds: wrapInTransaction
        // rolls the failed dual-write back to a savepoint inside the test's own outer
        // transaction, so the already-persisted agent entry must be gone. (Querying a
        // reset EntityManager would open a fresh view blind to this transaction.)
        self::assertInstanceOf(Connection::class, $this->connection);
        $orphans = $this->connection->fetchOne(
            "SELECT COUNT(*) FROM entries WHERE user_id = 1 AND day = '2024-05-22'",
        );
        self::assertEquals(0, $orphans, 'the agent entry must roll back with the failed human write — no orphan');
    }

    public function testRejectsNonPositiveAgentWalltime(): void
    {
        $this->useToken(['entries:write', 'reporting:read']);

        try {
            self::getContainer()->get(LogTimeTool::class)->logTime(
                project: '1',
                activity: '1',
                date: '2024-05-23',
                agentWalltimeMinutes: 0,
                humanMinutes: 45,
            );
            self::fail('expected a ToolCallException for non-positive agentWalltimeMinutes');
        } catch (ToolCallException $toolCallException) {
            self::assertStringContainsString('agentWalltimeMinutes', $toolCallException->getMessage());
        }
    }

    public function testRejectsNonPositiveHumanMinutes(): void
    {
        $this->useToken(['entries:write', 'reporting:read']);

        try {
            self::getContainer()->get(LogTimeTool::class)->logTime(
                project: '1',
                activity: '1',
                date: '2024-05-24',
                agentWalltimeMinutes: 120,
                humanMinutes: 0,
            );
            self::fail('expected a ToolCallException for non-positive humanMinutes');
        } catch (ToolCallException $toolCallException) {
            self::assertStringContainsString('humanMinutes', $toolCallException->getMessage());
        }
    }

    public function testSingleHumanWriteWithoutAgentArgs(): void
    {
        $this->useToken(['entries:write', 'reporting:read']);

        self::getContainer()->get(LogTimeTool::class)->logTime(
            project: '1',
            activity: '1',
            ticket: 'SA-101',
            durationMinutes: 60,
            date: '2024-05-21',
            description: 'plain human log',
        );

        $entries = $this->entriesForDay('2024-05-21');
        self::assertCount(1, $entries);
        self::assertSame(EntrySource::HUMAN, $entries[0]->getSource());
        self::assertFalse($entries[0]->isEstimated());
        self::assertNull($entries[0]->getTouchpoints());
    }
}
