<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Admin;

use App\Entity\Customer;
use App\Entity\Preset;
use App\Entity\Project;
use Doctrine\Bundle\DoctrineBundle\Registry;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;

/**
 * /preset/save refuses a project that belongs to another customer (#1103).
 *
 * A project is valid for a customer when it is global or owned by that
 * customer. Fixtures: project 1 belongs to customer 1; customer 2 is another
 * customer (activated here so only the pairing differs); preset 1 stores
 * customer 1 / project 1. A preset that keeps its stored pair saves unchanged.
 *
 * @internal
 *
 * @coversNothing
 */
final class SavePresetProjectCustomerTest extends AbstractWebTestCase
{
    public function testProjectOfAnotherCustomerIsRefused(): void
    {
        $this->logInSession('unittest');
        $this->prepareFixtures();
        $before = $this->presetCount();

        $this->save(['customer' => 2, 'project' => 1]);

        $this->assertStatusCode(422);
        $this->assertMismatchMessage();
        self::assertSame($before, $this->presetCount());
    }

    public function testGlobalProjectIsAcceptedForAnyCustomer(): void
    {
        $this->logInSession('unittest');
        $this->prepareFixtures(globalProject: true);

        $this->save(['customer' => 2, 'project' => 1]);

        $this->assertStatusCode(200);
        $data = $this->responseData();
        self::assertSame(2, $data['customer'] ?? null);
        self::assertSame(1, $data['project'] ?? null);
    }

    public function testProjectOfTheGivenCustomerIsAccepted(): void
    {
        $this->logInSession('unittest');
        $this->prepareFixtures();

        $this->save(['customer' => 1, 'project' => 1]);

        $this->assertStatusCode(200);
    }

    public function testExistingPresetCannotBeMovedToAnotherCustomer(): void
    {
        $this->logInSession('unittest');
        $this->prepareFixtures();

        $this->save(['id' => 1, 'customer' => 2, 'project' => 1]);

        $this->assertStatusCode(422);
        $this->assertMismatchMessage();
    }

    public function testExistingPresetKeepingAStoredMismatchedPairStillSaves(): void
    {
        $this->logInSession('unittest');
        $this->prepareFixtures();

        // Legacy data: preset 1 already carries customer 2 with project 1 of customer 1.
        $em = $this->entityManager();
        $preset = $em->getRepository(Preset::class)->find(1);
        $customer = $em->getRepository(Customer::class)->find(2);
        self::assertInstanceOf(Preset::class, $preset);
        self::assertInstanceOf(Customer::class, $customer);
        $preset->setCustomer($customer);
        $em->flush();

        $this->save(['id' => 1, 'customer' => 2, 'project' => 1, 'name' => 'Urlaub renamed']);

        $this->assertStatusCode(200);
    }

    /**
     * @param array<string, string|int> $overrides
     */
    private function save(array $overrides): void
    {
        $payload = $overrides + [
            'id' => 0,
            'name' => 'Pairing Preset',
            'activity' => 1,
            'description' => '',
        ];

        $this->client->request(
            Request::METHOD_POST,
            '/preset/save',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            (string) json_encode($payload),
        );
    }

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

    private function presetCount(): int
    {
        return $this->entityManager()->getRepository(Preset::class)->count([]);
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
