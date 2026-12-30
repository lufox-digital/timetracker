<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Security\ApiToken;

use App\Security\BearerChallenge;
use App\Service\Oauth\OAuthMetadata;
use Override;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * The 401 of the token firewall. On the MCP endpoint it names the metadata from
 * which a client learns how to get a token (ADR-030); elsewhere it says whether
 * the token was refused.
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
        if (OAuthMetadata::isResource($request)) {
            return new JsonResponse(
                ['error' => 'Unauthorized'],
                Response::HTTP_UNAUTHORIZED,
                ['WWW-Authenticate' => $this->metadata->challenge($request, $invalidToken)],
            );
        }

        return new JsonResponse(
            ['error' => 'Unauthorized', 'message' => $invalidToken ? 'The API token is not valid.' : 'You need to login.'],
            Response::HTTP_UNAUTHORIZED,
            ['WWW-Authenticate' => $invalidToken ? BearerChallenge::INVALID_TOKEN : BearerChallenge::LOGIN_REQUIRED],
        );
    }
}
