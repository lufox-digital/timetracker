<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Admin;

use App\Entity\AdminVersioned;
use App\Exception\EntityAlreadyDeletedException;
use App\Response\Error;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

use function is_int;
use function is_numeric;

/**
 * Optimistic locking of the admin saves (#1134): a save names the version of
 * the record it was edited from and is refused with a 409 once the record
 * changed since, instead of writing its whole row over the newer one. A save
 * naming no version (an older client) is not compared, but AdminVersionListener
 * still refuses it when another writer committed between its load and its write.
 */
final readonly class AdminVersionGuard
{
    public const string CONFLICT = 'This record was changed since you opened it. Reset the row or reload the list to see the saved version.';

    public function __construct(private TranslatorInterface $translator)
    {
    }

    /**
     * The refusal of a save of a stored record that the request loaded at
     * another version than the one the save names; checked before the save
     * changes the record.
     */
    public function staleError(AdminVersioned $adminVersioned, bool $stored, ?int $expectedVersion): ?Error
    {
        return $stored && null !== $expectedVersion && $expectedVersion !== $adminVersioned->getVersion() ? $this->conflictError() : null;
    }

    /**
     * Persists and flushes the record, unless its stored version is no longer
     * $expectedVersion. The version is read under a row lock in the transaction
     * of the flush, so a concurrent save of the same record waits there and then
     * reads the version this one wrote.
     *
     * @return Error|null the refusal; null when the record was written
     */
    public function flush(EntityManagerInterface $entityManager, AdminVersioned $adminVersioned, ?int $expectedVersion): ?Error
    {
        [$table, $id] = $this->row($entityManager, $adminVersioned);
        $connection = $entityManager->getConnection();
        try {
            return $connection->transactional(function () use ($entityManager, $connection, $adminVersioned, $table, $id, $expectedVersion): ?Error {
                $refused = null !== $id && null !== $expectedVersion ? $this->versionError($connection, $table, $id, $expectedVersion) : null;
                if ($refused instanceof Error) {
                    return $refused;
                }

                $entityManager->persist($adminVersioned);
                $entityManager->flush();

                return null;
            });
        } catch (OptimisticLockException) {
            return null !== $id && null === $this->storedVersion($connection, $table, $id, false) ? $this->goneError() : $this->conflictError();
        }
    }

    /**
     * Removes the record, unless its stored version is no longer
     * $expectedVersion (#1159): a delete from a list loaded before another
     * admin changed the record is refused instead of removing the newer
     * record. The version is read under a row lock in the transaction of the
     * flush. A delete naming no version (an older client) is not compared.
     * A record the request did not find answers 404 when the delete named a
     * version, and throws for an older client, as before.
     *
     * @throws EntityAlreadyDeletedException when the record is gone and the delete named no version
     *
     * @return Error|null the refusal; null when the record was removed
     */
    public function remove(EntityManagerInterface $entityManager, ?AdminVersioned $adminVersioned, ?int $expectedVersion): ?Error
    {
        if (!$adminVersioned instanceof AdminVersioned) {
            return null !== $expectedVersion ? $this->goneError() : throw new EntityAlreadyDeletedException('Already deleted');
        }

        [$table, $id] = $this->row($entityManager, $adminVersioned);

        return $entityManager->getConnection()->transactional(function (Connection $connection) use ($entityManager, $adminVersioned, $table, $id, $expectedVersion): ?Error {
            $refused = null !== $id && null !== $expectedVersion ? $this->versionError($connection, $table, $id, $expectedVersion) : null;
            if ($refused instanceof Error) {
                return $refused;
            }

            $entityManager->remove($adminVersioned);
            $entityManager->flush();

            return null;
        });
    }

    /**
     * The refusal of a delete or save of a record the request found by its id,
     * when the stored version, read under the row lock, is not $expectedVersion;
     * for a record stored outside the ORM (holidays).
     */
    public function lockedVersionError(Connection $connection, string $table, int $id, int $expectedVersion): ?Error
    {
        return $this->versionError($connection, $table, $id, $expectedVersion);
    }

    /**
     * Runs a write that names no version (a user's own settings or password,
     * the API v2 and MCP admin tools) on the record as stored now: the row is
     * read again under its lock in the transaction of the flush, so the write
     * lands on top of a save that committed after the request loaded the
     * record, instead of failing on it or writing older fields back.
     *
     * @template T
     *
     * @param callable(): T $write changes the record; runs after the read
     *
     * @return T
     */
    public function writeLatest(EntityManagerInterface $entityManager, AdminVersioned $adminVersioned, callable $write): mixed
    {
        return $entityManager->wrapInTransaction(static function () use ($entityManager, $adminVersioned, $write): mixed {
            $entityManager->refresh($adminVersioned, LockMode::PESSIMISTIC_WRITE);

            return $write();
        });
    }

    /** The refusal when the stored version, read under the row lock, is not $expectedVersion. */
    private function versionError(Connection $connection, string $table, int $id, int $expectedVersion): ?Error
    {
        try {
            $stored = $this->storedVersion($connection, $table, $id, true);
        } catch (LockWaitTimeoutException) {
            return $this->conflictError();
        }

        if (null === $stored) {
            return $this->goneError();
        }

        return $stored !== $expectedVersion ? $this->conflictError() : null;
    }

    public function conflictError(): Error
    {
        return new Error($this->translator->trans(self::CONFLICT), Response::HTTP_CONFLICT);
    }

    public function goneError(): Error
    {
        return new Error($this->translator->trans('No entry for id.'), Response::HTTP_NOT_FOUND);
    }

    /**
     * The table and id of the record.
     *
     * @return array{string, int|null}
     */
    private function row(EntityManagerInterface $entityManager, AdminVersioned $adminVersioned): array
    {
        $classMetadata = $entityManager->getClassMetadata($adminVersioned::class);
        $id = $classMetadata->getIdentifierValues($adminVersioned)['id'] ?? null;

        return [$classMetadata->getTableName(), is_int($id) ? $id : null];
    }

    /** The version stored now; null when the row is gone. */
    private function storedVersion(Connection $connection, string $table, int $id, bool $lock): ?int
    {
        $query = $connection->createQueryBuilder()
            ->select('version')
            ->from($table)
            ->where('id = :id')
            ->setParameter('id', $id);
        if ($lock) {
            $query->forUpdate();
        }

        $version = $query->fetchOne();

        return is_numeric($version) ? (int) $version : null;
    }
}
