<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Mcp;

use App\Entity\Customer;
use App\Entity\Entry;
use App\Entity\Project;
use App\Enum\EntrySource;
use App\Mcp\Tool\BulkLogTimeTool;
use App\Mcp\Tool\ListCustomersTool;
use App\Mcp\Tool\ListUsersTool;
use App\Mcp\Tool\LogTimeTool;
use App\Mcp\Tool\SaveTeamTool;
use App\Mcp\Tool\UpdateEntryTool;
use Mcp\Exception\ToolCallException;
use Tests\AbstractWebTestCase;
use Tests\Traits\ActsAsApiTokenUser;
use Tests\Traits\CreatesTestEntries;

/**
 * The Phase-4 write/list/manage MCP tools (ADR-022): edit, bulk, list and the
 * team/contract/ticketsystem management. Fixture user 1 = 'unittest' (ADMIN);
 * project/activity/customer/preset id 1 and teams 1-2 exist.
 *
 * @internal
 */
final class EditBulkAdminToolsTest extends AbstractWebTestCase
{
    use ActsAsApiTokenUser;
    use CreatesTestEntries;

    public function testUpdateEntryChangesOnlyTheGivenField(): void
    {
        $this->useToken(['entries:write']);
        $container = self::getContainer();
        $created = $container->get(LogTimeTool::class)->logTime(project: '1', activity: '1', ticket: 'SA-1', durationMinutes: 60, description: 'original');
        self::assertIsArray($created['result'] ?? null);
        $id = $created['result']['id'];
        self::assertIsInt($id);

        $result = $container->get(UpdateEntryTool::class)->updateEntry(entryId: $id, description: 'changed');

        self::assertIsArray($result['result']);
        self::assertSame('changed', $result['result']['description']);
        // Ticket and duration were not passed → kept.
        self::assertSame('SA-1', $result['result']['ticket']);
        self::assertSame('01:00', $result['result']['duration']);
    }

    /**
     * #1084: a changed project brings its own customer. The merged DTO used to
     * send no customer at all once a project was given, and SaveEntryAction
     * refused the update with "Customer ID is required".
     */
    public function testUpdateEntryToAProjectTakesItsCustomer(): void
    {
        $this->useToken(['entries:write']);
        $entry = $this->createEntryFor('unittest', ticket: 'SA-2', description: 'project change');
        $entityManager = $this->testEntityManager();
        $otherCustomer = $entityManager->getRepository(Customer::class)->find(3);
        self::assertInstanceOf(Customer::class, $otherCustomer);
        $entry->setCustomer($otherCustomer);
        $entityManager->flush();

        $result = self::getContainer()->get(UpdateEntryTool::class)->updateEntry(entryId: (int) $entry->getId(), project: '1');

        self::assertIsArray($result['result']);
        self::assertSame(1, $result['result']['project']);
        self::assertSame(1, $result['result']['customer']);
    }

    /**
     * #1084, v4 parity: a global project is offered under every customer, so
     * moving an entry onto one keeps the entry's customer.
     */
    public function testUpdateEntryToAGlobalProjectKeepsTheCustomer(): void
    {
        $this->useToken(['entries:write']);
        $entry = $this->createEntryFor('unittest', ticket: 'SA-3', description: 'global project');
        $entityManager = $this->testEntityManager();
        $globalProject = $entityManager->getRepository(Project::class)->find(3);
        self::assertInstanceOf(Project::class, $globalProject);
        self::assertSame(3, $globalProject->getCustomer()?->getId());
        $globalProject->setGlobal(true)->setActive(true)->setJiraId('');
        $entityManager->flush();

        $result = self::getContainer()->get(UpdateEntryTool::class)->updateEntry(entryId: (int) $entry->getId(), project: '3');

        self::assertIsArray($result['result']);
        self::assertSame(3, $result['result']['project']);
        self::assertSame(1, $result['result']['customer']);
    }

    /**
     * #1084: an entry without a customer moved onto a global project takes the
     * project's customer; the 0 Entry::getCustomerId() reports for it used to
     * be kept, and the update failed with "Customer ID must be positive".
     */
    public function testUpdateACustomerlessEntryToAGlobalProjectTakesItsCustomer(): void
    {
        $entityManager = $this->testEntityManager();
        $globalProject = $entityManager->getRepository(Project::class)->find(3);
        self::assertInstanceOf(Project::class, $globalProject);
        self::assertSame(3, $globalProject->getCustomer()?->getId());
        $globalProject->setGlobal(true)->setActive(true)->setJiraId('');
        $entityManager->flush();
        $entry = $this->createCustomerlessEntryFor('unittest', 'SA-4', 'customerless, global project');
        // After the helper cleared the entity manager, so the token user is a managed entity.
        $this->useToken(['entries:write']);

        $result = self::getContainer()->get(UpdateEntryTool::class)->updateEntry(entryId: (int) $entry->getId(), project: '3');

        self::assertIsArray($result['result']);
        self::assertSame(3, $this->storedCustomerIdOf((int) $entry->getId()));
    }

    /**
     * #1084: an update that keeps the project fills an empty customer from the
     * entry's project instead of sending 0.
     */
    public function testUpdateACustomerlessEntryTakesTheCustomerOfItsProject(): void
    {
        $entry = $this->createCustomerlessEntryFor('unittest', 'SA-5', 'customerless');
        $this->useToken(['entries:write']);

        $result = self::getContainer()->get(UpdateEntryTool::class)->updateEntry(entryId: (int) $entry->getId(), description: 'after');

        self::assertIsArray($result['result']);
        self::assertSame(1, $this->storedCustomerIdOf((int) $entry->getId()));
    }

    public function testUpdateEntryKeepsAgentAttributionOfADualWrittenPair(): void
    {
        // ADR-025: a partial update must not reset the attribution. Before the fix the
        // merged DTO carried no source, so the token channel defaulted it to human and
        // an agent entry silently became human labour (and lost estimated/touchpoints).
        $this->useToken(['entries:write', 'reporting:read']);
        $container = self::getContainer();
        $written = $container->get(LogTimeTool::class)->logTime(
            project: '1',
            activity: '1',
            ticket: 'SA-7',
            date: '2024-06-03',
            description: 'pair',
            agentWalltimeMinutes: 90,
            humanMinutes: 30,
            touchpoints: ['prompts' => 4],
        );
        $agentBody = $written['agent'] ?? null;
        $humanBody = $written['human'] ?? null;
        self::assertIsArray($agentBody);
        self::assertIsArray($humanBody);
        $agentResult = $agentBody['result'] ?? null;
        $humanResult = $humanBody['result'] ?? null;
        self::assertIsArray($agentResult);
        self::assertIsArray($humanResult);
        $agentId = $agentResult['id'] ?? null;
        $humanId = $humanResult['id'] ?? null;
        self::assertIsInt($agentId);
        self::assertIsInt($humanId);

        $updateEntryTool = $container->get(UpdateEntryTool::class);
        $updateEntryTool->updateEntry(entryId: $agentId, description: 'agent corrected');
        $updateEntryTool->updateEntry(entryId: $humanId, description: 'human corrected');

        // The save response carries no attribution fields, so read the stored rows.
        $manager = $container->get('doctrine')->getManager();
        $manager->clear();
        $agentEntry = $manager->getRepository(Entry::class)->find($agentId);
        $humanEntry = $manager->getRepository(Entry::class)->find($humanId);
        self::assertInstanceOf(Entry::class, $agentEntry);
        self::assertInstanceOf(Entry::class, $humanEntry);

        self::assertSame('agent corrected', $agentEntry->getDescription());
        self::assertSame(EntrySource::AGENT, $agentEntry->getSource());

        self::assertSame('human corrected', $humanEntry->getDescription());
        self::assertSame(EntrySource::HUMAN, $humanEntry->getSource());
        self::assertTrue($humanEntry->isEstimated());
        self::assertSame(['prompts' => 4], $humanEntry->getTouchpoints());
    }

    public function testUpdateEntryRejectsAnotherUsersEntry(): void
    {
        // Create an entry owned by 'developer', then try to edit it as 'unittest'.
        $this->useToken(['entries:write'], 'developer');
        $foreign = self::getContainer()->get(LogTimeTool::class)->logTime(project: '1', activity: '1', durationMinutes: 30);
        self::assertIsArray($foreign['result'] ?? null);
        $foreignId = $foreign['result']['id'];
        self::assertIsInt($foreignId);

        $this->useToken(['entries:write']); // back to unittest
        $this->expectException(ToolCallException::class);
        self::getContainer()->get(UpdateEntryTool::class)->updateEntry(entryId: $foreignId, description: 'hijack');
    }

    public function testUpdateEntryIsDeniedWithoutScope(): void
    {
        $this->useToken(['entries:read']);

        $this->expectException(ToolCallException::class);
        self::getContainer()->get(UpdateEntryTool::class)->updateEntry(entryId: 1, description: 'x');
    }

    public function testBulkLogTimeFillsARangeFromAPreset(): void
    {
        $this->useToken(['entries:write']);

        $result = self::getContainer()->get(BulkLogTimeTool::class)->bulkLogTime(
            preset: 'Urlaub',
            startDate: '2026-07-06',
            endDate: '2026-07-08',
            useContract: false,
            skipWeekend: false,
            skipHolidays: false,
            startTime: '09:00',
            endTime: '17:00',
        );

        self::assertTrue($result['success']);
        self::assertNotSame('', $result['message']);
    }

    public function testBulkLogTimeRejectsUnknownPreset(): void
    {
        $this->useToken(['entries:write']);

        $this->expectException(ToolCallException::class);
        self::getContainer()->get(BulkLogTimeTool::class)->bulkLogTime(preset: 'no-such-preset', startDate: '2026-07-06', endDate: '2026-07-06');
    }

    public function testListCustomersReturnsFixtureCustomer(): void
    {
        $this->useToken(['customers:read']);

        $result = self::getContainer()->get(ListCustomersTool::class)->listCustomers();

        self::assertNotCount(0, $result['customers']);
        self::assertArrayHasKey('active', $result['customers'][0]);
    }

    public function testListUsersRequiresAdmin(): void
    {
        // 'developer' holds users:read via the wildcard-free token but is not an admin.
        $this->useToken(['users:read'], 'developer');

        $this->expectException(ToolCallException::class);
        self::getContainer()->get(ListUsersTool::class)->listUsers();
    }

    public function testSaveTeamCreatesAndUpdates(): void
    {
        $this->useToken(['teams:write']);
        $container = self::getContainer();

        $created = $container->get(SaveTeamTool::class)->saveTeam(name: 'QA Crew', leadUser: 'unittest');
        self::assertIsArray($created['team']);
        $id = $created['team'][0];
        self::assertIsInt($id);

        $updated = $container->get(SaveTeamTool::class)->saveTeam(name: 'QA Crew Renamed', leadUser: 'unittest', teamId: $id);
        self::assertIsArray($updated['team']);
        self::assertSame($id, $updated['team'][0]);
    }

    public function testSaveTeamNonAdminWithScopeIsDenied(): void
    {
        // The write scope alone must not open an admin tool for a non-admin.
        $this->useToken(['teams:write'], 'developer');

        $this->expectException(ToolCallException::class);
        self::getContainer()->get(SaveTeamTool::class)->saveTeam(name: 'Sneaky', leadUser: 'developer');
    }
}
