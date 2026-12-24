<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Mcp;

use App\ValueObject\ApiScope;
use PHPUnit\Framework\TestCase;

use function array_diff;
use function array_unique;
use function dirname;
use function file_get_contents;
use function glob;
use function preg_match_all;

/**
 * The scopes an OAuth client is offered by default (ADR-030) have to follow the
 * tools: exactly what the tools for every user require.
 *
 * @internal
 *
 * @coversNothing
 */
final class McpDefaultScopesTest extends TestCase
{
    public function testDefaultScopesAreThoseOfTheNonAdminTools(): void
    {
        $required = [];
        $files = glob(dirname(__DIR__, 2) . '/src/Mcp/Tool/*.php');
        foreach (false === $files ? [] : $files as $file) {
            preg_match_all("/->requireScope\\('([^']+)'\\)/", (string) file_get_contents($file), $matches);
            $required = [...$required, ...$matches[1]];
        }

        self::assertNotSame([], $required);
        self::assertSame([], array_diff(array_unique($required), ApiScope::MCP_DEFAULT), 'a tool needs a scope clients are not offered');
        self::assertSame([], array_diff(ApiScope::MCP_DEFAULT, $required), 'a scope is offered that no such tool needs');
    }
}
