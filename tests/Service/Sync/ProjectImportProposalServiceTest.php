<?php

/*
 * Copyright (c) 2026 Lufox DTT GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Sync;

use App\Dto\Sync\ProjectImportProposal;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Exception\Integration\Jira\JiraApiException;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Security\TokenEncryptionService;
use App\Service\Sync\ProjectImportProposalService;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\RouterInterface;
use Tests\Traits\TokenEncryptionTestTrait;

use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * Unit tests for the ADR-026 P1a derivation service, driven by the four
 * live-verified Jira Server cases (OPSMON/OPSCERT=tempo, JOBS=category,
 * WEBFE=ambiguous) plus a tempo-default and a not-a-project case.
 *
 * @internal
 */
#[CoversClass(ProjectImportProposalService::class)]
#[CoversClass(ProjectImportProposal::class)]
final class ProjectImportProposalServiceTest extends TestCase
{
    use TokenEncryptionTestTrait;

    /**
     * @param array<string, array{id: int, name: string, categoryName: string|null}|null> $projectInfo key => getProjectInfo result
     * @param array<string, mixed>                                                        $tenant      absolute path => decoded body
     */
    private function service(array $projectInfo, array $tenant): ProjectImportProposalService
    {
        $api = $this->cannedApi($projectInfo, $tenant);

        $factory = self::createStub(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturn($api);

        return new ProjectImportProposalService($factory);
    }

    /**
     * @param array<string, array{id: int, name: string, categoryName: string|null}|null> $projectInfo
     * @param array<string, mixed>                                                        $tenant
     */
    private function cannedApi(array $projectInfo, array $tenant): JiraOAuthApiService
    {
        $user = self::createStub(User::class);
        $ticketSystem = self::createStub(TicketSystem::class);
        $managerRegistry = self::createStub(ManagerRegistry::class);
        $router = self::createStub(RouterInterface::class);
        $tokenEncryptionService = $this->createTokenEncryptionService();

        return new class($user, $ticketSystem, $managerRegistry, $router, $tokenEncryptionService, $projectInfo, $tenant) extends JiraOAuthApiService {
            /**
             * @param array<string, array{id: int, name: string, categoryName: string|null}|null> $projectInfo
             * @param array<string, mixed>                                                        $tenant
             */
            public function __construct(
                User $user,
                TicketSystem $ticketSystem,
                ManagerRegistry $managerRegistry,
                RouterInterface $router,
                TokenEncryptionService $tokenEncryptionService,
                private readonly array $projectInfo,
                private readonly array $tenant,
            ) {
                parent::__construct($user, $ticketSystem, $managerRegistry, $router, $tokenEncryptionService);
            }

            public function getProjectInfo(string $key): ?array
            {
                return $this->projectInfo[$key] ?? null;
            }

            public function getFromTenant(string $absolutePath): mixed
            {
                return $this->tenant[$absolutePath] ?? [];
            }
        };
    }

    private static function decode(string $json): mixed
    {
        return json_decode($json, false, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<ProjectImportProposal>
     */
    private function propose(ProjectImportProposalService $service, string ...$keys): array
    {
        return $service->proposeForKeys(array_values($keys), self::createStub(TicketSystem::class), self::createStub(User::class));
    }

    public function testSingleTempoCustomerResolvesToTempo(): void
    {
        // OPSMON(id 30100): 1 account -> customer Example Corp[EX]
        $service = $this->service(
            ['OPSMON' => ['id' => 30100, 'name' => 'Uptime Service', 'categoryName' => 'EX: IT Services']],
            [
                '/rest/tempo-accounts/1/account/project/30100' => self::decode(
                    '[{"id":100,"key":"EXIT","name":"EX IT","status":"OPEN",'
                    . '"customer":{"id":9,"key":"EX","name":"Example Corp"}}]',
                ),
            ],
        );

        $proposal = $this->propose($service, 'OPSMON')[0];

        self::assertSame(ProjectImportProposal::SOURCE_TEMPO, $proposal->derivationSource);
        self::assertSame('Example Corp', $proposal->derivedCustomerName);
        self::assertSame('EX', $proposal->derivedCustomerKey);
        self::assertSame(30100, $proposal->projectId);
        self::assertSame('Uptime Service', $proposal->projectName);
        self::assertSame('OPSMON', $proposal->jiraIdPrefix);
        self::assertSame([], $proposal->candidateCustomers);
    }

    public function testSecondSingleCustomerProjectAlsoResolvesToTempo(): void
    {
        // OPSCERT(id 30200): 1 account -> Example Corp[EX]
        $service = $this->service(
            ['OPSCERT' => ['id' => 30200, 'name' => 'Certificate Service', 'categoryName' => 'EX: IT Services']],
            [
                '/rest/tempo-accounts/1/account/project/30200' => self::decode(
                    '[{"id":100,"key":"EXIT","name":"EX IT","customer":{"id":9,"key":"EX","name":"Example Corp"}}]',
                ),
            ],
        );

        $proposal = $this->propose($service, 'OPSCERT')[0];

        self::assertSame(ProjectImportProposal::SOURCE_TEMPO, $proposal->derivationSource);
        self::assertSame('EX', $proposal->derivedCustomerKey);
    }

    public function testNoAccountsFallsBackToCategory(): void
    {
        // JOBS(id 30300): 0 accounts, projectCategory "EX: IT"
        $service = $this->service(
            ['JOBS' => ['id' => 30300, 'name' => 'Batch Jobs', 'categoryName' => 'EX: IT']],
            ['/rest/tempo-accounts/1/account/project/30300' => self::decode('[]')],
        );

        $proposal = $this->propose($service, 'JOBS')[0];

        self::assertSame(ProjectImportProposal::SOURCE_CATEGORY, $proposal->derivationSource);
        self::assertSame('EX: IT', $proposal->derivedCustomerName);
        self::assertNull($proposal->derivedCustomerKey);
    }

    public function testSeveralCustomersWithNoDefaultParksAsAmbiguous(): void
    {
        // WEBFE(id 30400): 4 accounts across 2 customers, no default link
        $service = $this->service(
            ['WEBFE' => ['id' => 30400, 'name' => 'Frontend', 'categoryName' => 'EX: IT']],
            [
                '/rest/tempo-accounts/1/account/project/30400' => self::decode(
                    '[{"id":100,"key":"A","name":"A","customer":{"id":9,"key":"EX","name":"Example Corp"}},'
                    . '{"id":101,"key":"B","name":"B","customer":{"id":9,"key":"EX","name":"Example Corp"}},'
                    . '{"id":102,"key":"C","name":"C","customer":{"id":12,"key":"EXSO","name":"Example Solutions"}},'
                    . '{"id":103,"key":"D","name":"D","customer":{"id":12,"key":"EXSO","name":"Example Solutions"}}]',
                ),
                '/rest/tempo-accounts/1/link/project/30400' => self::decode(
                    '[{"id":1,"accountId":100,"defaultAccount":false},'
                    . '{"id":2,"accountId":102,"defaultAccount":false}]',
                ),
            ],
        );

        $proposal = $this->propose($service, 'WEBFE')[0];

        self::assertSame(ProjectImportProposal::SOURCE_AMBIGUOUS, $proposal->derivationSource);
        self::assertNull($proposal->derivedCustomerName);
        self::assertNull($proposal->derivedCustomerKey);
        self::assertSame(['Example Corp [EX]', 'Example Solutions [EXSO]'], $proposal->candidateCustomers);
    }

    public function testSeveralCustomersWithSingleDefaultResolvesToTempoDefault(): void
    {
        $service = $this->service(
            ['WEBFE' => ['id' => 30400, 'name' => 'Frontend', 'categoryName' => 'EX: IT']],
            [
                '/rest/tempo-accounts/1/account/project/30400' => self::decode(
                    '[{"id":100,"key":"A","name":"A","customer":{"id":9,"key":"EX","name":"Example Corp"}},'
                    . '{"id":102,"key":"C","name":"C","customer":{"id":12,"key":"EXSO","name":"Example Solutions"}}]',
                ),
                '/rest/tempo-accounts/1/link/project/30400' => self::decode(
                    '[{"id":1,"accountId":100,"defaultAccount":false},'
                    . '{"id":2,"accountId":102,"defaultAccount":true}]',
                ),
            ],
        );

        $proposal = $this->propose($service, 'WEBFE')[0];

        self::assertSame(ProjectImportProposal::SOURCE_TEMPO_DEFAULT, $proposal->derivationSource);
        self::assertSame('Example Solutions', $proposal->derivedCustomerName);
        self::assertSame('EXSO', $proposal->derivedCustomerKey);
    }

    public function testUnknownKeyIsNotAProject(): void
    {
        $service = $this->service(['KNOWN' => ['id' => 1, 'name' => 'x', 'categoryName' => null]], []);

        $proposal = $this->propose($service, 'NOPE')[0];

        self::assertSame(ProjectImportProposal::SOURCE_NOT_A_PROJECT, $proposal->derivationSource);
        self::assertNull($proposal->projectId);
        self::assertSame('NOPE', $proposal->jiraKey);
        self::assertSame('NOPE', $proposal->jiraIdPrefix);
    }

    public function testNoCustomerAndNoCategoryIsNone(): void
    {
        $service = $this->service(
            ['BARE' => ['id' => 5, 'name' => 'Bare', 'categoryName' => null]],
            ['/rest/tempo-accounts/1/account/project/5' => self::decode('[]')],
        );

        $proposal = $this->propose($service, 'BARE')[0];

        self::assertSame(ProjectImportProposal::SOURCE_NONE, $proposal->derivationSource);
        self::assertNull($proposal->derivedCustomerName);
    }

    public function testJiraFailureOnOneKeyYieldsErrorRowAndDoesNotAbortBatch(): void
    {
        // GOOD resolves cleanly; BAD throws inside getProjectInfo. The batch must
        // still return both rows, with BAD flagged as an error (P1 review note).
        $api = $this->throwingApi(
            throwKey: 'BAD',
            goodKey: 'GOOD',
            goodInfo: ['id' => 42, 'name' => 'Good', 'categoryName' => null],
            tenant: [
                '/rest/tempo-accounts/1/account/project/42' => self::decode(
                    '[{"id":100,"key":"EXIT","name":"EX IT","customer":{"id":9,"key":"EX","name":"Example Corp"}}]',
                ),
            ],
        );

        $factory = self::createStub(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturn($api);
        $service = new ProjectImportProposalService($factory);

        $proposals = $this->propose($service, 'GOOD', 'BAD');

        self::assertCount(2, $proposals);
        self::assertSame(ProjectImportProposal::SOURCE_TEMPO, $proposals[0]->derivationSource);
        self::assertSame('BAD', $proposals[1]->jiraKey);
        self::assertSame(ProjectImportProposal::SOURCE_ERROR, $proposals[1]->derivationSource);
        self::assertNull($proposals[1]->derivedCustomerName);
        self::assertNull($proposals[1]->projectId);
    }

    public function testTempoForbiddenDegradesToCategoryNotError(): void
    {
        // A Tempo 403 (token lacks Tempo visibility) must fall back to the Jira
        // category, not surface as an error (ADR-026 §3, verification §1).
        $api = $this->forbiddenTempoApi(
            key: 'GX',
            info: ['id' => 700, 'name' => 'Globex', 'categoryName' => 'EX: IT'],
            forbiddenPath: '/rest/tempo-accounts/1/account/project/700',
        );

        $factory = self::createStub(JiraOAuthApiFactory::class);
        $factory->method('create')->willReturn($api);
        $service = new ProjectImportProposalService($factory);

        $proposal = $this->propose($service, 'GX')[0];

        self::assertSame(ProjectImportProposal::SOURCE_CATEGORY, $proposal->derivationSource);
        self::assertSame('EX: IT', $proposal->derivedCustomerName);
    }

    /**
     * An api that throws a JiraApiException from getProjectInfo for $throwKey and
     * behaves normally for $goodKey.
     *
     * @param array{id: int, name: string, categoryName: string|null} $goodInfo
     * @param array<string, mixed>                                    $tenant
     */
    private function throwingApi(string $throwKey, string $goodKey, array $goodInfo, array $tenant): JiraOAuthApiService
    {
        $user = self::createStub(User::class);
        $ticketSystem = self::createStub(TicketSystem::class);
        $managerRegistry = self::createStub(ManagerRegistry::class);
        $router = self::createStub(RouterInterface::class);
        $tokenEncryptionService = $this->createTokenEncryptionService();

        return new class($user, $ticketSystem, $managerRegistry, $router, $tokenEncryptionService, $throwKey, $goodKey, $goodInfo, $tenant) extends JiraOAuthApiService {
            /**
             * @param array{id: int, name: string, categoryName: string|null} $goodInfo
             * @param array<string, mixed>                                    $tenant
             */
            public function __construct(
                User $user,
                TicketSystem $ticketSystem,
                ManagerRegistry $managerRegistry,
                RouterInterface $router,
                TokenEncryptionService $tokenEncryptionService,
                private readonly string $throwKey,
                private readonly string $goodKey,
                private readonly array $goodInfo,
                private readonly array $tenant,
            ) {
                parent::__construct($user, $ticketSystem, $managerRegistry, $router, $tokenEncryptionService);
            }

            public function getProjectInfo(string $key): ?array
            {
                if ($key === $this->throwKey) {
                    throw new JiraApiException('boom', 500);
                }

                return $key === $this->goodKey ? $this->goodInfo : null;
            }

            public function getFromTenant(string $absolutePath): mixed
            {
                return $this->tenant[$absolutePath] ?? [];
            }
        };
    }

    /**
     * An api that resolves $key's project info but answers the Tempo accounts
     * path with a 403 JiraApiException.
     *
     * @param array{id: int, name: string, categoryName: string|null} $info
     */
    private function forbiddenTempoApi(string $key, array $info, string $forbiddenPath): JiraOAuthApiService
    {
        $user = self::createStub(User::class);
        $ticketSystem = self::createStub(TicketSystem::class);
        $managerRegistry = self::createStub(ManagerRegistry::class);
        $router = self::createStub(RouterInterface::class);
        $tokenEncryptionService = $this->createTokenEncryptionService();

        return new class($user, $ticketSystem, $managerRegistry, $router, $tokenEncryptionService, $key, $info, $forbiddenPath) extends JiraOAuthApiService {
            /**
             * @param array{id: int, name: string, categoryName: string|null} $info
             */
            public function __construct(
                User $user,
                TicketSystem $ticketSystem,
                ManagerRegistry $managerRegistry,
                RouterInterface $router,
                TokenEncryptionService $tokenEncryptionService,
                private readonly string $key,
                private readonly array $info,
                private readonly string $forbiddenPath,
            ) {
                parent::__construct($user, $ticketSystem, $managerRegistry, $router, $tokenEncryptionService);
            }

            public function getProjectInfo(string $key): ?array
            {
                return $key === $this->key ? $this->info : null;
            }

            public function getFromTenant(string $absolutePath): mixed
            {
                if ($absolutePath === $this->forbiddenPath) {
                    throw new JiraApiException('forbidden', 403);
                }

                return [];
            }
        };
    }
}
