<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Controller;

use Iterator;
use OpenSSLAsymmetricKey;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AbstractWebTestCase;
use Tests\Traits\SoftwareAuthenticatorTrait;

use function array_diff_key;
use function assert;
use function base64_encode;
use function is_array;
use function is_string;
use function openssl_pkey_get_details;
use function random_bytes;
use function str_pad;

use const STR_PAD_LEFT;

/**
 * A passkey that is already in the database signs in without a new registration.
 * The row is written with SQL, column by column as webauthn-symfony-bundle 5.3.19
 * stored it, so no code of the installed version shapes it.
 *
 * @internal
 *
 * @coversNothing
 */
final class PasskeyStoredCredentialTest extends AbstractWebTestCase
{
    use SoftwareAuthenticatorTrait;

    private const string RP_ID = 'example.com';

    private const string ORIGIN = 'https://tt.example.com';

    private const string CREDENTIAL_ID = 'stored-credential-id-0001';

    private const string HANDLE = '0d9a2f5e-6f0c-4a53-9c57-1f3a5b7c9d11';

    /** @var array<mixed> */
    private array $envBackup = [];

    #[Override]
    protected function setUp(): void
    {
        $this->envBackup = $_ENV;
        // The RP ID is the registrable domain, the origin a host below it.
        $_ENV['WEBAUTHN_RP_ID'] = self::RP_ID;
        $_ENV['WEBAUTHN_ALLOWED_ORIGINS'] = self::ORIGIN;
        parent::setUp();
    }

    #[Override]
    protected function tearDown(): void
    {
        $_ENV = $this->envBackup;
        parent::tearDown();
    }

    #[DataProvider('storedRpIdProvider')]
    public function testAStoredPasskeySignsIn(?string $storedRpId, string $rpIdAfterwards): void
    {
        $key = $this->newKey();
        $stored = $this->storeCredential($key, $storedRpId, 4);

        $result = $this->signIn($key, 5);

        $this->assertStatusCode(200);
        self::assertTrue($result['ok'] ?? null);
        $row = $this->storedRow();
        self::assertSame($rpIdAfterwards, $row['rp_id'] ?? null);
        self::assertEquals(5, $row['counter'] ?? null);
        // The sign-in rewrites nothing that identifies the passkey.
        $changes = ['id' => true, 'rp_id' => true, 'counter' => true];
        self::assertEquals(array_diff_key($stored, $changes), array_diff_key($row, $changes));
    }

    /**
     * The verification uses the RP ID of the login options; the stored one never
     * refuses a passkey.
     *
     * @return Iterator<string, array{string|null, string}>
     */
    public static function storedRpIdProvider(): Iterator
    {
        yield 'row older than the column' => [null, self::RP_ID];
        yield 'row with the RP ID' => [self::RP_ID, self::RP_ID];
        yield 'RP ID stored in another case' => ['Example.COM', 'Example.COM'];
    }

    /** The signature counter is an unsigned 32-bit number (WebAuthn, authenticator data). */
    public function testTheHighestCounterIsStored(): void
    {
        $key = $this->newKey();
        $this->storeCredential($key, self::RP_ID, 0);

        $this->signIn($key, 4294967295);

        $this->assertStatusCode(200);
        self::assertEquals(4294967295, $this->storedRow()['counter'] ?? null);
    }

    public function testACounterThatDidNotIncreaseIsRefused(): void
    {
        $key = $this->newKey();
        $this->storeCredential($key, self::RP_ID, 4);

        $this->signIn($key, 4);

        $this->assertStatusCode(401);
        self::assertEquals(4, $this->storedRow()['counter'] ?? null);
    }

    public function testAnAssertionWithoutUserVerificationIsRefused(): void
    {
        $key = $this->newKey();
        $this->storeCredential($key, self::RP_ID, 4);

        // User present, not verified.
        $this->signIn($key, 5, 0x01);

        $this->assertStatusCode(401);
    }

    public function testASignatureOfAnotherKeyIsRefused(): void
    {
        $this->storeCredential($this->newKey(), self::RP_ID, 4);

        $this->signIn($this->newKey(), 5);

        $this->assertStatusCode(401);
    }

    /** A signed answer counts only for the challenge that this session asked for. */
    #[DataProvider('wrongChallengeProvider')]
    public function testAWrongChallengeIsRefused(bool $issuedToAnotherSession): void
    {
        $key = $this->newKey();
        $this->storeCredential($key, self::RP_ID, 4);
        $challenge = $issuedToAnotherSession
            ? $this->post('/login/options', [])['challenge'] ?? null
            : $this->base64Url(random_bytes(32));
        self::assertIsString($challenge);

        // The sign-in starts a session of its own and asks for its own options.
        $this->signIn($key, 5, challenge: $challenge);

        $this->assertStatusCode(401);
        self::assertEquals(4, $this->storedRow()['counter'] ?? null);

        // Only the challenge was wrong: the same passkey and counter sign in.
        $this->signIn($key, 5);
        $this->assertStatusCode(200);
    }

    /**
     * @return Iterator<string, array{bool}>
     */
    public static function wrongChallengeProvider(): Iterator
    {
        yield 'never issued' => [false];
        yield 'issued to another session' => [true];
    }

    /**
     * @param int<0, 255> $flags
     *
     * @return array<mixed>
     */
    private function signIn(OpenSSLAsymmetricKey $key, int $counter, int $flags = 0x05, ?string $challenge = null): array
    {
        return $this->login($key, self::ORIGIN, $this->base64Url(self::HANDLE), self::RP_ID, self::CREDENTIAL_ID, counter: $counter, flags: $flags, challenge: $challenge);
    }

    /**
     * @return array<string, mixed> the stored columns
     */
    private function storeCredential(OpenSSLAsymmetricKey $key, ?string $rpId, int $counter): array
    {
        $details = openssl_pkey_get_details($key);
        assert(is_array($details) && is_array($details['ec']) && is_string($details['ec']['x']) && is_string($details['ec']['y']));
        // COSE key, CBOR: {1: 2, 3: -7, -1: 1, -2: x, -3: y}.
        $publicKey = "\xA5\x01\x02\x03\x26\x20\x01\x21\x58\x20" . str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)
            . "\x22\x58\x20" . str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
        $row = [
            'public_key_credential_id' => base64_encode(self::CREDENTIAL_ID),
            'type' => 'public-key',
            'transports' => '[]',
            'attestation_type' => 'none',
            'trust_path' => '[]',
            'aaguid' => '00000000-0000-0000-0000-000000000000',
            'credential_public_key' => base64_encode($publicKey),
            'user_handle' => self::HANDLE,
            'counter' => $counter,
            'other_ui' => null,
            'backup_eligible' => 0,
            'backup_status' => 0,
            'uv_initialized' => 1,
            'rp_id' => $rpId,
        ];
        self::assertNotNull($this->connection);
        $this->connection->executeStatement('UPDATE users SET webauthn_user_handle = ? WHERE id = 1', [self::HANDLE]);
        $this->connection->insert('webauthn_credentials', $row);

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function storedRow(): array
    {
        self::assertNotNull($this->connection);
        $rows = $this->connection->fetchAllAssociative('SELECT * FROM webauthn_credentials');
        self::assertCount(1, $rows);

        return $rows[0];
    }
}
