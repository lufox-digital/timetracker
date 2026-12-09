<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Traits;

use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Registry;
use Doctrine\ORM\EntityManagerInterface;

use function assert;

/**
 * Persists a minimal time entry owned by a named fixture user (project /
 * customer / activity id 1), for tests that need an entry with a pinned
 * owner — e.g. owner-scoping (IDOR) and summary assertions.
 */
trait CreatesTestEntries
{
    protected function createEntryFor(string $username, string $ticket = 'SA-42', string $description = 'test entry'): Entry
    {
        $entityManager = $this->testEntityManager();

        $owner = $entityManager->getRepository(User::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $owner);
        $project = $entityManager->getRepository(Project::class)->find(1);
        self::assertInstanceOf(Project::class, $project);
        $customer = $project->getCustomer();
        self::assertInstanceOf(Customer::class, $customer);
        $activity = $entityManager->getRepository(Activity::class)->find(1);
        self::assertInstanceOf(Activity::class, $activity);

        $entry = new Entry();
        $entry->setUser($owner)
            ->setCustomer($customer)
            ->setProject($project)
            ->setActivity($activity)
            ->setTicket($ticket)
            ->setDescription($description)
            ->setDay('2026-07-06')
            ->setStart('09:00:00')
            ->setEnd('10:00:00')
            ->setDuration(60);
        $entityManager->persist($entry);
        $entityManager->flush();

        return $entry;
    }

    /**
     * An entry stored without a customer, as ImportWorklogsService writes one
     * for a project without a customer (#1084). Entry::setCustomer() takes no
     * null, so the column is cleared directly and the entity manager forgets
     * the loaded copy.
     */
    protected function createCustomerlessEntryFor(string $username, string $ticket, string $description): Entry
    {
        $entry = $this->createEntryFor($username, $ticket, $description);
        $entryId = (int) $entry->getId();
        $entityManager = $this->testEntityManager();
        $entityManager->getConnection()->executeStatement('UPDATE entries SET customer_id = NULL WHERE id = ?', [$entryId]);
        $entityManager->clear();

        $stored = $entityManager->getRepository(Entry::class)->find($entryId);
        self::assertInstanceOf(Entry::class, $stored);
        self::assertNotInstanceOf(Customer::class, $stored->getCustomer());

        return $stored;
    }

    /** The customer id the database holds for an entry, read past the entity manager's cache. */
    protected function storedCustomerIdOf(int $entryId): ?int
    {
        $entityManager = $this->testEntityManager();
        $entityManager->clear();
        $entry = $entityManager->getRepository(Entry::class)->find($entryId);
        self::assertInstanceOf(Entry::class, $entry);

        return $entry->getCustomer()?->getId();
    }

    protected function testEntityManager(): EntityManagerInterface
    {
        /** @var Registry $doctrine */
        $doctrine = static::getContainer()->get('doctrine');
        $entityManager = $doctrine->getManager();
        assert($entityManager instanceof EntityManagerInterface);

        return $entityManager;
    }
}
