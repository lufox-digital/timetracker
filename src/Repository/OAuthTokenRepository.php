<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ApiToken;
use App\Entity\OAuthToken;
use App\Enum\OAuthTokenKind;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OAuthToken>
 */
class OAuthTokenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OAuthToken::class);
    }

    public function findOneByHash(OAuthTokenKind $kind, string $tokenHash): ?OAuthToken
    {
        return $this->findOneBy(['kind' => $kind, 'tokenHash' => $tokenHash]);
    }

    /**
     * Locks the connection a code or refresh token belongs to, so that requests for one
     * connection run one after the other. Needs an open transaction, and comes before
     * the token itself is read: every request then takes its locks in the same order.
     */
    public function lockConnectionOf(OAuthTokenKind $kind, string $tokenHash): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $id = $connection->fetchOne('SELECT api_token_id FROM oauth_tokens WHERE kind = ? AND token_hash = ?', [$kind->value, $tokenHash]);
        if (false !== $id) {
            $connection->fetchOne('SELECT id FROM api_tokens WHERE id = ? FOR UPDATE', [$id]);
        }
    }

    /**
     * Drops a connection's expired tokens. A used refresh token stays until its
     * expiry, because presenting it again is the sign of a stolen one.
     */
    public function deleteExpired(ApiToken $connection, DateTimeImmutable $now): void
    {
        // Read first, then delete by primary key: a DELETE by date can scan the table and
        // wait for rows another connection's request holds.
        $ids = $this->createQueryBuilder('t')
            ->select('t.id')
            ->where('t.connection = :connection')
            ->andWhere('t.expiresAt < :now')
            ->setParameter('connection', $connection)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->getSingleColumnResult();
        if ([] === $ids) {
            return;
        }

        $this->createQueryBuilder('t')
            ->delete()
            ->where('t.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute();
    }
}
