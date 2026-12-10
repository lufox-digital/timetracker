<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Tracking;

use App\Entity\Project;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;

use function assert;
use function count;

/**
 * Saving an entry writes the entry and the day classes of its user, never the
 * project row it references. A write to that shared row made concurrent saves
 * of two users on one project deadlock in MariaDB (#1121): each insert holds a
 * shared lock on the project row through the foreign key, and each then waited
 * for an exclusive lock on the same row.
 *
 * @internal
 *
 * @coversNothing
 */
final class SaveEntryProjectRowTest extends AbstractWebTestCase
{
    public function testSaveSchedulesNoUpdateOfTheProject(): void
    {
        $entityManager = $this->client->getContainer()->get('doctrine.orm.entity_manager');
        assert($entityManager instanceof EntityManagerInterface);

        $listener = new class {
            public int $flushes = 0;

            public int $projectUpdates = 0;

            public function onFlush(OnFlushEventArgs $args): void
            {
                ++$this->flushes;
                $this->projectUpdates += count(array_filter(
                    $args->getObjectManager()->getUnitOfWork()->getScheduledEntityUpdates(),
                    static fn (object $entity): bool => $entity instanceof Project,
                ));
            }
        };
        $entityManager->getEventManager()->addEventListener([Events::onFlush], $listener);

        try {
            $this->client->request(Request::METHOD_POST, '/tracking/save', [
                'date' => '2024-03-12',
                'start' => '09:00:00',
                'end' => '10:00:00',
                'project_id' => 1,
                'customer_id' => 1,
                'activity_id' => 1,
            ], [], ['HTTP_ACCEPT' => 'application/json']);
        } finally {
            $entityManager->getEventManager()->removeEventListener([Events::onFlush], $listener);
        }

        $this->assertStatusCode(200);
        // The listener must have seen the save's own flush, or the count below
        // proves nothing.
        self::assertGreaterThan(0, $listener->flushes);
        self::assertSame(0, $listener->projectUpdates);
    }
}
