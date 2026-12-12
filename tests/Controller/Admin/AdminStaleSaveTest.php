<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller\Admin;

use App\Entity\Customer;
use App\Entity\Project;
use App\Entity\TicketSystem;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Tests\AbstractWebTestCase;
use Tests\Traits\LocalPasswordTestTrait;

use function is_array;
use function is_numeric;
use function json_decode;
use function json_encode;
use function str_replace;

use const JSON_THROW_ON_ERROR;
use const PASSWORD_DEFAULT;

/**
 * Optimistic locking of the admin saves (#1134). Every admin page saves a whole
 * row; a save that names the version of the row it was edited from is refused
 * with a 409 once the row changed since, so a late save of an old edit cannot
 * overwrite a newer one. The version counts only changes of the fields the
 * admin form edits: a login, a settings change other than the locale or a sync
 * that writes the same row leaves it alone, and so does a save that changes
 * nothing. A save without a version (an older client) is not checked.
 *
 * @internal
 *
 * @coversNothing
 */
final class AdminStaleSaveTest extends AbstractWebTestCase
{
    use LocalPasswordTestTrait;

    /**
     * Admin B saves first, admin A's save still names the version both started
     * from: A's save is refused and B's change stays.
     */
    #[DataProvider('entities')]
    public function testStaleSaveIsRefusedWith409AndKeepsTheNewerSave(string $entity): void
    {
        [$id, $created] = $this->create($entity);

        $newer = $this->save($entity, $this->changed($entity, $id, 'B'), $created);
        $this->assertStatusCode(200);
        self::assertSame($created + 1, $newer['version'] ?? null);

        $refused = $this->save($entity, $this->changed($entity, $id, 'A'), $created);

        $this->assertStatusCode(409);
        self::assertIsString($refused['message'] ?? null);
        self::assertNotSame('', $refused['message']);
        self::assertSame($this->storedMark($entity, $id, 'B'), $this->storedMark($entity, $id));
        self::assertSame($created + 1, $this->storedVersion($entity, $id));
    }

    /**
     * A text field is compared as text: a name changed between two spellings
     * of the same number is a change, so the version moves and a save started
     * from the old version is refused instead of writing the old name back.
     */
    #[DataProvider('numberLikeNames')]
    public function testNumberLikeTextChangeMovesTheVersion(string $loaded, string $changed): void
    {
        $created = $this->post('/activity/save', ['name' => $loaded, 'needsTicket' => false, 'factor' => 1.0]);
        $this->assertStatusCode(200);
        $id = $created['id'] ?? $created[0] ?? null;
        self::assertIsInt($id);
        $version = $created['version'] ?? null;
        self::assertIsInt($version);

        $newer = $this->post('/activity/save', ['id' => $id, 'name' => $changed, 'needsTicket' => false, 'factor' => 1.0, 'version' => $version]);
        $this->assertStatusCode(200);
        self::assertSame($version + 1, $newer['version'] ?? null);

        $this->post('/activity/save', ['id' => $id, 'name' => $loaded, 'needsTicket' => false, 'factor' => 1.0, 'version' => $version]);

        $this->assertStatusCode(409);
        self::assertSame($changed, $this->db()->fetchOne('SELECT name FROM activities WHERE id = ?', [$id]));
    }

    /** @return iterable<string, array{string, string}> */
    public static function numberLikeNames(): iterable
    {
        yield 'leading zero' => ['0815', '815'];
        yield 'decimal places' => ['1.00', '1.0'];
        yield 'exponent' => ['100', '1e2'];
        yield 'last of 18 digits' => ['123456789012345678', '123456789012345679'];
    }

    /**
     * A holiday deleted and stored again on its day is another record, though
     * its version starts at 1 again: a save of the deleted one names its id and
     * is refused instead of overwriting the new holiday.
     */
    public function testSaveOfADeletedHolidayDoesNotOverwriteOneStoredAgainOnItsDay(): void
    {
        [$id, $created] = $this->create('holiday');
        $this->post('/holiday/delete', ['day' => '2031-05-05']);
        $this->assertStatusCode(200);
        $this->post('/holiday/save', $this->created('holiday'));
        $this->assertStatusCode(200);
        $again = $this->db()->fetchAssociative("SELECT id, version FROM holidays WHERE day = '2031-05-05'");
        self::assertIsArray($again);
        self::assertNotEquals($id, $again['id']);
        self::assertEquals($created, $again['version']);

        $this->save('holiday', $this->changed('holiday', $id, 'A'), $created);

        $this->assertStatusCode(404);
        self::assertSame('Stale holiday C', $this->db()->fetchOne("SELECT name FROM holidays WHERE day = '2031-05-05'"));
    }

    /**
     * The id names the holiday an edit changes, whatever originalDay says: an
     * edit started before the holiday moved to another day names the day it
     * left, and still updates it there.
     */
    public function testHolidaySaveWithAnIdIgnoresAStaleOriginalDay(): void
    {
        [$id, $created] = $this->create('holiday');
        $moved = $this->save('holiday', ['day' => '2031-05-06'] + $this->changed('holiday', $id, 'C'), $created);
        $this->assertStatusCode(200);
        self::assertSame($id, $moved['id'] ?? null);

        $this->save('holiday', ['day' => '2031-05-06'] + $this->changed('holiday', $id, 'A'), $created + 1);

        $this->assertStatusCode(200);
        self::assertSame([['day' => '2031-05-06', 'name' => 'Stale holiday A']], $this->db()->fetchAllAssociative('SELECT day, name FROM holidays WHERE id = ?', [$id]));
    }

    /** The holiday list and a holiday save answer the holiday's own id. */
    public function testHolidayListAndSaveAnswerTheRowId(): void
    {
        $saved = $this->post('/holiday/save', $this->created('holiday'));
        $this->assertStatusCode(200);
        $id = $this->db()->fetchOne("SELECT id FROM holidays WHERE day = '2031-05-05'");
        self::assertEquals($id, $saved['id'] ?? null);

        $this->client->request('GET', '/getAllHolidays');
        $this->assertStatusCode(200);
        $listed = array_values(array_filter($this->getJsonResponse($this->client->getResponse()), static fn (mixed $row): bool => is_array($row) && is_array($row['holiday'] ?? null) && '2031-05-05' === ($row['holiday']['day'] ?? null)));
        self::assertCount(1, $listed);
        self::assertIsArray($listed[0]);
        self::assertIsArray($listed[0]['holiday']);
        self::assertEquals($id, $listed[0]['holiday']['id'] ?? null);
    }

    /** A save naming the current version is written and answers the next one. */
    #[DataProvider('entities')]
    public function testSaveNamingTheCurrentVersionAnswersTheNextVersion(string $entity): void
    {
        [$id, $created] = $this->create($entity);

        $saved = $this->save($entity, $this->changed($entity, $id, 'B'), $created);

        $this->assertStatusCode(200);
        self::assertSame($created + 1, $saved['version'] ?? null);
        self::assertSame($created + 1, $this->storedVersion($entity, $id));
        self::assertSame($this->storedMark($entity, $id, 'B'), $this->storedMark($entity, $id));
    }

    /**
     * A save that changes nothing (the grid saving a row left unchanged, a
     * re-sent save) does not move the version, so it cannot make another
     * admin's open edit stale.
     */
    #[DataProvider('entities')]
    public function testUnchangedResaveKeepsTheVersion(string $entity): void
    {
        [$id, $created] = $this->create($entity);

        $saved = $this->save($entity, $this->changed($entity, $id, 'C'), $created);

        $this->assertStatusCode(200);
        self::assertSame($created, $saved['version'] ?? null);
        self::assertSame($created, $this->storedVersion($entity, $id));
    }

    /** A save naming no version (a client that predates #1134) is not checked. */
    #[DataProvider('entities')]
    public function testSaveWithoutVersionIsNotChecked(string $entity): void
    {
        [$id, $created] = $this->create($entity);
        $this->save($entity, $this->changed($entity, $id, 'B'), $created);

        $this->save($entity, $this->changed($entity, $id, 'A'), null);

        $this->assertStatusCode(200);
        self::assertSame($this->storedMark($entity, $id, 'A'), $this->storedMark($entity, $id));
    }

    /**
     * Admin B saves the record, admin A deletes it from the list loaded before:
     * the delete names the version A loaded and is refused, B's change stays
     * (#1159).
     */
    #[DataProvider('entities')]
    public function testStaleDeleteIsRefusedWith409AndKeepsTheRecord(string $entity): void
    {
        [$id, $created] = $this->create($entity);
        $this->save($entity, $this->changed($entity, $id, 'B'), $created);
        $this->assertStatusCode(200);

        $refused = $this->delete($entity, ['id' => $id, 'version' => $created]);

        $this->assertStatusCode(409);
        self::assertIsString($refused['message'] ?? null);
        self::assertSame($this->storedMark($entity, $id, 'B'), $this->storedMark($entity, $id));
    }

    /** A delete naming the version stored now removes the record. */
    #[DataProvider('entities')]
    public function testDeleteNamingTheCurrentVersionRemovesTheRecord(string $entity): void
    {
        [$id, $created] = $this->create($entity);

        $this->delete($entity, ['id' => $id, 'version' => $created]);

        $this->assertStatusCode(200);
        self::assertFalse($this->isStored($entity, $id));
    }

    /** A delete naming a version of a record that is gone answers 404. */
    #[DataProvider('entities')]
    public function testDeleteOfAGoneRecordAnswers404(string $entity): void
    {
        [$id, $created] = $this->create($entity);
        $this->delete($entity, ['id' => $id, 'version' => $created]);
        $this->assertStatusCode(200);

        $this->delete($entity, ['id' => $id, 'version' => $created]);

        $this->assertStatusCode(404);
    }

    /** A delete naming no version (an older client) is not compared. */
    #[DataProvider('entities')]
    public function testDeleteWithoutVersionIsNotChecked(string $entity): void
    {
        [$id, $created] = $this->create($entity);
        $this->save($entity, $this->changed($entity, $id, 'B'), $created);
        $this->assertStatusCode(200);

        $this->delete($entity, ['id' => $id]);

        $this->assertStatusCode(200);
        self::assertFalse($this->isStored($entity, $id));
    }

    /**
     * A holiday deleted and stored again on its day is another record with a
     * new id, though its version starts at 1 again: a delete of the old one
     * answers 404 and the new holiday stays.
     */
    public function testDeleteOfADeletedHolidayLeavesOneStoredAgainOnItsDay(): void
    {
        [$id, $created] = $this->create('holiday');
        $this->delete('holiday', ['id' => $id, 'version' => $created]);
        $this->assertStatusCode(200);
        [$again] = $this->create('holiday');

        $this->delete('holiday', ['id' => $id, 'version' => $created]);

        $this->assertStatusCode(404);
        self::assertTrue($this->isStored('holiday', $again));
    }

    /** A client that names a holiday by its day only still deletes it. */
    public function testHolidayDeleteByDayStillDeletes(): void
    {
        [$id] = $this->create('holiday');

        $this->delete('holiday', ['day' => '2031-05-05']);

        $this->assertStatusCode(200);
        self::assertFalse($this->isStored('holiday', $id));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function entities(): iterable
    {
        foreach (['activity', 'contract', 'customer', 'holiday', 'personio', 'preset', 'project', 'team', 'ticketsystem', 'user'] as $entity) {
            yield $entity => [$entity];
        }
    }

    /**
     * A write of a field the admin form does not edit — a two-factor change, a
     * user's own settings, the subticket sync, the Jira cloud id lookup, the
     * Tempo customer import — leaves the version alone: an admin save started
     * before it is accepted.
     */
    #[DataProvider('writesOutsideTheAdminForm')]
    public function testWriteOutsideTheAdminFormKeepsTheVersion(string $entity, string $write): void
    {
        [$id, $created] = $this->create($entity);
        $this->ormWrite($entity, $id, $write);

        $this->save($entity, $this->changed($entity, $id, 'B'), $created);

        $this->assertStatusCode(200);
        self::assertSame($this->storedMark($entity, $id, 'B'), $this->storedMark($entity, $id));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function writesOutsideTheAdminForm(): iterable
    {
        yield 'user two-factor' => ['user', 'twoFactor'];
        yield 'user settings' => ['user', 'settings'];
        yield 'project subticket sync' => ['project', 'subtickets'];
        yield 'ticket system cloud id' => ['ticketsystem', 'cloudId'];
        yield 'customer tempo key' => ['customer', 'tempoKey'];
    }

    /**
     * The admin form edits a user's locale too, so a user changing their own
     * locale makes an admin save started before it stale.
     */
    public function testOwnLocaleChangeMakesAnOpenAdminSaveStale(): void
    {
        [$id, $created] = $this->create('user');
        $this->ormWrite('user', $id, 'locale');

        $this->save('user', $this->changed('user', $id, 'B'), $created);

        $this->assertStatusCode(409);
        self::assertSame('en', $this->db()->fetchOne('SELECT locale FROM users WHERE id = ?', [$id]));
    }

    /** A change of only the teams is a change of the row. */
    #[DataProvider('withTeams')]
    public function testTeamsOnlyChangeMovesTheVersion(string $entity): void
    {
        [$id, $created] = $this->create($entity);

        $saved = $this->save($entity, ['teams' => [1, 2]] + $this->changed($entity, $id, 'C'), $created);

        $this->assertStatusCode(200);
        self::assertSame($created + 1, $saved['version'] ?? null);
        $this->save($entity, $this->changed($entity, $id, 'B'), $created);
        $this->assertStatusCode(409);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function withTeams(): iterable
    {
        yield 'customer' => ['customer'];
        yield 'user' => ['user'];
    }

    /**
     * Two saves of the same version: the other one commits after this one
     * loaded the row and before it writes. The check under the row lock refuses
     * this one instead of overwriting.
     */
    public function testSaveRacingAnotherSaveOfTheSameVersionIsRefusedWith409(): void
    {
        [$id, $created] = $this->create('activity');
        $this->onNextSaveLoad("UPDATE activities SET version = version + 1, name = 'Racing other save' WHERE id = ?", $id);

        $this->save('activity', $this->changed('activity', $id, 'A'), $created);

        $this->assertStatusCode(409);
        self::assertSame('Racing other save', $this->db()->fetchOne('SELECT name FROM activities WHERE id = ?', [$id]));
    }

    /**
     * A user's own settings change through the settings API: the locale is a
     * field of the admin user form, so an admin save opened before it is
     * refused; another setting is not, so the admin save goes through.
     */
    #[DataProvider('ownSettingsChanges')]
    public function testOwnSettingsChangeThroughTheApi(string $setting, mixed $value, int $status): void
    {
        $loaded = $this->storedVersion('user', 2);
        $this->logInSession('developer');
        $this->client->jsonRequest('PATCH', '/api/v2/settings', [$setting => $value]);
        $this->assertStatusCode(200);
        $this->entityManager()->clear();
        $this->logInSession();

        $this->save('user', ['id' => 2, 'username' => 'developer', 'abbr' => 'NPL', 'type' => 'DEV', 'locale' => 'de', 'active' => true, 'teams' => [2]], $loaded);

        $this->assertStatusCode($status);
        self::assertSame(409 === $status ? 'en' : 'de', $this->db()->fetchOne('SELECT locale FROM users WHERE id = 2'));
    }

    /**
     * A password change does not move the user's version (maintainer decision
     * on #1134): an admin save opened before it is accepted, and the new
     * password stays, because the admin save leaves an empty password alone.
     */
    public function testOwnPasswordChangeLeavesAnOpenAdminSaveValid(): void
    {
        $this->setStoredPassword(2, password_hash('oldpass12', PASSWORD_DEFAULT));
        $loaded = $this->storedVersion('user', 2);
        $this->logInSession('developer');
        $this->client->request('POST', '/settings/password', ['currentPassword' => 'oldpass12', 'newPassword' => 'brandnew34'], [], ['HTTP_ACCEPT' => 'application/json']);
        $this->assertStatusCode(200);
        self::assertSame($loaded, $this->storedVersion('user', 2));
        $this->entityManager()->clear();
        $this->logInSession();

        $this->save('user', ['id' => 2, 'username' => 'developer', 'abbr' => 'NPL', 'type' => 'DEV', 'locale' => 'de', 'active' => true, 'teams' => [2]], $loaded);

        $this->assertStatusCode(200);
        $stored = $this->db()->fetchOne('SELECT password FROM users WHERE id = 2');
        self::assertIsString($stored);
        self::assertTrue(password_verify('brandnew34', $stored), 'the new password stays');
    }

    /** A password an admin sets in the user form does not move the version either. */
    public function testAdminPasswordChangeKeepsTheVersion(): void
    {
        $loaded = $this->storedVersion('user', 2);

        $saved = $this->save('user', ['id' => 2, 'username' => 'developer', 'abbr' => 'NPL', 'type' => 'DEV', 'locale' => 'de', 'active' => true, 'teams' => [2], 'password' => 'adminset99', 'authSource' => 'local'], $loaded);

        $this->assertStatusCode(200);
        self::assertSame($loaded, $saved['version'] ?? null);
        self::assertSame($loaded, $this->storedVersion('user', 2));
        $stored = $this->db()->fetchOne('SELECT password FROM users WHERE id = 2');
        self::assertIsString($stored);
        self::assertTrue(password_verify('adminset99', $stored), 'the password is set');
    }

    /**
     * @return iterable<string, array{string, mixed, int}>
     */
    public static function ownSettingsChanges(): iterable
    {
        yield 'locale' => ['locale', 'en', 409];
        yield 'suggest time' => ['suggest_time', false, 200];
    }

    /**
     * A user's own locale or password is written over an admin save that
     * committed after the request loaded the user: both changes stay. Without
     * the locked read the write failed with an error page.
     */
    public function testOwnLocaleSaveRacingAnAdminSaveKeepsBoth(): void
    {
        $this->logInSession('developer');
        $before = $this->storedVersion('user', 2);
        $this->onNextSaveLoad("UPDATE users SET version = version + 1, abbr = 'RAC' WHERE id = ?", 2, User::class);

        $this->client->jsonRequest('PATCH', '/api/v2/settings', ['locale' => 'en']);

        $this->assertStatusCode(200);
        self::assertSame(['en', 'RAC'], array_values((array) $this->db()->fetchAssociative('SELECT locale, abbr FROM users WHERE id = 2')));
        self::assertSame($before + 2, $this->storedVersion('user', 2));
    }

    public function testOwnPasswordChangeRacingAnAdminSaveKeepsBoth(): void
    {
        $this->setStoredPassword(1, password_hash('oldpass12', PASSWORD_DEFAULT));
        $this->logInSession('unittest');
        $this->onNextSaveLoad("UPDATE users SET version = version + 1, abbr = 'RAC' WHERE id = ?", 1, User::class);

        $this->client->request('POST', '/settings/password', ['currentPassword' => 'oldpass12', 'newPassword' => 'brandnew34'], [], ['HTTP_ACCEPT' => 'application/json']);

        $this->assertStatusCode(200);
        $stored = $this->db()->fetchAssociative('SELECT password, abbr FROM users WHERE id = 1');
        self::assertIsArray($stored);
        self::assertIsString($stored['password']);
        self::assertTrue(password_verify('brandnew34', $stored['password']), 'the new password is stored');
        self::assertSame('RAC', $stored['abbr']);
        $this->client->request('GET', '/api/v2/settings');
        $this->assertStatusCode(200);
    }

    /**
     * The API v2 offboarding toggles name no version: they apply the active
     * flag over an admin save that committed after the record was loaded,
     * instead of failing on it.
     */
    /** @param class-string $class */
    #[DataProvider('activeToggles')]
    public function testActiveToggleRacingAnAdminSaveKeepsBoth(string $path, string $table, string $column, int $id, string $class): void
    {
        $this->onNextSaveLoad('UPDATE ' . $table . ' SET version = version + 1, ' . $column . " = 'RAC' WHERE id = ?", $id, $class);

        $this->client->request('POST', $path);

        $this->assertStatusCode(200);
        self::assertEquals(['active' => 0, $column => 'RAC'], $this->db()->fetchAssociative('SELECT active, ' . $column . ' FROM ' . $table . ' WHERE id = ?', [$id]));
    }

    /** @return iterable<string, array{string, string, string, int, class-string}> */
    public static function activeToggles(): iterable
    {
        yield 'project' => ['/api/v2/projects/1/deactivate', 'projects', 'name', 1, Project::class];
        yield 'customer' => ['/api/v2/customers/1/deactivate', 'customers', 'name', 1, Customer::class];
        yield 'user' => ['/api/v2/users/2/deactivate', 'users', 'abbr', 2, User::class];
    }

    public function testProjectUpdateRacingAnAdminSaveKeepsBoth(): void
    {
        $this->onNextSaveLoad("UPDATE projects SET version = version + 1, name = 'Racing other save' WHERE id = ?", 1, Project::class);

        $service = self::getContainer()->get(\App\Service\AdminOnboardingService::class);
        self::assertInstanceOf(\App\Service\AdminOnboardingService::class, $service);
        $service->updateProject(new \App\Dto\ProjectUpdateDto(id: 1, global: true));

        self::assertEquals(['global' => 1, 'name' => 'Racing other save'], $this->db()->fetchAssociative('SELECT global, name FROM projects WHERE id = 1'));
    }

    /**
     * A new contract ends the user's open one; when an admin saved that one
     * after this request loaded it, the save is refused like any stale admin
     * save: a 409, and neither contract is written.
     */
    public function testNewContractEndingAnOpenOneThatChangedMeanwhileIsRefusedWith409(): void
    {
        $this->onNextSaveLoad('UPDATE contracts SET version = version + 1 WHERE id = ?', 4, \App\Entity\Contract::class);

        $this->post('/contract/save', ['user_id' => 2, 'start' => '2031-01-01', 'end' => null, 'hours_0' => 0.0, 'hours_1' => 8.0, 'hours_2' => 8.0, 'hours_3' => 8.0, 'hours_4' => 8.0, 'hours_5' => 8.0, 'hours_6' => 0.0]);

        $this->assertStatusCode(409);
        self::assertNull($this->db()->fetchOne('SELECT end FROM contracts WHERE id = 4'));
        self::assertEquals(1, $this->db()->fetchOne('SELECT COUNT(*) FROM contracts WHERE user_id = 2'));
    }

    /**
     * A save naming no version (an older client) is not compared with one, but
     * another save committing between its load and its write still refuses it:
     * the write moves the version on only from the one it loaded.
     */
    public function testSaveWithoutVersionRacingAnotherSaveIsRefusedWith409(): void
    {
        [$id] = $this->create('activity');
        $this->onNextSaveLoad("UPDATE activities SET version = version + 1, name = 'Racing other save' WHERE id = ?", $id);

        $this->save('activity', $this->changed('activity', $id, 'A'), null);

        $this->assertStatusCode(409);
        self::assertSame('Racing other save', $this->db()->fetchOne('SELECT name FROM activities WHERE id = ?', [$id]));
    }

    /**
     * The admin list shows each record with the version a save of it names: the
     * row the frontend edits is all it knows of the record.
     */
    #[DataProvider('entities')]
    public function testListedRowCarriesTheVersionTheSaveAnswered(string $entity): void
    {
        [$id, $created] = $this->create($entity);
        $this->save($entity, $this->changed($entity, $id, 'B'), $created);
        $this->assertStatusCode(200);

        [$endpoint, $rowKey] = match ($entity) {
            'activity' => ['/getActivities', 'activity'],
            'contract' => ['/getContracts', 'contract'],
            'customer' => ['/getAllCustomers', 'customer'],
            'holiday' => ['/getAllHolidays', 'holiday'],
            'personio' => ['/getPersonioConfigs', 'personio'],
            'preset' => ['/getAllPresets', 'preset'],
            'project' => ['/getAllProjects', 'project'],
            'team' => ['/getAllTeams', 'team'],
            'ticketsystem' => ['/getTicketSystems', 'ticketSystem'],
            'user' => ['/getAllUsers', 'user'],
            default => self::fail('No list for ' . $entity),
        };
        $this->client->request('GET', $endpoint);
        $this->assertStatusCode(200);
        $listed = null;
        foreach ($this->getJsonResponse($this->client->getResponse()) as $wrapped) {
            $row = is_array($wrapped) ? ($wrapped[$rowKey] ?? null) : null;
            if (is_array($row) && $this->isListedRowOf($entity, $row, $id)) {
                $listed = $row;
            }
        }

        self::assertIsArray($listed, $entity . ' ' . $id . ' is listed');
        self::assertSame($created + 1, $listed['version'] ?? null);
    }

    /**
     * Whether a listed row is the record $id; a holiday is listed by its day.
     *
     * @param array<mixed> $row
     */
    private function isListedRowOf(string $entity, array $row, int $id): bool
    {
        if ('holiday' === $entity) {
            return '2031-05-05' === ($row['day'] ?? null);
        }

        return is_numeric($row['id'] ?? null) && (int) $row['id'] === $id;
    }

    /**
     * Creates a row of $entity through its admin save and returns its id and
     * the version the save answered.
     *
     * @return array{int, int}
     */
    private function create(string $entity): array
    {
        $data = $this->post($this->endpoint($entity), $this->created($entity));
        $this->assertStatusCode(200);
        $id = 'holiday' === $entity ? $this->db()->fetchOne("SELECT id FROM holidays WHERE day = '2031-05-05'") : ($data['id'] ?? $data[0] ?? null);
        if (is_numeric($id)) {
            $id = (int) $id;
        }

        self::assertIsInt($id);
        $version = $data['version'] ?? null;
        self::assertIsInt($version, 'the save answers the version');

        return [$id, $version];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<int|string, mixed>
     */
    private function save(string $entity, array $payload, ?int $version): array
    {
        if (null !== $version) {
            $payload['version'] = $version;
        }

        return $this->post($this->endpoint($entity), $payload);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<int|string, mixed>
     */
    private function delete(string $entity, array $payload): array
    {
        return $this->post(str_replace('/save', '/delete', $this->endpoint($entity)), $payload);
    }

    private function isStored(string $entity, int $id): bool
    {
        return false !== $this->db()->fetchOne('SELECT id FROM ' . $this->markColumn($entity)[0] . ' WHERE id = ?', [$id]);
    }

    private function endpoint(string $entity): string
    {
        return [
            'activity' => '/activity/save',
            'contract' => '/contract/save',
            'customer' => '/customer/save',
            'holiday' => '/holiday/save',
            'personio' => '/personio-config/save',
            'preset' => '/preset/save',
            'project' => '/project/save',
            'team' => '/team/save',
            'ticketsystem' => '/ticketsystem/save',
            'user' => '/user/save',
        ][$entity];
    }

    /**
     * The create payload; its mark (the field the tests change) holds 'C'.
     *
     * @return array<string, mixed>
     */
    private function created(string $entity): array
    {
        return ['id' => 0] + $this->changed($entity, 0, 'C');
    }

    /**
     * A whole-row payload whose mark field holds $mark: 'C' is the row as
     * created, 'A' and 'B' are two admins' edits of it.
     *
     * @return array<string, mixed>
     */
    private function changed(string $entity, int $id, string $mark): array
    {
        $name = 'Stale ' . $entity . ' ' . $mark;
        $row = match ($entity) {
            'activity' => ['name' => $name, 'needsTicket' => false, 'factor' => 1.0],
            'contract' => ['user_id' => 5, 'start' => '2031-01-01', 'end' => '2031-12-31', 'hours_0' => 0.0, 'hours_1' => ['A' => 1.0, 'B' => 2.0, 'C' => 8.0][$mark], 'hours_2' => 8.0, 'hours_3' => 8.0, 'hours_4' => 8.0, 'hours_5' => 8.0, 'hours_6' => 0.0],
            'customer' => ['name' => $name, 'active' => true, 'global' => false, 'teams' => [1]],
            'holiday' => ['id' => $id, 'day' => '2031-05-05', 'name' => $name, 'originalDay' => 0 === $id ? '' : '2031-05-05'],
            'personio' => ['name' => $name, 'baseUrl' => 'https://api.personio.test', 'clientId' => 'client', 'clientSecret' => 0 === $id ? 'secret' : '', 'active' => false],
            'preset' => ['name' => $name, 'customer' => 1, 'project' => 1, 'activity' => 1, 'description' => 'Preset'],
            'project' => ['name' => $name, 'customer' => 1, 'active' => true, 'global' => false],
            'team' => ['name' => $name, 'lead_user_id' => 1],
            'ticketsystem' => ['name' => 'Stale TS ' . $mark, 'type' => 'JIRA', 'url' => 'https://jira.test'],
            'user' => ['username' => 'stale' . $mark, 'abbr' => 'SZ' . $mark, 'type' => 'DEV', 'locale' => 'de', 'active' => true, 'teams' => [1]],
            default => self::fail('No payload for ' . $entity),
        };

        return 0 === $id || 'holiday' === $entity ? $row : ['id' => $id] + $row;
    }

    /** The stored value of the mark field, or the one a payload with $mark stores. */
    private function storedMark(string $entity, int $id, ?string $mark = null): string
    {
        if (null !== $mark) {
            return match ($entity) {
                'contract' => (string) ['A' => 1, 'B' => 2, 'C' => 8][$mark],
                'ticketsystem' => 'Stale TS ' . $mark,
                'user' => 'stale' . $mark,
                default => 'Stale ' . $entity . ' ' . $mark,
            };
        }

        [$table, $column] = $this->markColumn($entity);
        $value = $this->db()->fetchOne('SELECT ' . $column . ' FROM ' . $table . ' WHERE id = ?', [$id]);

        self::assertIsScalar($value);

        return 'contract' === $entity ? (string) (int) $value : (string) $value;
    }

    private function storedVersion(string $entity, int $id): int
    {
        $value = $this->db()->fetchOne('SELECT version FROM ' . $this->markColumn($entity)[0] . ' WHERE id = ?', [$id]);
        self::assertIsNumeric($value);

        return (int) $value;
    }

    /**
     * @return array{string, string}
     */
    private function markColumn(string $entity): array
    {
        return match ($entity) {
            'activity' => ['activities', 'name'],
            'contract' => ['contracts', 'hours_1'],
            'customer' => ['customers', 'name'],
            'holiday' => ['holidays', 'name'],
            'personio' => ['personio_configs', 'name'],
            'preset' => ['presets', 'name'],
            'project' => ['projects', 'name'],
            'team' => ['teams', 'name'],
            'ticketsystem' => ['ticket_systems', 'name'],
            'user' => ['users', 'username'],
            default => self::fail('No table for ' . $entity),
        };
    }

    /** A write through the ORM, as the login, settings and sync code does it. */
    private function ormWrite(string $entity, int $id, string $write): void
    {
        $manager = $this->entityManager();
        $manager->clear();
        $class = ['user' => User::class, 'project' => Project::class, 'ticketsystem' => TicketSystem::class, 'customer' => Customer::class][$entity];
        $record = $manager->find($class, $id);
        self::assertNotNull($record);
        match ($write) {
            'twoFactor' => $record instanceof User ? $record->bumpTwoFactorVersion() : null,
            'settings' => $record instanceof User ? $record->setShowEmptyLine(true)->setSuggestTime(false) : null,
            'locale' => $record instanceof User ? $record->setLocale('en') : null,
            'subtickets' => $record instanceof Project ? $record->setSubtickets('SA-1,SA-2') : null,
            'cloudId' => $record instanceof TicketSystem ? $record->setCloudId('cloud-1') : null,
            'tempoKey' => $record instanceof Customer ? $record->setTempoCustomerKey('TEMPO-1') : null,
            default => self::fail('No write ' . $write),
        };
        $manager->flush();
        $manager->clear();
    }

    /**
     * Runs $statement once, right after the next request loads row $id of $class.
     *
     * @param class-string $class
     */
    private function onNextSaveLoad(string $statement, int $id, string $class = \App\Entity\Activity::class): void
    {
        $manager = $this->entityManager();
        $manager->clear();
        $manager->getEventManager()->addEventListener(\Doctrine\ORM\Events::postLoad, new class($manager->getConnection(), $id, $statement, $class) {
            private bool $done = false;

            /** @param class-string $class */
            public function __construct(private readonly Connection $connection, private readonly int $id, private readonly string $statement, private readonly string $class)
            {
            }

            public function postLoad(\Doctrine\ORM\Event\PostLoadEventArgs $postLoadEventArgs): void
            {
                $entity = $postLoadEventArgs->getObject();
                if ($this->done || !$entity instanceof $this->class || !method_exists($entity, 'getId') || $entity->getId() !== $this->id) {
                    return;
                }

                $this->done = true;
                $this->connection->executeStatement($this->statement, [$this->id]);
            }
        });
    }

    private function entityManager(): EntityManagerInterface
    {
        /** @var \Doctrine\Bundle\DoctrineBundle\Registry $doctrine */
        $doctrine = $this->client->getContainer()->get('doctrine');
        $manager = $doctrine->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $manager);

        return $manager;
    }

    private function db(): Connection
    {
        self::assertNotNull($this->connection);

        return $this->connection;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<int|string, mixed>
     */
    private function post(string $uri, array $payload): array
    {
        $this->client->request(Request::METHOD_POST, $uri, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($payload, JSON_THROW_ON_ERROR));
        $content = (string) $this->client->getResponse()->getContent();
        $decoded = '' === $content ? [] : json_decode($content, true);

        return is_array($decoded) ? $decoded : [];
    }
}
