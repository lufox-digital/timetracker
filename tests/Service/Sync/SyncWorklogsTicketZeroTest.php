<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Sync;

use App\Dto\Jira\JiraIssueKeySearchResult;
use App\Dto\Jira\JiraUserIdentity;
use App\Entity\Entry;
use App\Entity\SyncRunItem;
use App\Enum\SyncRunStatus;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Sync\SyncWorklogsService;
use App\Service\Sync\VerifyWorklogsService;
use DateTime;
use DateTimeImmutable;
use Tests\AbstractWebTestCase;
use Tests\Traits\CreatesWorklogSyncFixtures;

use function array_map;
use function array_values;

/**
 * An entry with ticket "0" has no ticket as far as the app is concerned
 * (SaveEntryAction, WorklogWriteService::push). The sync candidates must agree,
 * or every run picks the entry up, push() skips it, and the skip is counted as
 * an item error that ends each run of that user completed_with_errors.
 *
 * Runs the real services against the test database; only the Jira API is stubbed.
 *
 * @internal
 */
final class SyncWorklogsTicketZeroTest extends AbstractWebTestCase
{
    use CreatesWorklogSyncFixtures;

    private const string DAY = '2030-04-10';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpWorklogSyncFixtures();

        $api = self::createStub(JiraOAuthApiService::class);
        $api->method('getMyself')->willReturn(new JiraUserIdentity(accountId: 'acc-developer'));
        $api->method('searchIssueKeysWithWorklogs')->willReturn(new JiraIssueKeySearchResult([], false));
        $api->method('getIssueWorklogs')->willReturn([]);
        $factory = self::createStub(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturn($api);
        self::getContainer()->set(JiraOAuthApiFactory::class, $factory);

        $entry = new Entry()
            ->setUser($this->developer)->setProject($this->project)->setTicket('0')
            ->setDay(new DateTime(self::DAY))->setStart('09:00:00')->setEnd('10:00:00');
        $entry->setDuration(60);
        $this->entityManager->persist($entry);
        $this->entityManager->flush();
    }

    public function testSyncRunWithATicketZeroEntryEndsCompletedWithoutErrorItem(): void
    {
        $service = self::getContainer()->get(SyncWorklogsService::class);
        self::assertInstanceOf(SyncWorklogsService::class, $service);

        $syncRun = $service->syncUser($this->developer, $this->developer, $this->ticketSystem, new DateTimeImmutable(self::DAY), new DateTimeImmutable(self::DAY));

        self::assertSame([], self::itemKinds($syncRun->getItems()->toArray()));
        self::assertSame(0, $syncRun->getCounters()['errors'] ?? 0);
        self::assertSame(SyncRunStatus::COMPLETED, $syncRun->getStatus());
    }

    public function testVerifyRunDoesNotReportATicketZeroEntryAsNeverSynced(): void
    {
        $service = self::getContainer()->get(VerifyWorklogsService::class);
        self::assertInstanceOf(VerifyWorklogsService::class, $service);

        $syncRun = $service->verify($this->developer, $this->ticketSystem, new DateTimeImmutable(self::DAY), new DateTimeImmutable(self::DAY));

        self::assertSame([], self::itemKinds($syncRun->getItems()->toArray()));
        self::assertSame(0, $syncRun->getCounters()['never_synced'] ?? 0);
        self::assertSame(SyncRunStatus::COMPLETED, $syncRun->getStatus());
    }

    /**
     * @param array<array-key, SyncRunItem> $items
     *
     * @return list<string>
     */
    private static function itemKinds(array $items): array
    {
        return array_values(array_map(static fn (SyncRunItem $item): string => $item->getKind()->value . ': ' . $item->getReason(), $items));
    }
}
