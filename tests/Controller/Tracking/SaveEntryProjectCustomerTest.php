<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Tracking;

use App\Entity\Customer;
use App\Entity\Entry;
use App\Entity\Project;
use Doctrine\Bundle\DoctrineBundle\Registry;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;

/**
 * /tracking/save refuses a project that belongs to another customer (#1103).
 *
 * A project is valid for a customer when it is global or owned by that
 * customer. Fixtures: project 1 belongs to customer 1; customer 2 is another
 * customer (activated here so only the pairing differs). An existing entry
 * that keeps its stored pair saves unchanged, so legacy data stays editable.
 *
 * @internal
 *
 * @coversNothing
 */
final class SaveEntryProjectCustomerTest extends AbstractWebTestCase
{
    public function testProjectOfAnotherCustomerIsRefused(): void
    {
        $this->logInSession('unittest');
        $this->prepareFixtures();
        $before = $this->entryCount();

        $this->save(['customer_id' => 2, 'project_id' => 1]);

        $this->assertStatusCode(422);
        $this->assertMismatchMessage();
        self::assertSame($before, $this->entryCount());
    }

    public function testGlobalProjectIsAcceptedForAnyCustomer(): void
    {
        $this->logInSession('unittest');
        $this->prepareFixtures(globalProject: true);

        $this->save(['customer_id' => 2, 'project_id' => 1]);

        $this->assertStatusCode(200);
        $data = $this->responseData();
        self::assertIsArray($data['result'] ?? null);
        self::assertSame(2, $data['result']['customer']);
        self::assertSame(1, $data['result']['project']);
    }

    public function testProjectOfTheGivenCustomerIsAccepted(): void
    {
        $this->logInSession('unittest');
        $this->prepareFixtures();

        $this->save(['customer_id' => 1, 'project_id' => 1]);

        $this->assertStatusCode(200);
    }

    public function testExistingEntryCannotBeMovedToAnotherCustomer(): void
    {
        $this->logInSession('unittest');
        $this->prepareFixtures();

        // Fixture entry 1 belongs to the unittest user, stored as customer 1 / project 1.
        $this->save(['id' => 1, 'customer_id' => 2, 'project_id' => 1]);

        $this->assertStatusCode(422);
        $this->assertMismatchMessage();
    }

    public function testExistingEntryKeepingAStoredMismatchedPairStillSaves(): void
    {
        $this->logInSession('unittest');
        $this->prepareFixtures();

        // Legacy data: entry 1 already carries customer 2 with project 1 of customer 1.
        $em = $this->entityManager();
        $entry = $em->getRepository(Entry::class)->find(1);
        $customer = $em->getRepository(Customer::class)->find(2);
        self::assertInstanceOf(Entry::class, $entry);
        self::assertInstanceOf(Customer::class, $customer);
        $entry->setCustomer($customer);
        $em->flush();

        $this->save(['id' => 1, 'customer_id' => 2, 'project_id' => 1, 'description' => 'edited']);

        $this->assertStatusCode(200);
    }

    /**
     * @param array<string, string|int> $overrides
     */
    private function save(array $overrides): void
    {
        $parameters = $overrides + [
            'date' => '2024-01-02',
            'start' => '09:00:00',
            'end' => '10:00:00',
            'activity_id' => 1,
            'ticket' => '',
            'description' => '',
        ];

        $this->client->request(Request::METHOD_POST, '/tracking/save', $parameters, [], ['HTTP_ACCEPT' => 'application/json']);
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

    private function entryCount(): int
    {
        return $this->entityManager()->getRepository(Entry::class)->count([]);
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
