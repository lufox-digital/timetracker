<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Personio;

use App\Dto\Personio\AttendancePeriod;
use App\Entity\Entry;
use App\Entity\PersonioAttendanceExport;
use App\Entity\PersonioConfig;
use App\Entity\SyncRun;
use App\Entity\SyncRunItem;
use App\Entity\User;
use App\Enum\EntrySource;
use App\Enum\SyncItemKind;
use App\Enum\SyncRunStatus;
use App\Exception\Personio\PersonioApiException;
use App\Repository\EntryRepository;
use App\Repository\PersonioAttendanceExportRepository;
use App\Repository\PersonioConfigRepository;
use App\Repository\UserRepository;
use App\Service\Personio\AttendanceExportService;
use App\Service\Personio\AttendanceProjector;
use App\Service\Personio\PersonioClient;
use App\Service\Personio\PersonioClientFactory;
use ArrayObject;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

use function array_combine;
use function array_filter;
use function array_keys;
use function array_map;
use function array_shift;
use function array_values;
use function count;
use function intdiv;
use function ksort;
use function sprintf;
use function strval;
use function substr;

#[CoversClass(AttendanceExportService::class)]
#[AllowMockObjectsWithoutExpectations]
final class AttendanceExportServiceTest extends TestCase
{
    private EntityManagerInterface&MockObject $entityManager;
    private EntryRepository&MockObject $entryRepository;
    private PersonioAttendanceExportRepository&MockObject $exportRepository;
    private PersonioConfigRepository&MockObject $configRepository;
    private PersonioClientFactory&MockObject $clientFactory;
    private PersonioClient&MockObject $client;
    private UserRepository&MockObject $userRepository;
    private AttendanceExportService $service;

    /** @var list<object> */
    private array $persisted = [];

    /** @var list<object> */
    private array $removed = [];

    /** @var array<string, list<Entry>> keyed by Y-m-d */
    private array $entriesByDay = [];

    /** @var array<string, PersonioAttendanceExport> keyed by Y-m-d */
    private array $stateByDay = [];

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->entityManager->method('isOpen')->willReturn(true);
        $this->entityManager->method('persist')->willReturnCallback(
            function (object $object): void { $this->persisted[] = $object; },
        );
        $this->entityManager->method('remove')->willReturnCallback(
            function (object $object): void { $this->removed[] = $object; },
        );

        $this->entryRepository = $this->createMock(EntryRepository::class);
        $this->entryRepository->method('findByDay')->willReturnCallback(
            function (int $userId, string $day, ?EntrySource $source = null): array {
                $entries = $this->entriesByDay[$day] ?? [];
                if ($source instanceof EntrySource) {
                    $entries = array_values(array_filter(
                        $entries,
                        static fn (Entry $entry): bool => $entry->getSource() === $source,
                    ));
                }

                return $entries;
            },
        );

        $this->exportRepository = $this->createMock(PersonioAttendanceExportRepository::class);
        $this->exportRepository->method('findOneByUserAndDay')->willReturnCallback(
            fn (User $user, DateTimeImmutable $day): ?PersonioAttendanceExport => $this->stateByDay[$day->format('Y-m-d')] ?? null,
        );

        $this->configRepository = $this->createMock(PersonioConfigRepository::class);
        $this->client = $this->createMock(PersonioClient::class);
        $this->clientFactory = $this->createMock(PersonioClientFactory::class);
        $this->clientFactory->method('create')->willReturn($this->client);
        $this->userRepository = $this->createMock(UserRepository::class);

        $this->service = new AttendanceExportService(
            $this->entityManager,
            $this->entryRepository,
            $this->exportRepository,
            $this->configRepository,
            $this->clientFactory,
            $this->userRepository,
            new AttendanceProjector(),
            new MockClock('2026-07-01 12:00:00'),
        );
    }

    public function testExportsNewDayCreatesPeriodsAndState(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $this->entriesByDay['2026-07-01'] = [
            $this->entry($user, '2026-07-01', '09:00:00', '10:00:00'),
            $this->entry($user, '2026-07-01', '11:00:00', '12:00:00'),
        ];

        $this->client->expects(self::exactly(2))
            ->method('createAttendancePeriod')
            ->willReturnOnConsecutiveCalls('1001', '1002');
        $this->client->expects(self::never())->method('updateAttendancePeriod');
        $this->client->expects(self::never())->method('deleteAttendancePeriod');

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(SyncRunStatus::COMPLETED, $run->getStatus());
        self::assertSame(2, $run->getCounters()['created'] ?? 0);

        $state = $this->persistedExport();
        self::assertSame(['1001', '1002'], $state->getPeriodIds());
        self::assertCount(2, $state->getBasePayload());
    }

    /**
     * Personio already holds hours of a day TimeTracker has no record of: typed in
     * there by hand, or created by a run that could not be stored. The day is left
     * alone as a whole, so the hours are not recorded twice.
     */
    #[DataProvider('collidingPeriodProvider')]
    public function testADayPersonioAlreadyHoldsIsNotExported(AttendancePeriod $untracked): void
    {
        $user = $this->dayWithTwoIntervals();
        $this->client->method('listAttendancePeriods')->willReturn([$untracked]);
        $this->client->expects(self::never())->method('createAttendancePeriod');
        $this->client->expects(self::never())->method('updateAttendancePeriod');
        $this->client->expects(self::never())->method('deleteAttendancePeriod');

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(SyncRunStatus::COMPLETED, $run->getStatus());
        self::assertSame(['conflicts' => 1], $run->getCounters());
        self::assertTrue($this->runHasItem($run, SyncItemKind::CONFLICT, 'Personio already holds attendance; day not exported: 2026-07-01'));
        self::assertNull($this->firstPersisted(PersonioAttendanceExport::class));
    }

    /**
     * @return iterable<string, array{AttendancePeriod}>
     */
    public static function collidingPeriodProvider(): iterable
    {
        yield 'the same hours' => [self::period('2026-07-01T09:00:00', '2026-07-01T10:00:00')];
        yield 'overlapping the second interval' => [self::period('2026-07-01T11:30:00', '2026-07-01T13:00:00')];
        yield 'still running' => [self::period('2026-07-01T10:30:00', null)];
        yield 'from the evening before' => [self::period('2026-06-30T22:00:00', '2026-07-01T09:30:00', day: '2026-06-30')];
        yield 'with another offset' => [self::period(self::elsewhere('2026-07-01 09:30:00'), self::elsewhere('2026-07-01 09:45:00'))];
        yield 'a duration without times' => [self::period('', null)];
    }

    #[DataProvider('compatiblePeriodProvider')]
    public function testOtherHoursInPersonioDoNotStopTheExport(AttendancePeriod $untracked): void
    {
        $user = $this->dayWithTwoIntervals();
        $this->client->expects(self::once())->method('listAttendancePeriods')
            ->with('42', self::equalTo($this->day('2026-06-30')), self::equalTo($this->day('2026-07-02')))
            ->willReturn([$untracked]);
        $this->client->expects(self::exactly(2))->method('createAttendancePeriod')->willReturnOnConsecutiveCalls('1001', '1002');

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(['created' => 2], $run->getCounters());
    }

    /**
     * @return iterable<string, array{AttendancePeriod}>
     */
    public static function compatiblePeriodProvider(): iterable
    {
        yield 'hours that only touch' => [self::period('2026-07-01T10:00:00', '2026-07-01T11:00:00')];
        yield 'a duration of the day before' => [self::period('', null, day: '2026-06-30')];
        yield 'a break' => [self::period('2026-07-01T09:00:00', '2026-07-01T10:00:00', 'BREAK')];
    }

    #[DataProvider('unreadablePeriodsProvider')]
    public function testNothingIsCreatedWhenThePeriodsCannotBeRead(?AttendancePeriod $answer): void
    {
        $user = $this->dayWithTwoIntervals();
        $listing = $this->client->method('listAttendancePeriods');
        if ($answer instanceof AttendancePeriod) {
            $listing->willReturn([$answer]);
        } else {
            $listing->willThrowException(new PersonioApiException('gateway timeout', 504));
        }
        $this->client->expects(self::never())->method('createAttendancePeriod');

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $run->getStatus());
        self::assertSame(['errors' => 1], $run->getCounters());
        self::assertSame('2026-07-01', $run->getItems()->first() instanceof SyncRunItem ? $run->getItems()->first()->getDay() : null);
        self::assertNull($this->firstPersisted(PersonioAttendanceExport::class));
    }

    /**
     * @return iterable<string, array{AttendancePeriod|null}>
     */
    public static function unreadablePeriodsProvider(): iterable
    {
        yield 'the request fails' => [null];
        yield 'a period without a readable start' => [self::period('soon-ish', null)];
        yield 'a period without a start or a day' => [self::period('', null, day: null)];
    }

    /**
     * The second period of a day reached Personio, but its answer was lost: the day has
     * a record with the first period only, and the next run must not create the second again.
     */
    public function testAPeriodMissingInTheRecordIsNotCreatedAgain(): void
    {
        $user = $this->dayWithTwoIntervals();
        $first = new AttendanceProjector()->project($this->entriesByDay['2026-07-01'])[0];
        $state = new PersonioAttendanceExport()
            ->setUser($user)
            ->setDay($this->day('2026-07-01'))
            ->setPeriodIds(['1001'])
            ->setBasePayload([$first->toArray()])
            ->setLastExportedAt(new DateTimeImmutable('2026-06-30 10:00:00'));
        $this->stateByDay['2026-07-01'] = $state;
        $this->client->method('listAttendancePeriods')->willReturn([
            self::period('2026-07-01T09:00:00', '2026-07-01T10:00:00', id: '1001'),
            self::period('2026-07-01T11:00:00', '2026-07-01T12:00:00', id: '1002'),
        ]);
        $this->client->expects(self::never())->method('createAttendancePeriod');

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(['conflicts' => 1], $run->getCounters());
        self::assertSame(['1001'], $state->getPeriodIds());
    }

    /**
     * 13-17 was exported and approved; the morning is booked later. The approved period
     * keeps its hours and only the morning is added.
     */
    public function testALaterEarlierIntervalLeavesTheStoredPeriodAlone(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $afternoon = $this->entry($user, '2026-07-01', '13:00:00', '17:00:00');
        $state = $this->storedDay($user, ['1001' => $afternoon]);
        $this->entriesByDay['2026-07-01'] = [$this->entry($user, '2026-07-01', '09:00:00', '12:00:00'), $afternoon];
        $this->client->expects(self::never())->method('updateAttendancePeriod');
        $this->client->expects(self::once())->method('createAttendancePeriod')
            ->with('42', 'WORK', '2026-07-01T09:00:00', '2026-07-01T12:00:00')
            ->willReturn('1002');

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(['in_sync' => 1, 'created' => 1], $run->getCounters());
        self::assertEqualsCanonicalizing(['1001', '1002'], $state->getPeriodIds());
    }

    public function testARemovedFirstIntervalDeletesItsOwnPeriod(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $second = $this->entry($user, '2026-07-01', '11:00:00', '12:00:00');
        $state = $this->storedDay($user, ['1001' => $this->entry($user, '2026-07-01', '09:00:00', '10:00:00'), '1002' => $second]);
        $this->entriesByDay['2026-07-01'] = [$second];
        $this->client->expects(self::never())->method('updateAttendancePeriod');
        $this->client->expects(self::once())->method('deleteAttendancePeriod')->with('1001');

        $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(['1002'], $state->getPeriodIds());
    }

    /**
     * 09-17 was exported and approved, a break is booked later: the refused period still holds
     * the afternoon, which must not be created a second time.
     */
    public function testARefusedPeriodIsNotDoubledByTheRestOfTheDay(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $state = $this->storedDay($user, ['1001' => $this->entry($user, '2026-07-01', '09:00:00', '17:00:00')]);
        $stored = $state->getBasePayload();
        $this->entriesByDay['2026-07-01'] = [
            $this->entry($user, '2026-07-01', '09:00:00', '12:00:00'),
            $this->entry($user, '2026-07-01', '13:00:00', '17:00:00'),
        ];
        $this->client->method('updateAttendancePeriod')->willThrowException(new PersonioApiException('approved', 403));
        $this->client->expects(self::never())->method('createAttendancePeriod');

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(['conflicts' => 1], $run->getCounters());
        self::assertSame(['1001'], $state->getPeriodIds());
        self::assertSame($stored, $state->getBasePayload());
    }

    /**
     * Two intervals became one, but Personio keeps the second period: the first one must not
     * grow over it.
     */
    public function testAPeriodDoesNotGrowOverOneThatCouldNotBeDeleted(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $state = $this->storedDay($user, [
            '1001' => $this->entry($user, '2026-07-01', '09:00:00', '10:00:00'),
            '1002' => $this->entry($user, '2026-07-01', '11:00:00', '12:00:00'),
        ]);
        $this->entriesByDay['2026-07-01'] = [$this->entry($user, '2026-07-01', '09:00:00', '12:00:00')];
        $this->client->method('deleteAttendancePeriod')->willThrowException(new PersonioApiException('approved', 403));
        $this->client->expects(self::once())->method('updateAttendancePeriod')->with('1001', '2026-07-01T09:00:00', '2026-07-01T11:00:00');
        $this->client->expects(self::never())->method('createAttendancePeriod');

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(['conflicts' => 1, 'updated' => 1], $run->getCounters());
        self::assertEqualsCanonicalizing(['1001', '1002'], $state->getPeriodIds());
    }

    /**
     * The afternoon is approved, then the morning is booked and the afternoon extended: the
     * morning must not be lost to the refusal of the afternoon.
     */
    public function testARefusedPeriodDoesNotKeepOtherHoursOut(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $state = $this->storedDay($user, ['1001' => $this->entry($user, '2026-07-01', '13:00:00', '17:00:00')]);
        $this->entriesByDay['2026-07-01'] = [
            $this->entry($user, '2026-07-01', '09:00:00', '12:00:00'),
            $this->entry($user, '2026-07-01', '13:00:00', '18:00:00'),
        ];
        $this->client->expects(self::once())->method('updateAttendancePeriod')
            ->with('1001', '2026-07-01T13:00:00', '2026-07-01T18:00:00')
            ->willThrowException(new PersonioApiException('approved', 403));
        $created = $this->recordCreatedPeriods();

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(['09:00:00-12:00:00', '17:00:00-18:00:00'], $created->getArrayCopy());
        self::assertSame(1, $run->getCounters()['conflicts'] ?? 0);
        self::assertEqualsCanonicalizing(['1001', 'new-1', 'new-2'], $state->getPeriodIds());
    }

    /**
     * The ids are stored in the order the periods were created, not in that of the day.
     */
    public function testChangedIntervalsKeepTheirOwnPeriods(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $this->storedDay($user, [
            '1001' => $this->entry($user, '2026-07-01', '10:00:00', '12:00:00'),
            '1002' => $this->entry($user, '2026-07-01', '08:00:00', '09:00:00'),
        ]);
        $this->entriesByDay['2026-07-01'] = [
            $this->entry($user, '2026-07-01', '08:00:00', '09:30:00'),
            $this->entry($user, '2026-07-01', '10:00:00', '12:30:00'),
        ];
        $written = [];
        $this->client->method('updateAttendancePeriod')->willReturnCallback(
            static function (string $id, string $start, string $end) use (&$written): void {
                $written[$id] = $start . '/' . $end;
            },
        );

        $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        ksort($written);
        self::assertSame(['1001' => '2026-07-01T10:00:00/2026-07-01T12:30:00', '1002' => '2026-07-01T08:00:00/2026-07-01T09:30:00'], array_combine(array_map(strval(...), array_keys($written)), $written));
    }

    /**
     * The first interval grows into hours the second period gives up: the second one is changed
     * first, and if Personio refuses that, the first one must not cover its hours as well.
     */
    public function testAPeriodGrowsOnlyIntoHoursAnotherOneHasGivenUp(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $state = $this->storedDay($user, [
            '1001' => $this->entry($user, '2026-07-01', '08:00:00', '12:00:00'),
            '1002' => $this->entry($user, '2026-07-01', '13:00:00', '17:00:00'),
        ]);
        $this->entriesByDay['2026-07-01'] = [
            $this->entry($user, '2026-07-01', '08:00:00', '13:30:00'),
            $this->entry($user, '2026-07-01', '14:30:00', '17:00:00'),
        ];
        $written = [];
        $this->client->method('updateAttendancePeriod')->willReturnCallback(
            static function (string $id, string $start, string $end) use (&$written): void {
                $written[] = $id . ' ' . substr($start, 11) . '-' . substr($end, 11);
                if ('1002' === $id) {
                    throw new PersonioApiException('approved', 403);
                }
            },
        );
        $this->client->expects(self::never())->method('createAttendancePeriod');

        $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(['1002 14:30:00-17:00:00', '1001 08:00:00-13:00:00'], $written);
        self::assertEqualsCanonicalizing(['1001', '1002'], $state->getPeriodIds());
    }

    /**
     * Each of the two periods would move into hours the other one still holds. Paired in their
     * order, both can be changed, and no booked hour is deleted in between.
     */
    public function testPeriodsThatSwapHoursDoNotBlockEachOther(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $state = $this->storedDay($user, [
            '1001' => $this->entry($user, '2026-07-01', '13:30:00', '16:30:00'),
            '1002' => $this->entry($user, '2026-07-01', '17:00:00', '19:00:00'),
        ]);
        $this->entriesByDay['2026-07-01'] = [
            $this->entry($user, '2026-07-01', '12:00:00', '14:30:00'),
            $this->entry($user, '2026-07-01', '15:00:00', '18:00:00'),
        ];
        $written = [];
        $this->client->method('updateAttendancePeriod')->willReturnCallback(
            static function (string $id, string $start, string $end) use (&$written): void {
                $written[] = $id . ' ' . substr($start, 11) . '-' . substr($end, 11);
            },
        );
        $this->client->expects(self::never())->method('deleteAttendancePeriod');
        $this->client->expects(self::never())->method('createAttendancePeriod');

        $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(['1001 12:00:00-14:30:00', '1002 15:00:00-18:00:00'], $written);
        self::assertEqualsCanonicalizing(['1001', '1002'], $state->getPeriodIds());
    }

    /**
     * 09-17 is cut to 13-17, 18-19 is deleted, and 09-12 is created in the end.
     */
    public function testADryRunCountsHoursThatAreCreatedAfterTheOtherChanges(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $this->storedDay($user, [
            '1001' => $this->entry($user, '2026-07-01', '09:00:00', '17:00:00'),
            '1002' => $this->entry($user, '2026-07-01', '18:00:00', '19:00:00'),
        ]);
        $this->entriesByDay['2026-07-01'] = [
            $this->entry($user, '2026-07-01', '09:00:00', '12:00:00'),
            $this->entry($user, '2026-07-01', '13:00:00', '17:00:00'),
        ];

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'), true);

        self::assertEquals(['would_update' => 1, 'would_delete' => 1, 'would_create' => 1], $run->getCounters());
    }

    /**
     * 08-12 is approved, 13-17 is not, then the lunch break is booked as well. The second period
     * is given up for the first one, which Personio refuses to extend: its hours must come back.
     */
    public function testARefusalDoesNotRemoveHoursThatAreStillBooked(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $state = $this->storedDay($user, [
            '1001' => $this->entry($user, '2026-07-01', '08:00:00', '12:00:00'),
            '1002' => $this->entry($user, '2026-07-01', '13:00:00', '17:00:00'),
        ]);
        $this->entriesByDay['2026-07-01'] = [$this->entry($user, '2026-07-01', '08:00:00', '17:00:00')];
        $this->client->expects(self::once())->method('updateAttendancePeriod')->willThrowException(new PersonioApiException('approved', 403));
        $this->client->expects(self::once())->method('deleteAttendancePeriod')->with('1002');
        $created = $this->recordCreatedPeriods();

        $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(['12:00:00-17:00:00'], $created->getArrayCopy());
        self::assertSame(['1001', 'new-1'], $state->getPeriodIds());

        // The two periods together hold exactly the booked hours: nothing is left to write.
        $second = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(['in_sync' => 2], $second->getCounters());
    }

    /**
     * Without the permission to create, or at the update limit, one attempt per interval is enough.
     */
    public function testARefusedCreationIsTriedOncePerRun(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $this->entriesByDay['2026-07-01'] = [$this->entry($user, '2026-07-01', '09:00:00', '12:00:00')];
        $this->client->expects(self::once())->method('createAttendancePeriod')->willThrowException(new PersonioApiException('forbidden', 403));

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(['conflicts' => 1], $run->getCounters());
    }

    /**
     * A server error leaves open whether the change was made: nothing is added on top of it.
     */
    public function testAFailedChangeAddsNoHours(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $this->storedDay($user, ['1001' => $this->entry($user, '2026-07-01', '13:00:00', '17:00:00')]);
        $this->entriesByDay['2026-07-01'] = [$this->entry($user, '2026-07-01', '13:00:00', '18:00:00')];
        $this->client->method('updateAttendancePeriod')->willThrowException(new PersonioApiException('gateway timeout', 500));
        $this->client->expects(self::never())->method('createAttendancePeriod');

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(['errors' => 1], $run->getCounters());
    }

    /**
     * 13-17 is deleted for the sake of 08-17, but the answer is lost. The next run must see that
     * the period is gone instead of taking the day for in sync.
     */
    public function testTheNextRunReadsTheHoursAfterALostAnswer(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $state = $this->storedDay($user, [
            '1001' => $this->entry($user, '2026-07-01', '08:00:00', '12:00:00'),
            '1002' => $this->entry($user, '2026-07-01', '13:00:00', '17:00:00'),
        ]);
        $this->entriesByDay['2026-07-01'] = [$this->entry($user, '2026-07-01', '08:00:00', '17:00:00')];
        $this->client->method('deleteAttendancePeriod')->willThrowException(new PersonioApiException('gateway timeout', 504));
        $written = [];
        $this->client->method('updateAttendancePeriod')->willReturnCallback(
            static function (string $id, string $start, string $end) use (&$written): void {
                $written[] = $id . ' ' . substr($start, 11) . '-' . substr($end, 11);
            },
        );
        $answers = [
            [self::period('2026-07-01T08:00:00', '2026-07-01T12:00:00', id: '1001'), self::period('2026-07-01T13:00:00', '2026-07-01T17:00:00', id: '1002')],
            [self::period('2026-07-01T08:00:00', '2026-07-01T13:00:00', id: '1001')],
        ];
        $this->client->method('listAttendancePeriods')->willReturnCallback(static function () use (&$answers): array {
            return count($answers) > 1 ? array_shift($answers) : $answers[0];
        });

        $first = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));
        $second = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertEquals(['updated' => 1, 'errors' => 1], $first->getCounters());
        self::assertSame(['updated' => 1], $second->getCounters());
        self::assertSame(['1001 08:00:00-13:00:00', '1001 08:00:00-17:00:00'], $written);
        self::assertSame(['1001'], $state->getPeriodIds());
    }

    public function testADayWithUnknownHoursIsNotChangedWhenItCannotBeRead(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $state = $this->storedDay($user, ['1001' => $this->entry($user, '2026-07-01', '13:00:00', '17:00:00')]);
        $state->setBasePayload([['start' => 0, 'end' => 0]]);
        $this->client->method('listAttendancePeriods')->willThrowException(new PersonioApiException('gateway timeout', 504));
        $this->client->expects(self::never())->method('deleteAttendancePeriod');

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(['errors' => 1], $run->getCounters());
        self::assertSame(['1001'], $state->getPeriodIds());
    }

    /**
     * Someone deleted the period in Personio: its id is forgotten, so that the next run
     * looks at the day afresh instead of failing on every run.
     */
    public function testAPeriodGoneFromPersonioIsForgotten(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $state = $this->storedDay($user, ['1001' => $this->entry($user, '2026-07-01', '13:00:00', '17:00:00')]);
        $this->entriesByDay['2026-07-01'] = [$this->entry($user, '2026-07-01', '13:00:00', '18:00:00')];
        $this->client->method('updateAttendancePeriod')->willThrowException(new PersonioApiException('not found', 404));

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(['conflicts' => 1], $run->getCounters());
        self::assertTrue($this->runHasItem($run, SyncItemKind::CONFLICT, 'period no longer exists in Personio; exported again by the next run: 2026-07-01'));
        self::assertContains($state, $this->removed);
    }

    public function testDeletingAPeriodGoneFromPersonioSucceeds(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $state = $this->storedDay($user, ['1001' => $this->entry($user, '2026-07-01', '13:00:00', '17:00:00')]);
        $this->client->method('deleteAttendancePeriod')->willThrowException(new PersonioApiException('not found', 404));

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(['deleted' => 1], $run->getCounters());
        self::assertContains($state, $this->removed);
    }

    /**
     * An own period grows over hours Personio holds in a period TimeTracker does not know.
     */
    public function testAnOwnPeriodIsNotExtendedOverAnUnknownOne(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $stored = new AttendanceProjector()->project([$this->entry($user, '2026-07-01', '09:00:00', '10:00:00')])[0];
        $this->entriesByDay['2026-07-01'] = [$this->entry($user, '2026-07-01', '09:00:00', '12:00:00')];
        $state = new PersonioAttendanceExport()
            ->setUser($user)
            ->setDay($this->day('2026-07-01'))
            ->setPeriodIds(['1001'])
            ->setBasePayload([$stored->toArray()])
            ->setLastExportedAt(new DateTimeImmutable('2026-06-30 10:00:00'));
        $this->stateByDay['2026-07-01'] = $state;
        $this->client->method('listAttendancePeriods')->willReturn([
            self::period('2026-07-01T09:00:00', '2026-07-01T10:00:00', id: '1001'),
            self::period('2026-07-01T11:00:00', '2026-07-01T12:00:00', id: '1002'),
        ]);
        $this->client->expects(self::never())->method('updateAttendancePeriod');

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(['conflicts' => 1], $run->getCounters());
        self::assertSame([$stored->toArray()], $state->getBasePayload());
    }

    /**
     * Hours taken off an own period cannot collide; the day needs no question to Personio.
     */
    public function testAShortenedPeriodIsPatchedWithoutAskingPersonio(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $stored = new AttendanceProjector()->project([$this->entry($user, '2026-07-01', '09:00:00', '12:00:00')])[0];
        $this->entriesByDay['2026-07-01'] = [$this->entry($user, '2026-07-01', '09:00:00', '10:00:00')];
        $this->stateByDay['2026-07-01'] = new PersonioAttendanceExport()
            ->setUser($user)
            ->setDay($this->day('2026-07-01'))
            ->setPeriodIds(['1001'])
            ->setBasePayload([$stored->toArray()])
            ->setLastExportedAt(new DateTimeImmutable('2026-06-30 10:00:00'));
        $this->client->expects(self::never())->method('listAttendancePeriods');
        $this->client->expects(self::once())->method('updateAttendancePeriod')
            ->with('1001', '2026-07-01T09:00:00', '2026-07-01T10:00:00');

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(['updated' => 1], $run->getCounters());
    }

    public function testAnAdditionalPeriodIsCreatedNextToTheOwnOnes(): void
    {
        $user = $this->dayWithTwoIntervals();
        $first = new AttendanceProjector()->project($this->entriesByDay['2026-07-01'])[0];
        $state = new PersonioAttendanceExport()
            ->setUser($user)
            ->setDay($this->day('2026-07-01'))
            ->setPeriodIds(['1001'])
            ->setBasePayload([$first->toArray()])
            ->setLastExportedAt(new DateTimeImmutable('2026-06-30 10:00:00'));
        $this->stateByDay['2026-07-01'] = $state;
        $this->client->method('listAttendancePeriods')->willReturn([self::period('2026-07-01T09:00:00', '2026-07-01T10:00:00', id: '1001')]);
        // Personio takes local times without an offset.
        $this->client->expects(self::once())->method('createAttendancePeriod')
            ->with('42', 'WORK', '2026-07-01T11:00:00', '2026-07-01T12:00:00')
            ->willReturn('1002');

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(['in_sync' => 1, 'created' => 1], $run->getCounters());
        self::assertSame(['1001', '1002'], $state->getPeriodIds());
    }

    public function testAMissingReadPermissionIsAnErrorAndNoApproval(): void
    {
        $user = $this->dayWithTwoIntervals();
        $this->client->method('listAttendancePeriods')->willThrowException(new PersonioApiException('forbidden', 403));

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(['errors' => 1], $run->getCounters());
        self::assertTrue($this->runHasItem($run, SyncItemKind::ERROR, 'forbidden'));
    }

    public function testADryRunReportsADayPersonioAlreadyHolds(): void
    {
        $user = $this->dayWithTwoIntervals();
        $this->client->method('listAttendancePeriods')->willReturn([self::period('2026-07-01T09:00:00', '2026-07-01T10:00:00')]);
        $this->client->expects(self::never())->method('createAttendancePeriod');

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'), true);

        self::assertSame(['conflicts' => 1], $run->getCounters());
    }

    public function testAgentIntervalsAreExcludedFromExport(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        // A human WORK interval and an agent wall-clock interval on the same day.
        $this->entriesByDay['2026-07-01'] = [
            $this->entry($user, '2026-07-01', '09:00:00', '10:00:00'),
            $this->entry($user, '2026-07-01', '11:00:00', '13:00:00')->setSource(EntrySource::AGENT),
        ];

        // Only the human interval becomes a Personio period (ArbZG boundary).
        $this->client->expects(self::once())
            ->method('createAttendancePeriod')
            ->willReturn('1001');
        $this->client->expects(self::never())->method('updateAttendancePeriod');
        $this->client->expects(self::never())->method('deleteAttendancePeriod');

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(SyncRunStatus::COMPLETED, $run->getStatus());
        self::assertSame(1, $run->getCounters()['created'] ?? 0);
        self::assertSame(['1001'], $this->persistedExport()->getPeriodIds());
    }

    public function testUnchangedDaySkips(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $entries = [$this->entry($user, '2026-07-01', '09:00:00', '10:00:00')];
        $this->entriesByDay['2026-07-01'] = $entries;

        $intervals = new AttendanceProjector()->project($entries);
        $state = new PersonioAttendanceExport()
            ->setUser($user)
            ->setDay($this->day('2026-07-01'))
            ->setPeriodIds(['1001'])
            ->setBasePayload(array_map(static fn ($i): array => $i->toArray(), $intervals))
            ->setLastExportedAt(new DateTimeImmutable('2026-06-30 10:00:00'));
        $this->stateByDay['2026-07-01'] = $state;

        $this->client->expects(self::never())->method('listAttendancePeriods');
        $this->client->expects(self::never())->method('createAttendancePeriod');
        $this->client->expects(self::never())->method('updateAttendancePeriod');
        $this->client->expects(self::never())->method('deleteAttendancePeriod');

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(SyncRunStatus::COMPLETED, $run->getStatus());
        self::assertSame(1, $run->getCounters()['in_sync'] ?? 0);
    }

    public function testChangedIntervalPatches(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $this->entriesByDay['2026-07-01'] = [$this->entry($user, '2026-07-01', '09:00:00', '11:00:00')];

        $state = new PersonioAttendanceExport()
            ->setUser($user)
            ->setDay($this->day('2026-07-01'))
            ->setPeriodIds(['1001'])
            ->setBasePayload([['start' => 1, 'end' => 2]])
            ->setLastExportedAt(new DateTimeImmutable('2026-06-30 10:00:00'));
        $this->stateByDay['2026-07-01'] = $state;

        $this->client->expects(self::once())
            ->method('updateAttendancePeriod')
            ->with('1001', self::anything(), self::anything());
        $this->client->expects(self::never())->method('createAttendancePeriod');
        $this->client->expects(self::never())->method('deleteAttendancePeriod');

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(SyncRunStatus::COMPLETED, $run->getStatus());
        self::assertSame(1, $run->getCounters()['updated'] ?? 0);
        self::assertSame(['1001'], $state->getPeriodIds());
    }

    public function testEmptiedDayDeletesPeriodsAndState(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        // No entries for the day.
        $state = new PersonioAttendanceExport()
            ->setUser($user)
            ->setDay($this->day('2026-07-01'))
            ->setPeriodIds(['1001'])
            ->setBasePayload([['start' => 1, 'end' => 2]])
            ->setLastExportedAt(new DateTimeImmutable('2026-06-30 10:00:00'));
        $this->stateByDay['2026-07-01'] = $state;

        $this->client->expects(self::once())->method('deleteAttendancePeriod')->with('1001');
        $this->client->expects(self::never())->method('createAttendancePeriod');
        $this->client->expects(self::never())->method('updateAttendancePeriod');

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(SyncRunStatus::COMPLETED, $run->getStatus());
        self::assertSame(1, $run->getCounters()['deleted'] ?? 0);
        self::assertContains($state, $this->removed);
    }

    public function testApprovedRejectionParksConflict(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $this->entriesByDay['2026-07-01'] = [$this->entry($user, '2026-07-01', '09:00:00', '11:00:00')];

        $longer = new AttendanceProjector()->project([$this->entry($user, '2026-07-01', '09:00:00', '12:00:00')])[0]->toArray();
        $state = new PersonioAttendanceExport()
            ->setUser($user)
            ->setDay($this->day('2026-07-01'))
            ->setPeriodIds(['1001'])
            ->setBasePayload([$longer])
            ->setLastExportedAt(new DateTimeImmutable('2026-06-30 10:00:00'));
        $this->stateByDay['2026-07-01'] = $state;

        $this->client->method('updateAttendancePeriod')
            ->willThrowException(new PersonioApiException('attendance approved', 403));

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(SyncRunStatus::COMPLETED, $run->getStatus());
        self::assertSame(1, $run->getCounters()['conflicts'] ?? 0);
        self::assertTrue($this->runHasItem($run, SyncItemKind::CONFLICT, 'change refused by Personio; not modified: 2026-07-01'));
        // The TT-owned id survives so a later run can retry once the approval is lifted.
        self::assertSame(['1001'], $state->getPeriodIds());
        // The base still reflects what Personio holds (the OLD value), not the rejected projection —
        // so the next run diffs again and retries instead of recording the change as in sync.
        self::assertSame([$longer], $state->getBasePayload());
    }

    public function testAFailedUpdateLeavesTheHoursUnknownForTheNextRun(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $this->entriesByDay['2026-07-01'] = [$this->entry($user, '2026-07-01', '09:00:00', '11:00:00')];

        $state = new PersonioAttendanceExport()
            ->setUser($user)
            ->setDay($this->day('2026-07-01'))
            ->setPeriodIds(['1001'])
            ->setBasePayload([['start' => 1, 'end' => 2]])
            ->setLastExportedAt(new DateTimeImmutable('2026-06-30 10:00:00'));
        $this->stateByDay['2026-07-01'] = $state;

        // A transient (non-approval) failure: the PATCH may have landed.
        $this->client->method('updateAttendancePeriod')
            ->willThrowException(new PersonioApiException('gateway timeout', 500));

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(SyncRunStatus::COMPLETED_WITH_ERRORS, $run->getStatus());
        self::assertSame(1, $run->getCounters()['errors'] ?? 0);
        self::assertTrue($this->runHasItem($run, SyncItemKind::ERROR));
        self::assertSame(['1001'], $state->getPeriodIds());
        // Whether the change was made is unknown: neither the old nor the new hours may be recorded,
        // or the next run could take the day for in sync.
        self::assertSame([['start' => 0, 'end' => 0]], $state->getBasePayload());
    }

    public function testNoEmployeeIdFailsRun(): void
    {
        $user = new User();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());

        $this->clientFactory->expects(self::never())->method('create');

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(SyncRunStatus::FAILED, $run->getStatus());
        self::assertTrue($this->runHasItem($run, SyncItemKind::ERROR, 'no Personio employee id mapped'));
    }

    public function testNoActiveConfigFailsRun(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(null);

        $this->clientFactory->expects(self::never())->method('create');

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertSame(SyncRunStatus::FAILED, $run->getStatus());
        self::assertTrue($this->runHasItem($run, SyncItemKind::ERROR, 'no active Personio configuration'));
    }

    public function testDryRunPerformsNoWrites(): void
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $this->entriesByDay['2026-07-01'] = [
            $this->entry($user, '2026-07-01', '09:00:00', '10:00:00'),
            $this->entry($user, '2026-07-01', '11:00:00', '12:00:00'),
        ];

        $this->client->expects(self::never())->method('createAttendancePeriod');
        $this->client->expects(self::never())->method('updateAttendancePeriod');
        $this->client->expects(self::never())->method('deleteAttendancePeriod');

        $run = $this->service->exportUser($user, $this->day('2026-07-01'), $this->day('2026-07-01'), true);

        self::assertSame(SyncRunStatus::COMPLETED, $run->getStatus());
        self::assertSame(2, $run->getCounters()['would_create'] ?? 0);
        self::assertNull($this->firstPersisted(PersonioAttendanceExport::class));
    }

    public function testExportAllOptedInIteratesEnabledUsers(): void
    {
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $this->userRepository->method('findPersonioExportEnabled')->willReturn([
            $this->mappedUser(),
            $this->mappedUser(),
        ]);

        $runs = $this->service->exportAllOptedIn($this->day('2026-07-01'), $this->day('2026-07-01'));

        self::assertCount(2, $runs);
        foreach ($runs as $run) {
            self::assertSame(SyncRunStatus::COMPLETED, $run->getStatus());
        }
    }

    private function dayWithTwoIntervals(): User
    {
        $user = $this->mappedUser();
        $this->configRepository->method('findActive')->willReturn(new PersonioConfig());
        $this->entriesByDay['2026-07-01'] = [
            $this->entry($user, '2026-07-01', '09:00:00', '10:00:00'),
            $this->entry($user, '2026-07-01', '11:00:00', '12:00:00'),
        ];

        return $user;
    }

    /**
     * @return ArrayObject<int, string> the created periods as "start-end", filled by the export
     */
    private function recordCreatedPeriods(): ArrayObject
    {
        /** @var ArrayObject<int, string> $created */
        $created = new ArrayObject();
        $this->client->method('createAttendancePeriod')->willReturnCallback(
            static function (string $person, string $type, string $start, string $end) use ($created): string {
                $created->append(substr($start, 11) . '-' . substr($end, 11));

                return 'new-' . count($created);
            },
        );

        return $created;
    }

    /**
     * @param array<int|string, Entry> $periods the exported entry per Personio period id
     */
    private function storedDay(User $user, array $periods): PersonioAttendanceExport
    {
        $state = new PersonioAttendanceExport()
            ->setUser($user)
            ->setDay($this->day('2026-07-01'))
            ->setPeriodIds(array_map(strval(...), array_keys($periods)))
            ->setBasePayload(array_map(
                static fn (Entry $entry): array => new AttendanceProjector()->project([$entry])[0]->toArray(),
                array_values($periods),
            ))
            ->setLastExportedAt(new DateTimeImmutable('2026-06-30 10:00:00'));
        $this->stateByDay['2026-07-01'] = $state;

        return $state;
    }

    private static function period(string $start, ?string $end, string $type = 'WORK', ?string $day = '2026-07-01', string $id = 'foreign-1'): AttendancePeriod
    {
        return new AttendancePeriod($id, '42', $type, $start, $end, null, null, $day);
    }

    /**
     * A local time as a place eight hours ahead writes it.
     */
    private static function elsewhere(string $local): string
    {
        $time = new DateTimeImmutable($local);
        $offset = intdiv($time->getOffset(), 3600) + 8;

        return $time->setTimezone(new DateTimeZone(sprintf('+%02d:00', $offset)))->format(DateTimeInterface::ATOM);
    }

    private function mappedUser(): User
    {
        return new User()->setPersonioEmployeeId(42);
    }

    private function entry(User $user, string $day, string $start, string $end): Entry
    {
        return new Entry()
            ->setUser($user)
            ->setDay($day)
            ->setStart($start)
            ->setEnd($end);
    }

    private function day(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date . ' 00:00:00');
    }

    private function persistedExport(): PersonioAttendanceExport
    {
        $state = $this->firstPersisted(PersonioAttendanceExport::class);
        self::assertInstanceOf(PersonioAttendanceExport::class, $state);

        return $state;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T|null
     */
    private function firstPersisted(string $class): ?object
    {
        foreach ($this->persisted as $object) {
            if ($object instanceof $class) {
                return $object;
            }
        }

        return null;
    }

    private function runHasItem(SyncRun $run, SyncItemKind $kind, ?string $reasonContains = null): bool
    {
        foreach ($run->getItems() as $item) {
            if ($item->getKind() !== $kind) {
                continue;
            }

            if (null === $reasonContains || str_contains($item->getReason(), $reasonContains)) {
                return true;
            }
        }

        return false;
    }
}
