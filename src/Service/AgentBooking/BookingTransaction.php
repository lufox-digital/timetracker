<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\AgentBooking;

use App\Entity\User;
use App\Service\Tracking\DeferredEntryEvents;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\Persistence\ManagerRegistry;
use LogicException;
use Throwable;

use function assert;

/**
 * The transaction of an agent booking under the rule (ADR-031): one booking of a person at a time,
 * and once more from the start when another writer was faster.
 */
class BookingTransaction
{
    private const int MAX_ATTEMPTS = 3;

    private bool $running = false;

    public function __construct(
        private readonly ManagerRegistry $managerRegistry,
        private readonly DeferredEntryEvents $deferredEntryEvents,
    ) {
    }

    /**
     * Runs $book alone among the bookings of the person and commits; the entry events of its saves
     * follow the commit. $book gets the person anew on each attempt and must not keep entities.
     *
     * @template T
     *
     * @param callable(User): T $book
     *
     * @throws Throwable what the last attempt threw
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
                if (self::MAX_ATTEMPTS === $attempt || !self::isLostRace($throwable)) {
                    throw $throwable;
                }
            }

            // A deadlock ends the whole transaction in the server and leaves DBAL counting its savepoints.
            if ($connection->getTransactionNestingLevel() !== $outerLevel) {
                $connection->close();
            }

            $this->managerRegistry->resetManager();
        }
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
        // READ COMMITTED: after the wait for the lock, each read sees what the booking before stored.
        if (!$connection->isTransactionActive()) {
            $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }

        return $entityManager->wrapInTransaction(function () use ($entityManager, $connection, $userId, $book): mixed {
            $connection->fetchOne('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId]);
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
