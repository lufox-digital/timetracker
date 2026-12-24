<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Personio;

use App\Dto\Personio\AbsencePeriod;
use App\Dto\Personio\AbsenceType;
use App\Entity\Activity;
use App\Entity\Entry;
use App\Entity\PersonioConfig;
use App\Entity\SyncRun;
use App\Entity\SyncRunItem;
use App\Entity\User;
use App\Enum\SyncRunStatus;
use App\Enum\SyncRunType;
use App\Service\Personio\AbsenceImportService;
use App\Service\Personio\AttendanceExportService;
use App\Service\Personio\PersonioClient;
use App\Service\Personio\PersonioClientFactory;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AbstractWebTestCase;
use Tests\Traits\CreatesWorklogSyncFixtures;

/**
 * A Personio run has no ticket system. The unit tests of the two services mock the
 * entity manager, so only the database can tell whether such a run can be stored.
 *
 * @internal
 */
final class PersonioRunDatabaseTest extends AbstractWebTestCase
{
    use CreatesWorklogSyncFixtures;

    /** A Monday. */
    private const string DAY = '2030-05-13';

    private PersonioConfig $config;

    /** @var list<AbsencePeriod> the absences Personio lists */
    private array $absences = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpWorklogSyncFixtures();
        $this->developer->setPersonioEmployeeId(42)->setPersonioSyncEnabled(true);

        $this->config = new PersonioConfig()
            ->setName('Personio')
            ->setBaseUrl('https://personio.example.invalid')
            ->setClientId('client')
            ->setClientSecret('unused')
            ->setAbsenceProject($this->project);
        $this->entityManager->persist($this->config);
        $this->entityManager->persist(new Activity()->setName(Activity::HOLIDAY)->setNeedsTicket(false)->setFactor(1.0));
        $this->entityManager->flush();

        $client = self::createStub(PersonioClient::class);
        $client->method('createAttendancePeriod')->willReturn('period-1');
        $client->method('listAbsenceTypes')->willReturn([new AbsenceType('type-vacation', 'Urlaub', null, 'DAY')]);
        $this->absences = [new AbsencePeriod('absence-1', '42', 'type-vacation', self::DAY . 'T00:00:00.000', null, self::DAY . 'T00:00:00.000', null, 'APPROVED', null)];
        $client->method('listAbsencePeriods')->willReturnCallback(fn (): array => $this->absences);
        $factory = self::createStub(PersonioClientFactory::class);
        $factory->method('create')->willReturn($client);
        self::getContainer()->set(PersonioClientFactory::class, $factory);
    }

    public function testAnExportRunIsStored(): void
    {
        $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();

        $stored = $this->storedRun(SyncRunType::PERSONIO_EXPORT);

        self::assertSame(SyncRunType::PERSONIO_EXPORT, $stored->getType());
        self::assertSame(SyncRunStatus::COMPLETED, $stored->getStatus());
        self::assertSame(['created' => 1], $stored->getCounters());
        self::assertNull($stored->getTicketSystem());
    }

    public function testAnImportRunIsStored(): void
    {
        $stored = $this->storedRun(SyncRunType::PERSONIO_IMPORT);

        self::assertSame(SyncRunType::PERSONIO_IMPORT, $stored->getType());
        self::assertSame(SyncRunStatus::COMPLETED, $stored->getStatus());
        self::assertSame(['imported' => 1], $stored->getCounters());
        self::assertNull($stored->getTicketSystem());
    }

    /**
     * The record of the first run tells the second which period in Personio is ours:
     * without it every run would create the attendance again.
     */
    public function testALaterExportRunRecognisesThePeriodOfTheFirst(): void
    {
        $entry = $this->createSyncEntry($this->developer, self::DAY);
        $this->entityManager->flush();
        $entryId = $entry->getId();
        $this->storedRun(SyncRunType::PERSONIO_EXPORT);

        self::assertSame(['in_sync' => 1], $this->storedRun(SyncRunType::PERSONIO_EXPORT)->getCounters());

        $entry = $this->entityManager->find(Entry::class, $entryId);
        self::assertInstanceOf(Entry::class, $entry);
        $this->entityManager->remove($entry);
        $this->entityManager->flush();

        self::assertSame(['deleted' => 1], $this->storedRun(SyncRunType::PERSONIO_EXPORT)->getCounters());
        self::assertSame([], $this->storedRun(SyncRunType::PERSONIO_EXPORT)->getCounters());
    }

    public function testALaterImportRunRecognisesTheEntryOfTheFirst(): void
    {
        $this->storedRun(SyncRunType::PERSONIO_IMPORT);

        self::assertSame(['in_sync' => 1], $this->storedRun(SyncRunType::PERSONIO_IMPORT)->getCounters());

        $this->absences = [];

        self::assertSame(['cancelled' => 1], $this->storedRun(SyncRunType::PERSONIO_IMPORT)->getCounters());
        self::assertSame([], $this->storedRun(SyncRunType::PERSONIO_IMPORT)->getCounters());
    }

    #[DataProvider('directionProvider')]
    public function testARunWithoutAnActiveConfigurationIsStoredAsFailed(SyncRunType $direction): void
    {
        $this->config->setActive(false);
        $this->entityManager->flush();

        $stored = $this->storedRun($direction);

        self::assertSame(SyncRunStatus::FAILED, $stored->getStatus());
        $item = $stored->getItems()->first();
        self::assertInstanceOf(SyncRunItem::class, $item);
        self::assertStringContainsString('configuration', $item->getReason());
    }

    /**
     * @return iterable<string, array{SyncRunType}>
     */
    public static function directionProvider(): iterable
    {
        yield 'export' => [SyncRunType::PERSONIO_EXPORT];
        yield 'import' => [SyncRunType::PERSONIO_IMPORT];
    }

    /**
     * Runs the direction for the developer and reads the run back from the database.
     */
    private function storedRun(SyncRunType $direction): SyncRun
    {
        $day = new DateTimeImmutable(self::DAY);
        $user = $this->entityManager->find(User::class, $this->developer->getId());
        self::assertInstanceOf(User::class, $user);

        if (SyncRunType::PERSONIO_EXPORT === $direction) {
            $service = self::getContainer()->get(AttendanceExportService::class);
            self::assertInstanceOf(AttendanceExportService::class, $service);
            $runId = $service->exportUser($user, $day, $day)->getId();
        } else {
            $service = self::getContainer()->get(AbsenceImportService::class);
            self::assertInstanceOf(AbsenceImportService::class, $service);
            $runId = $service->importUser($user, $day, $day)->getId();
        }

        $this->entityManager->clear();
        $stored = $this->entityManager->find(SyncRun::class, $runId);
        self::assertInstanceOf(SyncRun::class, $stored);

        return $stored;
    }
}
