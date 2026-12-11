<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Tracking;

use App\Entity\Entry;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ObjectManager;

use function assert;
use function is_numeric;

/**
 * A change to an entry that is written only while the entry is as this writer
 * read it (#1118). For writers that change an entry after a network call (the
 * Jira pull, the ticket remap), where another writer may have committed since.
 */
final class EntryVersionGuard
{
    /**
     * Runs $mutate and stores the result, unless the entry's stored version is no
     * longer the one it was loaded with, or its worklog link is no longer the one it
     * was read with (a relink, which leaves the version as it is). The version is read under a row lock and
     * the change is flushed in the same transaction, so no write can come between
     * the check and the write. An entry not stored yet has no version to compare and
     * is mutated without a check, for its writer to persist.
     *
     * On a version mismatch $mutate is not run and nothing is flushed: the entry
     * keeps no change that a later flush could write over the other writer's, and
     * the request's other pending changes stay with their own writer. The entity
     * manager's wrapInTransaction() is not used: it flushes after the callback
     * whatever it returns, and closes the entity manager on any exception.
     *
     * A row another transaction holds past the lock wait also leaves $mutate unrun:
     * the entry is left for a later write, and the entity manager stays open for the
     * rest of the request. A deadlock is not caught: the server ends the whole
     * transaction then, so it cannot be committed as if nothing happened, and the
     * exception reaches the caller.
     *
     * @param callable(): void $mutate
     *
     * @return bool whether $mutate ran
     */
    public static function applyUnlessChanged(ObjectManager $objectManager, Entry $entry, callable $mutate): bool
    {
        $entryId = $entry->getId();
        if (null === $entryId) {
            $mutate();

            return true;
        }

        assert($objectManager instanceof EntityManagerInterface);

        // The link as this writer read it: a relink changes it without a new version.
        $loadedWorklogId = $objectManager->getUnitOfWork()->getOriginalEntityData($entry)['worklogId'] ?? null;

        return $objectManager->getConnection()->transactional(static function (Connection $connection) use ($objectManager, $entry, $entryId, $loadedWorklogId, $mutate): bool {
            $stored = self::storedRow($connection, $entryId);
            if (null === $stored || $stored['version'] !== $entry->getVersion() || $stored['worklogId'] !== $loadedWorklogId) {
                return false;
            }

            $mutate();
            $objectManager->flush();

            return true;
        });
    }

    /**
     * The entry's stored version and worklog link under a row lock; null when the
     * lock is not had or the row is gone.
     *
     * @return array{version: int, worklogId: int|null}|null
     */
    private static function storedRow(Connection $connection, int $entryId): ?array
    {
        try {
            $stored = $connection->createQueryBuilder()
                ->select('version', 'worklog_id')
                ->from('entries')
                ->where('id = :id')
                ->setParameter('id', $entryId)
                ->forUpdate()
                ->fetchAssociative();
        } catch (LockWaitTimeoutException) {
            return null;
        }

        if (false === $stored || !is_numeric($stored['version'])) {
            return null;
        }

        return ['version' => (int) $stored['version'], 'worklogId' => is_numeric($stored['worklog_id']) ? (int) $stored['worklog_id'] : null];
    }
}
