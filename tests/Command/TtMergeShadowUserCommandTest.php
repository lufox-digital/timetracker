<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Command;

use App\Command\TtMergeShadowUserCommand;
use App\Dto\Sync\ShadowUserMergePlan;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Sync\ShadowUserMerger;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function is_string;

/**
 * @internal
 *
 * @coversNothing
 */
#[AllowMockObjectsWithoutExpectations]
final class TtMergeShadowUserCommandTest extends TestCase
{
    private ShadowUserMerger&MockObject $merger;

    private function tester(ShadowUserMergePlan $plan, bool $usersExist = true): CommandTester
    {
        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->method('findOneBy')->willReturnCallback(
            static fn (array $criteria): ?User => $usersExist && is_string($criteria['username'] ?? null) ? new User()->setUsername($criteria['username']) : null,
        );
        $this->merger = $this->createMock(ShadowUserMerger::class);
        $this->merger->method('plan')->willReturn($plan);

        return new CommandTester(new TtMergeShadowUserCommand($userRepository, $this->merger));
    }

    public function testThePreviewListsWhatMovesAndMergesNothing(): void
    {
        $tester = $this->tester(new ShadowUserMergePlan([], 3, [['ticketSystem' => 'Jira', 'accountId' => 'acc-1']]));
        $this->merger->expects(self::never())->method('merge');

        $exit = $tester->execute(['shadow' => 'jane.doe', 'user' => 'jdoe']);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertStringContainsString('acc-1', $tester->getDisplay());
        self::assertStringContainsString('3 entries of jane.doe move to jdoe', $tester->getDisplay());
        self::assertStringContainsString('--apply', $tester->getDisplay());
    }

    public function testApplyMerges(): void
    {
        $plan = new ShadowUserMergePlan([], 1, [['ticketSystem' => 'Jira', 'accountId' => 'acc-1']]);
        $tester = $this->tester($plan);
        $this->merger->expects(self::once())->method('merge')->willReturn($plan);

        $exit = $tester->execute(['shadow' => 'jane.doe', 'user' => 'jdoe', '--apply' => true]);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertStringContainsString('Merged jane.doe into jdoe', $tester->getDisplay());
    }

    public function testARefusedMergeFailsWithItsReasonAndMergesNothing(): void
    {
        $tester = $this->tester(new ShadowUserMergePlan(['jane.doe is active; a shadow user the import created is inactive.'], 0, []));
        $this->merger->expects(self::never())->method('merge');

        $exit = $tester->execute(['shadow' => 'jane.doe', 'user' => 'jdoe', '--apply' => true]);

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('jane.doe is active', $tester->getDisplay());
    }

    public function testAnUnknownUserFails(): void
    {
        $tester = $this->tester(new ShadowUserMergePlan([], 0, []), usersExist: false);
        $this->merger->expects(self::never())->method('plan');

        $exit = $tester->execute(['shadow' => 'jane.doe', 'user' => 'jdoe']);

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('No user "jane.doe"', $tester->getDisplay());
    }
}
