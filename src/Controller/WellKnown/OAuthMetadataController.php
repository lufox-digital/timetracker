<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Controller\WellKnown;

use App\Service\Oauth\OAuthMetadata;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The documents an MCP client reads before it asks for a token (ADR-030). Public,
 * like the other well-known URIs.
 */
final class OAuthMetadataController extends AbstractController
{
    public function __construct(private readonly OAuthMetadata $metadata)
    {
    }

    /**
     * RFC 9728. Clients try the address with the resource path first, then the root.
     */
    #[Route(path: '/.well-known/oauth-protected-resource/mcp', name: 'well_known_oauth_protected_resource_mcp', methods: ['GET'])]
    #[Route(path: '/.well-known/oauth-protected-resource', name: 'well_known_oauth_protected_resource', methods: ['GET'])]
    public function protectedResource(Request $request): JsonResponse
    {
        return new JsonResponse($this->metadata->protectedResource($request));
    }

    /**
     * RFC 8414.
     */
    #[Route(path: '/.well-known/oauth-authorization-server', name: 'well_known_oauth_authorization_server', methods: ['GET'])]
    public function authorizationServer(Request $request): JsonResponse
    {
        return new JsonResponse($this->metadata->authorizationServer($request));
    }
}
