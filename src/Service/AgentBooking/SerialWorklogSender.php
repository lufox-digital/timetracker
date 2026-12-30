<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\AgentBooking;

use App\Entity\Entry;
use App\Entity\WorklogSyncState;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

use function hash;
use function is_numeric;
use function sprintf;

/**
 * Sends the worklog of an entry that several bookings share (ADR-031): one request at a time, and
 * until the ticket system has the stored version.
 */
class SerialWorklogSender
{
    private const int MAX_SENDS = 5;

    private bool $sending = false;

    /**
     * @param int $lockWait seconds to wait for a request that sends the same entry
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
        #[Autowire(param: 'app.agent_booking.send_lock_wait')]
        private readonly int $lockWait,
    ) {
    }

    /**
     * Calls $send with the entry as stored now, again while another writer changed it during the
     * send. $send gets the entry as it was sent before, the first time $previousEntry.
     *
     * @param callable(?Entry): void $send handles its failures itself, except those of repeatsAfter()
     */
    public function send(Entry $entry, ?Entry $previousEntry, callable $send): void
    {
        $entryId = (int) $entry->getId();
        $connection = $this->entityManager->getConnection();
        $lock = $this->lockName($connection, $entryId);
        if (1 !== $this->number($connection, 'SELECT GET_LOCK(?, ?)', [$lock, $this->lockWait])) {
            // The change is committed, and the holder reads the entry once more after its send.
            $this->logger->info('Worklog left to the request that sends the entry already', ['entry' => $entryId]);

            return;
        }

        $this->sending = true;
        $sent = true;
        try {
            for ($sends = 0; $sends < self::MAX_SENDS; ++$sends) {
                if (null === $this->storedVersion($connection, $entryId)) {
                    return;
                }

                // A failed flush during the send closed it: this request can read nothing any more.
                if (!$this->entityManager->isOpen()) {
                    break;
                }

                if ($sent) {
                    $this->refresh($entry);
                }

                $sent = $this->isSent($send, $previousEntry);
                if (!$sent) {
                    continue;
                }

                if ($this->storedVersion($connection, $entryId) === $entry->getVersion()) {
                    return;
                }

                $previousEntry = clone $entry;
            }

            $this->logger->error('Worklog may hold old values: every send met another change of the entry', ['entry' => $entryId]);
        } finally {
            $this->sending = false;
            $connection->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /** Reads the entry and its sync state as they are stored after the wait; a query gives back what is loaded. */
    private function refresh(Entry $entry): void
    {
        $this->entityManager->refresh($entry);
        $state = $this->entityManager->getRepository(WorklogSyncState::class)->findOneBy(['entry' => $entry]);
        if ($state instanceof WorklogSyncState) {
            $this->entityManager->refresh($state);
        }
    }

    /**
     * Whether a failure inside $send must reach send(), which then sends again: a save or a booking
     * of the same person locked the same rows, and nothing was sent.
     */
    public function repeatsAfter(Throwable $throwable): bool
    {
        return $this->sending && BookingTransaction::isLostRace($throwable);
    }

    /**
     * @param callable(?Entry): void $send
     */
    private function isSent(callable $send, ?Entry $previousEntry): bool
    {
        try {
            $send($previousEntry);
        } catch (Throwable $throwable) {
            if (!$this->repeatsAfter($throwable)) {
                throw $throwable;
            }

            return false;
        }

        return true;
    }

    /** A lock name is valid for the whole database server, so it names the database too. */
    private function lockName(Connection $connection, int $entryId): string
    {
        return sprintf('worklog:%s:%d', hash('xxh64', (string) $connection->getDatabase()), $entryId);
    }

    private function storedVersion(Connection $connection, int $entryId): ?int
    {
        return $this->number($connection, 'SELECT version FROM entries WHERE id = ?', [$entryId]);
    }

    /**
     * @param list<int|string> $parameters
     */
    private function number(Connection $connection, string $sql, array $parameters): ?int
    {
        $number = $connection->fetchOne($sql, $parameters);

        return is_numeric($number) ? (int) $number : null;
    }
}
