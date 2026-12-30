<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Controller\Default;

use App\Controller\BaseController;
use App\Exception\UserscriptUnavailableException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function array_map;
use function in_array;
use function is_string;
use function json_encode;
use function parse_url;
use function rtrim;
use function sprintf;
use function str_ends_with;
use function strtolower;
use function trim;

use const JSON_HEX_AMP;
use const JSON_HEX_APOS;
use const JSON_HEX_QUOT;
use const JSON_HEX_TAG;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const PHP_URL_SCHEME;

/**
 * Serves the userscript for Jira Cloud with the address of this installation.
 *
 * Script managers offer to install a script whose address ends in `.user.js`.
 * They download it without the session cookie, so both paths are public.
 *
 * The address comes from WEBAUTHN_ALLOWED_ORIGINS, the list of the origins of this
 * installation, and never from the Host header: the script sends its requests there.
 */
final class GetTicketTimeSummaryJsAction extends BaseController
{
    /** Stands in the script for the address of the installation. */
    private const string ADDRESS_PLACEHOLDER = "'https://timetracker/'";

    /** Stands in the script for the host that the script manager may contact. */
    private const string CONNECT_PLACEHOLDER = '// @connect  timetracker';

    private const string NO_ADDRESS = 'The userscript for Jira Cloud takes its address from WEBAUTHN_ALLOWED_ORIGINS. The list has to name the address that people open, for example https://tt.example.com, and every web address in it has to be readable. A local entry such as http://localhost serves only requests to that same address.';

    /** @param list<string> $origins */
    public function __construct(
        #[Autowire('%kernel.project_dir%/public/scripts/timeSummaryForJira.js')]
        private readonly string $scriptFile,
        #[Autowire('%env(origins:WEBAUTHN_ALLOWED_ORIGINS)%')]
        private readonly array $origins,
    ) {
    }

    #[Route(path: '/scripts/timeSummaryForJira', name: '_getTicketTimeSummaryJs_attr', methods: ['GET'])]
    #[Route(path: '/scripts/timeSummaryForJira.user.js', name: '_getTicketTimeSummaryUserJs_attr', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $origin = $this->origin($request);
        $address = json_encode($origin->getSchemeAndHttpHost() . '/', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $script = is_readable($this->scriptFile) ? (string) file_get_contents($this->scriptFile) : '';
        $script = $this->replace(self::ADDRESS_PLACEHOLDER, $address, $script);
        $script = $this->replace(self::CONNECT_PLACEHOLDER, '// @connect  ' . $origin->getHost(), $script);

        return new Response($script, Response::HTTP_OK, ['Content-Type' => 'text/javascript; charset=UTF-8']);
    }

    /**
     * The entry of the list with the host and port of the request, else the first entry
     * that other computers can reach. The scheme of the request does not count: behind
     * a proxy that is not trusted it is http. An https entry goes before an http one.
     *
     * @throws UserscriptUnavailableException When the list has no such entry, or one that cannot be read
     */
    private function origin(Request $request): Request
    {
        $sameHost = null;
        $first = null;
        // All entries are read first, so the order of the list does not decide whether a wrong one is found.
        foreach (array_map($this->readEntry(...), $this->origins) as $origin) {
            if (!$origin instanceof Request) {
                continue;
            }

            if ($origin->getHttpHost() === $request->getHttpHost()) {
                if ($origin->isSecure()) {
                    return $origin;
                }

                $sameHost ??= $origin;
            } elseif (!$this->isLocal($origin->getHost())) {
                $first ??= $origin;
            }
        }

        return $sameHost ?? $first ?? throw new UserscriptUnavailableException(self::NO_ADDRESS);
    }

    /**
     * Reads scheme, host and port of an entry and ignores the rest, as the passkeys do
     * (CheckAllowedOrigins): an entry without a scheme is an https one. Request accepts
     * only a valid host, writes it in lower case and leaves out the default port.
     *
     * @throws UserscriptUnavailableException When a web address cannot be read
     *
     * @return Request|null Null for an entry of another kind, such as android:apk-key-hash:…
     */
    private function readEntry(string $entry): ?Request
    {
        $scheme = parse_url($entry, PHP_URL_SCHEME);
        if (is_string($scheme) && !in_array(strtolower($scheme), ['http', 'https'], true)) {
            return null;
        }

        try {
            return Request::create(null === $scheme ? 'https://' . $entry : $entry);
        } catch (BadRequestException $badRequestException) {
            throw new UserscriptUnavailableException(self::NO_ADDRESS, 0, $badRequestException);
        }
    }

    /** Whether the host names the computer of the reader itself. */
    private function isLocal(string $host): bool
    {
        return str_ends_with('.' . rtrim($host, '.'), '.localhost') || IpUtils::checkIp(trim($host, '[]'), ['127.0.0.0/8', '::1/128']);
    }

    /**
     * @throws UserscriptUnavailableException When the script does not contain the placeholder
     */
    private function replace(string $placeholder, string $value, string $script): string
    {
        if (!str_contains($script, $placeholder)) {
            throw new UserscriptUnavailableException(sprintf('%s is missing or does not belong to this version: it has no "%s". Recreate the volume that holds public/ after an update.', $this->scriptFile, $placeholder));
        }

        return str_replace($placeholder, $value, $script);
    }
}
