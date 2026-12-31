<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Fixtures\Ldap;

use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use RuntimeException;

use function array_map;
use function array_values;
use function bin2hex;
use function copy;
use function fgets;
use function file_put_contents;
use function gethostname;
use function glob;
use function is_bool;
use function is_resource;
use function is_string;
use function random_bytes;
use function random_int;
use function sprintf;
use function sys_get_temp_dir;
use function time;
use function usleep;

use const OPENSSL_KEYTYPE_EC;
use const PHP_BINARY;

/**
 * The ldap-dev directory behind TLS, with certificates of a CA that only this
 * object knows. The files live in a temporary directory until stop().
 */
final class TlsDirectory
{
    private const string FOREIGN_HOST = 'other.example.com';

    private readonly string $directory;

    private readonly OpenSSLAsymmetricKey $caKey;

    private readonly OpenSSLCertificate $ca;

    /** @var list<resource> */
    private array $processes = [];

    public function __construct(string $caName = 'Test CA')
    {
        $this->directory = sys_get_temp_dir() . '/ldap-tls-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0o700);
        file_put_contents($this->directory . '/openssl.cnf', sprintf(
            "[req]\ndistinguished_name=dn\n[dn]\n[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign\n[own]\nsubjectAltName=DNS:%s\n[foreign]\nsubjectAltName=DNS:%s\n",
            self::host(),
            self::FOREIGN_HOST,
        ));
        $this->caKey = $this->key();
        $this->ca = $this->sign($caName, $this->caKey, null, 'ca', 1);
        openssl_x509_export_to_file($this->ca, $this->caFile());
        $hash = openssl_x509_parse($this->ca)['hash'] ?? null;
        if (!is_string($hash)) {
            throw new RuntimeException('No hash of the CA.');
        }

        // OpenSSL finds a CA in a directory by this name.
        copy($this->caFile(), $this->directory . '/' . $hash . '.0');
    }

    /** The name a certificate has to carry for a connection to this machine. */
    public static function host(): string
    {
        return (string) gethostname();
    }

    public function caFile(): string
    {
        return $this->directory . '/ca.pem';
    }

    public function certificate(): string
    {
        return $this->store(self::host(), 'own', 1);
    }

    public function certificateOfAnotherHost(): string
    {
        return $this->store(self::FOREIGN_HOST, 'foreign', 1);
    }

    /** A connection with this certificate whose bind gets the LDAP result code. */
    public function answeringTheBindWith(int $resultCode): string
    {
        return $this->certificate() . '=' . $resultCode;
    }

    /**
     * What a second connection can meet while the first one works.
     *
     * @param 'expired certificate'|'no TLS'|'busy'|'unavailable'|'unwilling' $failure
     */
    public function serveWithAFailingSecondConnection(string $failure): int
    {
        return $this->serve($this->certificate(), match ($failure) {
            'expired certificate' => $this->expiredCertificate(),
            'no TLS' => '',
            'busy' => $this->answeringTheBindWith(51),
            'unavailable' => $this->answeringTheBindWith(52),
            'unwilling' => $this->answeringTheBindWith(53),
        });
    }

    public function expiredCertificate(): string
    {
        // Valid for zero days: it ends in the second it is made in.
        return $this->store(self::host(), 'own', 0);
    }

    /**
     * Starts the TLS end and returns its port. With several certificates, each
     * connection gets the next one.
     */
    public function serve(string ...$certificates): int
    {
        return $this->start(0, ...$certificates);
    }

    /** Like serve(), but a connection ends when a request follows the first one. */
    public function serveOneRequestPerConnection(string $certificate): int
    {
        return $this->start(1, $certificate);
    }

    private function start(int $requests, string ...$certificates): int
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/tls-proxy.php', 'ldap-dev:389', (string) $requests, ...array_values($certificates)],
            [1 => ['pipe', 'w'], 2 => ['file', $this->directory . '/proxy.log', 'a']],
            $pipes,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('The TLS proxy did not start.');
        }

        $this->processes[] = $process;

        return (int) fgets($pipes[1]);
    }

    public function stop(): void
    {
        array_map(proc_terminate(...), $this->processes);
        $this->processes = [];
        $files = glob($this->directory . '/*');
        foreach (false === $files ? [] : $files as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }

    private function store(string $name, string $extensions, int $days): string
    {
        $key = $this->key();
        $certificate = $this->sign($name, $key, $this->ca, $extensions, $days);
        $end = openssl_x509_parse($certificate)['validTo_time_t'] ?? 0;
        while (0 === $days && time() <= $end) {
            usleep(50_000);
        }

        $file = sprintf('%s/%s-%d.pem', $this->directory, $extensions, $days);
        openssl_x509_export_to_file($certificate, $file);
        openssl_pkey_export_to_file($key, $file . '.key');

        return $file;
    }

    private function key(): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']);

        return $key instanceof OpenSSLAsymmetricKey ? $key : throw new RuntimeException('No key.');
    }

    private function sign(string $name, OpenSSLAsymmetricKey $key, ?OpenSSLCertificate $ca, string $extensions, int $days): OpenSSLCertificate
    {
        $options = ['config' => $this->directory . '/openssl.cnf', 'digest_alg' => 'sha384', 'x509_extensions' => $extensions];
        $request = openssl_csr_new(['commonName' => $name], $key, $options);
        $certificate = is_bool($request) ? false : openssl_csr_sign($request, $ca, $this->caKey, $days, $options, random_int(1, 1_000_000));

        return $certificate instanceof OpenSSLCertificate ? $certificate : throw new RuntimeException('No certificate.');
    }
}
