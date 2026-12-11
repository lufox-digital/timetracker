<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\EventListener;

use App\Entity\Entry;
use App\Entity\Project;
use App\Entity\User;
use App\Enum\EntryClass;
use DateTime;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Tests\AbstractWebTestCase;

/**
 * The entry version guards every writer, not only the grid save (#1118): a
 * flush that writes content of an entry changed since it was loaded fails,
 * whoever flushes (the API, the Jira pull, conflict resolution, the remap).
 *
 * @internal
 *
 * @coversNothing
 */
final class EntryVersionListenerTest extends AbstractWebTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $dbal;

    protected function setUp(): void
    {
        parent::setUp();

        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
        $this->dbal = $entityManager->getConnection();
    }

    /** A stored entry, loaded afresh as a writer would load it. */
    private function loadedEntry(): Entry
    {
        $user = $this->entityManager->getRepository(User::class)->findOneBy([]);
        self::assertInstanceOf(User::class, $user, 'fixture user missing');
        $project = $this->entityManager->getRepository(Project::class)->findOneBy([]);
        self::assertInstanceOf(Project::class, $project, 'fixture project missing');
        $entry = new Entry()
            ->setUser($user)->setProject($project)->setTicket('')->setDescription('stored')
            ->setDay(new DateTime('2024-03-13'))->setStart(new DateTime('09:00'))->setEnd(new DateTime('10:00'))->calcDuration();
        $this->entityManager->persist($entry);
        $this->entityManager->flush();
        $id = (int) $entry->getId();
        $this->entityManager->clear();

        $loaded = $this->entityManager->find(Entry::class, $id);
        self::assertInstanceOf(Entry::class, $loaded);

        return $loaded;
    }

    /** Another writer commits between this writer's load and its flush. */
    private function changeElsewhere(Entry $entry, string $set): void
    {
        $this->dbal->executeStatement('UPDATE entries SET version = version + 1, ' . $set . ' WHERE id = ?', [$entry->getId()]);
    }

    /** @return array{description: string, start: string, version: int, class: int} */
    private function storedRow(Entry $entry): array
    {
        $row = $this->dbal->fetchAssociative('SELECT description, start, version, class FROM entries WHERE id = ?', [$entry->getId()]);
        self::assertIsArray($row);
        self::assertIsString($row['description']);
        self::assertIsString($row['start']);
        self::assertIsNumeric($row['version']);
        self::assertIsNumeric($row['class']);

        return ['description' => $row['description'], 'start' => $row['start'], 'version' => (int) $row['version'], 'class' => (int) $row['class']];
    }

    public function testFlushOfStaleContentFailsAndKeepsTheOtherWritersChange(): void
    {
        $entry = $this->loadedEntry();
        $version = $entry->getVersion();
        $this->changeElsewhere($entry, "description = 'theirs'");

        $entry->setDescription('mine');
        try {
            $this->entityManager->flush();
            self::fail('A flush over a newer version must fail.');
        } catch (OptimisticLockException $optimisticLockException) {
            self::assertSame($entry, $optimisticLockException->getEntity());
        }

        $row = $this->storedRow($entry);
        self::assertSame('theirs', $row['description']);
        self::assertSame($version + 1, $row['version']);
    }

    /**
     * A time set again to the value it was loaded with is no change: the ORM
     * (3.8) compares the database values and writes nothing, so the stale
     * writer cannot put its old time back over the newer one.
     */
    public function testFlushThatSetsAnEqualTimeAgainOnAStaleEntryWritesNothing(): void
    {
        $entry = $this->loadedEntry();
        $this->changeElsewhere($entry, "start = '11:00:00'");

        $entry->setStart(new DateTime('09:00'));
        $this->entityManager->flush();

        self::assertSame('11:00:00', $this->storedRow($entry)['start']);
    }

    /** The day class and the sync bookkeeping are no edit of the entry. */
    public function testFlushOfTheDayClassAloneOnAStaleEntrySucceedsAndKeepsTheVersion(): void
    {
        $entry = $this->loadedEntry();
        $this->changeElsewhere($entry, "description = 'theirs'");
        $version = $entry->getVersion() + 1;

        $entry->setClass(EntryClass::OVERLAP);
        $this->entityManager->flush();

        $row = $this->storedRow($entry);
        self::assertSame('theirs', $row['description']);
        self::assertSame($version, $row['version']);
        self::assertSame(EntryClass::OVERLAP->value, $row['class']);
    }

    public function testFlushThatSetsEqualValuesAgainKeepsTheVersion(): void
    {
        $entry = $this->loadedEntry();
        $version = $entry->getVersion();

        $entry->setDay(new DateTime('2024-03-13'))->setStart(new DateTime('09:00'))->setEnd(new DateTime('10:00'))->setDescription('stored');
        $this->entityManager->flush();

        self::assertSame($version, $this->storedRow($entry)['version']);
    }

    public function testFlushOfChangedContentBumpsTheVersionOnce(): void
    {
        $entry = $this->loadedEntry();
        $version = $entry->getVersion();

        $entry->setDescription('mine');
        $this->entityManager->flush();

        $row = $this->storedRow($entry);
        self::assertSame('mine', $row['description']);
        self::assertSame($version + 1, $row['version']);
        self::assertSame($version + 1, $entry->getVersion());
    }
}
