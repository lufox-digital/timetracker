<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Command;

use App\Command\TtSyncSubticketsCommand;
use App\Entity\Customer;
use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Enum\TicketSystemType;
use App\Exception\Integration\Jira\JiraApiUnauthorizedException;
use App\Repository\ProjectRepository;
use App\Service\FrozenClock;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Integration\Jira\JiraRequestDeadline;
use App\Service\SubticketSyncService;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function array_filter;
use function array_values;
use function preg_replace;

/**
 * The command with the real sync service; only the project list and Jira are stand-ins.
 *
 * @internal
 */
#[CoversClass(TtSyncSubticketsCommand::class)]
final class TtSyncSubticketsCommandTest extends TestCase
{
    private const string AUTHORIZE_URL = 'https://jira.example.com/authorize?state=secret-state';

    /** @var list<Project> */
    private array $projects = [];

    protected function setUp(): void
    {
        $this->projects = [
            $this->createProject(1, 'Alpha', 'Acme', 'X-1'),
            $this->createProject(2, 'Beta', 'Acme', 'REFUSED-1'),
            $this->createProject(3, 'Gamma', 'Globex', 'Y-1'),
            $this->createProject(4, 'Alpha', 'Globex', 'Z-1')->setActive(false),
            $this->createProject(5, '2024', 'Acme', 'N-1'),
        ];
    }

    public function testASuccessfulRunPrintsNothingAndEndsWithZero(): void
    {
        $this->projects = [$this->projects[0], $this->projects[2]];
        $tester = $this->createTester();

        self::assertSame(0, $tester->execute([]));
        self::assertSame('', $tester->getDisplay());
        self::assertSame('X-1,X-1-SUB', $this->projects[0]->getSubtickets());
        self::assertSame('Y-1,Y-1-SUB', $this->projects[1]->getSubtickets());
    }

    public function testARunGoesOnAfterAFailureAndEndsWithOne(): void
    {
        $tester = $this->createTester();

        self::assertSame(1, $tester->execute([]));

        $display = $tester->getDisplay();
        self::assertStringContainsString(
            '2 Beta (Acme): The Jira connection of pat.lead (project lead) to "Jira" is missing or no longer valid. pat.lead has to open this address in TimeTracker and allow the access: /jira/connect/3',
            $display,
        );
        self::assertStringContainsString('1 of 4 projects could not be synced.', $display);
        self::assertStringNotContainsString('secret-state', $display);
        self::assertSame('Y-1,Y-1-SUB', $this->projects[2]->getSubtickets(), 'the project after the failed one is synced');
    }

    public function testARunThatCanStoreNothingMoreEndsEarlyWithOne(): void
    {
        $tester = $this->createTester(open: false);

        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('The run ended early, because nothing more could be stored.', $tester->getDisplay());
        self::assertNull($this->projects[2]->getSubtickets(), 'the project after the failed one is not synced');
    }

    public function testARunWhoseDatabaseGoesAwayEndsEarlyWithOne(): void
    {
        $customer = self::createStub(Customer::class);
        $customer->method('getName')->willThrowException(new ConnectionLost(new class('MySQL server has gone away', null, 2006) extends AbstractException {}, null));
        $this->projects[1]->setCustomer($customer);
        $tester = $this->createTester();

        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString(
            'The run ended early, because of a database error: An exception occurred in the driver: MySQL server has gone away',
            (string) preg_replace('/\s+/', ' ', $tester->getDisplay()),
        );
    }

    public function testARunThatCannotStartEndsWithOneAndAFixedText(): void
    {
        $tester = $this->createTester(starts: false);

        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('An internal error occurred. The server log has the details.', $tester->getDisplay());
        self::assertStringNotContainsString('Deadlock', $tester->getDisplay());
    }

    public function testVerboseOutputNamesEachProjectAndItsNumberOfSubtickets(): void
    {
        $tester = $this->createTester();
        $tester->execute([], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

        $display = $tester->getDisplay();
        self::assertStringContainsString("Found 4 projects to sync\n", $display);
        self::assertStringContainsString("Syncing 1 Alpha\n 2 subtickets found\nSyncing 2 Beta\n2 Beta (Acme): ", $display);
        self::assertStringNotContainsString('X-1-SUB', $display);
    }

    public function testVeryVerboseOutputListsTheSubtickets(): void
    {
        $tester = $this->createTester();
        $tester->execute([], ['verbosity' => OutputInterface::VERBOSITY_VERY_VERBOSE]);

        self::assertStringContainsString("Syncing 1 Alpha\n 2 subtickets found\n X-1,X-1-SUB\n", $tester->getDisplay());
    }

    public function testASingleProjectIsFoundByItsId(): void
    {
        self::assertSame(0, $this->createTester()->execute(['project' => '3']));
        self::assertSame('Y-1,Y-1-SUB', $this->projects[2]->getSubtickets());
        self::assertNull($this->projects[0]->getSubtickets());
    }

    public function testASingleProjectIsFoundByItsNameAlsoWhenItIsInactiveOrANumber(): void
    {
        $this->projects[2]->setActive(false);

        self::assertSame(0, $this->createTester()->execute(['project' => 'Gamma']));
        self::assertSame('Y-1,Y-1-SUB', $this->projects[2]->getSubtickets());

        self::assertSame(0, $this->createTester()->execute(['project' => '2024']));
        self::assertSame('N-1,N-1-SUB', $this->projects[4]->getSubtickets());
    }

    public function testANameOfSeveralProjectsListsThemAndSyncsNone(): void
    {
        $tester = $this->createTester();

        self::assertSame(1, $tester->execute(['project' => 'Alpha']));

        self::assertMatchesRegularExpression('/1 +Alpha +Acme/', $tester->getDisplay());
        self::assertMatchesRegularExpression('/4 +Alpha +Globex/', $tester->getDisplay());
        self::assertNull($this->projects[0]->getSubtickets());
    }

    public function testFailsWhenTheProjectIsNotFound(): void
    {
        foreach (['999', 'Unknown'] as $unknown) {
            $tester = $this->createTester();

            self::assertSame(1, $tester->execute(['project' => $unknown]));
            self::assertStringContainsString('Project does not exist', $tester->getDisplay());
        }
    }

    private function createTester(bool $open = true, bool $starts = true): CommandTester
    {
        $repository = self::createStub(ProjectRepository::class);
        $repository->method('clearSubticketsWithoutMainTicket')->willReturnCallback(static fn (): int => $starts ? 0 : throw new RuntimeException('Deadlock found'));
        $repository->method('findForSubticketSync')->willReturnCallback(
            fn (): array => array_values(array_filter($this->projects, static fn (Project $project): bool => $project->getActive())),
        );
        $repository->method('findOneById')->willReturnCallback(
            fn (int $id): ?Project => array_find($this->projects, static fn (Project $project): bool => $project->getId() === $id),
        );
        $repository->method('findBy')->willReturnCallback(
            fn (array $criteria): array => array_values(array_filter($this->projects, static fn (Project $project): bool => $project->getName() === $criteria['name'])),
        );

        $entityManager = self::createStub(EntityManagerInterface::class);
        $entityManager->method('isOpen')->willReturn($open);
        $registry = self::createStub(ManagerRegistry::class);
        $registry->method('getRepository')->willReturn($repository);
        $registry->method('getManager')->willReturn($entityManager);

        $api = self::createStub(JiraOAuthApiService::class);
        $api->method('boundRequests')->willReturnSelf();
        $api->method('getSubtickets')->willReturnCallback(static fn (string $mainTicket): array => 'REFUSED-1' === $mainTicket
            ? throw new JiraApiUnauthorizedException('401 - Unauthorized. Please authorize: ' . self::AUTHORIZE_URL, 401, self::AUTHORIZE_URL) : [$mainTicket . '-SUB']);
        $factory = self::createStub(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturn($api);

        $urlGenerator = self::createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('/jira/connect/3');

        return new CommandTester(new TtSyncSubticketsCommand(
            new SubticketSyncService($registry, $factory, new FrozenClock('2024-01-15 12:00:00'), $urlGenerator, new JiraRequestDeadline(new FrozenClock('2024-01-15 12:00:00'))),
            $repository,
        ));
    }

    private function createProject(int $id, string $name, string $customer, string $jiraTicket): Project
    {
        $lead = self::createStub(User::class);
        $lead->method('getUsername')->willReturn('pat.lead');
        $lead->method('getTicketSystemAccessToken')->willReturn('token');

        return new Project()->setId($id)->setName($name)->setCustomer(new Customer()->setName($customer))->setActive(true)
            ->setTicketSystem(new TicketSystem()->setName('Jira')->setType(TicketSystemType::JIRA))
            ->setProjectLead($lead)->setJiraTicket($jiraTicket);
    }
}
