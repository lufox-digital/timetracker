<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Personio;

use App\Dto\Personio\AttendancePeriod;
use App\Entity\PersonioAttendanceExport;
use App\Entity\PersonioConfig;
use App\Entity\SyncRun;
use App\Entity\User;
use App\Enum\EntrySource;
use App\Enum\SyncItemKind;
use App\Enum\SyncRunStatus;
use App\Enum\SyncRunType;
use App\Exception\Personio\PersonioApiException;
use App\Exception\Personio\PersonioSyncPreconditionException;
use App\Repository\EntryRepository;
use App\Repository\PersonioAttendanceExportRepository;
use App\Repository\PersonioConfigRepository;
use App\Repository\UserRepository;
use App\Service\Sync\AbstractSyncRunService;
use App\ValueObject\Personio\WorkInterval;
use DateMalformedStringException;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

use function array_all;
use function array_any;
use function array_column;
use function array_fill;
use function array_filter;
use function array_find_key;
use function array_map;
use function array_shift;
use function array_values;
use function count;
use function date_default_timezone_get;
use function in_array;
use function max;
use function mb_substr;
use function min;
use function sprintf;
use function substr;
use function usort;

use const PHP_INT_MAX;

/**
 * Exports opted-in users' TT worklogs to Personio as daily WORK attendance periods (ADR-024 §3).
 *
 * A day's entries are projected into overlap-free work intervals ({@see AttendanceProjector});
 * each interval maps to one Personio WORK period. TimeTracker owns only the periods it created,
 * tracked per (user, day) in {@see PersonioAttendanceExport}: on every run the stored id set is
 * reconciled against the current projection — create the new, patch the changed,
 * delete the vanished — so the export is idempotent over a rolling window. Approved periods that
 * Personio refuses to modify (HTTP 403/409) are parked as conflicts and left untouched, and so is
 * a day that would gain hours Personio already holds in a period TimeTracker did not create. Read-only
 * on the TT side: it only reads entries and never dispatches an EntryEvent.
 */
class AttendanceExportService extends AbstractSyncRunService
{
    /** Stored for a period whose hours in Personio are not known, as after a lost answer. */
    private const array UNKNOWN_HOURS = ['start' => 0, 'end' => 0];

    public function __construct(
        EntityManagerInterface $entityManager,
        private readonly EntryRepository $entryRepository,
        private readonly PersonioAttendanceExportRepository $exportRepository,
        private readonly PersonioConfigRepository $configRepository,
        private readonly PersonioClientFactory $clientFactory,
        private readonly UserRepository $userRepository,
        private readonly AttendanceProjector $attendanceProjector,
        ClockInterface $clock,
        private readonly ?LoggerInterface $logger = null,
    ) {
        parent::__construct($entityManager, $clock);
    }

    /**
     * Exports one user's attendances across the day window, producing a single run.
     */
    public function exportUser(User $user, DateTimeImmutable $from, DateTimeImmutable $to, bool $dryRun = false): SyncRun
    {
        $syncRun = new SyncRun()
            ->setType(SyncRunType::PERSONIO_EXPORT)
            ->setStatus(SyncRunStatus::RUNNING)
            ->setTriggeredBy($user)
            ->setScope([
                'from' => $from->format('Y-m-d'),
                'to' => $to->format('Y-m-d'),
                'dry_run' => $dryRun,
            ])
            ->setCounters([])
            ->setStartedAt($this->now());

        return $this->executeRun($syncRun, function () use ($syncRun, $user, $from, $to, $dryRun): void {
            $config = $this->configRepository->findActive();
            if (!$config instanceof PersonioConfig) {
                throw PersonioSyncPreconditionException::noActiveConfiguration();
            }

            if (!$user->getPersonioSyncEnabled()) {
                throw PersonioSyncPreconditionException::notOptedIn();
            }

            $employeeId = $user->getPersonioEmployeeId();
            if (null === $employeeId) {
                throw PersonioSyncPreconditionException::noEmployeeIdMapped();
            }

            $client = $this->clientFactory->create($config);
            $personId = (string) $employeeId;

            $current = $from->setTime(0, 0);
            $last = $to->setTime(0, 0);
            while ($current <= $last) {
                $this->exportDay($syncRun, $client, $user, $personId, $current, $dryRun);
                $current = $current->modify('+1 day');
            }
        });
    }

    /**
     * Cron entry point: export every opted-in, employee-mapped user and return each run.
     *
     * @return list<SyncRun>
     */
    public function exportAllOptedIn(DateTimeImmutable $from, DateTimeImmutable $to, bool $dryRun = false): array
    {
        $runs = [];
        foreach ($this->userRepository->findPersonioExportEnabled() as $user) {
            $runs[] = $this->exportUser($user, $from, $to, $dryRun);
        }

        return $runs;
    }

    /**
     * Reconciles one day: project the entries, diff against the TT-owned period set, write the delta.
     */
    private function exportDay(SyncRun $syncRun, PersonioClient $client, User $user, string $personId, DateTimeImmutable $day, bool $dryRun): void
    {
        $intervals = $this->attendanceProjector->project(
            // ArbZG boundary (ADR-025 §5): only human labour becomes a Personio WORK
            // period; agent wall-clock must never be exported as working time.
            $this->entryRepository->findByDay((int) $user->getId(), $day->format('Y-m-d'), EntrySource::HUMAN),
        );
        $state = $this->exportRepository->findOneByUserAndDay($user, $day);

        if ([] === $intervals && !$state instanceof PersonioAttendanceExport) {
            return;
        }

        $storedIds = $state instanceof PersonioAttendanceExport ? $state->getPeriodIds() : [];
        $storedPayload = $state instanceof PersonioAttendanceExport ? $state->getBasePayload() : [];

        if (array_any($storedPayload, static fn (array $base): bool => self::UNKNOWN_HOURS['end'] === $base['end'])) {
            try {
                [$storedIds, $storedPayload] = $this->readOwnPeriods($client, $personId, $day, $storedIds);
            } catch (PersonioApiException $personioApiException) {
                $this->recordReadError($syncRun, $personioApiException, $day->format('Y-m-d'));

                return;
            }
        }

        $addsHours = count($intervals) > count($storedIds) || !$this->covers($storedPayload, $intervals);
        if ($addsHours && $this->isHeldByPersonio($syncRun, $client, $personId, $day, $intervals, $storedIds)) {
            return;
        }

        $errors = $syncRun->getCounters()['errors'] ?? 0;
        [$resultIds, $resultBases] = $this->reconcile($syncRun, $client, $personId, $intervals, $storedIds, $storedPayload, $dryRun);

        if ($dryRun) {
            return;
        }

        if ($errors !== ($syncRun->getCounters()['errors'] ?? 0)) {
            // Personio may have made a change whose answer was lost: the next run reads the hours.
            $resultBases = array_fill(0, count($resultIds), self::UNKNOWN_HOURS);
        }

        $this->persistState($syncRun, $user, $day, $resultBases, $resultIds, $state);
    }

    /**
     * The given periods with the hours they have in Personio; a deleted one is left out.
     *
     * @param list<string> $ids
     *
     * @throws PersonioApiException when Personio cannot be read
     *
     * @return array{0: list<string>, 1: list<array{start: int, end: int}>}
     */
    private function readOwnPeriods(PersonioClient $client, string $personId, DateTimeImmutable $day, array $ids): array
    {
        $found = [];
        $bases = [];
        foreach ($this->listPeriodsAround($client, $personId, $day) as $period) {
            if (null !== $period->id && in_array($period->id, $ids, true)) {
                $found[] = $period->id;
                $bases[] = ['start' => $this->periodTimestamp($period->startDateTime), 'end' => $this->periodTimestamp($period->endDateTime ?? '')];
            }
        }

        return [$found, $bases];
    }

    /**
     * A shift over midnight counts for one of its two days only.
     *
     * @throws PersonioApiException
     *
     * @return list<AttendancePeriod>
     */
    private function listPeriodsAround(PersonioClient $client, string $personId, DateTimeImmutable $day): array
    {
        return $client->listAttendancePeriods($personId, $day->modify('-1 day'), $day->modify('+1 day'));
    }

    private function recordReadError(SyncRun $syncRun, PersonioApiException $personioApiException, string $date): void
    {
        $this->logger?->warning('Personio attendance read failed', ['status' => $personioApiException->getStatusCode()]);
        $this->recordError($syncRun, $personioApiException, ['day' => $date]);
    }

    /**
     * Whether every interval lies within hours TimeTracker already wrote to Personio.
     *
     * @param list<array{start: int, end: int}> $bases
     * @param list<WorkInterval>                $intervals
     */
    private function covers(array $bases, array $intervals): bool
    {
        return array_all(
            $intervals,
            static fn (WorkInterval $interval): bool => array_any(
                $bases,
                static fn (array $base): bool => $base['start'] <= $interval->startTimestamp && $interval->endTimestamp <= $base['end'],
            ),
        );
    }

    /**
     * Asked before hours are added to a day: whether Personio already holds working time that
     * overlaps the day and that TimeTracker has no record of. Such a period was typed in by hand,
     * or created by a write whose answer or record was lost; which of the two is unknown, so the
     * day is parked as a whole instead of being recorded twice. Also true when Personio could not
     * be asked: the next run tries again.
     *
     * @param list<WorkInterval> $intervals
     * @param list<string>       $ownIds
     */
    private function isHeldByPersonio(SyncRun $syncRun, PersonioClient $client, string $personId, DateTimeImmutable $day, array $intervals, array $ownIds): bool
    {
        $date = $day->format('Y-m-d');
        try {
            $periods = $this->listPeriodsAround($client, $personId, $day);
            $held = array_any(
                $periods,
                fn (AttendancePeriod $period): bool => !in_array($period->id, $ownIds, true) && $this->overlaps($period, $date, $intervals),
            );
        } catch (PersonioApiException $personioApiException) {
            $this->recordReadError($syncRun, $personioApiException, $date);

            return true;
        }

        if ($held) {
            $syncRun->incrementCounter('conflicts');
            $this->addItem($syncRun, SyncItemKind::CONFLICT, reason: 'Personio already holds attendance; day not exported: ' . $date, payload: ['day' => $date]);
        }

        return $held;
    }

    /**
     * @param list<WorkInterval> $intervals
     *
     * @throws PersonioApiException when the period has no readable start or end
     */
    private function overlaps(AttendancePeriod $period, string $date, array $intervals): bool
    {
        if ('WORK' !== $period->type) {
            return false;
        }

        // A duration without times covers no particular hours of its day: any of them may be meant.
        if ('' === $period->startDateTime && null !== $period->attributionDate) {
            return $period->attributionDate === $date;
        }

        $start = $this->periodTimestamp($period->startDateTime);
        // A period without an end is still running.
        $end = null === $period->endDateTime ? PHP_INT_MAX : $this->periodTimestamp($period->endDateTime);

        return array_any($intervals, static fn (WorkInterval $interval): bool => $interval->startTimestamp < $end && $start < $interval->endTimestamp);
    }

    /**
     * Personio may send the time without an offset; it is then read in the server timezone.
     *
     * @throws PersonioApiException
     */
    private function periodTimestamp(string $dateTime): int
    {
        try {
            return '' !== $dateTime
                ? new DateTimeImmutable($dateTime)->getTimestamp()
                : throw new PersonioApiException('Personio returned an attendance period without a start or end.', 502);
        } catch (DateMalformedStringException $dateMalformedStringException) {
            throw new PersonioApiException(sprintf('Personio returned an attendance period with an unreadable time: %s', $dateTime), 502, $dateMalformedStringException);
        }
    }

    /**
     * Pairs the stored periods with the projected intervals and writes the difference. An interval
     * that overlaps a period Personio refused to change or delete is not written, as its hours
     * would count twice; only the part no period holds is created. Returns the id set the day now
     * owns (created + kept, minus deleted) AND the base value each retained period actually holds in
     * Personio — the base is NOT the aspirational projection: a failed write keeps the OLD base so
     * the next run retries it instead of falsely treating it as in sync.
     *
     * @param list<WorkInterval>                $intervals
     * @param list<string>                      $storedIds
     * @param list<array{start: int, end: int}> $storedPayload
     *
     * @return array{0: list<string>, 1: list<array{start: int, end: int}>}
     */
    private function reconcile(SyncRun $syncRun, PersonioClient $client, string $personId, array $intervals, array $storedIds, array $storedPayload, bool $dryRun): array
    {
        $resultIds = [];
        $resultBases = [];
        $refused = [];
        $gone = false;
        $errors = $syncRun->getCounters()['errors'] ?? 0;

        $pairs = $this->pair($intervals, $storedIds, $storedPayload);
        while ([] !== $pairs) {
            $next = $this->nextPair($pairs);
            if (null === $next) {
                // Every one waits for another: paired in their order, at least one can go first.
                $pairs = $this->inOrder($pairs);
                $next = $this->nextPair($pairs) ?? 0;
            }

            [$interval, $storedId, $base] = $pairs[$next];
            unset($pairs[$next]);
            if ($interval instanceof WorkInterval) {
                // Only what no period holds already: one that could not be changed keeps its old hours.
                $interval = $this->missing([$interval], $resultBases)[0] ?? null;
            }

            $slot = $this->reconcileSlot($syncRun, $client, $personId, $interval, $storedId, $base, $dryRun);

            if (null !== $slot) {
                $resultIds[] = $slot['id'];
                $resultBases[] = $slot['base'];
            } elseif ($interval instanceof WorkInterval && null !== $storedId) {
                $gone = true;
            } elseif ($interval instanceof WorkInterval) {
                $refused[] = $interval->toArray();
            }
        }

        // A refused change may have cost hours that are still booked: create exactly those. Not after
        // an error or a vanished period, where it is unknown what Personio holds; the next run sees to it.
        $known = !$gone && $errors === ($syncRun->getCounters()['errors'] ?? 0);
        foreach ($known ? $this->missing($intervals, [...$resultBases, ...$refused]) : [] as $interval) {
            $slot = $this->createPeriod($syncRun, $client, $personId, $interval, $dryRun);
            if (null !== $slot) {
                $resultIds[] = $slot['id'];
                $resultBases[] = $slot['base'];
            }
        }

        return [$resultIds, $resultBases];
    }

    /**
     * The first pair that can be written now: an interval that grows into the hours of another
     * period waits until that one is written. Null when every pair waits for another.
     *
     * @param array<int, array{WorkInterval|null, string|null, array{start: int, end: int}|null}> $pairs
     */
    private function nextPair(array $pairs): ?int
    {
        return array_find_key(
            $pairs,
            fn (array $pair, int $key): bool => !array_any(
                $pairs,
                fn (array $other, int $otherKey): bool => $otherKey !== $key && $this->sharedSeconds($pair[0], $other[2]) > 0,
            ),
        );
    }

    /**
     * The same intervals and periods, paired by their start.
     *
     * @param array<int, array{WorkInterval|null, string|null, array{start: int, end: int}|null}> $pairs
     *
     * @return list<array{WorkInterval|null, string|null, array{start: int, end: int}|null}>
     */
    private function inOrder(array $pairs): array
    {
        $intervals = array_column($pairs, 0);
        usort($intervals, static fn (?WorkInterval $a, ?WorkInterval $b): int => $a?->startTimestamp <=> $b?->startTimestamp);
        $periods = array_values(array_filter($pairs, static fn (array $pair): bool => null !== $pair[1]));
        usort($periods, static fn (array $a, array $b): int => ($a[2]['start'] ?? 0) <=> ($b[2]['start'] ?? 0));

        return array_map(
            static fn (?WorkInterval $interval, ?array $period): array => [$interval, $period[1] ?? null, $period[2] ?? null],
            $intervals,
            $periods,
        );
    }

    /**
     * Whether the periods hold every booked hour, and each of them once.
     *
     * @param list<WorkInterval>                $intervals
     * @param list<array{start: int, end: int}> $bases
     */
    private function holdAll(array $intervals, array $bases): bool
    {
        $booked = 0;
        $held = 0;
        foreach ($intervals as $interval) {
            $booked += $interval->endTimestamp - $interval->startTimestamp;
            foreach ($bases as $base) {
                $held += $this->sharedSeconds($interval, $base);
            }
        }

        return $booked === $held && [] === $this->missing($intervals, $bases);
    }

    /**
     * @param array{start: int, end: int} $base
     */
    private function overlap(WorkInterval $interval, array $base): WorkInterval
    {
        return new WorkInterval(max($interval->startTimestamp, $base['start']), min($interval->endTimestamp, $base['end']));
    }

    /**
     * The parts of the intervals that no period holds.
     *
     * @param list<WorkInterval>                $intervals
     * @param list<array{start: int, end: int}> $bases
     *
     * @return list<WorkInterval>
     */
    private function missing(array $intervals, array $bases): array
    {
        foreach ($bases as $base) {
            $rest = [];
            foreach ($intervals as $interval) {
                if (0 === $this->sharedSeconds($interval, $base)) {
                    $rest[] = $interval;

                    continue;
                }

                if ($interval->startTimestamp < $base['start']) {
                    $rest[] = new WorkInterval($interval->startTimestamp, $base['start']);
                }

                if ($base['end'] < $interval->endTimestamp) {
                    $rest[] = new WorkInterval($base['end'], $interval->endTimestamp);
                }
            }

            $intervals = $rest;
        }

        return $intervals;
    }

    /**
     * Gives every stored period the interval it shares the most time with. The others are paired
     * in their order (an entry was moved), and what is then left is deleted or created. Periods that
     * together hold all booked hours already, as after a refusal, only lose the hours that are not booked.
     *
     * @param list<WorkInterval>                $intervals
     * @param list<string>                      $storedIds
     * @param list<array{start: int, end: int}> $storedPayload
     *
     * @return array<int, array{WorkInterval|null, string|null, array{start: int, end: int}|null}>
     */
    private function pair(array $intervals, array $storedIds, array $storedPayload): array
    {
        if ($this->holdAll($intervals, $storedPayload)) {
            return $this->trim($intervals, $storedIds, $storedPayload);
        }

        $pairs = [];
        $unpaired = [];
        foreach ($storedIds as $slot => $storedId) {
            $base = $storedPayload[$slot] ?? null;
            $best = $this->mostShared($intervals, $base);
            if (null === $best) {
                $unpaired[] = [$storedId, $base];

                continue;
            }

            $pairs[] = [$intervals[$best], $storedId, $base];
            unset($intervals[$best]);
        }

        foreach ($unpaired as [$storedId, $base]) {
            $pairs[] = [array_shift($intervals), $storedId, $base];
        }

        foreach ($intervals as $interval) {
            $pairs[] = [$interval, null, null];
        }

        return $pairs;
    }

    /**
     * Pairs every stored period with the booked part of its own hours.
     *
     * @param list<WorkInterval>                $intervals
     * @param list<string>                      $storedIds
     * @param list<array{start: int, end: int}> $storedPayload
     *
     * @return list<array{WorkInterval|null, string, array{start: int, end: int}|null}>
     */
    private function trim(array $intervals, array $storedIds, array $storedPayload): array
    {
        $pairs = [];
        foreach ($storedIds as $slot => $storedId) {
            $base = $storedPayload[$slot] ?? null;
            $best = $this->mostShared($intervals, $base);
            $pairs[] = [null !== $best && null !== $base ? $this->overlap($intervals[$best], $base) : null, $storedId, $base];
        }

        return $pairs;
    }

    /**
     * The key of the interval that shares the most time with the period, null when none does.
     *
     * @param array<int, WorkInterval>         $intervals
     * @param array{start: int, end: int}|null $base
     */
    private function mostShared(array $intervals, ?array $base): ?int
    {
        $best = null;
        $most = 0;
        foreach ($intervals as $key => $interval) {
            $shared = $this->sharedSeconds($interval, $base);
            if ($shared > $most) {
                $best = $key;
                $most = $shared;
            }
        }

        return $best;
    }

    /**
     * @param array{start: int, end: int}|null $base
     */
    private function sharedSeconds(?WorkInterval $interval, ?array $base): int
    {
        if (!$interval instanceof WorkInterval || null === $base) {
            return 0;
        }

        return max(0, min($interval->endTimestamp, $base['end']) - max($interval->startTimestamp, $base['start']));
    }

    /**
     * @param array{start: int, end: int}|null $base
     *
     * @return array{id: string, base: array{start: int, end: int}}|null the retained period id and
     *                                                                   the base it actually holds in Personio
     */
    private function reconcileSlot(SyncRun $syncRun, PersonioClient $client, string $personId, ?WorkInterval $interval, ?string $storedId, ?array $base, bool $dryRun): ?array
    {
        if ($interval instanceof WorkInterval && null === $storedId) {
            return $this->createPeriod($syncRun, $client, $personId, $interval, $dryRun);
        }

        if ($interval instanceof WorkInterval) {
            return $this->updatePeriod($syncRun, $client, $storedId ?? '', $interval, $base, $dryRun);
        }

        if (null !== $storedId) {
            return $this->deletePeriod($syncRun, $client, $storedId, $base, $dryRun);
        }

        return null;
    }

    /**
     * @return array{id: string, base: array{start: int, end: int}}|null
     */
    private function createPeriod(SyncRun $syncRun, PersonioClient $client, string $personId, WorkInterval $interval, bool $dryRun): ?array
    {
        if ($dryRun) {
            $syncRun->incrementCounter('would_create');

            return ['id' => '', 'base' => $interval->toArray()];
        }

        try {
            $id = $client->createAttendancePeriod($personId, 'WORK', $this->localTime($interval->startTimestamp), $this->localTime($interval->endTimestamp));
            $syncRun->incrementCounter('created');

            // Written: the interval is now the base Personio holds for this period.
            return ['id' => $id, 'base' => $interval->toArray()];
        } catch (PersonioApiException $personioApiException) {
            $this->handleWriteError($syncRun, $personioApiException, null, $interval->startTimestamp);

            return null;
        }
    }

    /**
     * @param array{start: int, end: int}|null $base
     *
     * @return array{id: string, base: array{start: int, end: int}}|null null when the period is gone
     */
    private function updatePeriod(SyncRun $syncRun, PersonioClient $client, string $storedId, WorkInterval $interval, ?array $base, bool $dryRun): ?array
    {
        if (null !== $base && $interval->toArray() === $base) {
            $syncRun->incrementCounter('in_sync');

            return ['id' => $storedId, 'base' => $base];
        }

        if ($dryRun) {
            $syncRun->incrementCounter('would_update');

            return ['id' => $storedId, 'base' => $interval->toArray()];
        }

        try {
            $client->updateAttendancePeriod($storedId, $this->localTime($interval->startTimestamp), $this->localTime($interval->endTimestamp));
            $syncRun->incrementCounter('updated');

            // Patched: the interval is what Personio now holds.
            return ['id' => $storedId, 'base' => $interval->toArray()];
        } catch (PersonioApiException $personioApiException) {
            if (404 === $personioApiException->getStatusCode()) {
                // Deleted in Personio: without the id, the next run checks the day and creates it again.
                $day = $this->dayOf($interval->startTimestamp);
                $syncRun->incrementCounter('conflicts');
                $this->addItem($syncRun, SyncItemKind::CONFLICT, reason: 'period no longer exists in Personio; exported again by the next run: ' . $day, payload: ['period_id' => $storedId, 'day' => $day]);

                return null;
            }

            $this->handleWriteError($syncRun, $personioApiException, $storedId, $interval->startTimestamp);

            // Not written: Personio still holds the OLD base, so keep it — the next run then
            // sees a diff again and retries instead of falsely recording the change as in sync.
            // Base unknown (corrupt/legacy state) → a never-matching sentinel forces the retry.
            return ['id' => $storedId, 'base' => $base ?? self::UNKNOWN_HOURS];
        }
    }

    /**
     * @param array{start: int, end: int}|null $base
     *
     * @return array{id: string, base: array{start: int, end: int}}|null
     */
    private function deletePeriod(SyncRun $syncRun, PersonioClient $client, string $storedId, ?array $base, bool $dryRun): ?array
    {
        if ($dryRun) {
            $syncRun->incrementCounter('would_delete');

            return null;
        }

        try {
            $client->deleteAttendancePeriod($storedId);
            $syncRun->incrementCounter('deleted');

            return null;
        } catch (PersonioApiException $personioApiException) {
            if (404 === $personioApiException->getStatusCode()) {
                // Already deleted in Personio: nothing left to remove.
                $syncRun->incrementCounter('deleted');

                return null;
            }

            $this->handleWriteError($syncRun, $personioApiException, $storedId, $base['start'] ?? null);

            // Not deleted: retain the id AND its base so a later run retries the removal.
            return ['id' => $storedId, 'base' => $base ?? self::UNKNOWN_HOURS];
        }
    }

    /**
     * Parks a refusal (403/409) as a conflict, any other API failure as an error; either way the
     * day and run continue. Personio refuses a change of an approved period, but also one for which
     * the credential lacks the permission or the day's update limit is reached.
     */
    private function handleWriteError(SyncRun $syncRun, PersonioApiException $personioApiException, ?string $periodId, ?int $periodStart): void
    {
        $day = null !== $periodStart ? $this->dayOf($periodStart) : '';
        $payload = array_filter(['period_id' => $periodId, 'day' => $day], static fn (?string $value): bool => null !== $value && '' !== $value);
        $status = $personioApiException->getStatusCode();

        if (403 === $status || 409 === $status) {
            $syncRun->incrementCounter('conflicts');
            $this->addItem($syncRun, SyncItemKind::CONFLICT, reason: 'change refused by Personio; not modified: ' . $day, payload: $payload);

            return;
        }

        $this->logger?->warning('Personio attendance write failed', ['status' => $status, 'period' => $periodId]);
        $this->recordError($syncRun, $personioApiException, $payload);
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    private function recordError(SyncRun $syncRun, PersonioApiException $personioApiException, ?array $payload = null): void
    {
        $syncRun->incrementCounter('errors');
        $this->addItem($syncRun, SyncItemKind::ERROR, reason: mb_substr($personioApiException->getMessage(), 0, 255), payload: $payload);
    }

    /**
     * Upserts (or removes) the day's TT-owned period record after a non-dry write set.
     *
     * The base payload is what each retained period ACTUALLY holds in Personio (per
     * {@see reconcile}), never the projection — so a write that failed keeps its old base and
     * gets retried on the next run rather than being silently recorded as in sync.
     *
     * @param list<array{start: int, end: int}> $bases
     * @param list<string>                      $resultIds
     */
    private function persistState(SyncRun $syncRun, User $user, DateTimeImmutable $day, array $bases, array $resultIds, ?PersonioAttendanceExport $state): void
    {
        // Day emptied and nothing survived: drop the record. If a conflict/error kept an id, keep
        // the record so the retained period stays tracked.
        if ([] === $resultIds) {
            if ($state instanceof PersonioAttendanceExport) {
                $this->entityManager->remove($state);
            }

            return;
        }

        if (!$state instanceof PersonioAttendanceExport) {
            $state = new PersonioAttendanceExport()->setUser($user)->setDay($day);
            $this->entityManager->persist($state);
        }

        $state->setPeriodIds($resultIds)
            ->setBasePayload($bases)
            ->setLastExportedAt($this->now())
            ->setLastSyncRun($syncRun);
    }

    private function dayOf(int $timestamp): string
    {
        return substr($this->localTime($timestamp), 0, 10);
    }

    /**
     * Renders a work-interval Unix timestamp as the wall-clock time the projector built it from.
     * Personio takes times without an offset.
     */
    private function localTime(int $timestamp): string
    {
        return new DateTimeImmutable('@' . $timestamp)
            ->setTimezone(new DateTimeZone(date_default_timezone_get()))
            ->format('Y-m-d\TH:i:s');
    }
}
