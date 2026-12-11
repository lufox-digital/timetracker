<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Repository;

use App\Entity\TicketSystem;
use App\Entity\UserTicketsystem;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

use function spl_object_id;

/**
 * @extends ServiceEntityRepository<UserTicketsystem>
 */
class UserTicketsystemRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, UserTicketsystem::class);
    }

    /**
     * Rows whose author opted their own worklogs into cron sync (ADR-023 amendment):
     * `sync_enabled`, connected (`avoidConnection = false`), with a non-empty token.
     *
     * @return list<UserTicketsystem>
     */
    public function findSyncEnabled(TicketSystem $ticketSystem): array
    {
        return $this->findConnectedOptIn($ticketSystem, 'uts.syncEnabled = true');
    }

    /**
     * PO rows that opted into sync-all (ADR-023 amendment): `sync_all`, connected
     * (`avoidConnection = false`), with a non-empty token. The runtime additionally
     * requires the user to be ROLE_PL/ADMIN — that check is not enforced here.
     *
     * @return list<UserTicketsystem>
     */
    public function findSyncAllOwners(TicketSystem $ticketSystem): array
    {
        return $this->findConnectedOptIn($ticketSystem, 'uts.syncAll = true');
    }

    /**
     * Stores the Jira account id of a row that has none, at once and outside the unit of work
     * (#1110): it is written right before a worklog create that may fail without a flush.
     * A row that has an id keeps it, also one another request stored after this row was
     * loaded: the loaded row then keeps its value, so no later flush overwrites that id.
     *
     * @param UserTicketsystem $userTicketsystem a stored row, managed by this entity manager
     * @param string           $remoteAccountId  the token owner's non-empty Jira account id
     */
    public function recordRemoteAccountId(UserTicketsystem $userTicketsystem, string $remoteAccountId): void
    {
        $entityManager = $this->getEntityManager();
        $stored = $entityManager->createQuery('UPDATE ' . UserTicketsystem::class . " uts SET uts.remoteAccountId = :account WHERE uts.id = :id AND (uts.remoteAccountId IS NULL OR uts.remoteAccountId = '')")
            ->setParameter('account', $remoteAccountId)
            ->setParameter('id', $userTicketsystem->getId())
            ->execute();
        if (1 !== $stored) {
            return;
        }

        // Written already: the unit of work learns the value as stored, not as a change.
        $userTicketsystem->setRemoteAccountId($remoteAccountId);
        $entityManager->getUnitOfWork()->setOriginalEntityProperty(spl_object_id($userTicketsystem), 'remoteAccountId', $remoteAccountId);
    }

    /**
     * @param string $optInPredicate DQL predicate selecting the opt-in flag
     *
     * @return list<UserTicketsystem>
     */
    private function findConnectedOptIn(TicketSystem $ticketSystem, string $optInPredicate): array
    {
        /** @var list<UserTicketsystem> */
        return $this->createQueryBuilder('uts')
            ->join('uts.user', 'u')->addSelect('u')
            ->where('uts.ticketSystem = :ts')
            ->andWhere($optInPredicate)
            ->andWhere('uts.avoidConnection = false')
            ->andWhere("uts.accessToken != ''")
            ->setParameter('ts', $ticketSystem)
            ->getQuery()
            ->getResult();
    }
}
