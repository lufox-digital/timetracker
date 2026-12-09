<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Traits;

use App\Entity\Customer;
use App\Entity\Project;
use Doctrine\Bundle\DoctrineBundle\Registry;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Shared fixtures and assertions for the project/customer pairing check on
 * entry and preset save (#1103). Fixtures: project 1 belongs to customer 1;
 * customer 2 is another customer, activated here so only the pairing differs.
 * Requires the using class to extend AbstractWebTestCase (for `$this->client`).
 */
trait ProjectCustomerPairingTestTrait
{
    private function prepareFixtures(bool $globalProject = false): void
    {
        $em = $this->entityManager();
        $customer = $em->getRepository(Customer::class)->find(2);
        $project = $em->getRepository(Project::class)->find(1);
        self::assertInstanceOf(Customer::class, $customer);
        self::assertInstanceOf(Project::class, $project);

        $customer->setActive(true);
        $project->setGlobal($globalProject);
        $em->flush();
    }

    private function assertMismatchMessage(): void
    {
        // The 'unittest' user is German, so the message is localized.
        self::assertSame(
            'Das Projekt "Das Kuchenbacken" gehört nicht zum Kunden "Der nebenan vom Bäcker".',
            $this->responseData()['message'] ?? null,
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    private function responseData(): array
    {
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($data);

        return $data;
    }

    private function entityManager(): EntityManagerInterface
    {
        /** @var Registry $doctrine */
        $doctrine = $this->client->getContainer()->get('doctrine');
        $em = $doctrine->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
