<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Oauth;

use App\Entity\User;
use App\Service\Oauth\Entity\UserEntity;
use App\ValueObject\ApiScope;
use DateInterval;
use Doctrine\DBAL\Connection;
use GuzzleHttp\Psr7\HttpFactory;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\RefreshTokenGrant;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Throwable;

use function array_filter;
use function array_map;
use function array_values;
use function implode;
use function in_array;
use function is_string;
use function mb_substr;
use function parse_url;
use function rawurlencode;
use function sprintf;
use function str_contains;

/**
 * The OAuth 2.1 authorization server for the MCP endpoint (ADR-030). The protocol
 * is league/oauth2-server; this class adds what MCP asks for on top (the resource
 * parameter of RFC 8707, the issuer in the redirect of RFC 9207) and keeps the
 * library's types away from the controllers.
 */
final readonly class OAuthServer
{
    private const string CODE_LIFETIME = 'PT5M';

    private const string ACCESS_TOKEN_LIFETIME = 'PT1H';

    private const string REFRESH_TOKEN_LIFETIME = 'P30D';

    private const int MAX_HINT_LENGTH = 255;

    public function __construct(
        private ClientRegistry $clients,
        private ClientRepository $clientRepository,
        private ScopeRepository $scopeRepository,
        private TokenStore $tokenStore,
        private OAuthMetadata $metadata,
        private Connection $connection,
        private LoggerInterface $logger,
        #[Autowire(param: 'app.encryption_key')]
        #[SensitiveParameter]
        private string $encryptionKey,
    ) {
    }

    /**
     * What the client asks the user for, or the redirect that tells the client why
     * its request is refused.
     *
     * @throws BadRequestHttpException when the client or its redirect URI cannot be
     *                                 trusted, so that nothing may be sent there
     */
    public function describe(Request $request): ConsentRequest|RedirectResponse
    {
        try {
            $authorization = $this->authorizationRequest($this->server(), $request);
        } catch (OAuthServerException $exception) {
            return $this->authorizationError($exception, $request);
        }

        $client = $authorization->getClient();
        $origin = $this->origin($this->redirectUri($authorization));

        return new ConsentRequest(
            $client->getName(),
            $client->getIdentifier(),
            $origin,
            !str_contains($origin, 'https://'),
            $this->scopeNames($authorization->getScopes()),
        );
    }

    /**
     * Sends the user back to the client: with a code for the scopes the user left
     * ticked, or with access_denied when there are none.
     *
     * @param list<string> $grantedScopes
     *
     * @throws BadRequestHttpException as describe()
     */
    public function decide(Request $request, User $user, array $grantedScopes): RedirectResponse
    {
        try {
            $server = $this->server();
            $authorization = $this->authorizationRequest($server, $request);
            $scopes = array_values(array_filter(
                $authorization->getScopes(),
                static fn (ScopeEntityInterface $scope): bool => in_array($scope->getIdentifier(), $grantedScopes, true),
            ));

            $authorization->setUser(new UserEntity((string) ($user->getId() ?? throw new LogicException('A signed-in user is stored.'))));
            $authorization->setScopes($scopes);
            $authorization->setAuthorizationApproved([] !== $scopes);

            return $this->redirect($server->completeAuthorizationRequest($authorization, $this->emptyResponse()), $request);
        } catch (OAuthServerException $exception) {
            return $this->authorizationError($exception, $request);
        }
    }

    /**
     * The token endpoint: redeems a code or a refresh token.
     */
    public function token(Request $request): Response
    {
        $psrRequest = $this->psrRequest($request);

        // One transaction for check, use and issue, so that of two requests with the
        // same code or refresh token the second one sees it used. A refusal commits:
        // it can carry the revocation of a connection. READ COMMITTED, because MariaDB
        // answers the second request's lock with error 1020 when the row has changed
        // since the snapshot a REPEATABLE READ transaction took with its first read.
        if (!$this->connection->isTransactionActive()) {
            $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }

        $refusal = null;
        $this->connection->beginTransaction();
        try {
            try {
                // The body as the library reads it: it accepts JSON as well as a form.
                $this->assertResource((array) $psrRequest->getParsedBody(), $request);
                $response = $this->server()->respondToAccessTokenRequest($psrRequest, $this->emptyResponse());
            } catch (OAuthServerException $exception) {
                $refusal = $exception;
                $response = $exception->generateHttpResponse($this->emptyResponse());
            }

            $this->connection->commit();
        } catch (Throwable $throwable) {
            $this->connection->rollBack();

            throw $throwable;
        }

        // After the commit, so that a failure to log does not undo what the refusal changed.
        if ($refusal instanceof OAuthServerException) {
            $this->logger->notice('OAuth token request refused.', [
                'error' => $refusal->getErrorType(),
                'hint' => $this->loggableHint($refusal),
            ]);
        }

        $answer = new HttpFoundationFactory()->createResponse($response);
        $answer->headers->set('Cache-Control', 'no-store');

        return $answer;
    }

    /**
     * @throws OAuthServerException
     */
    private function authorizationRequest(AuthorizationServer $server, Request $request): AuthorizationRequestInterface
    {
        $clientId = $request->query->all()['client_id'] ?? null;
        $psrRequest = $this->psrRequest($request);
        if (!is_string($clientId)) {
            throw OAuthServerException::invalidRequest('client_id');
        }

        if (!$this->clients->register($clientId)) {
            // The registry has logged why.
            throw new BadRequestHttpException('The client is not accepted.');
        }

        $authorization = $server->validateAuthorizationRequest($psrRequest);
        // After the redirect URI was checked, so the refusal can go to the client.
        $this->assertResource($request->query->all(), $request, $this->redirectUri($authorization), $authorization->getState());

        return $authorization;
    }

    /**
     * Tokens are valid for the MCP endpoint only, so a client that names another
     * resource (RFC 8707) must not get one.
     *
     * @param array<mixed> $parameters
     *
     * @throws OAuthServerException
     */
    private function assertResource(array $parameters, Request $request, ?string $redirectUri = null, ?string $state = null): void
    {
        $resource = $parameters['resource'] ?? null;
        if (null === $resource || $resource === $this->metadata->resource($request)) {
            return;
        }

        if (null !== $redirectUri && null !== $state) {
            $redirectUri = $this->withParameter($redirectUri, 'state', $state);
        }

        throw new OAuthServerException('The requested resource is not served here.', 0, 'invalid_target', Response::HTTP_BAD_REQUEST, null, $redirectUri);
    }

    /**
     * @throws BadRequestHttpException
     */
    private function authorizationError(OAuthServerException $exception, Request $request): RedirectResponse
    {
        // access_denied is the user's own decision, not a refusal.
        if ('access_denied' !== $exception->getErrorType()) {
            $query = $request->query->all();
            $this->logger->notice('OAuth authorization request refused.', [
                'client_id' => LoggableUrl::from($query['client_id'] ?? null),
                'redirect_uri' => LoggableUrl::from($query['redirect_uri'] ?? null),
                'resource' => LoggableUrl::from($query['resource'] ?? null),
                'error' => $exception->getErrorType(),
                'hint' => $this->loggableHint($exception),
            ]);
        }

        if (!$exception->hasRedirect()) {
            throw new BadRequestHttpException($exception->getHint() ?? $exception->getMessage(), $exception);
        }

        return $this->redirect($exception->generateHttpResponse($this->emptyResponse()), $request);
    }

    /**
     * The library puts the scope from the request into the hint. It can be anything,
     * also a token sent in the wrong field.
     */
    private function loggableHint(OAuthServerException $exception): string
    {
        if ('invalid_scope' === $exception->getErrorType()) {
            return 'A requested scope is not offered or not granted.';
        }

        return mb_substr($exception->getHint() ?? '', 0, self::MAX_HINT_LENGTH);
    }

    private function redirect(ResponseInterface $response, Request $request): RedirectResponse
    {
        return new RedirectResponse($this->withParameter($response->getHeaderLine('Location'), 'iss', $this->metadata->issuer($request)));
    }

    private function withParameter(string $uri, string $name, string $value): string
    {
        return sprintf('%s%s%s=%s', $uri, str_contains($uri, '?') ? '&' : '?', $name, rawurlencode($value));
    }

    private function redirectUri(AuthorizationRequestInterface $authorization): string
    {
        // Without a redirect_uri parameter the client has exactly one registered.
        return $authorization->getRedirectUri() ?? implode('', (array) $authorization->getClient()->getRedirectUri());
    }

    private function origin(string $uri): string
    {
        $parts = parse_url($uri);
        if (!isset($parts['scheme'], $parts['host'])) {
            throw new LogicException('A registered redirect URI has a scheme and a host.');
        }

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * @param array<ScopeEntityInterface> $scopes
     *
     * @return list<string>
     */
    private function scopeNames(array $scopes): array
    {
        return array_values(array_map(static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(), $scopes));
    }

    private function server(): AuthorizationServer
    {
        $refreshTokenLifetime = new DateInterval(self::REFRESH_TOKEN_LIFETIME);
        $accessTokenLifetime = new DateInterval(self::ACCESS_TOKEN_LIFETIME);

        $server = new AuthorizationServer(
            $this->clientRepository,
            $this->tokenStore,
            $this->scopeRepository,
            new UnusedSigningKey(),
            PayloadKey::fromSecret($this->encryptionKey),
            new ScopedBearerTokenResponse(),
        );
        $server->setDefaultScope(implode(' ', ApiScope::MCP_DEFAULT));

        $codeGrant = new PkceAuthCodeGrant($this->tokenStore, $this->tokenStore, new DateInterval(self::CODE_LIFETIME));
        $codeGrant->setRefreshTokenTTL($refreshTokenLifetime);
        $server->enableGrantType($codeGrant, $accessTokenLifetime);

        $refreshGrant = new RefreshTokenGrant($this->tokenStore);
        $refreshGrant->setRefreshTokenTTL($refreshTokenLifetime);
        $server->enableGrantType($refreshGrant, $accessTokenLifetime);

        return $server;
    }

    private function psrRequest(Request $request): ServerRequestInterface
    {
        $factory = new HttpFactory();

        return new PsrHttpFactory($factory, $factory, $factory, $factory)->createRequest($request);
    }

    private function emptyResponse(): ResponseInterface
    {
        return new HttpFactory()->createResponse();
    }
}
