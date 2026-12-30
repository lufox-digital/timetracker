<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Enum;

use App\Enum\DeploymentType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for DeploymentType enum.
 *
 * @internal
 */
#[CoversClass(DeploymentType::class)]
final class DeploymentTypeTest extends TestCase
{
    public function testGetDisplayNameForServer(): void
    {
        self::assertSame('Server / Data Center', DeploymentType::SERVER->getDisplayName());
    }

    public function testGetDisplayNameForCloud(): void
    {
        self::assertSame('Cloud', DeploymentType::CLOUD->getDisplayName());
    }

    public function testAllReturnsAllCases(): void
    {
        $all = DeploymentType::all();

        self::assertCount(2, $all);
        self::assertContains(DeploymentType::SERVER, $all);
        self::assertContains(DeploymentType::CLOUD, $all);
    }

    #[DataProvider('storedValueProvider')]
    public function testStoredValueMapsToCase(string $storedValue, DeploymentType $expected): void
    {
        self::assertSame($expected, DeploymentType::from($storedValue));
    }

    /**
     * @return iterable<string, array{string, DeploymentType}>
     */
    public static function storedValueProvider(): iterable
    {
        yield 'SERVER' => ['SERVER', DeploymentType::SERVER];
        yield 'CLOUD' => ['CLOUD', DeploymentType::CLOUD];
    }

    public function testTryFromReturnsNullForInvalidValue(): void
    {
        self::assertNull(DeploymentType::tryFrom('INVALID'));
        self::assertNull(DeploymentType::tryFrom('server')); // lowercase
    }
}
