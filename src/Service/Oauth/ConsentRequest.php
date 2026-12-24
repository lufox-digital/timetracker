<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Oauth;

/**
 * A valid authorization request, as the consent page shows it.
 */
final readonly class ConsentRequest
{
    /**
     * @param string       $redirectOrigin scheme, host and port the browser is sent back to
     * @param list<string> $scopes
     */
    public function __construct(
        public string $clientName,
        public string $clientId,
        public string $redirectOrigin,
        public bool $redirectsToThisComputer,
        public array $scopes,
    ) {
    }
}
