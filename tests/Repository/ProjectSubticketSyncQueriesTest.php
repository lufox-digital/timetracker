<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Repository;

use App\Entity\Customer;
use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Enum\TicketSystemType;
use App\Repository\ProjectRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Tests\AbstractWebTestCase;

use function array_map;
use function assert;

/**
 * Which projects a full subticket sync reads from Jira, and which it only clears.
 *
 * @internal
 *
 * @coversNothing
 */
final class ProjectSubticketSyncQueriesTest extends AbstractWebTestCase
{
    private EntityManagerInterface $entityManager;

    private ProjectRepository $projectRepository;

    private TicketSystem $jira;

    private TicketSystem $otrs;

    protected function setUp(): void
    {
        parent::setUp();

        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        assert($entityManager instanceof EntityManagerInterface);
        $this->entityManager = $entityManager;
        $projectRepository = self::getContainer()->get(ProjectRepository::class);
        assert($projectRepository instanceof ProjectRepository);
        $this->projectRepository = $projectRepository;

        $jira = $entityManager->find(TicketSystem::class, 1);
        assert($jira instanceof TicketSystem);
        $this->jira = $jira->setType(TicketSystemType::JIRA);
        $this->otrs = new TicketSystem()->setName('subticketOtrs')->setType(TicketSystemType::OTRS)
            ->setUrl('https://otrs.example.com')->setLogin('')->setPassword('')->setPublicKey('')->setPrivateKey('');
        $entityManager->persist($this->otrs);
        $entityManager->flush();
    }

    public function testOnlyActiveJiraProjectsWithATicketNumberAreSelected(): void
    {
        $first = $this->createProject('selected first', $this->jira, 'ABC-1');
        $this->createProject('no ticket system', null, 'ABC-2');
        $this->createProject('another ticket system', $this->otrs, 'ABC-3');
        $this->createProject('inactive', $this->jira, 'ABC-4', active: false);
        $this->createProject('no ticket number', $this->jira, null);
        $this->createProject('empty ticket number', $this->jira, '');
        $this->createProject('blank ticket number', $this->jira, ' ');
        $second = $this->createProject('selected second', $this->jira, 'ABC-5,ABC-6');

        self::assertSame(
            [$first, $second],
            array_map(static fn (Project $project): ?int => $project->getId(), $this->projectRepository->findForSubticketSync()),
        );
    }

    public function testOnlySubticketsWithoutATicketNumberAreCleared(): void
    {
        $withoutNumber = $this->createProject('no ticket number', $this->jira, null, subtickets: 'OLD-1');
        $emptyNumber = $this->createProject('empty ticket number', $this->jira, '', subtickets: 'OLD-2');
        $withNumber = $this->createProject('ticket number', $this->jira, 'ABC-1', subtickets: 'ABC-2');
        $nothingToClear = $this->createProject('nothing to clear', $this->jira, '', subtickets: '');
        $inactive = $this->createProject('inactive', $this->jira, null, active: false, subtickets: 'OLD-3');
        $at = new DateTimeImmutable('2026-03-04 05:06:07');

        self::assertSame(2, $this->projectRepository->clearSubticketsWithoutMainTicket($at));

        self::assertSame(['', '2026-03-04 05:06:07'], $this->stored($withoutNumber));
        self::assertSame(['', '2026-03-04 05:06:07'], $this->stored($emptyNumber));
        self::assertSame(['ABC-2', null], $this->stored($withNumber));
        self::assertSame(['', null], $this->stored($nothingToClear));
        self::assertSame(['OLD-3', null], $this->stored($inactive));
    }

    private function createProject(string $name, ?TicketSystem $ticketSystem, ?string $jiraTicket, bool $active = true, ?string $subtickets = null): int
    {
        $customer = $this->entityManager->find(Customer::class, 1);
        assert($customer instanceof Customer);
        $project = new Project()->setName($name)->setCustomer($customer)->setTicketSystem($ticketSystem)
            ->setActive($active)->setGlobal(false)->setSubtickets($subtickets);
        $this->entityManager->persist($project);
        $this->entityManager->flush();

        // Written past the entity: rows with an empty text exist that no setter would store.
        $id = (int) $project->getId();
        $this->connection()->update('projects', ['jira_ticket' => $jiraTicket], ['id' => $id]);

        return $id;
    }

    /** @return array{mixed, mixed} */
    private function stored(int $projectId): array
    {
        $row = $this->connection()->fetchAssociative('SELECT subtickets, subtickets_synced_at FROM projects WHERE id = ?', [$projectId]);
        assert(false !== $row);

        return [$row['subtickets'], $row['subtickets_synced_at']];
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
