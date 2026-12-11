<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Entry;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\OptimisticLockException;

use function array_diff;
use function array_keys;
use function is_numeric;

/**
 * Bumps an entry's version whenever a flush changes its content (#1118), so
 * every writer counts: the grid, the API, the Jira pull and the ticket remap.
 * The day class (recalculated for the neighbours of every save) and the sync
 * bookkeeping are no edit of the entry and leave the version alone; counting
 * them would refuse a save of a row the user never changed elsewhere.
 *
 * The bump is also the check: the content of an entry that changed since this
 * writer loaded it is not written (preUpdate), whoever writes.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::preUpdate)]
final class EntryVersionListener
{
    private const array NOT_CONTENT = ['class', 'worklogId', 'syncedToTicketsystem', 'pairedEntry', 'version'];

    public function onFlush(OnFlushEventArgs $onFlushEventArgs): void
    {
        $entityManager = $onFlushEventArgs->getObjectManager();
        $unitOfWork = $entityManager->getUnitOfWork();
        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            if (!$entity instanceof Entry) {
                continue;
            }

            $changed = array_diff(array_keys($unitOfWork->getEntityChangeSet($entity)), self::NOT_CONTENT);
            if ([] === $changed) {
                continue;
            }

            $entity->bumpVersion();
            $unitOfWork->recomputeSingleEntityChangeSet($entityManager->getClassMetadata(Entry::class), $entity);
        }
    }

    /**
     * Inside the flush transaction: the version is moved on only from the one
     * this writer loaded, and the row stays locked until the commit. When
     * another writer committed in between, nothing of this flush is written.
     *
     * @throws OptimisticLockException
     */
    public function preUpdate(PreUpdateEventArgs $preUpdateEventArgs): void
    {
        $entity = $preUpdateEventArgs->getObject();
        if (!$entity instanceof Entry || !$preUpdateEventArgs->hasChangedField('version')) {
            return;
        }

        $loaded = $preUpdateEventArgs->getOldValue('version');
        $moved = $preUpdateEventArgs->getObjectManager()->getConnection()->executeStatement(
            'UPDATE entries SET version = version + 1 WHERE id = ? AND version = ?',
            [$entity->getId(), is_numeric($loaded) ? (int) $loaded : 0],
        );
        if (1 !== $moved) {
            throw OptimisticLockException::lockFailed($entity);
        }
    }
}
