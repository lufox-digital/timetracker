<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Integration\Jira;

use App\Entity\TicketSystem;
use App\Entity\User;
use App\Enum\DeploymentType;
use App\Service\FrozenClock;
use App\Service\Integration\Jira\JiraCloudApiService;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Integration\Jira\JiraRequestDeadline;
use App\Service\Sync\WorklogCreateAttempts;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Routing\RouterInterface;
use Tests\Traits\TokenEncryptionTestTrait;

/**
 * Unit tests for JiraOAuthApiFactory.
 *
 * @internal
 */
#[CoversClass(JiraOAuthApiFactory::class)]
final class JiraOAuthApiFactoryTest extends TestCase
{
    use TokenEncryptionTestTrait;

    public function testSetDependenciesStoresDependencies(): void
    {
        $factory = new JiraOAuthApiFactory();
        $managerRegistry = self::createStub(ManagerRegistry::class);
        $router = self::createStub(RouterInterface::class);
        $tokenEncryptionService = $this->createTokenEncryptionService();
        $clock = new FrozenClock('2026-07-02 12:00:00');

        $factory->setDependencies($managerRegistry, $router, $tokenEncryptionService, $clock);

        self::assertSame($managerRegistry, $factory->managerRegistry);
        self::assertSame($router, $factory->router);
        self::assertSame($tokenEncryptionService, $factory->tokenEncryptionService);
        self::assertSame($clock, $factory->clock);
    }

    public function testCreateReturnsServerServiceForServerDeployment(): void
    {
        $factory = $this->createFactory();

        $user = self::createStub(User::class);
        $ticketSystem = self::createStub(TicketSystem::class);
        $ticketSystem->method('getUrl')->willReturn('https://jira.example.com');
        $ticketSystem->method('getDeploymentType')->willReturn(DeploymentType::SERVER);

        $service = $factory->create($user, $ticketSystem);

        self::assertNotInstanceOf(JiraCloudApiService::class, $service);
    }

    public function testCreateReturnsCloudServiceForCloudDeployment(): void
    {
        $factory = $this->createFactory();

        $user = self::createStub(User::class);
        $ticketSystem = self::createStub(TicketSystem::class);
        $ticketSystem->method('getUrl')->willReturn('https://example.atlassian.net');
        $ticketSystem->method('getDeploymentType')->willReturn(DeploymentType::CLOUD);

        $service = $factory->create($user, $ticketSystem);

        self::assertInstanceOf(JiraCloudApiService::class, $service);
    }

    /**
     * #1110: every API the factory builds writes its worklog creates to the outbox.
     *
     * @return iterable<string, array{DeploymentType}>
     */
    public static function deploymentTypeProvider(): iterable
    {
        yield 'server' => [DeploymentType::SERVER];
        yield 'cloud' => [DeploymentType::CLOUD];
    }

    #[DataProvider('deploymentTypeProvider')]
    public function testEveryApiCreatedWritesItsCreatesToTheOutbox(DeploymentType $deploymentType): void
    {
        $factory = $this->createFactory();
        $attempts = self::createStub(WorklogCreateAttempts::class);
        $factory->setWorklogCreateAttempts($attempts);
        $ticketSystem = self::createStub(TicketSystem::class);
        $ticketSystem->method('getUrl')->willReturn('https://jira.example.com');
        $ticketSystem->method('getDeploymentType')->willReturn($deploymentType);

        $service = $factory->create(self::createStub(User::class), $ticketSystem);

        self::assertSame($attempts, new ReflectionProperty(JiraOAuthApiService::class, 'worklogCreateAttempts')->getValue($service));
    }

    /** #1251: the clients of one save share its time. */
    #[DataProvider('deploymentTypeProvider')]
    public function testEveryApiCreatedSharesTheTimeOfASave(DeploymentType $deploymentType): void
    {
        $factory = $this->createFactory();
        $deadline = new JiraRequestDeadline(new FrozenClock('2026-07-02 12:00:00'));
        $factory->setJiraRequestDeadline($deadline);
        $ticketSystem = self::createStub(TicketSystem::class);
        $ticketSystem->method('getUrl')->willReturn('https://jira.example.com');
        $ticketSystem->method('getDeploymentType')->willReturn($deploymentType);

        $service = $factory->create(self::createStub(User::class), $ticketSystem);

        self::assertSame($deadline, new ReflectionProperty(JiraOAuthApiService::class, 'jiraRequestDeadline')->getValue($service));
    }

    private function createFactory(): JiraOAuthApiFactory
    {
        $factory = new JiraOAuthApiFactory();
        $factory->setDependencies(
            self::createStub(ManagerRegistry::class),
            self::createStub(RouterInterface::class),
            $this->createTokenEncryptionService(),
            new FrozenClock('2026-07-02 12:00:00'),
        );

        return $factory;
    }
}
