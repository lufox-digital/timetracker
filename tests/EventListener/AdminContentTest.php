<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\EventListener;

use App\Entity\Customer;
use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Service\Admin\AdminContent;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

use function array_keys;

/**
 * The fields whose change moves an admin record's version on (#1134) are read
 * from the record's admin save DTO; these tests pin that every DTO maps onto
 * its entity and that the fields other writers change stay outside.
 *
 * @internal
 */
final class AdminContentTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{class-string}>
     */
    public static function entities(): iterable
    {
        foreach (array_keys(AdminContent::SAVE_DTOS) as $class) {
            yield $class => [$class];
        }
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('entities')]
    public function testEverySaveDtoFieldIsAFieldOfItsEntity(string $class): void
    {
        $fields = AdminContent::fields($this->entityManager()->getClassMetadata($class));

        self::assertNotSame([], $fields);
        self::assertNotContains('id', $fields);
        self::assertNotContains('version', $fields);
    }

    public function testWritesOutsideTheAdminFormAreNoContent(): void
    {
        $entityManager = $this->entityManager();
        $user = AdminContent::fields($entityManager->getClassMetadata(User::class));
        self::assertContains('locale', $user);
        self::assertContains('teams', $user);
        foreach (['twoFactorVersion', 'showEmptyLine', 'suggestTime', 'showFuture', 'totpSecret', 'webauthnUserHandle'] as $field) {
            self::assertNotContains($field, $user);
        }

        self::assertNotContains('subtickets', AdminContent::fields($entityManager->getClassMetadata(Project::class)));
        self::assertNotContains('cloudId', AdminContent::fields($entityManager->getClassMetadata(TicketSystem::class)));
        self::assertNotContains('tempoCustomerKey', AdminContent::fields($entityManager->getClassMetadata(Customer::class)));
    }

    private function entityManager(): EntityManagerInterface
    {
        self::bootKernel();
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }
}
