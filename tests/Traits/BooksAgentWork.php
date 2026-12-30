<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Traits;

use App\Entity\User;
use App\Mcp\Tool\LogTimeTool;
use App\Service\AgentBooking\BookingTransaction;
use App\Service\Integration\Jira\JiraOAuthApiFactory;
use App\Service\Tracking\DeferredEntryEvents;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Tests\Fixtures\Jira\FileJira;
use Tests\Fixtures\Jira\FileJiraApiFactory;

use function array_diff_key;
use function file_exists;
use function is_int;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * Books agent work through log_time and reads the entries of a unit as they are stored (ADR-031),
 * for tests with a database.
 */
trait BooksAgentWork
{
    use ActsAsApiTokenUser;
    use SetsTheBookingRule;

    /** Today for the clock of the application. */
    private const string TODAY = '2023-10-24';

    private ?string $jiraFile = null;

    /** For tearDown(): the settings and the Jira of the test are gone after it. */
    private function forgetAgentWork(): void
    {
        $this->restoreEnvironmentVariables();
        if (null !== $this->jiraFile && file_exists($this->jiraFile)) {
            unlink($this->jiraFile);
        }
    }

    /**
     * Books under the rule, as a request of its own: no entity of an earlier booking is loaded.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array{agent: int, human: int, rule: array<mixed>}
     */
    private function book(array $arguments, string $username = 'unittest'): array
    {
        $answer = $this->logAgentTime($arguments, $username);
        self::assertIsArray($answer['booking_rule'] ?? null);

        return ['agent' => $this->idIn($answer['agent'] ?? null), 'human' => $this->idIn($answer['human'] ?? null), 'rule' => $answer['booking_rule']];
    }

    /**
     * Stores a unit with human minutes and a text of its own, whatever the rule is now: two agent
     * entries of 40 and 70 minutes, at 10:05 and 10:30, that point to one human entry.
     *
     * @param array<string, int|string|null> $human other values of the human entry
     *
     * @return array{human: int, first: int, second: int}
     */
    private function storeUnit(array $human = []): array
    {
        $common = ['day' => $human['day'] ?? self::TODAY, 'user_id' => $human['user_id'] ?? 1, 'customer_id' => 1, 'project_id' => 1, 'ticket' => 'SA-1', 'class' => 1, 'logged_by_id' => 1, 'responsible_user_id' => 1];
        $humanId = $this->insertEntry($human + $common + ['start' => '10:05:00', 'end' => '10:16:00', 'duration' => 11, 'activity_id' => 2, 'description' => 'one; two', 'source' => 'human', 'estimated' => 1, 'touchpoints' => '{"prompts":5}', 'version' => 2, 'rule_version' => 2]);
        $first = $this->insertEntry($common + ['start' => '10:05:00', 'end' => '10:45:00', 'duration' => 40, 'activity_id' => 1, 'description' => 'one', 'source' => 'agent', 'paired_entry_id' => $humanId]);
        $second = $this->insertEntry($common + ['start' => '10:30:00', 'end' => '11:40:00', 'duration' => 70, 'activity_id' => 2, 'description' => 'two', 'source' => 'agent', 'paired_entry_id' => $humanId]);
        $this->database()->executeStatement('UPDATE entries SET paired_entry_id = ? WHERE id = ?', [$first, $humanId]);

        return ['human' => $humanId, 'first' => $first, 'second' => $second];
    }

    /**
     * @param array<string, int|string|null> $values
     */
    private function insertEntry(array $values): int
    {
        $this->database()->insert('entries', $values);

        return (int) $this->database()->lastInsertId();
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<mixed>
     */
    private function logAgentTime(array $arguments, string $username = 'unittest'): array
    {
        $this->entityManager()->clear();
        $this->useToken(['entries:write', 'reporting:read'], $username);
        /** @var array{project: string, activity: string} $named */
        $named = $arguments + ['project' => '1', 'activity' => '1', 'ticket' => 'SA-1', 'start' => '10:00', 'date' => self::TODAY, 'description' => 'work', 'agentWalltimeMinutes' => 30];

        return $this->logTimeTool()->logTime(...$named);
    }

    private function logTimeTool(): LogTimeTool
    {
        $tool = self::getContainer()->get(LogTimeTool::class);
        self::assertInstanceOf(LogTimeTool::class, $tool);

        return $tool;
    }

    private function idIn(mixed $body): int
    {
        self::assertIsArray($body);
        self::assertIsArray($body['result'] ?? null);
        $id = $body['result']['id'] ?? null;
        self::assertTrue(is_int($id));

        return $id;
    }

    private function useFileJira(): FileJira
    {
        $this->jiraFile = (string) tempnam(sys_get_temp_dir(), 'jira');
        $jira = new FileJira($this->jiraFile);
        self::getContainer()->set(JiraOAuthApiFactory::class, FileJiraApiFactory::in(self::getContainer(), $jira));

        return $jira;
    }

    /** From now on, project 1 books on its own Jira (ticket system 1). */
    private function bookProjectOneOnJira(): void
    {
        $this->database()->executeStatement("UPDATE ticket_systems SET type = 'JIRA', book_time = 1 WHERE id = 1");
        $this->database()->executeStatement('UPDATE projects SET ticket_system = 1 WHERE id = 1');
        $this->entityManager()->clear();
    }

    /** From now on, project 1 books on the internal Jira (ticket system 1) only. */
    private function mirrorProjectOne(): void
    {
        $this->database()->executeStatement("UPDATE ticket_systems SET type = 'JIRA', book_time = 1 WHERE id = 1");
        $this->database()->executeStatement("UPDATE projects SET internal_jira_project_key = 'INT', internal_jira_ticket_system = 1, ticket_system = NULL, jira_id = 'EXT' WHERE id = 1");
        $this->entityManager()->clear();
    }

    /**
     * Runs $work while another request of the person holds the lock of a booking. The services of
     * the application do not wait for it.
     *
     * @param callable(): void $work
     */
    private function whileAnotherBookingRuns(int $userId, callable $work): void
    {
        self::getContainer()->set(BookingTransaction::class, $this->transactionOn($this->entityManager()));
        $connection = $this->otherConnection();
        $otherManager = self::createStub(EntityManagerInterface::class);
        $otherManager->method('getConnection')->willReturn($connection);
        $otherManager->method('find')->willReturn(new User());
        $otherManager->method('wrapInTransaction')->willReturnCallback(static fn (callable $book): mixed => $book($otherManager));

        $this->transactionOn($otherManager)->run($userId, static function () use ($work): void {
            $work();
        });
    }

    /** The transaction of a booking on this manager, without any wait. */
    private function transactionOn(EntityManagerInterface $entityManager): BookingTransaction
    {
        $managerRegistry = self::createStub(ManagerRegistry::class);
        $managerRegistry->method('getManager')->willReturn($entityManager);

        return new BookingTransaction($managerRegistry, new DeferredEntryEvents(), 0);
    }

    /** The connection of another writer: its own session, its own transactions. */
    private function otherConnection(): Connection
    {
        return DriverManager::getConnection(new DsnParser(['mysql' => 'pdo_mysql', 'mariadb' => 'pdo_mysql'])->parse($this->databaseUrl()));
    }

    private function databaseUrl(): string
    {
        $url = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? null;
        self::assertIsString($url);

        return $url;
    }

    /**
     * @return array<string, mixed>
     */
    private function storedRow(int $id): array
    {
        $row = $this->database()->fetchAssociative('SELECT * FROM entries WHERE id = ?', [$id]);
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @return array<string, mixed> the row without the day class, which follows the neighbours
     */
    private function contentOf(int $id): array
    {
        return array_diff_key($this->storedRow($id), ['class' => true]);
    }

    private function database(): Connection
    {
        self::assertInstanceOf(Connection::class, $this->connection);

        return $this->connection;
    }

    private function entityManager(): EntityManagerInterface
    {
        $manager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $manager);

        return $manager;
    }
}
