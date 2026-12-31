<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Enum\TicketSystemType;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

use function assert;
use function count;
use function is_array;
use function is_int;

/**
 * @extends ServiceEntityRepository<Project>
 */
class ProjectRepository extends ServiceEntityRepository
{
    use LastActivityTrait;

    public function __construct(ManagerRegistry $managerRegistry)
    {
        parent::__construct($managerRegistry, Project::class);
    }

    /**
     * Priority 2: Add explicit type-safe repository method for mixed type handling.
     */
    public function findOneById(int $id): ?Project
    {
        $result = $this->find($id);

        return $result instanceof Project ? $result : null;
    }

    /**
     * @return array<int, array{project: array<string, mixed>}>
     */
    public function getProjectsByUser(int $userId, int $customerId = 0): array
    {
        $queryBuilder = $this->createQueryBuilder('project')
            ->where('customer.global = 1 OR user.id = :userId')
            ->setParameter('userId', $userId);

        if ($customerId > 0) {
            $queryBuilder->andWhere('project.global = 1 OR customer.id = :customerId')
                ->setParameter('customerId', $customerId);
        }

        /** @var Project[] $result */
        $result = $queryBuilder->leftJoin('project.customer', 'customer')
            ->leftJoin('customer.teams', 'team')
            ->leftJoin('team.users', 'user')
            ->getQuery()
            ->execute();

        $data = [];
        foreach ($result as $project) {
            if ($project instanceof Project) {
                $data[] = ['project' => $project->toArray()];
            }
        }

        return $data;
    }

    /**
     * @return list<Project>
     */
    public function findByCustomer(int $customerId = 0): array
    {
        $result = $this->createQueryBuilder('project')
            ->where('project.global = 1 OR customer.id = :customerId')
            ->setParameter('customerId', $customerId)
            ->leftJoin('project.customer', 'customer')
            ->leftJoin('customer.teams', 'team')
            ->leftJoin('team.users', 'user')
            ->getQuery()
            ->getResult();

        assert(is_array($result));
        // All results are Project entities due to the repository context
        assert(array_is_list($result) || 0 === count($result));
        /** @var list<Project> $result */

        return $result;
    }

    /**
     * @return array<int, array{id: int, name: string, customerId: int, customerName: string}>
     */
    public function getAllProjectsForAdmin(): array
    {
        // addSelect hydrates the joined customer: getName() below would otherwise
        // initialize one customer proxy per project (N+1 lazy loads).
        $queryBuilder = $this->createQueryBuilder('p')
            ->leftJoin('p.customer', 'c')
            ->addSelect('c')
            ->orderBy('p.name', 'ASC');

        /** @var Project[] $projects */
        $projects = $queryBuilder->getQuery()->execute();

        $data = [];
        foreach ($projects as $project) {
            $customer = $project->getCustomer();
            $data[] = [
                'id' => (int) ($project->getId() ?? 0),
                'name' => (string) ($project->getName() ?? ''),
                'customerId' => null !== $customer ? (int) $customer->getId() : 0,
                'customerName' => null !== $customer ? (string) $customer->getName() : '',
            ];
        }

        return $data;
    }

    /**
     * One or more Jira project keys (a letter, then letters or digits), separated
     * by commas with optional spaces around them: the format SaveEntryAction and
     * TicketProjectResolver split again with explode(',') and trim().
     *
     * @param string $jiraId the prefix as stored on the project, already upper-cased
     *
     * @return int 1 if the prefix is valid, 0 otherwise
     */
    public function isValidJiraPrefix(string $jiraId): int
    {
        return (int) preg_match('/^[A-Z][A-Z0-9]*(?: *, *[A-Z][A-Z0-9]*)*$/D', $jiraId);
    }

    /**
     * The project claiming $jiraId on $ticketSystem, if any, alone or as one
     * entry of a comma-separated list — the idempotency key for the ADR-026
     * project import: a confirmed prefix that a project already owns is linked,
     * not duplicated. A list entry counts as TicketProjectResolver counts it.
     */
    public function findOneByJiraIdAndTicketSystem(string $jiraId, TicketSystem $ticketSystem): ?Project
    {
        $result = $this->findOneBy(['jiraId' => $jiraId, 'ticketSystem' => $ticketSystem]);
        if ($result instanceof Project) {
            return $result;
        }

        /** @var list<Project> $candidates */
        $candidates = $this->createQueryBuilder('p')
            ->where('p.ticketSystem = :ticketSystem')
            ->andWhere('p.jiraId LIKE :jiraId')
            ->setParameter('ticketSystem', $ticketSystem)
            ->setParameter('jiraId', '%' . $jiraId . '%')
            ->orderBy('p.id', 'ASC')
            ->getQuery()
            ->getResult();

        foreach ($candidates as $candidate) {
            if ($candidate->claimsJiraPrefix($jiraId)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * The subset of $jiraIds a project already claims on $ticketSystem, alone
     * or as one entry of a comma-separated list — the prefixes to drop from the
     * ADR-026 P1 project-import review because they now resolve. One query for
     * the whole batch; empty in, empty out.
     *
     * @param list<string> $jiraIds
     *
     * @return list<string>
     */
    public function findOwnedJiraIds(array $jiraIds, TicketSystem $ticketSystem): array
    {
        if ([] === $jiraIds) {
            return [];
        }

        $claimed = [];
        foreach ($this->findByTicketSystem($ticketSystem) as $project) {
            foreach ($project->getJiraPrefixes() as $prefix) {
                $claimed[$prefix] = true;
            }
        }

        return array_values(array_unique(array_filter(
            $jiraIds,
            static fn (string $jiraId): bool => isset($claimed[$jiraId]),
        )));
    }

    /**
     * The projects whose subtickets a full sync reads from Jira: active, on a Jira ticket
     * system and with a ticket number (ADR-020).
     *
     * @return list<Project>
     */
    public function findForSubticketSync(): array
    {
        /** @var list<Project> */
        return $this->createQueryBuilder('p')
            ->addSelect('t')
            ->join('p.ticketSystem', 't')
            ->where('t.type = :type')
            ->andWhere('p.active = true')
            ->andWhere("TRIM(p.jiraTicket) != ''")
            ->setParameter('type', TicketSystemType::JIRA->value)
            ->orderBy('p.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Clears the subtickets of the active projects that have none, because they have no ticket number.
     *
     * @return int the number of projects cleared
     */
    public function clearSubticketsWithoutMainTicket(DateTimeImmutable $syncedAt): int
    {
        $cleared = $this->createQueryBuilder('p')
            ->update()
            ->set('p.subtickets', "''")
            ->set('p.subticketsSyncedAt', ':syncedAt')
            ->where("p.jiraTicket IS NULL OR TRIM(p.jiraTicket) = ''")
            ->andWhere("p.subtickets != ''")
            ->andWhere('p.active = true')
            ->setParameter('syncedAt', $syncedAt, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->execute();
        assert(is_int($cleared));

        return $cleared;
    }

    /**
     * All projects booking on the given ticket system (ADR-023 import: ticket→project resolution).
     *
     * @return list<Project>
     */
    public function findByTicketSystem(TicketSystem $ticketSystem): array
    {
        /** @var list<Project> */
        return $this->createQueryBuilder('p')
            ->where('p.ticketSystem = :ticketSystem')
            ->setParameter('ticketSystem', $ticketSystem)
            ->getQuery()
            ->getResult();
    }
}
