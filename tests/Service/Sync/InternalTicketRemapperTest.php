<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Sync;

use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Enum\TicketSystemType;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Sync\InternalTicketRemapper;
use App\Service\Sync\WorklogWriteService;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * #1118: which entries wait for their internal ticket remap, and what the deferred
 * remap leaves alone.
 */
#[CoversClass(InternalTicketRemapper::class)]
final class InternalTicketRemapperTest extends TestCase
{
    #[DataProvider('pendingProvider')]
    public function testAnEntryWaitsForItsRemapOnlyWithAnExternalTicketAndNoOriginalKey(string $ticket, ?string $originalKey, bool $pending): void
    {
        $entry = $this->entry($ticket)->setInternalJiraTicketOriginalKey($originalKey);

        self::assertSame($pending, $this->remapper(self::createStub(JiraOAuthApiFactory::class))->isPending($entry));
    }

    /**
     * @return iterable<string, array{string, ?string, bool}>
     */
    public static function pendingProvider(): iterable
    {
        yield 'external ticket' => ['TIM-1', null, true];
        yield 'external ticket with an original key' => ['TIM-2', 'TIM-1', false];
        yield 'ticket of the internal project' => ['INT-7', null, false];
        yield 'no ticket' => ['', null, false];
    }

    /**
     * Only the save knows the ticket a carried worklog id was booked on: the deferred
     * remap neither asks Jira nor books anything for such an entry.
     */
    public function testAnEntryHoldingAWorklogIdIsLeftToItsNextSave(): void
    {
        $factory = $this->createMock(JiraOAuthApiFactory::class);
        $factory->expects(self::never())->method('create');
        $entry = $this->entry('TIM-1')->setWorklogId(77);

        self::assertNull($this->remapper($factory)->remapPending($entry));
        self::assertSame('TIM-1', $entry->getTicket());
    }

    private function entry(string $ticket): Entry
    {
        return new Entry()
            ->setUser(new User()->setId(7)->setUsername('owner'))
            ->setTicket($ticket)
            ->setProject(new Project()->setInternalJiraProjectKey('INT')->setInternalJiraTicketSystem('9'));
    }

    private function remapper(JiraOAuthApiFactory $factory): InternalTicketRemapper
    {
        $repository = self::createStub(ObjectRepository::class);
        $repository->method('find')->willReturn(new TicketSystem()->setType(TicketSystemType::JIRA)->setBookTime(true));
        $registry = self::createStub(ManagerRegistry::class);
        $registry->method('getRepository')->willReturn($repository);

        return new InternalTicketRemapper($factory, $registry, self::createStub(WorklogWriteService::class));
    }
}
