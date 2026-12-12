<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\AdminVersioned;
use App\Service\Admin\AdminContent;
use App\Service\Tracking\EntryContent;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\ORM\PersistentCollection;

use function is_array;
use function is_iterable;
use function is_numeric;
use function is_object;
use function method_exists;
use function sort;
use function spl_object_id;

/**
 * Bumps the version of a record the admin pages edit (#1134) whenever a flush
 * changes a field its admin form edits (AdminContent), whoever writes it: an
 * admin save, a user's own locale, an import. A login, a two-factor or settings
 * change and the sync bookkeeping write other fields and leave the version
 * alone, and so does a save that writes the stored values again.
 *
 * The bump is also the check: the change of a record that another writer
 * changed since this one loaded it is not written (preUpdate), as for entries
 * (EntryVersionListener).
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::preUpdate)]
final class AdminVersionListener
{
    public function onFlush(OnFlushEventArgs $onFlushEventArgs): void
    {
        $entityManager = $onFlushEventArgs->getObjectManager();
        $unitOfWork = $entityManager->getUnitOfWork();
        $candidates = [];
        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            if ($entity instanceof AdminVersioned) {
                $candidates[spl_object_id($entity)] = $entity;
            }
        }

        // A collection changed in place (a team added) leaves its owner off the
        // entity updates.
        $collections = [...$unitOfWork->getScheduledCollectionUpdates(), ...$unitOfWork->getScheduledCollectionDeletions()];
        foreach ($collections as $collection) {
            $owner = $collection->getOwner();
            if ($owner instanceof AdminVersioned && !$unitOfWork->isScheduledForInsert($owner) && !$unitOfWork->isScheduledForDelete($owner)) {
                $candidates[spl_object_id($owner)] = $owner;
            }
        }

        foreach ($candidates as $entity) {
            $classMetadata = $entityManager->getClassMetadata($entity::class);
            if (!$this->editedByAdminForm($entityManager, $classMetadata, $entity)) {
                continue;
            }

            $entity->bumpVersion();
            $unitOfWork->recomputeSingleEntityChangeSet($classMetadata, $entity);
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
        if (!$entity instanceof AdminVersioned || !$preUpdateEventArgs->hasChangedField('version')) {
            return;
        }

        $entityManager = $preUpdateEventArgs->getObjectManager();
        $classMetadata = $entityManager->getClassMetadata($entity::class);
        $loaded = $preUpdateEventArgs->getOldValue('version');
        $moved = $entityManager->getConnection()->executeStatement(
            'UPDATE ' . $classMetadata->getTableName() . ' SET version = version + 1 WHERE id = ? AND version = ?',
            [$classMetadata->getIdentifierValues($entity)['id'] ?? null, is_numeric($loaded) ? (int) $loaded : 0],
        );
        if (1 !== $moved) {
            throw OptimisticLockException::lockFailed($entity);
        }
    }

    /**
     * Whether a field of the record's admin form now holds another value than
     * loaded, compared as the database stores it: a fresh DateTime of the same
     * day, a float against a decimal string, or the same teams in a new
     * collection are no change.
     *
     * @param ClassMetadata<AdminVersioned> $classMetadata
     */
    private function editedByAdminForm(EntityManagerInterface $entityManager, ClassMetadata $classMetadata, AdminVersioned $entity): bool
    {
        $unitOfWork = $entityManager->getUnitOfWork();
        $changeSet = $unitOfWork->getEntityChangeSet($entity);
        $connection = $entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        $types = $connection->getConfiguration()->getTypeProvider();
        foreach (AdminContent::fields($classMetadata) as $field) {
            if ($classMetadata->isCollectionValuedAssociation($field)) {
                if ($this->collectionChanged($classMetadata->getFieldValue($entity, $field), $changeSet[$field] ?? null)) {
                    return true;
                }

                continue;
            }

            $typeName = $classMetadata->hasField($field) ? $classMetadata->getTypeOfField($field) : null;
            if ($this->valueChanged($changeSet[$field] ?? null, null === $typeName ? null : $types->get($typeName), $platform)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a change set pair holds two values the database stores
     * differently, compared strictly as EntryContent does for time entries:
     * text such as "0815" against "815" is a change. The float fields (activity
     * factor, contract hours) hold floats on both sides, which !== compares as
     * numbers.
     */
    private function valueChanged(mixed $pair, ?Type $type, AbstractPlatform $platform): bool
    {
        if (!is_array($pair)) {
            return false;
        }

        [$before, $after] = $pair;

        return EntryContent::stored($type, $before, $platform) !== EntryContent::stored($type, $after, $platform);
    }

    /**
     * A collection changed in place is compared with its snapshot; one that
     * replaced the loaded collection (the change set holds the loaded one) with
     * the loaded one.
     */
    private function collectionChanged(mixed $current, mixed $replaced): bool
    {
        if ($replaced instanceof PersistentCollection) {
            return $this->idsOf($replaced->toArray()) !== $this->idsOf($current);
        }

        if (!$current instanceof PersistentCollection || !$current->isDirty()) {
            return false;
        }

        return !$current->isInitialized() || $this->idsOf($current->getSnapshot()) !== $this->idsOf($current->toArray());
    }

    /**
     * @return list<mixed>
     */
    private function idsOf(mixed $elements): array
    {
        $ids = [];
        foreach (is_iterable($elements) ? $elements : [] as $element) {
            $ids[] = is_object($element) && method_exists($element, 'getId') ? $element->getId() : $element;
        }

        sort($ids);

        return $ids;
    }
}
