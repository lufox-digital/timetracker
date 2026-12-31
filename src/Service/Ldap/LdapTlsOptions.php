<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Ldap;

use App\Exception\Ldap\LdapConnectionException;

use function is_file;
use function is_readable;
use function ldap_set_option;
use function sprintf;
use function str_contains;

use const LDAP_OPT_X_TLS_CACERTDIR;
use const LDAP_OPT_X_TLS_CACERTFILE;
use const LDAP_OPT_X_TLS_DEMAND;
use const LDAP_OPT_X_TLS_NEVER;
use const LDAP_OPT_X_TLS_REQUIRE_CERT;

/**
 * How the certificate of the LDAP server is checked (LDAP_TLS_*).
 */
final readonly class LdapTlsOptions
{
    /**
     * @param string $caFile     PEM file with the CA certificates to trust; empty
     *                           for the CA list of the system
     * @param bool   $skipVerify accept every certificate
     */
    public function __construct(
        public string $caFile = '',
        public bool $skipVerify = false,
    ) {
    }

    /**
     * Applies the options to the next ldaps:// connection of this process.
     *
     * libldap takes them from the process, not from the connection: ldap_connect()
     * builds a new TLS context from the global options after one of them was set.
     * All three are set each time, so neither an earlier connection nor
     * LDAPTLS_REQCERT, LDAPTLS_CACERT, LDAPTLS_CACERTDIR or their ldap.conf lines
     * decide. LDAPTLS_CIPHER_SUITE stays with the operator; a list with anonymous
     * suites leaves no certificate to check.
     *
     * @throws LdapConnectionException When the CA file is unusable or an option is refused
     */
    public function apply(): void
    {
        if (!$this->skipVerify) {
            $this->assertUsableCaFile();
        }

        $applied = ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, $this->skipVerify ? LDAP_OPT_X_TLS_NEVER : LDAP_OPT_X_TLS_DEMAND)
            && ldap_set_option(null, LDAP_OPT_X_TLS_CACERTFILE, $this->skipVerify ? '' : $this->caFile)
            && ldap_set_option(null, LDAP_OPT_X_TLS_CACERTDIR, '');
        if (!$applied) {
            throw new LdapConnectionException('The TLS options of the LDAP connection could not be set.');
        }
    }

    /**
     * @throws LdapConnectionException
     */
    private function assertUsableCaFile(): void
    {
        if ('' === $this->caFile) {
            return;
        }

        if (!is_file($this->caFile) || !is_readable($this->caFile)) {
            throw new LdapConnectionException(sprintf('LDAP_TLS_CA_FILE cannot be read: %s', $this->caFile));
        }

        if (!str_contains((string) file_get_contents($this->caFile), '-----BEGIN CERTIFICATE-----')) {
            throw new LdapConnectionException(sprintf('LDAP_TLS_CA_FILE holds no certificate in PEM format: %s', $this->caFile));
        }
    }
}
