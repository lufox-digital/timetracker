<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Security\ApiToken;

use App\Service\Oauth\OAuthMetadata;
use Override;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * The 401 of the token firewall. On the MCP endpoint it names the metadata from
 * which a client learns how to get a token (ADR-030).
 */
final readonly class McpEntryPoint implements AuthenticationEntryPointInterface
{
    public function __construct(private OAuthMetadata $metadata)
    {
    }

    #[Override]
    public function start(Request $request, ?AuthenticationException $authException = null): JsonResponse
    {
        return $this->unauthorized($request, invalidToken: false);
    }

    public function unauthorized(Request $request, bool $invalidToken): JsonResponse
    {
        $response = new JsonResponse(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
        if (OAuthMetadata::isResource($request)) {
            $response->headers->set('WWW-Authenticate', $this->metadata->challenge($request, $invalidToken));
        }

        return $response;
    }
}
