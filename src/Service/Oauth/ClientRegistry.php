<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Oauth;

use App\Entity\OAuthClient;
use App\Exception\OAuthClientMetadataException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireInline;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function in_array;
use function is_array;
use function is_string;
use function mb_substr;
use function parse_url;
use function preg_match;
use function strlen;
use function trim;

/**
 * Turns a client id into a stored client by reading its Client ID Metadata
 * Document (ADR-030). There is no open registration: the id has to be an https
 * URL on one of the hosts in OAUTH_CLIENT_HOSTS, and only that URL is fetched,
 * without following redirects.
 */
final readonly class ClientRegistry
{
    private const int MAX_ID_LENGTH = 255;

    private const int MAX_NAME_LENGTH = 100;

    private const int MAX_DOCUMENT_BYTES = 10_240;

    private const string STORED_COPY_LIFETIME = '-1 hour';

    /**
     * @param list<string> $allowedHosts
     */
    public function __construct(
        #[AutowireInline(NoPrivateNetworkHttpClient::class, ['@http_client'])]
        private HttpClientInterface $httpClient,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        #[Autowire(param: 'app.oauth_client_hosts')]
        private array $allowedHosts,
    ) {
    }

    /**
     * Whether the client is known afterwards, with a copy at most an hour old.
     */
    public function register(string $clientId): bool
    {
        if (!$this->isAllowed($clientId)) {
            $this->logger->notice('OAuth client refused: its id is not an https URL on an allowed host.', ['client_id' => LoggableUrl::from($clientId)]);

            return false;
        }

        $now = $this->clock->now();
        $client = $this->entityManager->find(OAuthClient::class, $clientId);
        if ($client instanceof OAuthClient && $client->getFetchedAt() > $now->modify(self::STORED_COPY_LIFETIME)) {
            return true;
        }

        try {
            [$name, $redirectUris] = $this->parse($clientId, $this->fetch($clientId));
        } catch (ExceptionInterface|OAuthClientMetadataException $exception) {
            $this->logger->warning('OAuth client refused: its metadata document is not usable.', ['client_id' => $clientId, 'reason' => $exception->getMessage()]);

            return false;
        }

        if ($client instanceof OAuthClient) {
            $client->update($name, $redirectUris, $now);
            $this->entityManager->flush();

            return true;
        }

        // Not persist(): two users can bring a new client at the same moment, and the
        // second insert must not fail.
        $this->entityManager->getConnection()->executeStatement(
            'INSERT IGNORE INTO oauth_clients (id, name, redirect_uris, fetched_at) VALUES (?, ?, ?, ?)',
            [$clientId, $name, $redirectUris, $now],
            [Types::STRING, Types::STRING, Types::JSON, Types::DATETIME_IMMUTABLE],
        );

        return true;
    }

    private function isAllowed(string $clientId): bool
    {
        // Host and path only: no credentials, port, query, fragment or dot segments.
        return strlen($clientId) <= self::MAX_ID_LENGTH
            && 1 === preg_match('~^https://([a-z0-9.-]+)(?:/(?!\.{1,2}(?:/|$))[A-Za-z0-9._\~-]+)+$~D', $clientId, $matches)
            && in_array($matches[1], $this->allowedHosts, true);
    }

    /**
     * @throws ExceptionInterface           when the request fails, takes too long or answers no JSON object
     * @throws OAuthClientMetadataException when the answer is not a 200
     *
     * @return array<mixed>
     */
    private function fetch(string $url): array
    {
        $response = $this->httpClient->request('GET', $url, [
            // Uncompressed, so that the size limit counts what is parsed.
            'headers' => ['Accept' => 'application/json', 'Accept-Encoding' => 'identity'],
            'max_redirects' => 0,
            'timeout' => 5,
            'max_duration' => 5,
            'on_progress' => static function (int $downloaded): void {
                if ($downloaded > self::MAX_DOCUMENT_BYTES) {
                    throw new OAuthClientMetadataException('The document is too large.');
                }
            },
        ]);

        if (200 !== $response->getStatusCode()) {
            throw new OAuthClientMetadataException('The document was not answered with status 200.');
        }

        return $response->toArray();
    }

    /**
     * @param array<mixed> $document
     *
     * @throws OAuthClientMetadataException when the document does not describe a client we can serve
     *
     * @return array{string, list<string>}
     */
    private function parse(string $clientId, array $document): array
    {
        if (($document['client_id'] ?? null) !== $clientId) {
            throw new OAuthClientMetadataException('The document names another client_id.');
        }

        if ('none' !== ($document['token_endpoint_auth_method'] ?? 'none')) {
            throw new OAuthClientMetadataException('Only public clients are supported.');
        }

        $name = $document['client_name'] ?? null;
        if (!is_string($name) || '' === trim($name)) {
            throw new OAuthClientMetadataException('The document has no client_name.');
        }

        $redirectUris = [];
        $listed = $document['redirect_uris'] ?? null;
        foreach (is_array($listed) ? $listed : [] as $uri) {
            if (!is_string($uri) || 1 !== preg_match('~^(?:https://[A-Za-z0-9.-]+|http://(?:localhost|127\.0\.0\.1|\[::1]))(?::\d+)?(?:/[^#\s]*)?$~D', $uri)) {
                throw new OAuthClientMetadataException('A redirect URI is neither https nor a loopback address.');
            }

            if (false === parse_url($uri)) {
                throw new OAuthClientMetadataException('A redirect URI is malformed.');
            }

            $redirectUris[] = $uri;
        }

        if ([] === $redirectUris) {
            throw new OAuthClientMetadataException('The document has no redirect_uris.');
        }

        return [mb_substr(trim($name), 0, self::MAX_NAME_LENGTH), $redirectUris];
    }
}
