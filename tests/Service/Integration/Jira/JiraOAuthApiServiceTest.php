<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Service\Integration\Jira;

use App\Dto\Jira\JiraWorkLog;
use App\Entity\Activity;
use App\Entity\Entry;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Entity\UserTicketsystem;
use App\Enum\DeploymentType;
use App\Exception\Integration\Jira\JiraApiException;
use App\Exception\Integration\Jira\JiraApiInvalidResourceException;
use App\Exception\Integration\Jira\JiraTicketNotFoundException;
use App\Repository\EntryRepository;
use App\Repository\UserTicketsystemRepository;
use App\Service\Integration\Jira\JiraOAuthApiService;
use App\Service\Integration\Jira\JiraRequestDeadline;
use App\Service\Security\TokenEncryptionService;
use App\Service\Sync\WorklogCreateAttempts;
use ArrayObject;
use Closure;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use JsonException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use ReflectionClass;
use Symfony\Component\Routing\RouterInterface;
use Tests\Service\TestClock;
use Tests\Traits\TokenEncryptionTestTrait;
use Throwable;

use function assert;
use function is_string;
use function json_encode;

/**
 * Unit tests for JiraOAuthApiService.
 *
 * @internal
 */
#[CoversClass(JiraOAuthApiService::class)]
#[AllowMockObjectsWithoutExpectations]
final class JiraOAuthApiServiceTest extends TestCase
{
    use TokenEncryptionTestTrait;

    private User&Stub $user;
    private TicketSystem&Stub $ticketSystem;
    private ManagerRegistry&Stub $managerRegistry;
    private RouterInterface&Stub $router;
    private EntityManagerInterface&Stub $entityManager;
    private TokenEncryptionService $tokenEncryptionService;

    protected function setUp(): void
    {
        $this->user = self::createStub(User::class);
        $this->ticketSystem = self::createStub(TicketSystem::class);
        $this->managerRegistry = self::createStub(ManagerRegistry::class);
        $this->router = self::createStub(RouterInterface::class);
        $this->entityManager = self::createStub(EntityManagerInterface::class);

        $this->tokenEncryptionService = $this->createTokenEncryptionService();

        $this->ticketSystem->method('getUrl')->willReturn('https://jira.example.com');
        $this->ticketSystem->method('getId')->willReturn(1);
        $this->ticketSystem->method('getName')->willReturn('Test Jira');

        $this->router->method('generate')
            ->willReturn('https://app.example.com/jira/callback');
    }

    // ==================== URL building tests ====================

    public function testGetJiraBaseUrlTrimsTrailingSlash(): void
    {
        $this->ticketSystem = self::createStub(TicketSystem::class);
        $this->ticketSystem->method('getUrl')->willReturn('https://jira.example.com/');
        $this->ticketSystem->method('getId')->willReturn(1);

        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('getJiraBaseUrl');

        self::assertSame('https://jira.example.com', $method->invoke($service));
    }

    public function testGetJiraApiUrlConcatenatesCorrectly(): void
    {
        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('getJiraApiUrl');

        self::assertSame('https://jira.example.com/rest/api/latest/', $method->invoke($service));
    }

    public function testGetOAuthRequestUrlBuildsCorrectly(): void
    {
        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('getOAuthRequestUrl');

        self::assertSame('https://jira.example.com/plugins/servlet/oauth/request-token', $method->invoke($service));
    }

    public function testGetOAuthAccessUrlBuildsCorrectly(): void
    {
        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('getOAuthAccessUrl');

        self::assertSame('https://jira.example.com/plugins/servlet/oauth/access-token', $method->invoke($service));
    }

    public function testGetOAuthCallbackUrlIncludesTicketSystemId(): void
    {
        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('getOAuthCallbackUrl');

        self::assertSame('https://app.example.com/jira/callback?tsid=1', $method->invoke($service));
    }

    public function testGetOAuthAuthUrlIncludesToken(): void
    {
        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('getOAuthAuthUrl');

        $result = $method->invoke($service, 'test_token_123');

        self::assertSame('https://jira.example.com/plugins/servlet/oauth/authorize?oauth_token=test_token_123', $result);
    }

    // ==================== Token handling tests ====================

    public function testGetTokenSecretReturnsEmptyStringWhenNull(): void
    {
        $this->user->method('getTicketSystemAccessTokenSecret')->willReturn(null);

        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('getTokenSecret');

        self::assertSame('', $method->invoke($service));
    }

    public function testGetTokenSecretReturnsValue(): void
    {
        $this->user->method('getTicketSystemAccessTokenSecret')->willReturn('my_secret');

        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('getTokenSecret');

        self::assertSame('my_secret', $method->invoke($service));
    }

    public function testGetTokenReturnsEmptyStringWhenNull(): void
    {
        $this->user->method('getTicketSystemAccessToken')->willReturn(null);

        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('getToken');

        self::assertSame('', $method->invoke($service));
    }

    public function testGetTokenReturnsValue(): void
    {
        $this->user->method('getTicketSystemAccessToken')->willReturn('my_token');

        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('getToken');

        self::assertSame('my_token', $method->invoke($service));
    }

    public function testGetTokenSecretDecryptsEncryptedStoredValue(): void
    {
        $this->user->method('getTicketSystemAccessTokenSecret')
            ->willReturn($this->tokenEncryptionService->encryptToken('my_secret'));

        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('getTokenSecret');

        self::assertSame('my_secret', $method->invoke($service));
    }

    public function testGetTokenDecryptsEncryptedStoredValue(): void
    {
        $this->user->method('getTicketSystemAccessToken')
            ->willReturn($this->tokenEncryptionService->encryptToken('my_token'));

        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('getToken');

        self::assertSame('my_token', $method->invoke($service));
    }

    public function testStoreTokenEncryptsBeforePersistingAndReturnsPlaintext(): void
    {
        $capturedSecret = null;
        $capturedToken = null;
        $userTicketSystem = $this->createMock(UserTicketsystem::class);
        $userTicketSystem->method('setUser')->willReturnSelf();
        $userTicketSystem->method('setTicketSystem')->willReturnSelf();
        $userTicketSystem->method('setTokenSecret')
            ->willReturnCallback(static function (string $value) use (&$capturedSecret, $userTicketSystem): UserTicketsystem {
                $capturedSecret = $value;

                return $userTicketSystem;
            });
        $userTicketSystem->method('setAccessToken')
            ->willReturnCallback(static function (string $value) use (&$capturedToken, $userTicketSystem): UserTicketsystem {
                $capturedToken = $value;

                return $userTicketSystem;
            });
        $userTicketSystem->method('setAvoidConnection')->willReturnSelf();

        $repository = self::createStub(EntityRepository::class);
        $repository->method('findOneBy')->willReturn($userTicketSystem);
        $this->managerRegistry->method('getRepository')->willReturn($repository);
        $this->managerRegistry->method('getManager')->willReturn($this->entityManager);

        $service = $this->createService();
        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('storeToken');

        /** @var array{oauth_token_secret: string, oauth_token: string} $result */
        $result = $method->invoke($service, 'plain_secret', 'plain_token', false);

        // Persisted values are encrypted (not the plaintext) and decrypt back to the input.
        self::assertIsString($capturedSecret);
        self::assertNotSame('plain_secret', $capturedSecret);
        self::assertSame('plain_secret', $this->tokenEncryptionService->decryptToken($capturedSecret));
        self::assertIsString($capturedToken);
        self::assertNotSame('plain_token', $capturedToken);
        self::assertSame('plain_token', $this->tokenEncryptionService->decryptToken($capturedToken));

        // The return value stays plaintext for an immediate post-store request.
        self::assertSame('plain_secret', $result['oauth_token_secret']);
        self::assertSame('plain_token', $result['oauth_token']);
    }

    // ==================== OAuth consumer tests ====================

    public function testGetOAuthConsumerKeyReturnsEmptyWhenNull(): void
    {
        $this->ticketSystem->method('getOauthConsumerKey')->willReturn(null);

        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('getOAuthConsumerKey');

        self::assertSame('', $method->invoke($service));
    }

    public function testGetOAuthConsumerKeyReturnsValue(): void
    {
        $this->ticketSystem->method('getOauthConsumerKey')->willReturn('consumer_key');

        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('getOAuthConsumerKey');

        self::assertSame('consumer_key', $method->invoke($service));
    }

    public function testGetOAuthConsumerSecretReturnsEmptyWhenNull(): void
    {
        $this->ticketSystem->method('getOauthConsumerSecret')->willReturn(null);

        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('getOAuthConsumerSecret');

        self::assertSame('', $method->invoke($service));
    }

    // ==================== Worklog comment formatting tests ====================

    public function testGetTicketSystemWorkLogCommentWithActivity(): void
    {
        $activity = self::createStub(Activity::class);
        $activity->method('getName')->willReturn('Development');

        $entry = self::createStub(Entry::class);
        $entry->method('getId')->willReturn(123);
        $entry->method('getActivity')->willReturn($activity);
        $entry->method('getDescription')->willReturn('Fixed bug in login');

        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('getTicketSystemWorkLogComment');

        $result = $method->invoke($service, $entry);

        self::assertSame('#123: Development: Fixed bug in login', $result);
    }

    public function testGetTicketSystemWorkLogCommentWithoutActivity(): void
    {
        $entry = self::createStub(Entry::class);
        $entry->method('getId')->willReturn(456);
        $entry->method('getActivity')->willReturn(null);
        $entry->method('getDescription')->willReturn('Some work done');

        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('getTicketSystemWorkLogComment');

        $result = $method->invoke($service, $entry);

        self::assertSame('#456: no activity specified: Some work done', $result);
    }

    public function testGetTicketSystemWorkLogCommentWithEmptyDescription(): void
    {
        $activity = self::createStub(Activity::class);
        $activity->method('getName')->willReturn('Meeting');

        $entry = self::createStub(Entry::class);
        $entry->method('getId')->willReturn(789);
        $entry->method('getActivity')->willReturn($activity);
        $entry->method('getDescription')->willReturn('');

        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('getTicketSystemWorkLogComment');

        $result = $method->invoke($service, $entry);

        self::assertSame('#789: Meeting: no description given', $result);
    }

    public function testGetTicketSystemWorkLogCommentWithZeroDescription(): void
    {
        $entry = self::createStub(Entry::class);
        $entry->method('getId')->willReturn(1);
        $entry->method('getActivity')->willReturn(null);
        $entry->method('getDescription')->willReturn('0');

        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('getTicketSystemWorkLogComment');

        $result = $method->invoke($service, $entry);

        self::assertSame('#1: no activity specified: no description given', $result);
    }

    // ==================== Worklog date formatting tests ====================

    public function testGetTicketSystemWorkLogStartDateFormatsCorrectly(): void
    {
        $day = new DateTime('2025-01-15');
        $start = new DateTime('2025-01-15 09:30:00');

        $entry = self::createStub(Entry::class);
        $entry->method('getDay')->willReturn($day);
        $entry->method('getStart')->willReturn($start);

        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('getTicketSystemWorkLogStartDate');

        $result = $method->invoke($service, $entry);
        assert(is_string($result));

        // Should be in format: 2025-01-15T09:30:00.000+0100 (timezone varies)
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T09:30:00\.000[+-]\d{4}$/', $result);
    }

    // ==================== User ticket system check tests ====================

    public function testCheckUserTicketSystemReturnsFalseWhenBookTimeDisabled(): void
    {
        $this->ticketSystem->method('getBookTime')->willReturn(false);

        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('checkUserTicketSystem');

        self::assertFalse($method->invoke($service));
    }

    public function testCheckUserTicketSystemReturnsTrueWhenNoUserTicketSystemExists(): void
    {
        $this->ticketSystem->method('getBookTime')->willReturn(true);

        $repository = self::createStub(EntityRepository::class);
        $repository->method('findOneBy')->willReturn(null);

        $this->managerRegistry->method('getRepository')
            ->willReturn($repository);

        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('checkUserTicketSystem');

        self::assertTrue($method->invoke($service));
    }

    public function testCheckUserTicketSystemReturnsFalseWhenAvoidConnectionSet(): void
    {
        $this->ticketSystem->method('getBookTime')->willReturn(true);

        $userTicketSystem = self::createStub(UserTicketsystem::class);
        $userTicketSystem->method('getAvoidConnection')->willReturn(true);

        $repository = self::createStub(EntityRepository::class);
        $repository->method('findOneBy')->willReturn($userTicketSystem);

        $this->managerRegistry->method('getRepository')
            ->willReturn($repository);

        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('checkUserTicketSystem');

        self::assertFalse($method->invoke($service));
    }

    public function testCheckUserTicketSystemReturnsTrueWhenAvoidConnectionNotSet(): void
    {
        $this->ticketSystem->method('getBookTime')->willReturn(true);

        $userTicketSystem = self::createStub(UserTicketsystem::class);
        $userTicketSystem->method('getAvoidConnection')->willReturn(false);

        $repository = self::createStub(EntityRepository::class);
        $repository->method('findOneBy')->willReturn($userTicketSystem);

        $this->managerRegistry->method('getRepository')
            ->willReturn($repository);

        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('checkUserTicketSystem');

        self::assertTrue($method->invoke($service));
    }

    // ==================== Entry worklog methods with early returns ====================

    #[DoesNotPerformAssertions]
    public function testUpdateEntryJiraWorkLogReturnsEarlyForEmptyTicket(): void
    {
        $entry = self::createStub(Entry::class);
        $entry->method('getTicket')->willReturn('');

        $service = $this->createServiceWithMockedClient();
        $service->updateEntryJiraWorkLog($entry);
    }

    #[DoesNotPerformAssertions]
    public function testUpdateEntryJiraWorkLogReturnsEarlyForZeroTicket(): void
    {
        $entry = self::createStub(Entry::class);
        $entry->method('getTicket')->willReturn('0');

        $service = $this->createServiceWithMockedClient();
        $service->updateEntryJiraWorkLog($entry);
    }

    // An early return attempted no delete, so it must not claim the worklog is gone.

    public function testDeleteEntryJiraWorkLogReturnsEarlyForEmptyTicket(): void
    {
        $entry = self::createStub(Entry::class);
        $entry->method('getTicket')->willReturn('');

        $service = $this->createServiceWithMockedClient();
        self::assertFalse($service->deleteEntryJiraWorkLog($entry));
    }

    public function testDeleteEntryJiraWorkLogReturnsEarlyForNullWorklogId(): void
    {
        $entry = self::createStub(Entry::class);
        $entry->method('getTicket')->willReturn('TEST-123');
        $entry->method('getWorklogId')->willReturn(null);

        $service = $this->createServiceWithMockedClient();
        self::assertFalse($service->deleteEntryJiraWorkLog($entry));
    }

    public function testDeleteEntryJiraWorkLogReturnsEarlyForZeroWorklogId(): void
    {
        $entry = self::createStub(Entry::class);
        $entry->method('getTicket')->willReturn('TEST-123');
        $entry->method('getWorklogId')->willReturn(0);

        $service = $this->createServiceWithMockedClient();
        self::assertFalse($service->deleteEntryJiraWorkLog($entry));
    }

    public function testDeleteEntryJiraWorkLogUnlinksAndConfirmsADeletedWorklog(): void
    {
        // Jira answers a worklog DELETE with 204 and an empty body.
        $entry = $this->bookedEntryOnABookableSystem();
        $service = $this->createServiceWithMockedClientReturning(new Response(204, [], ''));

        self::assertTrue($service->deleteEntryJiraWorkLog($entry));
        self::assertNull($entry->getWorklogId());
    }

    public function testAnEmptyBodyOnAReadStillFails(): void
    {
        // Only a 204 may be empty. An empty 200 (a proxy or gateway page) read as "no data"
        // would let the worklog sync see no remote worklogs and delete local entries.
        $service = $this->createServiceWithMockedClientReturning(new Response(200, [], ''));
        $getResponse = new ReflectionClass($service)->getMethod('getResponse');

        $this->expectException(JsonException::class);

        $getResponse->invoke($service, 'GET', 'myself');
    }

    public function testDeleteEntryJiraWorkLogConfirmsAWorklogJiraNoLongerHasButKeepsTheId(): void
    {
        // A 404 on the ticket and no such worklog anywhere on this Jira (#941) means the
        // worklog is gone here. The id stays set: another ticket system the caller tries
        // next may still hold the worklog.
        $entry = $this->bookedEntryOnABookableSystem();
        $request = new Request('DELETE', 'https://jira.example.com');
        $client = self::createStub(Client::class);
        $client->method('request')->willReturnCallback(static function (string $method) use ($request): ResponseInterface {
            if ('DELETE' === $method) {
                throw new ClientException('Not found', $request, new Response(404));
            }

            return new Response(200, [], '[]');
        });
        $service = $this->createServiceWithClient($client);

        self::assertTrue($service->deleteEntryJiraWorkLog($entry));
        self::assertSame(77, $entry->getWorklogId());
    }

    private function bookedEntryOnABookableSystem(): Entry
    {
        $this->ticketSystem->method('getBookTime')->willReturn(true);
        $repository = self::createStub(EntityRepository::class);
        $repository->method('findOneBy')->willReturn(null);
        $this->managerRegistry->method('getRepository')->willReturn($repository);

        return new Entry()->setTicket('TEST-1')->setWorklogId(77);
    }

    // ==================== Pending entry push tests ====================

    public function testPushingOnePendingEntrySkipsAnEntryJiraCannotBookAndLeavesTheRestAlone(): void
    {
        // After an authorization the callback pushes one pending entry, oldest first. An
        // entry Jira cannot book (its ticket does not exist there) must not use up that
        // push, or it would block every reconnect for the 30 days of the sync window.
        $missing = $this->pendingEntry(1, 'GONE-1');
        $booked = $this->pendingEntry(2, 'TEST-2');
        $untouched = $this->pendingEntry(3, 'TEST-3');

        $entryRepository = self::createStub(EntryRepository::class);
        $entryRepository->method('findByUserAndTicketSystemToSync')->willReturn([$missing, $booked, $untouched]);
        $userTicketSystemRepository = self::createStub(EntityRepository::class);
        $userTicketSystemRepository->method('findOneBy')->willReturn(null);
        $this->managerRegistry->method('getRepository')->willReturnCallback(
            static fn (string $class): EntityRepository => Entry::class === $class ? $entryRepository : $userTicketSystemRepository,
        );
        $this->managerRegistry->method('getManager')->willReturn($this->entityManager);
        $this->ticketSystem->method('getBookTime')->willReturn(true);

        $requests = [];
        $client = self::createStub(Client::class);
        $client->method('request')->willReturnCallback(static function (string $method, string $url) use (&$requests): ResponseInterface {
            $requests[] = $method . ' ' . $url;
            if ('issue/GONE-1' === $url) {
                throw new ClientException('Not found', new Request($method, $url), new Response(404));
            }

            if ('POST' === $method) {
                return new Response(201, [], (string) json_encode((object) ['id' => '555']));
            }

            return new Response(200, [], (string) json_encode((object) ['key' => 'TEST']));
        });
        $service = $this->createServiceWithClient($client);

        $service->updateEntriesJiraWorkLogsLimited(10, 1);

        self::assertNull($missing->getWorklogId());
        self::assertFalse($missing->getSyncedToTicketsystem());
        self::assertSame(555, $booked->getWorklogId());
        self::assertTrue($booked->getSyncedToTicketsystem());
        self::assertNull($untouched->getWorklogId());
        self::assertFalse($untouched->getSyncedToTicketsystem());
        self::assertSame(['GET issue/GONE-1', 'GET issue/TEST-2', 'POST issue/TEST-2/worklog'], $requests);
    }

    /**
     * @return iterable<string, array{string, class-string<JiraApiException>, string}> the body of the 404,
     *                                                                                 what it means, and what the message holds
     */
    public static function issueNotFoundProvider(): iterable
    {
        yield 'Jira has no such ticket, or the user may not see it' => ['{"errorMessages":["Issue does not exist or you do not have permission to see it."],"errors":{}}', JiraTicketNotFoundException::class, 'TEST-404'];
        yield 'a web server without a Jira behind it' => ['<html><title>404 Not Found</title></html>', JiraApiInvalidResourceException::class, 'issue/TEST-404'];
        yield 'a gateway that answers JSON' => ['{"type":"about:blank","title":"Not Found","status":404}', JiraApiInvalidResourceException::class, 'issue/TEST-404'];
        yield 'an empty answer' => ['', JiraApiInvalidResourceException::class, 'issue/TEST-404'];
    }

    /**
     * #1251: a worklog for a ticket Jira does not have is refused by name, and only Jira's own answer
     * says so: a proxy or a wrong address answers 404 for every ticket.
     *
     * @param class-string<JiraApiException> $expected
     */
    #[DataProvider('issueNotFoundProvider')]
    public function testAWorklogForATicketThatIsNotFoundIsRefused(string $body, string $expected, string $named): void
    {
        $this->managerRegistry->method('getRepository')->willReturn(self::createStub(EntityRepository::class));
        $this->ticketSystem->method('getBookTime')->willReturn(true);
        $requests = [];
        $answer = new ClientException('Not found', new Request('GET', 'issue/TEST-404'), new Response(404, [], $body));
        $client = self::createStub(Client::class);
        $client->method('request')->willReturnCallback(static function (string $method, string $url) use (&$requests, $answer): never {
            $requests[] = $method . ' ' . $url;

            throw $answer;
        });
        $entry = $this->pendingEntry(1, 'TEST-404');

        try {
            $this->createServiceWithClient($client)->updateEntryJiraWorkLog($entry);
            self::fail('The worklog must be refused.');
        } catch (JiraApiException $jiraApiException) {
            self::assertSame($expected, $jiraApiException::class);
            self::assertSame(404, $jiraApiException->getCode());
            self::assertStringContainsString($named, $jiraApiException->getMessage());
            self::assertSame($answer, $jiraApiException->getPrevious(), 'a sync run reads the words of Jira from it');
        }

        self::assertSame(['GET issue/TEST-404'], $requests);
        self::assertNull($entry->getWorklogId());
    }

    /** The save of an entry waits for its requests, so each of them has a time limit, the lookup by id too. */
    public function testABoundedApiLimitsTheTimeOfEveryRequest(): void
    {
        /** @var ArrayObject<int, array{string, mixed, mixed}> $requests */
        $requests = new ArrayObject();
        $client = self::createStub(Client::class);
        $client->method('request')->willReturnCallback(static function (string $method, string $url, array $options) use ($requests): ResponseInterface {
            $requests[] = [$method . ' ' . $url, $options['connect_timeout'] ?? null, $options['timeout'] ?? null];

            return new Response(200, [], 'worklog/list' === $url ? '[]' : '{}');
        });
        $service = $this->createServiceWithClient($client);

        $service->findEntryWorklog(new Entry()->setTicket('TEST-1')->setWorklogId(77));
        $service->boundRequests();
        $service->findEntryWorklog(new Entry()->setTicket('TEST-1')->setWorklogId(77));
        $service->getIssueWorklog('TEST-1', 77);

        self::assertSame([
            ['POST worklog/list', null, null],
            ['POST worklog/list', JiraOAuthApiService::CONNECT_TIMEOUT, JiraOAuthApiService::REQUEST_TIMEOUT],
            ['GET issue/TEST-1/worklog/77', JiraOAuthApiService::CONNECT_TIMEOUT, JiraOAuthApiService::REQUEST_TIMEOUT],
        ], $requests->getArrayCopy());
    }

    /** While an entry is saved, all bounded requests share its time; one of another kind keeps no limit. */
    public function testDuringASaveABoundedRequestGetsTheTimeThatIsLeft(): void
    {
        /** @var ArrayObject<int, mixed> $timeouts */
        $timeouts = new ArrayObject();
        $client = self::createStub(Client::class);
        $client->method('request')->willReturnCallback(static function (string $method, string $url, array $options) use ($timeouts): ResponseInterface {
            $timeouts[] = $options['timeout'] ?? null;

            return new Response(200, [], 'worklog/list' === $url ? '[]' : '{}');
        });
        $clock = new TestClock();
        $deadline = new JiraRequestDeadline($clock);
        $deadline->start(20);
        $service = $this->createServiceWithClient($client);
        $service->setJiraRequestDeadline($deadline);

        $service->getIssueWorklog('TEST-1', 77);
        $service->boundRequests();
        $service->getIssueWorklog('TEST-1', 77);
        $clock->setTestNow($clock->now()->modify('+13 seconds'));
        $service->findEntryWorklog(new Entry()->setTicket('TEST-1')->setWorklogId(77));

        self::assertSame([null, 10, 7], $timeouts->getArrayCopy());
    }

    /** Building the client can refresh the token of a Jira Cloud; what that takes is not left for the request. */
    public function testTheTimeOfARequestCountsFromTheClient(): void
    {
        $timeouts = [];
        $client = self::createStub(Client::class);
        $client->method('request')->willReturnCallback(static function (string $method, string $url, array $options) use (&$timeouts): ResponseInterface {
            $timeouts[] = $options['timeout'] ?? null;

            return new Response(200, [], 'worklog/list' === $url ? '[]' : '{}');
        });
        $clock = new TestClock();
        $deadline = new JiraRequestDeadline($clock);
        $deadline->start(15);
        $service = new class($this->user, $this->ticketSystem, $this->managerRegistry, $this->router, $this->tokenEncryptionService, $client, $clock) extends JiraOAuthApiService {
            public function __construct(User $user, TicketSystem $ticketSystem, ManagerRegistry $managerRegistry, RouterInterface $router, TokenEncryptionService $tokenEncryptionService, private Client $mockClient, private TestClock $clock)
            {
                parent::__construct($user, $ticketSystem, $managerRegistry, $router, $tokenEncryptionService);
            }

            protected function getClient(string $tokenMode = 'user', ?string $oAuthToken = null): Client
            {
                $this->clock->setTestNow($this->clock->now()->modify('+6 seconds'));

                return $this->mockClient;
            }
        };
        $service->setJiraRequestDeadline($deadline);
        $service->boundRequests();

        $service->getIssueWorklog('TEST-1', 77);
        $service->findEntryWorklog(new Entry()->setTicket('TEST-1')->setWorklogId(77));

        self::assertSame([9, 3], $timeouts);
    }

    /** The caller can tell that nothing was sent. */
    public function testATicketSystemThatBooksNoTimeGivesNoAnswer(): void
    {
        self::assertNull($this->createServiceWithMockedClient()->updateEntryJiraWorkLog($this->pendingEntry(2, 'TEST-2')));
    }

    /** Without time left the create is not sent, so nothing is left to resolve in the outbox. */
    public function testACreateASaveHasNoTimeForOpensNoRowInTheOutbox(): void
    {
        $clock = new TestClock();
        $deadline = new JiraRequestDeadline($clock);
        $deadline->start(20);
        $clock->setTestNow($clock->now()->modify('+18 seconds'));
        $attempts = $this->createMock(WorklogCreateAttempts::class);
        $attempts->expects(self::never())->method('open');
        $log = [];

        try {
            $this->createThroughTheOutbox($this->pendingEntry(2, 'TEST-2'), $attempts, new Response(201, [], '{"id":"777"}'), $log, $deadline);
            self::fail('The create must not be sent.');
        } catch (JiraApiException $jiraApiException) {
            self::assertStringContainsString('the request was not sent', $jiraApiException->getMessage());
        }

        self::assertSame(['client', 'GET issue/TEST-2', 'client'], $log);
    }

    /**
     * #1110: a create goes to the outbox before it is sent and is marked answered with the
     * worklog Jira booked. The client is built first: a Jira Cloud token refresh is a request
     * of its own and must not run inside the create's lease.
     */
    public function testACreateIsOpenedInTheOutboxBeforeItIsSentAndAnsweredAfter(): void
    {
        $log = [];
        $attempts = $this->createMock(WorklogCreateAttempts::class);
        $attempts->expects(self::once())->method('open')
            ->with(self::isInstanceOf(Entry::class), 1, 'TEST-2', '10042', 7, null)
            ->willReturnCallback(static function () use (&$log): array {
                $log[] = 'open';

                return [5, 'lease'];
            });
        $attempts->expects(self::once())->method('answered')->with(5, 'lease', 777)
            ->willReturnCallback(static function () use (&$log): void {
                $log[] = 'answered';
            });
        $attempts->expects(self::never())->method('answerLost');
        $attempts->expects(self::never())->method('refused');
        $entry = $this->pendingEntry(2, 'TEST-2');

        $answer = $this->createThroughTheOutbox($entry, $attempts, new Response(201, [], (string) json_encode((object) ['id' => '777', 'updated' => 'U1'])), $log);

        self::assertSame(777, $entry->getWorklogId());
        self::assertSame([777, 'U1'], [$answer?->id, $answer?->updated], 'the caller gets what Jira answered');
        self::assertSame(['client', 'GET issue/TEST-2', 'client', 'open', 'client', 'POST issue/TEST-2/worklog', 'answered'], $log);
    }

    /**
     * Whether Jira booked the worklog is unknown after a timeout, a server error, a lost
     * connection or an answer without an id: the outbox row stays open for the reconciler. A
     * refusal (a 4xx other than 408) booked nothing and removes the row.
     *
     * @return iterable<string, array{ResponseInterface|Throwable, string}>
     */
    public static function createOutcomeProvider(): iterable
    {
        $request = new Request('POST', 'issue/TEST-2/worklog');
        yield 'connection lost' => [new ConnectException('reset', $request), 'answerLost'];
        yield 'server error' => [new ServerException('bad gateway', $request, new Response(502)), 'answerLost'];
        yield 'request timeout' => [new ClientException('timeout', $request, new Response(408)), 'answerLost'];
        yield 'answer that is no JSON' => [new Response(201, [], '<html>proxy</html>'), 'answerLost'];
        yield 'answer without an id' => [new Response(201, [], (string) json_encode((object) [])), 'answerLost'];
        yield 'refused' => [new ClientException('no', $request, new Response(400)), 'refused'];
    }

    #[DataProvider('createOutcomeProvider')]
    public function testACreateWhoseAnswerIsMissingStaysOpenAndARefusedOneIsClosed(ResponseInterface|Throwable $answer, string $outcome): void
    {
        $log = [];
        $attempts = $this->createMock(WorklogCreateAttempts::class);
        $attempts->expects(self::once())->method('open')->willReturn([5, 'lease']);
        $attempts->expects(self::never())->method('answered');
        foreach (['answerLost', 'refused'] as $method) {
            $attempts->expects($method === $outcome ? self::once() : self::never())->method($method)->with(5, 'lease');
        }

        try {
            $this->createThroughTheOutbox($this->pendingEntry(2, 'TEST-2'), $attempts, $answer, $log);
            self::fail('Expected the create to fail');
        } catch (JiraApiException|JsonException) {
            // Expected: the mocks above assert what the failed create did to the outbox row.
        }
    }

    /**
     * On Jira Cloud a worklog names its author by account id only, and connecting Jira stores
     * none. A token whose row holds no account id stores the author of the worklog its create
     * booked, so a later check under another token can tell that this user booked it.
     */
    public function testACloudTokenStoresItsAccountIdFromTheAnswerToItsCreate(): void
    {
        $ownRow = new UserTicketsystem();
        $userTicketSystemRepository = $this->createMock(UserTicketsystemRepository::class);
        $userTicketSystemRepository->method('findOneBy')->willReturnCallback(
            static fn (array $criteria): ?UserTicketsystem => isset($criteria['user']) ? $ownRow : null,
        );
        $userTicketSystemRepository->expects(self::once())->method('recordRemoteAccountId')->with($ownRow, 'acc-me');
        $entry = $this->pendingEntry(2, 'TEST-2');

        $requests = $this->createAnswering($entry, 'acc-me', $userTicketSystemRepository, DeploymentType::CLOUD);

        self::assertSame(['GET issue/TEST-2', 'POST issue/TEST-2/worklog'], $requests);
        self::assertSame(777, $entry->getWorklogId());
    }

    /**
     * Nothing is stored where it gains nothing or is wrong: a row that already holds an account
     * id, Jira Server, whose worklogs name their author by user name, and an answer that names
     * no author. An account id another row holds already (a shadow user an import created) is
     * not stored a second time, or the import could no longer tell whose worklogs carry it.
     *
     * @return iterable<string, array{DeploymentType, ?string, bool, string}>
     */
    public static function noAccountIdToStoreProvider(): iterable
    {
        yield 'cloud row with an account id' => [DeploymentType::CLOUD, 'acc-me', false, 'acc-me'];
        yield 'server' => [DeploymentType::SERVER, null, false, 'acc-me'];
        yield 'cloud, the id belongs to another row' => [DeploymentType::CLOUD, null, true, 'acc-me'];
        yield 'cloud, the answer names no author' => [DeploymentType::CLOUD, null, false, ''];
    }

    #[DataProvider('noAccountIdToStoreProvider')]
    public function testNoAccountIdIsStoredWhereItGainsNothing(DeploymentType $deploymentType, ?string $storedAccountId, bool $heldByAnotherRow, string $answerAuthor): void
    {
        $ownRow = new UserTicketsystem()->setRemoteAccountId($storedAccountId);
        $userTicketSystemRepository = $this->createMock(UserTicketsystemRepository::class);
        $userTicketSystemRepository->method('findOneBy')->willReturnCallback(
            static fn (array $criteria): ?UserTicketsystem => isset($criteria['user']) ? $ownRow : ($heldByAnotherRow ? new UserTicketsystem() : null),
        );
        $userTicketSystemRepository->expects(self::never())->method('recordRemoteAccountId');
        $entry = $this->pendingEntry(2, 'TEST-2');

        $requests = $this->createAnswering($entry, $answerAuthor, $userTicketSystemRepository, $deploymentType);

        self::assertSame(['GET issue/TEST-2', 'POST issue/TEST-2/worklog'], $requests);
        self::assertSame(777, $entry->getWorklogId());
    }

    /**
     * An update answers with the worklog's original author, who may be another user: only a
     * create's answer names the token owner, so an update stores no account id.
     */
    public function testTheAuthorOfAnUpdatedWorklogIsNotStoredAsTheTokenOwnersAccountId(): void
    {
        $ownRow = new UserTicketsystem();
        $userTicketSystemRepository = $this->createMock(UserTicketsystemRepository::class);
        $userTicketSystemRepository->method('findOneBy')->willReturnCallback(
            static fn (array $criteria): ?UserTicketsystem => isset($criteria['user']) ? $ownRow : null,
        );
        $userTicketSystemRepository->expects(self::never())->method('recordRemoteAccountId');
        $entry = $this->pendingEntry(2, 'TEST-2')->setWorklogId(555);

        $requests = $this->createAnswering($entry, 'acc-colleague', $userTicketSystemRepository, DeploymentType::CLOUD);

        self::assertSame(['GET issue/TEST-2', 'GET issue/TEST-2/worklog/555', 'PUT issue/TEST-2/worklog/555'], $requests);
        self::assertSame(555, $entry->getWorklogId());
    }

    /**
     * Pushes a new entry through an API whose outbox is $attempts; $log records each client
     * build, each request and what $attempts logs.
     *
     * @param list<string> $log
     */
    private function createThroughTheOutbox(Entry $entry, WorklogCreateAttempts $attempts, ResponseInterface|Throwable $answer, array &$log, ?JiraRequestDeadline $deadline = null): ?JiraWorkLog
    {
        $this->user->method('getId')->willReturn(7);
        $this->ticketSystem->method('getDeploymentType')->willReturn(DeploymentType::SERVER);
        $this->user->method('getTicketSystemAccessToken')->willReturn('token');
        $this->user->method('getTicketSystemAccessTokenSecret')->willReturn('secret');
        $this->ticketSystem->method('getBookTime')->willReturn(true);
        $this->ticketSystem->method('getOauthConsumerKey')->willReturn('consumer_key');
        $this->ticketSystem->method('getOauthConsumerSecret')->willReturn("-----BEGIN PRIVATE KEY-----\ntest");
        $this->managerRegistry->method('getRepository')->willReturn(self::createStub(UserTicketsystemRepository::class));
        $client = self::createStub(Client::class);
        $client->method('request')->willReturnCallback(static function (string $method, string $url) use ($answer, &$log): ResponseInterface {
            $log[] = $method . ' ' . $url;
            if ('POST' !== $method) {
                return new Response(200, [], (string) json_encode((object) ['id' => '10042', 'key' => 'TEST-2']));
            }

            if ($answer instanceof Throwable) {
                throw $answer;
            }

            return $answer;
        });
        $onClient = static function () use (&$log): void {
            $log[] = 'client';
        };
        $service = new class($this->user, $this->ticketSystem, $this->managerRegistry, $this->router, $this->tokenEncryptionService, $client, $onClient) extends JiraOAuthApiService {
            public function __construct(User $user, TicketSystem $ticketSystem, ManagerRegistry $managerRegistry, RouterInterface $router, TokenEncryptionService $tokenEncryptionService, private Client $mockClient, private Closure $onClient)
            {
                parent::__construct($user, $ticketSystem, $managerRegistry, $router, $tokenEncryptionService);
            }

            protected function getClient(string $tokenMode = 'user', ?string $oAuthToken = null): Client
            {
                ($this->onClient)();

                return $this->mockClient;
            }
        };
        $service->setWorklogCreateAttempts($attempts);
        $service->setJiraRequestDeadline($deadline);

        return $service->updateEntryJiraWorkLog($entry);
    }

    /**
     * Pushes an entry against a Jira that answers a create or an update with the worklog,
     * authored by $author (a create's names none when empty).
     *
     * @return list<string> the requests sent
     */
    private function createAnswering(Entry $entry, string $author, UserTicketsystemRepository $userTicketSystemRepository, DeploymentType $deploymentType): array
    {
        $this->ticketSystem->method('getDeploymentType')->willReturn($deploymentType);
        $this->ticketSystem->method('getBookTime')->willReturn(true);
        $this->managerRegistry->method('getRepository')->willReturn($userTicketSystemRepository);
        $requests = [];
        $client = self::createStub(Client::class);
        $client->method('request')->willReturnCallback(static function (string $method, string $url) use ($author, &$requests): ResponseInterface {
            $requests[] = $method . ' ' . $url;

            // A create and an update answer with the worklog, naming its author.
            return match ($method) {
                'POST' => new Response(201, [], (string) json_encode((object) (['id' => '777'] + ('' === $author ? [] : ['author' => (object) ['accountId' => $author]])))),
                'PUT' => new Response(200, [], (string) json_encode((object) ['id' => '555', 'author' => (object) ['accountId' => $author]])),
                default => new Response(200, [], (string) json_encode((object) ['id' => '10042', 'key' => 'TEST-2'])),
            };
        });

        $this->createServiceWithClient($client)->updateEntryJiraWorkLog($entry);

        return $requests;
    }

    private function pendingEntry(int $id, string $ticket): Entry
    {
        return new Entry()
            ->setId($id)
            ->setTicket($ticket)
            ->setDay('2026-12-01')
            ->setStart('09:00')
            ->setEnd('10:00')
            ->setDuration(60)
            ->setDescription('work');
    }

    // ==================== Create ticket tests ====================

    public function testCreateTicketThrowsExceptionForEntryWithoutProject(): void
    {
        $entry = self::createStub(Entry::class);
        $entry->method('getProject')->willReturn(null);

        $service = $this->createServiceWithMockedClient();

        $this->expectException(JiraApiException::class);
        $this->expectExceptionMessageIsOrContains('Entry has no project');

        $service->createTicket($entry);
    }

    // ==================== Private key file tests ====================

    public function testGetPrivateKeyFileReturnsPathForExistingFile(): void
    {
        // Create temp file
        $tempFile = tempnam(sys_get_temp_dir(), 'test_key');
        assert(false !== $tempFile);
        file_put_contents($tempFile, 'test key content');

        try {
            $this->ticketSystem->method('getOauthConsumerSecret')->willReturn($tempFile);

            $service = $this->createService();

            $reflection = new ReflectionClass($service);
            $method = $reflection->getMethod('getPrivateKeyFile');

            self::assertSame($tempFile, $method->invoke($service));
        } finally {
            unlink($tempFile);
        }
    }

    public function testGetPrivateKeyFileCreatesTempFileForPemContent(): void
    {
        $pemContent = "-----BEGIN PRIVATE KEY-----\nMIIEvQIBADANBg...test...";

        $this->ticketSystem->method('getOauthConsumerSecret')->willReturn($pemContent);

        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('getPrivateKeyFile');

        $result = $method->invoke($service);
        assert(is_string($result));

        self::assertFileExists($result);
        self::assertSame($pemContent, file_get_contents($result));

        // Cleanup
        unlink($result);
    }

    public function testGetPrivateKeyFileThrowsForInvalidCertificate(): void
    {
        $this->ticketSystem->method('getOauthConsumerSecret')->willReturn('invalid_cert_data');

        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('getPrivateKeyFile');

        $this->expectException(JiraApiException::class);
        $this->expectExceptionMessageIsOrContains('Invalid certificate');

        $method->invoke($service);
    }

    // ==================== Extract tokens tests ====================

    public function testExtractTokensThrowsForEmptyResponse(): void
    {
        $response = new Response(200, [], '');

        $this->setupStoreTokenMock();

        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('extractTokens');

        $this->expectException(JiraApiException::class);
        $this->expectExceptionMessageIsOrContains('An unknown error occurred while requesting OAuth token');

        $method->invoke($service, $response);
    }

    public function testExtractTokensParsesTokensCorrectly(): void
    {
        $response = new Response(200, [], 'oauth_token=access123&oauth_token_secret=secret456');

        $this->setupStoreTokenMock();

        $service = $this->createService();

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('extractTokens');

        $result = $method->invoke($service, $response);

        self::assertIsArray($result);
        self::assertArrayHasKey('oauth_token', $result);
        self::assertArrayHasKey('oauth_token_secret', $result);
    }

    // ==================== doesResourceExist tests ====================

    public function testDoesResourceExistReturnsTrueForValidResource(): void
    {
        $service = $this->createServiceWithMockedClientReturning(
            new Response(200, [], (string) json_encode((object) ['id' => '123'])),
        );

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('doesResourceExist');

        self::assertTrue($method->invoke($service, 'issue/TEST-1'));
    }

    public function testDoesResourceExistReturnsFalseFor404(): void
    {
        $request = new Request('GET', 'https://jira.example.com');
        $exception = new ClientException('Not found', $request, new Response(404));

        $service = $this->createServiceWithMockedClientThrowing($exception);

        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('doesResourceExist');

        self::assertFalse($method->invoke($service, 'issue/NONEXISTENT'));
    }

    // ==================== doesTicketExist tests ====================

    public function testDoesTicketExistCallsCorrectEndpoint(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::once())
            ->method('request')
            ->willReturn(new Response(200, [], (string) json_encode((object) ['key' => 'TEST-123'])));

        $service = $this->createServiceWithClient($client);

        self::assertTrue($service->doesTicketExist('TEST-123'));
    }

    // ==================== getSubtickets tests ====================

    public function testGetSubticketsReturnsEmptyForNonExistentTicket(): void
    {
        $request = new Request('GET', 'https://jira.example.com');
        $exception = new ClientException('Not found', $request, new Response(404));

        $service = $this->createServiceWithMockedClientThrowing($exception);

        $result = $service->getSubtickets('NONEXISTENT-123');

        self::assertSame([], $result);
    }

    public function testGetSubticketsReturnsSubtaskKeysForRegularTicket(): void
    {
        $issueBody = (string) json_encode((object) [
            'key' => 'TEST-1',
            'fields' => (object) [
                'issuetype' => (object) ['name' => 'Task'],
                'subtasks' => [
                    (object) ['key' => 'TEST-2'],
                    (object) ['key' => 'TEST-3'],
                ],
            ],
        ]);

        $client = $this->createClientReturningSequence(
            new Response(200, [], '{}'),
            new Response(200, [], $issueBody),
        );

        $service = $this->createServiceWithClient($client);

        self::assertSame(['TEST-2', 'TEST-3'], $service->getSubtickets('TEST-1'));
    }

    public function testGetSubticketsIncludesEpicChildIssuesAndNestedSubtasks(): void
    {
        $epicBody = (string) json_encode((object) [
            'key' => 'EPIC-1',
            'fields' => (object) [
                'issuetype' => (object) ['name' => 'Epic'],
                'subtasks' => [
                    (object) ['key' => 'EPIC-1-S1'],
                ],
            ],
        ]);

        $searchBody = (string) json_encode((object) [
            'issues' => [
                (object) [
                    'key' => 'STORY-1',
                    'fields' => (object) [
                        'subtasks' => [
                            (object) ['key' => 'STORY-2'],
                        ],
                    ],
                ],
            ],
        ]);

        $client = $this->createClientReturningSequence(
            new Response(200, [], '{}'),
            new Response(200, [], $epicBody),
            new Response(200, [], $searchBody),
        );

        $service = $this->createServiceWithClient($client);

        self::assertSame(['EPIC-1-S1', 'STORY-1', 'STORY-2'], $service->getSubtickets('EPIC-1'));
    }

    // ==================== fetchOAuthAccessToken tests ====================

    public function testFetchOAuthAccessTokenDeletesTokensWhenDenied(): void
    {
        $userTicketSystem = $this->createMock(UserTicketsystem::class);
        $userTicketSystem->method('getTokenSecret')->willReturn('');
        $userTicketSystem->method('getAccessToken')->willReturn('');
        $userTicketSystem->method('setUser')->willReturnSelf();
        $userTicketSystem->method('setTicketSystem')->willReturnSelf();
        $userTicketSystem->method('setTokenSecret')->willReturnSelf();
        $userTicketSystem->method('setAccessToken')->willReturnSelf();
        $userTicketSystem->expects(self::once())
            ->method('setAvoidConnection')
            ->willReturnSelf();

        $repository = self::createStub(EntityRepository::class);
        $repository->method('findOneBy')->willReturn($userTicketSystem);

        $this->managerRegistry->method('getRepository')
            ->willReturn($repository);

        $this->managerRegistry->method('getManager')
            ->willReturn($this->entityManager);

        $service = $this->createService();

        $service->fetchOAuthAccessToken('request_token', 'denied');
    }

    // ==================== Helper methods ====================

    private function createService(): JiraOAuthApiService
    {
        return new JiraOAuthApiService(
            $this->user,
            $this->ticketSystem,
            $this->managerRegistry,
            $this->router,
            $this->tokenEncryptionService,
        );
    }

    private function createServiceWithMockedClient(): JiraOAuthApiService
    {
        $this->ticketSystem->method('getBookTime')->willReturn(false);

        return $this->createService();
    }

    private function createServiceWithMockedClientReturning(ResponseInterface $response): JiraOAuthApiService
    {
        return $this->createServiceWithClient(
            $this->createClientReturning($response),
        );
    }

    private function createServiceWithMockedClientThrowing(Throwable $exception): JiraOAuthApiService
    {
        return $this->createServiceWithClient(
            $this->createClientThrowing($exception),
        );
    }

    private function createServiceWithClient(Client $client): JiraOAuthApiService
    {
        $this->user->method('getTicketSystemAccessToken')->willReturn('token');
        $this->user->method('getTicketSystemAccessTokenSecret')->willReturn('secret');
        $this->ticketSystem->method('getOauthConsumerKey')->willReturn('consumer_key');
        $this->ticketSystem->method('getOauthConsumerSecret')->willReturn("-----BEGIN PRIVATE KEY-----\ntest");

        $user = $this->user;
        $ticketSystem = $this->ticketSystem;
        $managerRegistry = $this->managerRegistry;
        $router = $this->router;
        $tokenEncryptionService = $this->tokenEncryptionService;

        return new class($user, $ticketSystem, $managerRegistry, $router, $tokenEncryptionService, $client) extends JiraOAuthApiService {
            public function __construct(
                User $user,
                TicketSystem $ticketSystem,
                ManagerRegistry $managerRegistry,
                RouterInterface $router,
                TokenEncryptionService $tokenEncryptionService,
                private Client $mockClient,
            ) {
                parent::__construct($user, $ticketSystem, $managerRegistry, $router, $tokenEncryptionService);
            }

            protected function getClient(string $tokenMode = 'user', ?string $oAuthToken = null): Client
            {
                return $this->mockClient;
            }
        };
    }

    private function createClientReturning(ResponseInterface $response): Client
    {
        $client = self::createStub(Client::class);
        $client->method('request')->willReturn($response);

        return $client;
    }

    private function createClientThrowing(Throwable $exception): Client
    {
        $client = self::createStub(Client::class);
        $client->method('request')->willThrowException($exception);

        return $client;
    }

    private function createClientReturningSequence(ResponseInterface ...$responses): Client
    {
        $client = self::createStub(Client::class);
        $client->method('request')->willReturnOnConsecutiveCalls(...array_values($responses));

        return $client;
    }

    private function setupStoreTokenMock(): void
    {
        $userTicketSystem = self::createStub(UserTicketsystem::class);
        $userTicketSystem->method('getTokenSecret')->willReturn('secret');
        $userTicketSystem->method('getAccessToken')->willReturn('token');
        $userTicketSystem->method('setUser')->willReturnSelf();
        $userTicketSystem->method('setTicketSystem')->willReturnSelf();
        $userTicketSystem->method('setTokenSecret')->willReturnSelf();
        $userTicketSystem->method('setAccessToken')->willReturnSelf();
        $userTicketSystem->method('setAvoidConnection')->willReturnSelf();

        $repository = self::createStub(EntityRepository::class);
        $repository->method('findOneBy')->willReturn($userTicketSystem);

        $this->managerRegistry->method('getRepository')
            ->willReturn($repository);

        $this->managerRegistry->method('getManager')
            ->willReturn($this->entityManager);
    }
}
