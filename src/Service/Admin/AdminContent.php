<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Admin;

use App\Dto\ActivitySaveDto;
use App\Dto\Attribute\NotAnEntityField;
use App\Dto\Attribute\NotVersioned;
use App\Dto\ContractSaveDto;
use App\Dto\CustomerSaveDto;
use App\Dto\HolidaySaveDto;
use App\Dto\PersonioConfigSaveDto;
use App\Dto\PresetSaveDto;
use App\Dto\ProjectSaveDto;
use App\Dto\TeamSaveDto;
use App\Dto\TicketSystemSaveDto;
use App\Dto\UserSaveDto;
use App\Entity\Activity;
use App\Entity\Contract;
use App\Entity\Customer;
use App\Entity\Holiday;
use App\Entity\PersonioConfig;
use App\Entity\Preset;
use App\Entity\Project;
use App\Entity\Team;
use App\Entity\TicketSystem;
use App\Entity\User;
use Doctrine\Persistence\Mapping\ClassMetadata;
use LogicException;
use ReflectionClass;

use function in_array;
use function lcfirst;
use function sprintf;
use function str_ends_with;
use function str_replace;
use function substr;
use function ucwords;

/**
 * The fields of a record that its admin form edits, the part its version
 * covers (#1134). They are read from the record's admin save DTO, so a field
 * added to the form is covered without a second list: a DTO property names its
 * entity field directly, in snake_case, or as the id of an association
 * (`lead_user_id` is `leadUser`). A property that is no field of its own
 * carries #[NotAnEntityField]; any other property that names no field is an
 * error, not a field silently left out. A field whose change does not move the
 * version (the password) carries #[NotVersioned].
 */
final class AdminContent
{
    /** The admin save DTO of each record the admin pages edit. */
    public const array SAVE_DTOS = [
        Activity::class => ActivitySaveDto::class,
        Contract::class => ContractSaveDto::class,
        Customer::class => CustomerSaveDto::class,
        Holiday::class => HolidaySaveDto::class,
        PersonioConfig::class => PersonioConfigSaveDto::class,
        Preset::class => PresetSaveDto::class,
        Project::class => ProjectSaveDto::class,
        Team::class => TeamSaveDto::class,
        TicketSystem::class => TicketSystemSaveDto::class,
        User::class => UserSaveDto::class,
    ];

    /** DTO properties that address the record or its version, not a field. */
    private const array NOT_CONTENT = ['id', 'version'];

    /** @var array<class-string, list<string>> */
    private static array $fields = [];

    /**
     * @param ClassMetadata<object> $classMetadata
     *
     * @throws LogicException when the entity has no admin save DTO, or a DTO property names no field
     *
     * @return list<string> the entity fields and associations the admin form edits
     */
    public static function fields(ClassMetadata $classMetadata): array
    {
        $entityClass = $classMetadata->getName();

        return self::$fields[$entityClass] ??= self::derive($classMetadata);
    }

    /**
     * @param ClassMetadata<object> $classMetadata
     *
     * @return list<string>
     */
    private static function derive(ClassMetadata $classMetadata): array
    {
        $entityClass = $classMetadata->getName();
        $dtoClass = self::SAVE_DTOS[$entityClass] ?? throw new LogicException(sprintf('%s has no admin save DTO.', $entityClass));
        $fields = [];
        foreach (new ReflectionClass($dtoClass)->getConstructor()?->getParameters() ?? [] as $parameter) {
            $property = $parameter->getName();
            if (in_array($property, self::NOT_CONTENT, true) || [] !== $parameter->getAttributes(NotAnEntityField::class) || [] !== $parameter->getAttributes(NotVersioned::class)) {
                continue;
            }

            $fields[] = self::fieldOf($classMetadata, $property)
                ?? throw new LogicException(sprintf('%s::$%s names no field of %s; mark it #[NotAnEntityField] if it is none.', $dtoClass, $property, $entityClass));
        }

        return $fields;
    }

    /**
     * @param ClassMetadata<object> $classMetadata
     */
    private static function fieldOf(ClassMetadata $classMetadata, string $property): ?string
    {
        $camel = lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $property))));
        foreach ([$property, $camel] as $candidate) {
            if ($classMetadata->hasField($candidate) || $classMetadata->hasAssociation($candidate)) {
                return $candidate;
            }
        }

        $association = str_ends_with($camel, 'Id') ? substr($camel, 0, -2) : null;

        return null !== $association && $classMetadata->hasAssociation($association) ? $association : null;
    }
}
