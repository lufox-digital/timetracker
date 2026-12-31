<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Integration\Jira;

use App\Dto\Jira\JiraAuthorizationRequest;
use App\Dto\Jira\JiraIssue;
use App\Dto\Jira\JiraIssueKeySearchResult;
use App\Dto\Jira\JiraSearchResult;
use App\Dto\Jira\JiraUserIdentity;
use App\Dto\Jira\JiraWorkLog;
use App\Entity\Activity;
use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Entity\UserTicketsystem;
use App\Enum\DeploymentType;
use App\Exception\Integration\Jira\JiraApiException;
use App\Exception\Integration\Jira\JiraApiInvalidResourceException;
use App\Exception\Integration\Jira\JiraApiUnauthorizedException;
use App\Exception\Integration\Jira\JiraTicketNotFoundException;
use App\Repository\EntryRepository;
use App\Repository\UserTicketsystemRepository;
use App\Service\Security\TokenEncryptionService;
use App\Service\Sync\WorklogCreateAttempts;
use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Subscriber\Oauth\Oauth1;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use stdClass;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use Throwable;
use UnexpectedValueException;

use function array_chunk;
use function array_push;
use function assert;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_numeric;
use function is_object;
use function is_string;
use function sprintf;

use const JSON_THROW_ON_ERROR;

/**
 * Jira OAuth API service responsible for OAuth handshake and Jira REST operations.
 */
class JiraOAuthApiService
{
    /** Defensive cap on issue-search pagination (ADR-023 read path 2) — an API that never advances stops here. */
    protected const int MAX_SEARCH_PAGES = 100;

    /** Ids POST worklog/list takes per call; Jira answers more with a 400. */
    private const int WORKLOG_LIST_MAX_IDS = 1000;

    private const string WORKLOG_LIST_URL = 'worklog/list';

    private const string MSG_RESOURCE_NOT_AVAILABLE = '404 - Resource is not available: (';

    private const string MSG_UNKNOWN_GUZZLE_EXCEPTION = 'Unknown Guzzle exception: ';

    /**
     * Seconds to connect to Jira for a time-bounded request: a worklog create, and the requests
     * of an API in bounded mode (boundRequests()), as the save of an entry uses. Other requests
     * keep Guzzle's default of no limit, as a search or a page of 1000 worklogs may legitimately
     * take long.
     */
    public const int CONNECT_TIMEOUT = 10;

    /** Seconds for a whole time-bounded request, connect included (#1110: a lease outlives it). */
    public const int REQUEST_TIMEOUT = 60;

    /** Whether every getResponse() and getResponseArray() request carries the time limits (boundRequests()). */
    private bool $boundRequests = false;

    /** Outbox of worklog creates (#1110); null for an API not built by JiraOAuthApiFactory. */
    protected ?WorklogCreateAttempts $worklogCreateAttempts = null;

    /** Limits the time-bounded requests of a web request further; null for an API not built by JiraOAuthApiFactory. */
    private ?JiraRequestDeadline $jiraRequestDeadline = null;

    protected string $oAuthCallbackUrl;

    protected string $jiraApiUrl = '/rest/api/latest/';

    protected string $oAuthRequestUrl = '/plugins/servlet/oauth/request-token';

    protected string $oAuthAccessUrl = '/plugins/servlet/oauth/access-token';

    protected string $oAuthAuthUrl = '/plugins/servlet/oauth/authorize';

    /** @var Client[] */
    protected array $clients = [];

    public function __construct(
        protected User $user,
        protected TicketSystem $ticketSystem,
        protected ManagerRegistry $managerRegistry,
        protected RouterInterface $router,
        protected TokenEncryptionService $tokenEncryptionService,
    ) {
        $this->oAuthCallbackUrl = $router->generate('jiraOAuthCallback', [], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /**
     * Returns a HTTP client preconfigured for OAuth request token retrieval.
     *
     * @throws JiraApiException
     */
    protected function getFetchRequestTokenClient(): Client
    {
        return $this->getClient('new');
    }

    /**
     * Returns a HTTP client preconfigured for OAuth access token retrieval.
     *
     * @throws JiraApiException
     */
    protected function getFetchAccessTokenClient(#[SensitiveParameter] string $oAuthRequestToken): Client
    {
        return $this->getClient('request', $oAuthRequestToken);
    }

    /**
     * Returns a HTTP client preconfigured for OAuth communication.
     *
     * @param string      $tokenMode  user|new|request
     * @param string|null $oAuthToken Request token when supplied
     *
     * @throws JiraApiException
     */
    protected function getClient(string $tokenMode = 'user', #[SensitiveParameter] ?string $oAuthToken = null): Client
    {
        if ('user' === $tokenMode) {
            $oAuthTokenSecret = $this->getTokenSecret();
            $oAuthToken = $this->getToken();
            if ('' === $oAuthToken && '' === $oAuthTokenSecret) {
                $this->throwUnauthorizedRedirect();
            }
        } elseif ('new' === $tokenMode) {
            $oAuthToken = '';
            $oAuthTokenSecret = '';
        } elseif ('request' === $tokenMode) {
            $oAuthTokenSecret = '';
        } else {
            throw new UnexpectedValueException('Invalid token mode: ' . $tokenMode);
        }

        $key = $oAuthToken . $oAuthTokenSecret;

        if (isset($this->clients[$key])) {
            return $this->clients[$key];
        }

        $curlHandler = new CurlHandler();
        $handlerStack = HandlerStack::create($curlHandler);

        $oauthConfig = [
            'consumer_key' => $this->getOAuthConsumerKey(),
            'consumer_secret' => $this->getOAuthConsumerSecret(),
            'token_secret' => $oAuthTokenSecret,
            'request_method' => Oauth1::REQUEST_METHOD_QUERY,
            'signature_method' => Oauth1::SIGNATURE_METHOD_RSA,
            'private_key_file' => $this->getPrivateKeyFile(),
            'private_key_passphrase' => '',
        ];
        // A null token is left out, as before: Oauth1 omits unset parameters,
        // while an empty string would sign an empty oauth_token.
        if (null !== $oAuthToken) {
            $oauthConfig['token'] = $oAuthToken;
        }

        $oauth1 = new Oauth1($oauthConfig);
        $handlerStack->push($oauth1);

        $this->clients[$key] = new Client([
            'base_uri' => $this->getJiraApiUrl(),
            'handler' => $handlerStack,
            'auth' => 'oauth',
        ]);

        return $this->clients[$key];
    }

    /**
     * Returns path to private key file.
     *
     * @throws JiraApiException
     */
    protected function getPrivateKeyFile(): string
    {
        $certificate = $this->getOAuthConsumerSecret();

        if (is_file($certificate)) {
            return $certificate;
        }

        $keyFileHeader = '-----BEGIN PRIVATE KEY-----';

        if (str_starts_with($certificate, $keyFileHeader)) {
            return $this->getTempKeyFile($certificate);
        }

        throw new JiraApiException('Invalid certificate, fix your certificate information in ticket system settings for: "' . $this->ticketSystem->getName() . '"', 1541160391);
    }

    /**
     * Returns temp key file name.
     */
    protected function getTempKeyFile(string $certificate): string
    {
        $keyFile = $this->getTempFile();
        file_put_contents($keyFile, $certificate);

        return $keyFile;
    }

    /**
     * Returns temp file name.
     */
    protected function getTempFile(): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'TTT');
        if (false === $tmp) {
            throw new JiraApiException('Failed to create temporary file');
        }

        return $tmp;
    }

    /**
     * Fetches and Stores Jira access token.
     *
     * @throws JiraApiException
     */
    public function fetchOAuthAccessToken(#[SensitiveParameter] string $oAuthRequestToken, #[SensitiveParameter] string $oAuthVerifier): void
    {
        try {
            if ('denied' === $oAuthVerifier) {
                $this->recordDeniedAuthorization();
            } else {
                $response = $this->getFetchAccessTokenClient($oAuthRequestToken)->post(
                    $this->getOAuthAccessUrl() . '?oauth_verifier=' . urlencode($oAuthVerifier),
                );
                $this->extractTokens($response);
            }
        } catch (Throwable $throwable) {
            throw new JiraApiException($throwable->getMessage(), (int) $throwable->getCode());
        }
    }

    /**
     * The user declined the authorization in Jira. A stored access token stays
     * as it is: the user may have clicked "Reconnect" and then "Deny", and
     * wiping the token here would silently stop a working sync. Only a user
     * without a token gets the opt-out recorded, which keeps TimeTracker from
     * asking again on each sync.
     */
    protected function recordDeniedAuthorization(): void
    {
        if ('' !== $this->getToken()) {
            return;
        }

        $this->storeToken('', '', true);
    }

    /**
     * Returns the URL where the user authorizes TimeTracker in Jira.
     *
     * @throws JiraApiException
     */
    public function getAuthorizationUrl(): string
    {
        return $this->createAuthorizationRequest()->url;
    }

    /**
     * Starts the authorization (the "connect Jira" action): fetches a request
     * token and returns the authorize URL together with that token, which the
     * caller binds to the user's session for the callback to check. Stores
     * nothing: the stored access token is replaced only by the OAuth callback
     * after the user approved.
     *
     * @throws JiraApiException
     */
    public function createAuthorizationRequest(): JiraAuthorizationRequest
    {
        $requestToken = $this->fetchOAuthRequestToken();

        return new JiraAuthorizationRequest($this->getOAuthAuthUrl($requestToken), $requestToken);
    }

    /**
     * Fetches a request token from Jira and returns it.
     *
     * The request token is not written to users_ticket_systems: it is not
     * authorized yet, and storing it would replace a still-valid access token
     * (#911). The OAuth callback carries it back as `oauth_token`; with
     * RSA-SHA1 signing the exchange does not need its secret.
     *
     * @throws JiraApiException
     */
    protected function fetchOAuthRequestToken(): string
    {
        try {
            $response = $this->getFetchRequestTokenClient()->post(
                $this->getOAuthRequestUrl() . '?oauth_callback=' . urlencode($this->getOAuthCallbackUrl()),
            );

            return $this->parseTokens($response)['oauth_token'];
        } catch (Throwable $throwable) {
            throw new JiraApiException($throwable->getMessage(), (int) $throwable->getCode(), null, $throwable);
        }
    }

    /**
     * Parses an access-token response and stores the token as the user's access token.
     *
     * @throws JiraApiException
     *
     * @return array{oauth_token_secret:string,oauth_token:string}
     */
    protected function extractTokens(ResponseInterface $response): array
    {
        $tokenData = $this->parseTokens($response);

        return $this->storeToken($tokenData['oauth_token_secret'], $tokenData['oauth_token']);
    }

    /**
     * Parses an OAuth token response without storing anything.
     *
     * @throws JiraApiException when the response carries no token
     *
     * @return array{oauth_token_secret:string,oauth_token:string}
     */
    protected function parseTokens(ResponseInterface $response): array
    {
        $body = (string) $response->getBody();

        $tokenRaw = [];
        parse_str($body, $tokenRaw);

        if ([] === $tokenRaw) {
            throw new JiraApiException('An unknown error occurred while requesting OAuth token.', 1541147716);
        }

        $secret = is_string($tokenRaw['oauth_token_secret'] ?? null) ? $tokenRaw['oauth_token_secret'] : '';
        $token = is_string($tokenRaw['oauth_token'] ?? null) ? $tokenRaw['oauth_token'] : '';

        if ('' === $token) {
            // A body without a token (e.g. "oauth_problem=…") must not be stored
            // over a working access token as an empty one.
            throw new JiraApiException('The OAuth response contained no token.', 1541147717);
        }

        return [
            'oauth_token_secret' => $secret,
            'oauth_token' => $token,
        ];
    }

    /**
     * Pushes up to $entryLimit of the user's pending entries on the set ticket system
     * as Jira work logs, oldest first. Pending: not yet synced, or edited since
     * the last push, with a duration, on the last 30 days up to today
     * (EntryRepository::findByUserAndTicketSystemToSync()).
     *
     * With $syncLimit set, the push stops once that many entries got a worklog.
     * An entry Jira does not book (its ticket does not exist there, or the request
     * fails) does not count, so the next candidate is tried instead.
     */
    public function updateEntriesJiraWorkLogsLimited(?int $entryLimit = null, ?int $syncLimit = null): void
    {
        if (!$this->checkUserTicketSystem()) {
            return;
        }

        $objectManager = $this->managerRegistry->getManager();
        $objectRepository = $this->managerRegistry->getRepository(Entry::class);
        assert($objectRepository instanceof EntryRepository);
        $entries = $objectRepository->findByUserAndTicketSystemToSync((int) $this->user->getId(), (int) $this->ticketSystem->getId(), $entryLimit ?? 50);

        $synced = 0;
        foreach ($entries as $entry) {
            try {
                $this->updateEntryJiraWorkLog($entry);
                $objectManager->persist($entry);
            } catch (Exception) {
                // Best effort: one entry's failed worklog sync must not abort
                // the batch; the finally still flushes the others.
            } finally {
                $objectManager->flush();
            }

            // The flush stored the link of a create this loop sent: its outbox row is done (#1110).
            if (null !== $entry->getId()) {
                $this->worklogCreateAttempts?->forgetLinked((int) $entry->getId());
            }

            if ($entry->getSyncedToTicketsystem() && null !== $entry->getWorklogId()) {
                ++$synced;
            }

            if (null !== $syncLimit && $synced >= $syncLimit) {
                return;
            }
        }
    }

    /**
     * Create or update Jira work log entry.
     *
     * @throws JiraApiException
     * @throws JiraTicketNotFoundException     when Jira answers that it has no such ticket (#1251)
     * @throws JiraApiInvalidResourceException
     * @throws JsonException                   when a response body is not JSON
     *
     * @return JiraWorkLog|null what Jira answered to the write; null when none was sent
     */
    public function updateEntryJiraWorkLog(Entry $entry): ?JiraWorkLog
    {
        $sTicket = $entry->getTicket();
        if ('' === $sTicket || '0' === $sTicket) {
            return null;
        }

        if (!$this->checkUserTicketSystem()) {
            return null;
        }

        $issue = $this->requireIssue($sTicket);
        if (0 === $entry->getDuration()) {
            // delete possible old work log entry
            $this->deleteEntryJiraWorkLog($entry);

            // without duration we do not add any work log entry as Jira complains
            return null;
        }

        // The link as this request loaded it, before a stale id is cleared below (#1110).
        $loadedLink = $this->loadedLink($entry);
        if (null !== $entry->getWorklogId() && !$this->doesWorkLogExist($sTicket, $entry->getWorklogId())) {
            $entry->setWorklogId(null);
        }

        $workLogId = $entry->getWorklogId();
        $workLog = null !== $workLogId
            ? $this->updateIssueWorklog($entry, $sTicket, $workLogId)
            : $this->createWorklog($entry, $sTicket, null !== $issue->id ? (string) $issue->id : null, $loadedLink);

        if (!$workLog->hasValidId()) {
            throw new JiraApiException('Unexpected response from Jira when updating worklog', 500);
        }

        $entry->setWorklogId($workLog->id);
        $entry->setSyncedToTicketsystem(true);

        // Only a create's answer names the token owner as author; an update answers with the
        // worklog's original author, who may be another user.
        if (null === $workLogId) {
            $this->rememberOwnAccountId($workLog->authorAccountId);
        }

        return $workLog;
    }

    /**
     * Writes the entry's current values to one of its worklogs.
     *
     * @param string $issueIdOrKey the issue key, or the numeric issue id Jira reports
     *
     * @throws JiraApiException
     * @throws JiraApiInvalidResourceException
     * @throws JsonException                   when a response body is not JSON
     */
    public function updateIssueWorklog(Entry $entry, string $issueIdOrKey, int $worklogId): JiraWorkLog
    {
        return JiraWorkLog::fromApiResponse($this->put(
            sprintf(JiraWorkLogService::WORKLOG_ITEM_URL_TEMPLATE, $issueIdOrKey, $worklogId),
            $this->worklogPayload($entry),
        ));
    }

    /**
     * Books the entry's worklog (#1110). The create is written to the outbox
     * (WorklogCreateAttempts) and committed before it is sent: if Jira books it and the answer
     * is lost, the row says so, and nothing books the entry again until it is resolved. A
     * refusal (a 4xx other than a timeout) booked nothing and removes the row; any other failure
     * leaves it for the reconciler. Only an API built by JiraOAuthApiFactory has the outbox.
     *
     * @throws JiraApiException
     * @throws JsonException    when a response body is not JSON
     */
    private function createWorklog(Entry $entry, string $issueKey, ?string $issueId, ?int $loadedLink): JiraWorkLog
    {
        $url = sprintf('issue/%s/worklog', $issueKey);
        if (!$this->worklogCreateAttempts instanceof WorklogCreateAttempts || null === $entry->getId()) {
            return JiraWorkLog::fromApiResponse($this->post($url, $this->worklogPayload($entry)));
        }

        // The client first: a Jira Cloud token refresh is a request of its own and must not use
        // up the lease of the create. The time limits too: a create without time left is not sent,
        // so it opens no row.
        $this->getClient();
        $this->timeLimits(true);
        [$attemptId, $leaseToken] = $this->worklogCreateAttempts->open($entry, $this->ticketSystemId(), $issueKey, $issueId, $this->user->getId(), $loadedLink);

        try {
            // Bounded: the create's lease must outlive the request.
            $workLog = JiraWorkLog::fromApiResponse($this->getResponse('POST', $url, $this->worklogPayload($entry), true));
        } catch (JiraApiException $jiraApiException) {
            if (WorklogCreateAttempts::isRefusal($jiraApiException)) {
                $this->worklogCreateAttempts->refused($attemptId, $leaseToken);
            } else {
                $this->worklogCreateAttempts->answerLost($attemptId, $leaseToken);
            }

            throw $jiraApiException;
        } catch (Throwable $throwable) {
            $this->worklogCreateAttempts->answerLost($attemptId, $leaseToken);

            throw $throwable;
        }

        if ($workLog->hasValidId()) {
            $this->worklogCreateAttempts->answered($attemptId, $leaseToken, (int) $workLog->id);
        } else {
            $this->worklogCreateAttempts->answerLost($attemptId, $leaseToken);
        }

        return $workLog;
    }

    /** The id of the user whose token this API uses. */
    public function getUserId(): ?int
    {
        return $this->user->getId();
    }

    /**
     * The fingerprint (WorklogCreateAttempts::fingerprint()) of the values a write of the entry's
     * worklog sends.
     */
    public function worklogFingerprint(Entry $entry): ?string
    {
        $payload = $this->worklogPayload($entry);

        return WorklogCreateAttempts::fingerprint($payload['comment'] ?? null, $payload['started'] ?? null, $payload['timeSpentSeconds'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private function worklogPayload(Entry $entry): array
    {
        return [
            'comment' => $this->getTicketSystemWorkLogComment($entry),
            'started' => $this->getTicketSystemWorkLogStartDate($entry),
            'timeSpentSeconds' => $entry->getDuration() * 60,
        ];
    }

    /**
     * The worklog link the entry's row holds as far as this request knows: the unit of work's
     * original data, which a caller's in-memory clearing does not change; for an unmanaged
     * entity its current value.
     */
    private function loadedLink(Entry $entry): ?int
    {
        $manager = $this->managerRegistry->getManagerForClass(Entry::class);
        if (!$manager instanceof EntityManagerInterface || !$manager->getUnitOfWork()->isInIdentityMap($entry)) {
            return $entry->getWorklogId();
        }

        $worklogId = $manager->getUnitOfWork()->getOriginalEntityData($entry)['worklogId'] ?? null;

        return is_int($worklogId) ? $worklogId : null;
    }

    /**
     * Wires the outbox of worklog creates (#1110); JiraOAuthApiFactory does it for every API it
     * builds.
     */
    public function setWorklogCreateAttempts(?WorklogCreateAttempts $worklogCreateAttempts): void
    {
        $this->worklogCreateAttempts = $worklogCreateAttempts;
    }

    /** JiraOAuthApiFactory does it for every API it builds. */
    public function setJiraRequestDeadline(?JiraRequestDeadline $jiraRequestDeadline): void
    {
        $this->jiraRequestDeadline = $jiraRequestDeadline;
    }

    /**
     * The issue, or null when this Jira does not have it.
     *
     * @throws JiraApiException
     * @throws JsonException    when a response body is not JSON
     */
    private function readIssue(string $issueKey): ?JiraIssue
    {
        try {
            return $this->fetchIssue($issueKey);
        } catch (JiraApiInvalidResourceException) {
            return null;
        }
    }

    /**
     * The issue a worklog is to be booked on.
     *
     * @throws JiraApiException
     * @throws JiraTicketNotFoundException     when Jira answers that it has no such ticket
     * @throws JiraApiInvalidResourceException on a 404 that is no answer of Jira
     * @throws JsonException                   when a response body is not JSON
     */
    private function requireIssue(string $issueKey): JiraIssue
    {
        try {
            return $this->fetchIssue($issueKey);
        } catch (JiraApiInvalidResourceException $jiraApiInvalidResourceException) {
            throw [] === JiraErrorMessages::of($jiraApiInvalidResourceException) ? $jiraApiInvalidResourceException : new JiraTicketNotFoundException($issueKey, $jiraApiInvalidResourceException);
        }
    }

    /**
     * @throws JiraApiException
     * @throws JiraApiInvalidResourceException
     * @throws JsonException                   when a response body is not JSON
     */
    private function fetchIssue(string $issueKey): JiraIssue
    {
        $response = $this->get(sprintf('issue/%s', $issueKey));

        return is_object($response) ? JiraIssue::fromApiResponse($response) : new JiraIssue();
    }

    /**
     * The id of an issue, which still names it after a move to another project; null when this
     * Jira does not have the issue or reports no id.
     *
     * @throws JiraApiException
     * @throws JsonException    when a response body is not JSON
     */
    public function getIssueId(string $issueKey): ?string
    {
        $id = $this->readIssue($issueKey)?->id;

        return null !== $id ? (string) $id : null;
    }

    /**
     * Stores the token owner's Jira Cloud account id on their row, once (#1110). On Jira Cloud
     * a worklog names its author by account id only, and connecting Jira stores none; with it
     * stored, a later check under another token can tell that this user wrote a worklog. The
     * id comes from what Jira said about the token owner: the author of the worklog a create
     * booked, or the identity a sync run or a check read.
     */
    public function rememberOwnAccountId(?string $accountId): void
    {
        if (DeploymentType::CLOUD !== $this->ticketSystem->getDeploymentType() || null === $accountId || '' === $accountId) {
            return;
        }

        $repository = $this->managerRegistry->getRepository(UserTicketsystem::class);
        $ownRow = $repository->findOneBy(['user' => $this->user, 'ticketSystem' => $this->ticketSystem]);
        if (!$ownRow instanceof UserTicketsystem || !in_array($ownRow->getRemoteAccountId(), [null, ''], true)) {
            return;
        }

        // An id another row holds (a shadow user an import created) is not stored twice, or
        // the import could no longer tell whose worklogs carry it.
        if ($repository->findOneBy(['ticketSystem' => $this->ticketSystem, 'remoteAccountId' => $accountId]) instanceof UserTicketsystem) {
            return;
        }

        assert($repository instanceof UserTicketsystemRepository);
        $repository->recordRemoteAccountId($ownRow, $accountId);
    }

    private function ticketSystemId(): int
    {
        return (int) $this->ticketSystem->getId();
    }

    /**
     * Creates a work log entry for the given entry in JIRA.
     * This is an alias for updateEntryJiraWorkLog to maintain backward compatibility.
     *
     * @throws JiraApiException
     * @throws JiraApiInvalidResourceException
     * @throws JsonException                   when a response body is not JSON
     */
    public function createEntryJiraWorkLog(Entry $entry): void
    {
        $this->updateEntryJiraWorkLog($entry);
    }

    /**
     * Removes Jira workLog entry. When the entry's ticket does not hold it, the worklog is
     * looked up on this Jira (findEntryWorklog) and deleted where it is.
     *
     * @throws JiraApiException when the delete or the lookup fails; the id stays set
     * @throws JsonException    when a response body is not JSON
     *
     * @return bool whether this Jira confirmed the worklog is gone (deleted, or not found);
     *              false when no delete was attempted
     */
    public function deleteEntryJiraWorkLog(Entry $entry): bool
    {
        $sTicket = $entry->getTicket();
        if ('' === $sTicket || '0' === $sTicket) {
            return false;
        }

        $worklogId = $entry->getWorklogId();
        if (null === $worklogId || $worklogId <= 0) {
            return false;
        }

        if (!$this->checkUserTicketSystem()) {
            return false;
        }

        try {
            $this->deleteIssueWorklog($sTicket, $worklogId);
        } catch (JiraApiInvalidResourceException) {
            // Not on this ticket. It may sit on another issue of this Jira, left there
            // by a move that stopped half-way (#941): delete it there.
            $found = $this->findEntryWorklog($entry);
            if (!$found instanceof JiraWorkLog) {
                // Not this entry's worklog on this Jira. The id stays set: the worklog
                // may live on another ticket system the caller still tries.
                return true;
            }

            $this->deleteIssueWorklog((string) $found->issueId, $worklogId);
        }

        $entry->setWorklogId(null);

        return true;
    }

    /**
     * Whether worklogs are written to this Jira for this user: the ticket system books
     * time and the user has not opted out of the connection. The write path checks the
     * same and silently writes nothing when it fails.
     */
    public function canWriteWorklogs(): bool
    {
        return $this->checkUserTicketSystem();
    }

    /**
     * Deletes one worklog of one issue.
     *
     * @param string $issueIdOrKey the issue key, or the numeric issue id Jira reports
     *
     * @throws JiraApiException
     * @throws JiraApiInvalidResourceException when the issue holds no such worklog
     * @throws JsonException                   when a response body is not JSON
     */
    public function deleteIssueWorklog(string $issueIdOrKey, int $worklogId): void
    {
        $this->delete(sprintf(JiraWorkLogService::WORKLOG_ITEM_URL_TEMPLATE, $issueIdOrKey, $worklogId));
    }

    /**
     * Finds the entry's worklog on this Jira by its id, on whichever issue it sits
     * (POST worklog/list). Only a worklog that is provably the entry's counts: the token
     * owner is its author, and its start and duration are the ones the write path books
     * for this entry. Worklog ids are unique per Jira instance only, so the same number
     * on another instance (a project booking on an internal and an external Jira) is an
     * unrelated worklog, and a caller must never delete it.
     *
     * Null means "absent": Jira does not list the id, or the listed worklog is not
     * provably the entry's. Jira also leaves out worklogs the user may not see, so
     * absent can mean "not visible to this user". Treating that as absent is no worse
     * than before this lookup existed, when every 404 counted as gone.
     *
     * @throws JiraApiException when the lookup fails or its answer settles nothing (not a
     *                          list, another worklog, no issue id): the location is unknown
     * @throws JsonException    when a response body is not JSON
     */
    public function findEntryWorklog(Entry $entry): ?JiraWorkLog
    {
        $worklogId = $entry->getWorklogId();
        if (null === $worklogId || $worklogId <= 0) {
            return null;
        }

        $listed = $this->getResponseArray(self::WORKLOG_LIST_URL, ['ids' => [$worklogId]]);
        if ([] === $listed) {
            return null;
        }

        $workLog = JiraWorkLog::fromApiResponse($listed[0]);
        if (1 !== count($listed) || $workLog->id !== $worklogId || null === $workLog->issueId || '' === $workLog->issueId) {
            throw new JiraApiException('Unexpected response from Jira when looking up worklog ' . $worklogId, 500);
        }

        return $this->isEntryWorklog($entry, $workLog) ? $workLog : null;
    }

    /** Whether this Jira lists a worklog with this id, on whichever issue and of whichever entry. */
    public function listsWorklog(int $worklogId): bool
    {
        return [] !== $this->getResponseArray(self::WORKLOG_LIST_URL, ['ids' => [$worklogId]]);
    }

    /**
     * Whether a worklog is the one the write path booked for this entry.
     *
     * @throws JiraApiException
     * @throws JsonException    when a response body is not JSON
     */
    private function isEntryWorklog(Entry $entry, JiraWorkLog $workLog): bool
    {
        if ($workLog->timeSpentSeconds !== $entry->getDuration() * 60 || null === $workLog->started) {
            return false;
        }

        try {
            $started = new DateTimeImmutable($workLog->started);
        } catch (Exception) {
            return false;
        }

        $booked = new DateTimeImmutable($this->getTicketSystemWorkLogStartDate($entry));
        if ($started->getTimestamp() !== $booked->getTimestamp()) {
            return false;
        }

        return $this->getMyself()->matchesWorklogAuthor($workLog);
    }

    /**
     * @throws JiraApiException
     * @throws JiraApiInvalidResourceException
     * @throws JsonException                   when a response body is not JSON
     */
    public function createTicket(Entry $entry): mixed
    {
        $project = $entry->getProject();
        if (!$project instanceof Project) {
            throw new JiraApiException('Entry has no project', 400);
        }

        return $this->post(
            'issue/',
            [
                'fields' => [
                    'project' => [
                        // The setting may list several keys; a new mirror
                        // issue goes into the first one (#935).
                        'key' => $project->getInternalJiraProjectKeys()[0] ?? '',
                    ],
                    'summary' => $entry->getTicket(),
                    'description' => $entry->getTicketSystemIssueLink(),
                    'issuetype' => [
                        'name' => 'Task',
                    ],
                ],
            ],
        );
    }

    /**
     * we use POST to support very large queries.
     *
     * @param array<int, string> $fields
     *
     * @throws JiraApiException
     * @throws JiraApiInvalidResourceException
     * @throws JsonException                   when a response body is not JSON
     */
    public function searchTicket(string $jql, array $fields, int $limit = 1, int $startAt = 0): mixed
    {
        return $this->searchPage($jql, $fields, $limit, $startAt, true);
    }

    /**
     * One page of `POST search/`, the Jira Server/Data Center search; Jira Cloud
     * removed that endpoint, so Cloud code must not call this method. With $validateQuery false the body carries
     * `"validateQuery": false` (a JSON boolean; the string "warn" is rejected by
     * the request schema): Jira Server then answers a `key in (...)` list that
     * names a missing issue with the issues that exist instead of 400
     * "An issue with key ... does not exist" (measured on Jira Server 9.12.3).
     *
     * @param array<int, string> $fields
     *
     * @throws JiraApiException
     * @throws JiraApiInvalidResourceException
     * @throws JsonException                   when a response body is not JSON
     */
    protected function searchPage(string $jql, array $fields, int $limit, int $startAt, bool $validateQuery): mixed
    {
        $body = [
            'jql' => $jql,
            // A list, or json_encode() writes an object and Jira answers 400 (#1048).
            'fields' => array_values($fields),
            'maxResults' => $limit,
            'startAt' => $startAt,
        ];
        if (!$validateQuery) {
            $body['validateQuery'] = false;
        }

        return $this->post('search/', $body);
    }

    /**
     * Every issue a JQL search matches, read page by page over `startAt`.
     *
     * Jira Server/DC caps a page at its configured maximum whatever
     * `maxResults` asks for, so a page shorter than $pageSize is the
     * last one only when the response carries no `total` (#1083).
     *
     * $validateQuery false lets Jira Server ignore keys of missing issues in
     * the JQL (see searchPage()); only the export asks for it, every other
     * search keeps Jira's strict validation.
     *
     * @param array<int, string> $fields
     *
     * @throws JiraApiException                when a page carries no `issues` list, or the search does not end within MAX_SEARCH_PAGES pages
     * @throws JiraApiInvalidResourceException
     * @throws JsonException                   when a response body is not JSON
     *
     * @return list<object>
     */
    public function searchAllIssues(string $jql, array $fields, int $pageSize = 100, bool $validateQuery = true): array
    {
        $issues = [];
        $startAt = 0;

        for ($page = 0; $page < self::MAX_SEARCH_PAGES; ++$page) {
            $response = $this->searchPage($jql, $fields, $pageSize, $startAt, $validateQuery);

            $pageIssues = $this->requirePageIssues($response);
            foreach ($pageIssues as $issue) {
                if (is_object($issue)) {
                    $issues[] = $issue;
                }
            }

            $pageCount = count($pageIssues);
            $startAt += $pageCount;
            if ($this->isLastOffsetPage($pageCount, $pageSize, $startAt, $this->extractTotal($response))) {
                return $issues;
            }
        }

        throw new JiraApiException(sprintf('Jira search exceeded the page limit of %d pages: %s', self::MAX_SEARCH_PAGES, $jql));
    }

    /**
     * Whether an offset search has read its last page: the known `total` is
     * reached, or, without a `total`, the page came back short or empty.
     */
    private function isLastOffsetPage(int $pageCount, int $pageSize, int $startAt, ?int $total): bool
    {
        if (0 === $pageCount) {
            return true;
        }

        return null === $total ? $pageCount < $pageSize : $startAt >= $total;
    }

    /**
     * Checks existence of a ticket in Jira.
     *
     * @throws JiraApiException
     * @throws JsonException    when a response body is not JSON
     */
    public function doesTicketExist(string $sTicket): bool
    {
        return $this->doesResourceExist(sprintf('issue/%s', $sTicket));
    }

    /**
     * Get an array of ticket numbers that are subtickets of the given issue.
     *
     * @throws JiraApiException
     * @throws JiraApiInvalidResourceException
     * @throws JsonException                   when a response body is not JSON
     *
     * @return list<string>
     */
    public function getSubtickets(string $sTicket): array
    {
        if (!$this->doesTicketExist($sTicket)) {
            return [];
        }

        $response = $this->get('issue/' . $sTicket);

        // Convert response to DTO
        if (!is_object($response)) {
            return [];
        }

        $ticket = JiraIssue::fromApiResponse($response);
        $subtickets = $ticket->subtaskKeys;

        // Check for epic type tickets
        if ($ticket->isEpic()) {
            return array_merge($subtickets, $this->getEpicSubtickets($sTicket));
        }

        return $subtickets;
    }

    /**
     * Reads all worklogs of one issue (ADR-023 read path 3).
     *
     * @throws JiraApiException
     * @throws JiraApiInvalidResourceException
     * @throws JsonException                   when a response body is not JSON
     *
     * @return list<JiraWorkLog>
     */
    public function getIssueWorklogs(string $issueKey): array
    {
        return $this->readIssueWorklogs($issueKey, null) ?? [];
    }

    /**
     * The issue's worklogs, reading at most $maxPages pages of 1000. The list ends at the first
     * empty page, also one short of Jira's total.
     *
     * @throws JiraApiException
     * @throws JiraApiInvalidResourceException when the issue does not exist
     * @throws JsonException                   when a response body is not JSON
     *
     * @return list<JiraWorkLog>|null null when more pages remain than $maxPages
     */
    public function readIssueWorklogs(string $issueKey, ?int $maxPages): ?array
    {
        return $this->readIssueWorklogsCounted($issueKey, $maxPages)[0] ?? null;
    }

    /**
     * The issue's worklogs as readIssueWorklogs() reads them, and whether Jira listed as many as
     * its total (not when it reported none). An empty page can come before the total: Jira leaves out the worklogs the
     * token's user may not see, and its documentation does not say whether the total counts
     * them. A caller that concludes from a worklog's absence (#1110) needs the list complete.
     *
     * @throws JiraApiException
     * @throws JiraApiInvalidResourceException when the issue does not exist
     * @throws JsonException                   when a response body is not JSON
     *
     * @return array{list<JiraWorkLog>, bool}|null null when more pages remain than $maxPages
     */
    public function readIssueWorklogsCounted(string $issueKey, ?int $maxPages): ?array
    {
        $workLogs = [];
        $startAt = 0;
        $pages = 0;

        do {
            if (null !== $maxPages && $pages >= $maxPages) {
                return null;
            }

            ++$pages;
            [$page, $pageSize, $total] = $this->readWorklogPage($issueKey, $startAt);
            array_push($workLogs, ...$page);
            $startAt += $pageSize;
        } while ($pageSize > 0 && null !== $total && $startAt < $total);

        // Without a total the read ends after one page and cannot tell whether more follow.
        return [$workLogs, null !== $total && $startAt >= $total];
    }

    /**
     * One page of an issue's worklogs: the worklogs, the number of items the page listed, and
     * the total Jira reports (null when it reports none).
     *
     * @throws JiraApiException
     * @throws JiraApiInvalidResourceException
     * @throws JsonException
     *
     * @return array{list<JiraWorkLog>, int, ?int}
     */
    private function readWorklogPage(string $issueKey, int $startAt): array
    {
        $response = $this->get(sprintf('issue/%s/worklog?maxResults=1000&startAt=%d', $issueKey, $startAt));

        // A page without `worklogs` is no answer; read as "no worklogs" it
        // would make the issue's worklogs look deleted to sync and verify.
        // Its code is 502, an invalid answer from upstream, never a transport error.
        if (!is_object($response) || !isset($response->worklogs) || !is_array($response->worklogs)) {
            throw new JiraApiException(sprintf('Jira returned the worklogs of %s without a worklog list.', $issueKey), 502);
        }

        $workLogs = [];
        foreach ($response->worklogs as $workLog) {
            $read = is_object($workLog) ? JiraWorkLog::fromApiResponse($workLog) : null;
            // An item that is no worklog with an id is no answer either: left out, the page
            // would count as complete without it (#1110).
            if (!$read instanceof JiraWorkLog || !$read->hasValidId()) {
                throw new JiraApiException(sprintf('Jira returned a worklog of %s that cannot be read.', $issueKey), 502);
            }

            $workLogs[] = $read;
        }

        $total = isset($response->total) && is_numeric($response->total) ? (int) $response->total : null;

        return [$workLogs, count($response->worklogs), $total];
    }

    /**
     * JQL search returning issue keys only, paginated over `startAt` until exhausted
     * (ADR-023 read path 2). `truncated` is only set if the defensive page cap is hit
     * with results still pending — the normal path fetches every page.
     *
     * @throws JiraApiException
     * @throws JiraApiInvalidResourceException
     * @throws JsonException                   when a response body is not JSON
     */
    public function searchIssueKeysWithWorklogs(string $jql, int $limit = 500): JiraIssueKeySearchResult
    {
        $keys = [];
        $startAt = 0;
        $truncated = false;

        for ($page = 0;; ++$page) {
            $response = $this->searchTicket($jql, ['key'], $limit, $startAt);

            // A page without `issues` must not read as "no issue has a worklog":
            // sync and verify count a worklog missing from the remote read as
            // deleted in Jira unless the read reported a gap (RemoteReadGaps).
            $pageCount = count($this->requirePageIssues($response));
            foreach ($this->extractIssueKeys($response) as $key) {
                $keys[] = $key;
            }
            $startAt += $pageCount;

            // A page Jira Server capped below $limit is not the last page while the total is not reached (#1083).
            if ($this->isLastOffsetPage($pageCount, $limit, $startAt, $this->extractTotal($response))) {
                break;
            }

            // Defensive stop against a misbehaving API that never advances/terminates.
            if ($page + 1 >= self::MAX_SEARCH_PAGES) {
                $truncated = true;
                break;
            }
        }

        return new JiraIssueKeySearchResult($keys, $truncated);
    }

    /**
     * Pull the string issue keys out of a JQL-search response, tolerating any shape.
     *
     * @return list<string>
     */
    protected function extractIssueKeys(mixed $response): array
    {
        $keys = [];
        if (is_object($response) && isset($response->issues) && is_array($response->issues)) {
            foreach ($response->issues as $issue) {
                if (is_object($issue) && isset($issue->key) && is_string($issue->key)) {
                    $keys[] = $issue->key;
                }
            }
        }

        return $keys;
    }

    /**
     * The `issues` list of a search page. A response without one is no
     * search result, and reading it as an empty last page would hide that.
     *
     * @throws JiraApiException when the page carries no `issues` list
     *
     * @return array<mixed>
     */
    protected function requirePageIssues(mixed $response): array
    {
        if (!is_object($response) || !isset($response->issues) || !is_array($response->issues)) {
            throw new JiraApiException('Jira returned a search page without issues.');
        }

        return $response->issues;
    }

    /**
     * The offset-search `total`, or null when the endpoint omits it (e.g. Cloud `search/jql`).
     */
    protected function extractTotal(mixed $response): ?int
    {
        return is_object($response) && isset($response->total) && is_numeric($response->total)
            ? (int) $response->total
            : null;
    }

    /**
     * The Jira account behind the current token (GET myself) — for author filtering.
     *
     * @throws JiraApiException
     * @throws JiraApiInvalidResourceException
     * @throws JsonException                   when a response body is not JSON
     */
    public function getMyself(): JiraUserIdentity
    {
        $response = $this->get('myself');

        return JiraUserIdentity::fromApiResponse(is_object($response) ? $response : new stdClass());
    }

    /**
     * The worklogs of the given ids on this Jira, keyed by id (POST worklog/list). Jira lists
     * at most 1000 ids per call, so longer lists take one call per 1000. Jira leaves out a
     * worklog that is gone and one the user may not see.
     *
     * @param list<int> $worklogIds
     *
     * @throws JiraApiException
     * @throws JsonException    when a response body is not JSON
     *
     * @return array<int, JiraWorkLog>
     */
    public function getWorklogsByIds(array $worklogIds): array
    {
        $worklogs = [];
        foreach (array_chunk($worklogIds, self::WORKLOG_LIST_MAX_IDS) as $chunk) {
            foreach ($this->getResponseArray(self::WORKLOG_LIST_URL, ['ids' => $chunk]) as $listed) {
                $worklog = JiraWorkLog::fromApiResponse($listed);
                if (null !== $worklog->id) {
                    $worklogs[$worklog->id] = $worklog;
                }
            }
        }

        return $worklogs;
    }

    /**
     * Single worklog read — the lease comparand (ADR-023 §1). Null when the worklog is gone.
     *
     * @throws JiraApiException
     * @throws JsonException    when a response body is not JSON
     */
    public function getIssueWorklog(string $issueKey, int $worklogId): ?JiraWorkLog
    {
        try {
            $response = $this->get(sprintf(JiraWorkLogService::WORKLOG_ITEM_URL_TEMPLATE, $issueKey, $worklogId));
        } catch (JiraApiInvalidResourceException) {
            return null;
        }

        return is_object($response) ? JiraWorkLog::fromApiResponse($response) : null;
    }

    /**
     * GET a tenant-absolute path (leading slash) through the OAuth1-signed
     * client, bypassing the /rest/api/latest/ base so sibling REST namespaces
     * on the same tenant — notably Tempo's /rest/tempo-accounts/… (ADR-026) —
     * are reachable with the same token. Guzzle resolves an absolute path
     * against the base host, replacing the base path; the OAuth1 middleware
     * signs the effective URL. Returns the json-decoded body (an object or a
     * list, depending on the endpoint).
     *
     * @throws JiraApiException
     * @throws JiraApiInvalidResourceException
     * @throws JsonException                   when a response body is not JSON
     */
    public function getFromTenant(string $absolutePath): mixed
    {
        try {
            $response = $this->getClient()->request('GET', $absolutePath);
        } catch (GuzzleException $guzzleException) {
            if (401 === $guzzleException->getCode()) {
                $this->throwUnauthorizedRedirect();
            }

            if (404 === $guzzleException->getCode()) {
                throw new JiraApiInvalidResourceException(self::MSG_RESOURCE_NOT_AVAILABLE . $absolutePath . ')', 404, null, $guzzleException);
            }

            throw new JiraApiException(self::MSG_UNKNOWN_GUZZLE_EXCEPTION . $guzzleException->getMessage(), $guzzleException->getCode(), null, $guzzleException);
        }

        return json_decode((string) $response->getBody(), false, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Fetch a Jira project's id, name and (optional) category name via the
     * OAuth1-signed client, for ADR-026 customer derivation. Null when the key
     * is not a project (404) or the response lacks a usable id/name.
     *
     * @throws JiraApiException
     * @throws JsonException    when a response body is not JSON
     *
     * @return array{id: int, name: string, categoryName: string|null}|null
     */
    public function getProjectInfo(string $key): ?array
    {
        try {
            $response = $this->get(sprintf('project/%s', $key));
        } catch (JiraApiInvalidResourceException) {
            return null;
        }

        if (!is_object($response) || !isset($response->id, $response->name)
            || !is_numeric($response->id) || !is_string($response->name)) {
            return null;
        }

        $categoryName = null;
        if (isset($response->projectCategory)
            && is_object($response->projectCategory)
            && isset($response->projectCategory->name)
            && is_string($response->projectCategory->name)) {
            $categoryName = $response->projectCategory->name;
        }

        return [
            'id' => (int) $response->id,
            'name' => $response->name,
            'categoryName' => $categoryName,
        ];
    }

    /**
     * Collects the issues linked to an epic including their nested subtasks.
     *
     * @throws JiraApiException
     * @throws JiraApiInvalidResourceException
     * @throws JsonException                   when a response body is not JSON
     *
     * @return list<string>
     */
    private function getEpicSubtickets(string $sTicket): array
    {
        $subtickets = [];
        $epicSearchResult = JiraSearchResult::fromApiResponse((object) [
            'issues' => $this->searchAllIssues('"Epic Link" = ' . $sTicket, ['key', 'subtasks']),
        ]);

        foreach ($epicSearchResult->issues as $epicSubtask) {
            if (null !== $epicSubtask->key) {
                $subtickets[] = $epicSubtask->key;

                // Add nested subtasks
                foreach ($epicSubtask->subtaskKeys as $nestedKey) {
                    $subtickets[] = $nestedKey;
                }
            }
        }

        return $subtickets;
    }

    /**
     * Checks existence of a work log entry in Jira.
     *
     * @throws JiraApiException
     * @throws JsonException    when a response body is not JSON
     */
    protected function doesWorkLogExist(string $sTicket, int $workLogId): bool
    {
        return $this->doesResourceExist(sprintf(JiraWorkLogService::WORKLOG_ITEM_URL_TEMPLATE, $sTicket, $workLogId));
    }

    /**
     * Checks existence of a Jira resource.
     *
     * @throws JiraApiException
     * @throws JsonException    when a response body is not JSON
     */
    protected function doesResourceExist(string $url): bool
    {
        try {
            $this->get($url);
        } catch (JiraApiInvalidResourceException) {
            return false;
        }

        return true;
    }

    /**
     * Puts every later getResponse() and getResponseArray() request of this API (the GET, POST,
     * PUT and DELETE of the REST resources) under CONNECT_TIMEOUT and REQUEST_TIMEOUT, for a
     * caller working under a lease (#1110: the reconciler of lost worklog creates) and for the
     * save of an entry, whose answer waits for Jira. While a JiraRequestDeadline runs, a request has
     * less time than REQUEST_TIMEOUT.
     */
    public function boundRequests(): static
    {
        $this->boundRequests = true;

        return $this;
    }

    /**
     * The request options limiting its time, when bounded.
     *
     * @throws JiraApiException when the web request has no time left for one
     *
     * @return array{connect_timeout?: int, timeout?: int}
     */
    protected function timeLimits(bool $bounded = false): array
    {
        if (!$bounded && !$this->boundRequests) {
            return [];
        }

        return ['connect_timeout' => self::CONNECT_TIMEOUT, 'timeout' => $this->jiraRequestDeadline?->requestSeconds() ?? self::REQUEST_TIMEOUT];
    }

    /**
     * Execute GET request and return response as simple object.
     *
     * @throws JiraApiException
     * @throws JiraApiInvalidResourceException
     * @throws JsonException                   when a response body is not JSON
     */
    protected function get(string $url): mixed
    {
        return $this->getResponse('GET', $url);
    }

    /**
     * Execute POST request and return response as simple object.
     *
     * @param array<string, mixed> $data
     *
     * @throws JiraApiException
     * @throws JiraApiInvalidResourceException
     * @throws JsonException                   when a response body is not JSON
     */
    protected function post(string $url, array $data = []): object
    {
        return $this->getResponse('POST', $url, $data);
    }

    /**
     * Execute PUT request and return response as simple object.
     *
     * @param array<string, mixed> $data
     *
     * @throws JiraApiException
     * @throws JiraApiInvalidResourceException
     * @throws JsonException                   when a response body is not JSON
     */
    protected function put(string $url, array $data = []): object
    {
        return $this->getResponse('PUT', $url, $data);
    }

    /**
     * @throws JiraApiException
     * @throws JiraApiInvalidResourceException
     * @throws JsonException                   when a response body is not JSON
     */
    protected function delete(string $url): object
    {
        return $this->getResponse('DELETE', $url);
    }

    /**
     * Get Response of Jira-API request.
     *
     * @param array<string, mixed> $data
     *
     * @throws JiraApiException
     * @throws JiraApiInvalidResourceException
     * @throws JsonException                   when a response body is not JSON
     */
    protected function getResponse(string $method, string $url, array $data = [], bool $bounded = false): object
    {
        $additionalParameter = [];
        if ([] !== $data) {
            $additionalParameter = [
                'headers' => [
                    'Content-Type' => 'application/json',
                ],
                'body' => json_encode($data, JSON_THROW_ON_ERROR),
            ];
        }

        try {
            // The client first: a Jira Cloud token refresh takes from the time of JiraRequestDeadline.
            $client = $this->getClient();
            $response = $client->request($method, $url, $this->timeLimits($bounded) + $additionalParameter);
        } catch (GuzzleException $guzzleException) {
            if (401 === $guzzleException->getCode()) {
                $this->throwUnauthorizedRedirect();
            } elseif (404 === $guzzleException->getCode()) {
                $message = self::MSG_RESOURCE_NOT_AVAILABLE . $url . ')';
                throw new JiraApiInvalidResourceException($message, 404, null, $guzzleException);
            } else {
                throw new JiraApiException(self::MSG_UNKNOWN_GUZZLE_EXCEPTION . $guzzleException->getMessage(), $guzzleException->getCode(), null, $guzzleException);
            }
        }

        // A worklog DELETE answers 204 No Content; decoding that empty body would throw after
        // the request already succeeded. Only a 204 may be empty: an empty 200 on a read (a
        // proxy or gateway page) must still fail, or callers would take it as "no data" —
        // the worklog sync would then see no remote worklogs and delete local entries.
        $body = (string) $response->getBody();
        if ('' === $body && 204 === $response->getStatusCode()) {
            return new stdClass();
        }

        $decoded = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
        if (!is_object($decoded)) {
            throw new JiraApiException('Unexpected non-object response from Jira API', 500);
        }

        return $decoded;
    }

    /**
     * Like getResponse(), for endpoints returning a JSON array (e.g. POST worklog/list).
     *
     * @param array<string, mixed> $data
     *
     * @throws JiraApiException
     * @throws JiraApiInvalidResourceException
     * @throws JsonException                   when a response body is not JSON
     *
     * @return list<object>
     */
    protected function getResponseArray(string $url, array $data = []): array
    {
        $additionalParameter = [];
        if ([] !== $data) {
            $additionalParameter = [
                'headers' => [
                    'Content-Type' => 'application/json',
                ],
                'body' => json_encode($data, JSON_THROW_ON_ERROR),
            ];
        }

        try {
            $client = $this->getClient();
            $response = $client->request('POST', $url, $this->timeLimits() + $additionalParameter);
        } catch (GuzzleException $guzzleException) {
            if (401 === $guzzleException->getCode()) {
                $this->throwUnauthorizedRedirect();
            } elseif (404 === $guzzleException->getCode()) {
                $message = self::MSG_RESOURCE_NOT_AVAILABLE . $url . ')';
                throw new JiraApiInvalidResourceException($message, 404, null, $guzzleException);
            } else {
                throw new JiraApiException(self::MSG_UNKNOWN_GUZZLE_EXCEPTION . $guzzleException->getMessage(), $guzzleException->getCode(), null, $guzzleException);
            }
        }

        $decoded = json_decode((string) $response->getBody(), false, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            // Read as "no rows", an error object would tell a caller that nothing exists.
            throw new JiraApiException('Unexpected non-list response from Jira API', 500);
        }

        return array_values(array_filter($decoded, is_object(...)));
    }

    /**
     * Stores access token and token secret to Database.
     *
     * @return array{oauth_token_secret:string,oauth_token:string}
     */
    protected function storeToken(
        #[SensitiveParameter] string $tokenSecret,
        #[SensitiveParameter] string $accessToken = 'token_request_unfinished',
        bool $avoidConnection = false,
    ): array {
        $repository = $this->managerRegistry->getRepository(UserTicketsystem::class);
        $userTicketSystem = $repository->findOneBy([
            'user' => $this->user,
            'ticketSystem' => $this->ticketSystem,
        ]);

        if (!$userTicketSystem instanceof UserTicketsystem) {
            $userTicketSystem = new UserTicketsystem();
            $userTicketSystem->setUser($this->user)
                ->setTicketSystem($this->ticketSystem);
            // getToken() reads through the user's collection; without this a first
            // connection would not see its own token within the same request
            // (the callback books the pending worklogs right after the exchange).
            $this->user->getUserTicketsystems()->add($userTicketSystem);
        }

        // Encrypt at rest (AES-256-GCM); reads decrypt in getToken()/getTokenSecret().
        $userTicketSystem->setTokenSecret($this->tokenEncryptionService->encryptToken($tokenSecret))
            ->setAccessToken($this->tokenEncryptionService->encryptToken($accessToken))
            ->setAvoidConnection($avoidConnection);

        $objectManager = $this->managerRegistry->getManager();
        $objectManager->persist($userTicketSystem);
        $objectManager->flush();

        // Return the plaintext the caller passed in, not the encrypted stored value,
        // so an immediate post-store request still uses a usable token.
        return [
            'oauth_token_secret' => $tokenSecret,
            'oauth_token' => $accessToken,
        ];
    }

    protected function getJiraBaseUrl(): string
    {
        return rtrim($this->ticketSystem->getUrl(), '/');
    }

    protected function getTokenSecret(): string
    {
        return $this->decryptStored($this->user->getTicketSystemAccessTokenSecret($this->ticketSystem) ?? '');
    }

    protected function getToken(): string
    {
        return $this->decryptStored($this->user->getTicketSystemAccessToken($this->ticketSystem) ?? '');
    }

    /**
     * Decrypts a stored OAuth token, transparently passing through legacy
     * unencrypted values written before encryption-at-rest was added.
     */
    protected function decryptStored(string $stored): string
    {
        if ('' === $stored) {
            return '';
        }

        try {
            return $this->tokenEncryptionService->decryptToken($stored);
        } catch (Exception) {
            return $stored;
        }
    }

    protected function getJiraApiUrl(): string
    {
        return $this->getJiraBaseUrl() . $this->jiraApiUrl;
    }

    protected function getOAuthRequestUrl(): string
    {
        return $this->getJiraBaseUrl() . $this->oAuthRequestUrl;
    }

    protected function getOAuthCallbackUrl(): string
    {
        return $this->oAuthCallbackUrl . '?tsid=' . $this->ticketSystem->getId();
    }

    protected function getOAuthAccessUrl(): string
    {
        return $this->getJiraBaseUrl() . $this->oAuthAccessUrl;
    }

    protected function getOAuthAuthUrl(#[SensitiveParameter] string $oAuthToken): string
    {
        return $this->getJiraBaseUrl() . $this->oAuthAuthUrl . '?oauth_token=' . $oAuthToken;
    }

    protected function getOAuthConsumerSecret(): string
    {
        return $this->ticketSystem->getOauthConsumerSecret() ?? '';
    }

    protected function getOAuthConsumerKey(): string
    {
        return $this->ticketSystem->getOauthConsumerKey() ?? '';
    }

    /**
     * Returns work log entry description for ticket system.
     */
    protected function getTicketSystemWorkLogComment(Entry $entry): string
    {
        $activity = $entry->getActivity() instanceof Activity
            ? $entry->getActivity()->getName()
            : 'no activity specified';

        $description = $entry->getDescription();
        if ('' === $description || '0' === $description) {
            $description = 'no description given';
        }

        return '#' . $entry->getId() . ': ' . $activity . ': ' . $description;
    }

    /**
     * Returns work log entry start date formatted for Jira API.
     * "2016-02-17T14:35:51.000+0100".
     */
    protected function getTicketSystemWorkLogStartDate(Entry $entry): string
    {
        $startDate = DateTime::createFromInterface($entry->getDay());
        $startDate->setTime(
            (int) $entry->getStart()->format('H'),
            (int) $entry->getStart()->format('i'),
        );

        return $startDate->format('Y-m-d\TH:i:s.000O');
    }

    /**
     * Checks if Jira interaction for user and ticket system should take place.
     */
    protected function checkUserTicketSystem(): bool
    {
        $repository = $this->managerRegistry->getRepository(UserTicketsystem::class);
        $result = $repository->findOneBy([
            'user' => $this->user,
            'ticketSystem' => $this->ticketSystem,
        ]);
        $userTicketSystem = $result instanceof UserTicketsystem ? $result : null;

        return $this->ticketSystem->getBookTime()
            && (!$userTicketSystem instanceof UserTicketsystem || !$userTicketSystem->getAvoidConnection());
    }

    /**
     * Throws the exception that tells the user to (re)connect Jira.
     *
     * The URL is TimeTracker's connect route, not a Jira authorize URL: the
     * connect route issues the request token and binds it to the session, and
     * the callback accepts no other. Nothing is fetched here, so the notice
     * does not depend on Jira answering a request-token call.
     *
     * @throws JiraApiUnauthorizedException
     */
    protected function throwUnauthorizedRedirect(?Throwable $throwable = null): never
    {
        $connectUrl = $this->router->generate(
            'jiraConnect',
            ['ticketSystem' => $this->ticketSystem->getId()],
            UrlGeneratorInterface::ABSOLUTE_URL,
        );

        throw new JiraApiUnauthorizedException('401 - Unauthorized. Please authorize: ' . $connectUrl, 401, $connectUrl, $throwable);
    }
}
