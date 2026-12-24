<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Oauth;

use App\ValueObject\ApiScope;
use Symfony\Component\HttpFoundation\Request;

use function array_diff;
use function array_values;
use function implode;
use function rawurldecode;
use function sprintf;

/**
 * What the OAuth server says about itself (ADR-030): the metadata documents of
 * RFC 8414 and RFC 9728 and the challenge that points a client to them.
 */
final readonly class OAuthMetadata
{
    private const string RESOURCE_PATH = '/mcp';

    /**
     * Whether the request goes to the MCP endpoint. The router matches the decoded
     * path, so `/%6Dcp` is that endpoint too.
     */
    public static function isResource(Request $request): bool
    {
        return self::RESOURCE_PATH === rawurldecode($request->getPathInfo());
    }

    public function issuer(Request $request): string
    {
        return $request->getSchemeAndHttpHost();
    }

    /**
     * The one resource tokens are issued for.
     */
    public function resource(Request $request): string
    {
        return $this->issuer($request) . self::RESOURCE_PATH;
    }

    /**
     * Protected resource metadata (RFC 9728).
     *
     * @return array{resource: string, authorization_servers: list<string>, scopes_supported: list<string>, bearer_methods_supported: list<string>}
     */
    public function protectedResource(Request $request): array
    {
        return [
            'resource' => $this->resource($request),
            'authorization_servers' => [$this->issuer($request)],
            'scopes_supported' => ApiScope::MCP_DEFAULT,
            'bearer_methods_supported' => ['header'],
        ];
    }

    /**
     * Authorization server metadata (RFC 8414).
     *
     * @return array<string, bool|string|list<string>>
     */
    public function authorizationServer(Request $request): array
    {
        $issuer = $this->issuer($request);

        return [
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer . '/oauth/authorize',
            'token_endpoint' => $issuer . '/oauth/token',
            'scopes_supported' => array_values(array_diff(ApiScope::all(), [ApiScope::WILDCARD])),
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'code_challenge_methods_supported' => ['S256'],
            'client_id_metadata_document_supported' => true,
            'authorization_response_iss_parameter_supported' => true,
        ];
    }

    /**
     * The WWW-Authenticate value of a 401 on the MCP endpoint. An error is named
     * only when the request carried a token (RFC 6750 §3.1).
     */
    public function challenge(Request $request, bool $invalidToken): string
    {
        return sprintf(
            'Bearer %sresource_metadata="%s/.well-known/oauth-protected-resource%s", scope="%s"',
            $invalidToken ? 'error="invalid_token", ' : '',
            $this->issuer($request),
            self::RESOURCE_PATH,
            implode(' ', ApiScope::MCP_DEFAULT),
        );
    }
}
