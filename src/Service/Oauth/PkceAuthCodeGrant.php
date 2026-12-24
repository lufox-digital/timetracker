<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Oauth;

use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\RedirectUriValidators\RedirectUriValidator;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use Override;
use Psr\Http\Message\ServerRequestInterface;

use function array_filter;
use function array_map;
use function parse_url;
use function preg_match;
use function strlen;
use function substr;

/**
 * The library's authorization-code grant with two differences: PKCE only with
 * S256, and `http://localhost` treated as a loopback address whose port is free.
 * Command-line clients listen on a random port, and Claude Code registers
 * `localhost` next to `127.0.0.1`; the library exempts only the IP addresses.
 */
final class PkceAuthCodeGrant extends AuthCodeGrant
{
    #[Override]
    public function validateAuthorizationRequest(ServerRequestInterface $request): AuthorizationRequestInterface
    {
        // The check below covers a missing challenge too. The library's own check would
        // not tell the client, although its redirect URI is valid by then.
        $this->disableRequireCodeChallengeForPublicClients();
        $authorizationRequest = parent::validateAuthorizationRequest($request);
        if ('S256' === $authorizationRequest->getCodeChallengeMethod()) {
            return $authorizationRequest;
        }

        $state = $authorizationRequest->getState();

        throw new OAuthServerException('PKCE with the method S256 is required.', 3, 'invalid_request', 400, 'Only S256 is supported.', $this->makeRedirectUri($authorizationRequest->getRedirectUri() ?? $this->getClientRedirectUri($authorizationRequest->getClient()), null === $state ? [] : ['state' => $state]));
    }

    #[Override]
    protected function validateRedirectUri(string $redirectUri, ClientEntityInterface $client, ServerRequestInterface $request): void
    {
        // The comparison ignores the port of a loopback address, so also one above 65535.
        if (false === parse_url($redirectUri)) {
            throw OAuthServerException::invalidClient($request);
        }

        if (self::isLocalhost($redirectUri)) {
            // Compared as 127.0.0.1, but only against what is registered for localhost.
            $registered = array_filter((array) $client->getRedirectUri(), self::isLocalhost(...));
            if (new RedirectUriValidator(array_map(self::asLoopbackIp(...), $registered))->validateRedirectUri(self::asLoopbackIp($redirectUri))) {
                return;
            }
        }

        parent::validateRedirectUri($redirectUri, $client, $request);
    }

    private static function isLocalhost(string $uri): bool
    {
        return 1 === preg_match('~^http://localhost(?=[:/]|$)~', $uri);
    }

    private static function asLoopbackIp(string $uri): string
    {
        return 'http://127.0.0.1' . substr($uri, strlen('http://localhost'));
    }
}
