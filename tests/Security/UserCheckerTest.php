<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Security;

use App\Entity\User;
use App\Security\UserChecker;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * @internal
 */
final class UserCheckerTest extends TestCase
{
    #[DoesNotPerformAssertions]
    public function testActiveUserPassesPostAuth(): void
    {
        new UserChecker()->checkPostAuth(new User()->setActive(true));
    }

    public function testDeactivatedUserIsRejectedAfterCredentials(): void
    {
        $this->expectException(CustomUserMessageAccountStatusException::class);

        new UserChecker()->checkPostAuth(new User()->setActive(false));
    }

    #[DoesNotPerformAssertions]
    public function testPreAuthNeverRejects(): void
    {
        // The active check moved to checkPostAuth so a wrong password can't be
        // used to probe deactivated usernames; preAuth is now a no-op.
        new UserChecker()->checkPreAuth(new User()->setActive(false));
    }

    #[DoesNotPerformAssertions]
    public function testNonAppUserIsIgnored(): void
    {
        // The check only applies to our User entity; any other UserInterface passes.
        new UserChecker()->checkPostAuth(new InMemoryUser('x', null));
    }
}
