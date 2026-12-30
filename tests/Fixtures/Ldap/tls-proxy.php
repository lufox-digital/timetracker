<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

/*
 * Accepts TLS connections and passes the decrypted bytes on to a plain LDAP
 * server, so a test meets a real directory behind a certificate of its choice.
 *
 * Usage: php tls-proxy.php <upstream host:port> <requests> <certificate file>...
 * After that number of requests on a connection the next one ends it; 0 never does.
 * The key is in a file of the same name with ".key" at the end.
 * The first line of the output is the port. The first connection gets the first
 * file, the second one the second file; the last file serves all further ones.
 * With an empty name the server has no certificate, so the handshake fails.
 */

/** @var list<string> $argv */
[, $upstream, $requests] = $argv;
$certificates = array_slice($argv, 3);

$server = stream_socket_server('tcp://0.0.0.0:0', $errorCode, $errorMessage);
if (false === $server) {
    fwrite(\STDERR, (string) $errorMessage);
    exit(1);
}

echo substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1), "\n";

/** @var array<int, resource> $peers the other end of each open stream */
$peers = [];
/** @var array<int, resource> $streams */
$streams = [];
/** @var array<int, int> $requestsLeft by client stream */
$requestsLeft = [];
while (true) {
    $read = [$server, ...array_values($streams)];
    $write = null;
    $except = null;
    if (false === stream_select($read, $write, $except, null)) {
        exit(1);
    }

    foreach ($read as $stream) {
        if ($stream === $server) {
            $client = stream_socket_accept($server);
            if (false === $client) {
                continue;
            }

            $certificate = count($certificates) > 1 ? array_shift($certificates) : $certificates[0];
            if ('' !== $certificate) {
                stream_context_set_option($client, ['ssl' => ['local_cert' => $certificate, 'local_pk' => $certificate . '.key']]);
            }

            // A client that refuses the certificate ends the handshake here.
            if (true !== @stream_socket_enable_crypto($client, true, \STREAM_CRYPTO_METHOD_TLS_SERVER)) {
                fclose($client);

                continue;
            }

            $directory = stream_socket_client('tcp://' . $upstream);
            if (false === $directory) {
                exit(1);
            }

            stream_set_blocking($client, false);
            stream_set_blocking($directory, false);
            $streams[(int) $client] = $client;
            $streams[(int) $directory] = $directory;
            $peers[(int) $client] = $directory;
            $peers[(int) $directory] = $client;
            if ((int) $requests > 0) {
                $requestsLeft[(int) $client] = (int) $requests;
            }

            continue;
        }

        $peer = $peers[(int) $stream] ?? null;
        if (null === $peer) {
            continue;
        }

        $data = (string) stream_get_contents($stream);
        $isOver = feof($stream);
        if ('' !== $data) {
            $left = $requestsLeft[(int) $stream] ?? null;
            if (0 === $left) {
                $isOver = true;
            } else {
                fwrite($peer, $data);
            }

            if (null !== $left) {
                $requestsLeft[(int) $stream] = $left - 1;
            }
        }

        if ($isOver) {
            foreach ([$stream, $peer] as $end) {
                unset($streams[(int) $end], $peers[(int) $end], $requestsLeft[(int) $end]);
                fclose($end);
            }
        }
    }
}
