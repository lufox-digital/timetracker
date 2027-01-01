<?php

/*
 * Copyright (c) 2027 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Migrations;

use App\Dto\Jira\JiraWorkLog;
use App\Entity\TicketSystem;
use App\Entity\User;
use App\Repository\WebauthnCredentialRepository;
use App\Security\LoginFormAuthenticator;
use App\Service\Ldap\LdapClientService;
use App\Service\Security\TwoFactorStatusService;
use App\Service\Sync\JiraAuthorMapper;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Tests\AbstractWebTestCase;
use Throwable;

use function basename;

/**
 * Three places save an account without a short name: the command, the first sign-in through the
 * directory and the worklog import. A database that an old version created refuses that, because
 * its column users.abbr is NOT NULL. An ALTER TABLE ends a transaction, so this test cleans up
 * by itself.
 *
 * @internal
 */
#[CoversNothing]
final class NullableUserAbbrMigrationTest extends AbstractWebTestCase
{
    private const string FILE = __DIR__ . '/../../migrations/Version20270101_NullableUserAbbr.php';

    private const string USERNAME = 'no.short.name';

    private const string OLD_COLUMN = 'VARCHAR(255) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL';

    protected bool $useTransactions = false;

    private Connection $database;

    protected function setUp(): void
    {
        parent::setUp();

        self::assertInstanceOf(Connection::class, $this->connection);
        $this->database = $this->connection;
    }

    protected function tearDown(): void
    {
        $this->database->executeStatement('DELETE FROM users_ticket_systems WHERE user_id IN (SELECT id FROM users WHERE username = ?)', [self::USERNAME]);
        $this->database->executeStatement('DELETE FROM users WHERE username = ?', [self::USERNAME]);
        $this->database->executeStatement('ALTER TABLE users MODIFY abbr CHAR(3) DEFAULT NULL');

        parent::tearDown();
    }

    protected function startsLoggedIn(): bool
    {
        return false;
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function callers(): iterable
    {
        yield 'command app:user:create' => ['command'];
        yield 'first sign-in through the directory' => ['directory'];
        yield 'worklog import with an unknown author' => ['import'];
    }

    /** Shows that the layout of this test is the one with the fault. */
    #[DataProvider('callers')]
    public function testTheOldColumnRefusesAnAccountWithoutAShortName(string $caller): void
    {
        $this->useTheOldColumn();

        $error = null;
        try {
            $this->createAccount($caller);
        } catch (Throwable $throwable) {
            // The sign-in answers with a general text and keeps the cause.
            $error = $throwable->getPrevious() instanceof NotNullConstraintViolationException ? $throwable->getPrevious() : $throwable;
        }

        self::assertInstanceOf(NotNullConstraintViolationException::class, $error);
        self::assertStringContainsString("'abbr'", $error->getMessage());
        self::assertFalse($this->storedShortName());
    }

    #[DataProvider('callers')]
    public function testAnAccountWithoutAShortNameIsSavedAfterTheMigration(string $caller): void
    {
        $this->useTheOldColumn();
        $this->migrateUp();

        $this->createAccount($caller);

        self::assertSame(['abbr' => null], $this->storedShortName());
    }

    public function testTheMigrationKeepsTheWidthTheCollationAndTheShortNames(): void
    {
        $this->useTheOldColumn();
        $before = $this->database->fetchAllKeyValue('SELECT id, abbr FROM users ORDER BY id');
        self::assertContains('UTE', $before);

        $this->migrateUp();

        self::assertSame(
            ['COLUMN_TYPE' => 'varchar(255)', 'IS_NULLABLE' => 'YES', 'COLUMN_DEFAULT' => 'NULL', 'COLLATION_NAME' => 'utf8mb3_unicode_ci'],
            $this->column(),
        );
        self::assertSame($before, $this->database->fetchAllKeyValue('SELECT id, abbr FROM users ORDER BY id'));
    }

    public function testTheMigrationChangesNothingOnTheNewLayout(): void
    {
        $before = $this->column();
        self::assertSame('YES', $before['IS_NULLABLE'] ?? null);

        self::assertSame([], $this->migrateUp());

        self::assertSame($before, $this->column());
    }

    public function testThereIsNoWayBackToTheOldColumn(): void
    {
        $this->expectException(IrreversibleMigration::class);

        $this->migration()->down($this->database->createSchemaManager()->introspectSchema());
    }

    private function useTheOldColumn(): void
    {
        $this->database->executeStatement('ALTER TABLE users MODIFY abbr ' . self::OLD_COLUMN);
    }

    /**
     * @return list<string> the statements that ran
     */
    private function migrateUp(): array
    {
        $migration = $this->migration();
        $migration->up($this->database->createSchemaManager()->introspectSchema());
        $statements = [];
        foreach ($migration->getSql() as $query) {
            $this->database->executeStatement($query->getStatement());
            $statements[] = $query->getStatement();
        }

        return $statements;
    }

    private function migration(): AbstractMigration
    {
        require_once self::FILE;
        $class = 'DoctrineMigrations\\' . basename(self::FILE, '.php');
        $migration = new $class($this->database, new NullLogger());
        self::assertInstanceOf(AbstractMigration::class, $migration);

        return $migration;
    }

    private function createAccount(string $caller): void
    {
        match ($caller) {
            'command' => $this->createByCommand(),
            'directory' => $this->createBySignIn(),
            default => $this->createByImport(),
        };
    }

    private function createByCommand(): void
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester(new Application(self::$kernel)->find('app:user:create'));

        self::assertSame(0, $tester->execute(['username' => self::USERNAME, '--type' => 'DEV', '--password' => 'an-invented-password']));
    }

    /** The real authenticator and the real database; only the directory is a stand-in that accepts the sign-in. */
    private function createBySignIn(): void
    {
        $directory = self::createStub(LdapClientService::class);
        foreach (['setHost', 'setPort', 'setReadUser', 'setReadPass', 'setBaseDn', 'setUserName', 'setUserPass', 'setUseSSL', 'setTlsCaFile', 'setTlsSkipVerify', 'setUserNameField'] as $setter) {
            $directory->method($setter)->willReturnSelf();
        }
        $directory->method('login')->willReturn(true);
        $directory->method('getTeams')->willReturn([]);

        $authenticator = new LoginFormAuthenticator(
            $this->entityManager(),
            self::createStub(RouterInterface::class),
            new ParameterBag([
                'ldap_host' => 'ldap.example.com',
                'ldap_port' => 389,
                'ldap_readuser' => '',
                'ldap_readpass' => '',
                'ldap_basedn' => 'dc=example,dc=com',
                'ldap_usessl' => false,
                'ldap_tls_ca_file' => '',
                'ldap_tls_skip_verify' => false,
                'ldap_usernamefield' => 'uid',
                'ldap_create_user' => true,
            ]),
            new NullLogger(),
            $directory,
            self::createStub(PasswordHasherFactoryInterface::class),
            new TwoFactorStatusService(self::createStub(WebauthnCredentialRepository::class)),
        );

        $passport = $authenticator->authenticate(new Request([], ['_username' => self::USERNAME, '_password' => 'an-invented-password', '_csrf_token' => 'token']));
        $userBadge = $passport->getBadge(UserBadge::class);
        self::assertInstanceOf(UserBadge::class, $userBadge);
        self::assertInstanceOf(User::class, $userBadge->getUser());
    }

    private function createByImport(): void
    {
        $entityManager = $this->entityManager();
        $ticketSystem = $entityManager->getRepository(TicketSystem::class)->findOneBy([]);
        self::assertInstanceOf(TicketSystem::class, $ticketSystem);

        new JiraAuthorMapper($entityManager)->createShadow(new JiraWorkLog(id: 1, authorAccountId: 'an-invented-account', authorName: self::USERNAME), $ticketSystem);
        $entityManager->flush();
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    /**
     * @return array<string, mixed>|false false when there is no such account
     */
    private function storedShortName(): array|false
    {
        return $this->database->fetchAssociative('SELECT abbr FROM users WHERE username = ?', [self::USERNAME]);
    }

    /**
     * @return array<string, mixed>|false
     */
    private function column(): array|false
    {
        return $this->database->fetchAssociative("SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'abbr'");
    }
}
