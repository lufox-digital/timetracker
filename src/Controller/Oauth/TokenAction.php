<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Controller\Oauth;

use App\Service\Oauth\OAuthServer;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The OAuth token endpoint (ADR-030). Public: the caller proves itself with the
 * code and its PKCE verifier, or with a refresh token.
 */
#[AsController]
final readonly class TokenAction
{
    public function __construct(private OAuthServer $server)
    {
    }

    #[Route(path: '/oauth/token', name: 'oauth_token', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        return $this->server->token($request);
    }
}
