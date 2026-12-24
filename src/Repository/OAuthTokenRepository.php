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
use Doctrine\DBAL\LockMode;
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
     * Same lookup with a row lock, so two requests redeeming one code or refresh
     * token run one after the other. Needs an open transaction, and has to be the
     * first read of the row in its request: an entity already loaded is not reread.
     */
    public function lockOneByHash(OAuthTokenKind $kind, string $tokenHash): ?OAuthToken
    {
        $token = $this->createQueryBuilder('t')
            ->where('t.kind = :kind')
            ->andWhere('t.tokenHash = :hash')
            ->setParameter('kind', $kind)
            ->setParameter('hash', $tokenHash)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        return $token instanceof OAuthToken ? $token : null;
    }

    /**
     * Drops a connection's expired tokens. A used refresh token stays until its
     * expiry, because presenting it again is the sign of a stolen one.
     */
    public function deleteExpired(ApiToken $connection, DateTimeImmutable $now): void
    {
        $this->createQueryBuilder('t')
            ->delete()
            ->where('t.connection = :connection')
            ->andWhere('t.expiresAt < :now')
            ->setParameter('connection', $connection)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->execute();
    }
}
