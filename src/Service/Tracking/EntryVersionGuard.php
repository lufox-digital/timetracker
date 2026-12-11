<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Tracking;

use App\Entity\Entry;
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
     * longer the one it was loaded with. The version is read under a row lock and
     * the change is flushed in the same transaction, so no write can come between
     * the check and the write. An entry not stored yet has no version to compare and
     * is mutated without a check, for its writer to persist.
     *
     * On a version mismatch $mutate is not run: the entry keeps no change that a
     * later flush could write over the other writer's.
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

        return $objectManager->wrapInTransaction(static function (EntityManagerInterface $entityManager) use ($entry, $entryId, $mutate): bool {
            $stored = $entityManager->getConnection()->createQueryBuilder()
                ->select('version')
                ->from('entries')
                ->where('id = :id')
                ->setParameter('id', $entryId)
                ->forUpdate()
                ->fetchOne();
            if (!is_numeric($stored) || (int) $stored !== $entry->getVersion()) {
                return false;
            }

            $mutate();

            return true;
        });
    }
}
