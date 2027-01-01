<?php

/*
 * Copyright (c) 2027 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function defined;
use function is_int;
use function preg_match;
use function sprintf;

use const CURLOPT_QUICK_EXIT;

/**
 * Asks GitHub how many commits the running build is behind the main branch.
 *
 * The application asks and not the browser, because the Content-Security-Policy
 * allows a page to ask the application only (connect-src 'self').
 *
 * @phpstan-type UpdateStatus array{state: 'current'|'behind'|'unknown'|'unavailable', behind: int|null}
 */
final readonly class UpdateCheckService
{
    /** Seconds an answer is kept. */
    private const int KEEP_ANSWER = 3600;

    /** Seconds a failed check is kept, so that a server without internet does not wait on every visit. */
    private const int KEEP_FAILURE = 300;

    /** Seconds the whole request may take. */
    private const int TIME_LIMIT = 5;

    public function __construct(
        private HttpClientInterface $httpClient,
        private CacheInterface $cache,
        private LoggerInterface $logger,
        #[Autowire(param: 'app.update_check.api_url')]
        private string $apiUrl,
        #[Autowire(env: 'default::APP_BUILD_REVISION')]
        private ?string $revision,
    ) {
    }

    /**
     * The state is "unknown" for a build without a commit that GitHub knows, and "unavailable"
     * when GitHub gave no usable answer. Only "behind" has a number of commits.
     *
     * @return UpdateStatus
     */
    public function check(): array
    {
        // The revision becomes a part of the address and of the cache key.
        if (null === $this->revision || 1 !== preg_match('/^[0-9a-f]{7,64}$/D', $this->revision)) {
            return ['state' => 'unknown', 'behind' => null];
        }

        $revision = $this->revision;

        /** @var UpdateStatus $kept */
        $kept = $this->cache->get('update_check.' . $revision, function (ItemInterface $item) use ($revision): array {
            $status = $this->askGitHub($revision);
            $item->expiresAfter('unavailable' === $status['state'] ? self::KEEP_FAILURE : self::KEEP_ANSWER);

            return $status;
        });

        return $kept;
    }

    /**
     * @return UpdateStatus
     */
    private function askGitHub(string $revision): array
    {
        try {
            $response = $this->httpClient->request('GET', sprintf('%s/compare/%s...main', $this->apiUrl, $revision), [
                // The first page lists all changed files, which can be megabytes. The count is on every page.
                'query' => ['per_page' => 1, 'page' => 2],
                'headers' => ['Accept' => 'application/vnd.github+json', 'User-Agent' => 'timetracker'],
                'timeout' => self::TIME_LIMIT,
                'max_duration' => self::TIME_LIMIT,
                // Without it, curl reports the limit in time and then waits until the look-up of the
                // name ends, which takes half a minute when no DNS server answers. PHP accepts older
                // versions of curl than 7.87, which brought the option.
                'extra' => ['curl' => defined('CURLOPT_QUICK_EXIT') ? [CURLOPT_QUICK_EXIT => true] : []],
            ]);
            if (Response::HTTP_NOT_FOUND === $response->getStatusCode()) {
                return ['state' => 'unknown', 'behind' => null];
            }

            $behind = $response->toArray()['ahead_by'] ?? null;
        } catch (ExceptionInterface $exception) {
            $this->logger->warning('The update check got no answer from GitHub.', ['error' => $exception->getMessage()]);

            return ['state' => 'unavailable', 'behind' => null];
        }

        if (!is_int($behind)) {
            $this->logger->warning('The update check got an answer from GitHub without a number of commits.');

            return ['state' => 'unavailable', 'behind' => null];
        }

        return $behind > 0 ? ['state' => 'behind', 'behind' => $behind] : ['state' => 'current', 'behind' => null];
    }
}
