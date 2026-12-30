<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Tracking;

use App\Entity\Entry;
use BackedEnum;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;

use function array_diff;
use function array_intersect;
use function array_keys;
use function is_object;
use function method_exists;

/**
 * What of an entry is its content, the part its version covers (#1118). The
 * day class (recalculated for the neighbours of every save), the sync
 * bookkeeping and the mark of the booking rule are no edit of the entry.
 */
final class EntryContent
{
    public const array NOT_CONTENT = ['class', 'worklogId', 'syncedToTicketsystem', 'pairedEntry', 'version', 'ruleVersion'];

    /**
     * The content fields of an entry that differ from what was loaded, compared
     * as the database stores them, without touching the unit of work.
     *
     * @return list<string>
     */
    public static function changedFields(EntityManagerInterface $entityManager, Entry $entry): array
    {
        $metadata = $entityManager->getClassMetadata(Entry::class);
        $connection = $entityManager->getConnection();
        $types = $connection->getConfiguration()->getTypeProvider();
        $platform = $connection->getDatabasePlatform();
        $loaded = $entityManager->getUnitOfWork()->getOriginalEntityData($entry);
        $fields = [...$metadata->getFieldNames(), ...$metadata->getAssociationNames()];
        $changed = [];
        foreach (array_diff(array_intersect($fields, array_keys($loaded)), self::NOT_CONTENT) as $field) {
            $typeName = $metadata->hasAssociation($field) ? null : $metadata->getTypeOfField($field);
            $type = null === $typeName ? null : $types->get($typeName);
            if (self::stored($type, $loaded[$field], $platform) !== self::stored($type, $metadata->getFieldValue($entry, $field), $platform)) {
                $changed[] = $field;
            }
        }

        return $changed;
    }

    /** A field value as the database holds it; an associated entity by its id. */
    public static function stored(?Type $type, mixed $value, AbstractPlatform $platform): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if (is_object($value) && method_exists($value, 'getId')) {
            return $value->getId();
        }

        return $type instanceof Type ? $type->convertToDatabaseValue($value, $platform) : $value;
    }
}
