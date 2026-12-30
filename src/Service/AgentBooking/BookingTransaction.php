<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\AgentBooking;

use App\Entity\User;
use App\Exception\BookingLockTimeoutException;
use App\Service\Tracking\DeferredEntryEvents;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\Persistence\ManagerRegistry;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

use function assert;
use function hash;
use function is_numeric;
use function sprintf;

/**
 * The transaction of every write under the booking rule (ADR-031): one at a time for a person, and
 * once more from the start when another writer was faster.
 */
class BookingTransaction
{
    private const int MAX_ATTEMPTS = 3;

    private bool $running = false;

    /**
     * @param int $lockWait seconds to wait for another booking of the same person
     */
    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly DeferredEntryEvents $deferredEntryEvents,
        #[Autowire(param: 'app.agent_booking.person_lock_wait')]
        private readonly int $lockWait,
    ) {
    }

    /**
     * Runs $book alone among the bookings of the person and commits; the entry events of its saves
     * follow the commit. Each attempt starts with an empty entity manager, so $book loads what it
     * needs and must not use entities from before.
     *
     * @template T
     *
     * @param callable(User): T $book
     *
     * @throws BookingLockTimeoutException when another booking of the person did not end in time
     * @throws Throwable                   what the last attempt threw
     *
     * @return T
     */
    public function run(int $userId, callable $book): mixed
    {
        $connection = $this->entityManager()->getConnection();
        $outerLevel = $connection->getTransactionNestingLevel();
        for ($attempt = 1;; ++$attempt) {
            try {
                return $this->deferredEntryEvents->collect(fn (): mixed => $this->attempt($userId, $book));
            } catch (Throwable $throwable) {
                // A deadlock ends the whole transaction in the server and leaves DBAL counting its savepoints.
                if ($connection->getTransactionNestingLevel() !== $outerLevel) {
                    $connection->close();
                }

                if (self::MAX_ATTEMPTS === $attempt || !self::isLostRace($throwable)) {
                    throw $throwable;
                }
            }

            $this->managerRegistry->resetManager();
        }
    }

    /**
     * Whether the caller runs inside $book: a booking under the rule writes its own entries.
     */
    public function isRunning(): bool
    {
        return $this->running;
    }

    /**
     * Whether a failure inside $book must reach run(), which then repeats the booking.
     */
    public function repeatsAfter(Throwable $throwable): bool
    {
        return $this->running && self::isLostRace($throwable);
    }

    /**
     * Whether another writer was faster: a version that moved on, a deadlock, or error 1020 of
     * MariaDB, which DBAL reports as a deadlock.
     */
    public static function isLostRace(Throwable $throwable): bool
    {
        for ($cause = $throwable; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof OptimisticLockException || $cause instanceof DeadlockException) {
                return true;
            }
        }

        return false;
    }

    /**
     * @template T
     *
     * @param callable(User): T $book
     *
     * @return T
     */
    private function attempt(int $userId, callable $book): mixed
    {
        $entityManager = $this->entityManager();
        $connection = $entityManager->getConnection();
        $lock = $this->lock($connection, $userId);
        try {
            return $this->commit($entityManager, $userId, $book);
        } finally {
            $connection->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /**
     * A named lock and no row lock: an insert that names the person locks the row of the person
     * too, so a row lock stops every other write for the person.
     *
     * @throws BookingLockTimeoutException
     */
    private function lock(Connection $connection, int $userId): string
    {
        // A lock name is valid for the whole database server, so it names the database too.
        $lock = sprintf('booking:%s:%d', hash('xxh64', (string) $connection->getDatabase()), $userId);
        $locked = $connection->fetchOne('SELECT GET_LOCK(?, ?)', [$lock, $this->lockWait]);
        if (!is_numeric($locked) || 1 !== (int) $locked) {
            throw new BookingLockTimeoutException('Another booking of the same person is still running.');
        }

        return $lock;
    }

    /**
     * @template T
     *
     * @param callable(User): T $book
     *
     * @return T
     */
    private function commit(EntityManagerInterface $entityManager, int $userId, callable $book): mixed
    {
        $connection = $entityManager->getConnection();
        // What was loaded before the wait for the lock can be old by now.
        $entityManager->clear();
        // READ COMMITTED: after the wait for the lock, each read sees what the booking before stored.
        if (!$connection->isTransactionActive()) {
            $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }

        return $entityManager->wrapInTransaction(function () use ($entityManager, $userId, $book): mixed {
            $this->running = true;
            try {
                return $book($entityManager->find(User::class, $userId) ?? throw new LogicException('The person who books is stored.'));
            } finally {
                $this->running = false;
            }
        });
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = $this->managerRegistry->getManager();
        assert($entityManager instanceof EntityManagerInterface);

        return $entityManager;
    }
}
