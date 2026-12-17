<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Api\Functional;

use App\Entity\Project;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;

/**
 * `projects.estimation` may be NULL in the database. Such a project counts as one
 * without an estimate; it must not make the whole project list fail.
 *
 * @internal
 *
 * @coversNothing
 */
final class ProjectWithoutEstimationTest extends AbstractWebTestCase
{
    public function testTheProjectListShowsAProjectWithoutAnEstimation(): void
    {
        self::assertNotNull($this->serviceContainer);
        $connection = $this->serviceContainer->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $entityManager = $this->serviceContainer->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $connection->update('projects', ['estimation' => null], ['id' => 1]);

        $this->logInSession('unittest');
        $this->client->request(Request::METHOD_GET, '/getAllProjects');

        $this->assertStatusCode(200);
        $project = $entityManager->getRepository(Project::class)->find(1);
        self::assertInstanceOf(Project::class, $project);
        self::assertSame(0, $project->getEstimation());
        // Reading the project is no change of the row.
        $entityManager->flush();
        self::assertNull($connection->fetchOne('SELECT estimation FROM projects WHERE id = 1'));
    }
}
