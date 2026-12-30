<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Fixtures\Jira;

use App\Exception\Integration\Jira\JiraApiException;
use App\Exception\Integration\Jira\JiraApiInvalidResourceException;
use Closure;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use RuntimeException;
use stdClass;

use function array_values;
use function count;
use function crc32;
use function fclose;
use function flock;
use function fopen;
use function ftruncate;
use function fwrite;
use function in_array;
use function intdiv;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function preg_match;
use function rewind;
use function sprintf;
use function str_contains;
use function str_replace;
use function stream_get_contents;
use function usleep;

use const JSON_THROW_ON_ERROR;
use const LOCK_EX;

/**
 * A Jira that several PHP processes share: its issues and worklogs live in one file.
 *
 * @phpstan-type StoredWorklog array{issue: string, comment: string, started: string, timeSpentSeconds: int, updated: string}
 * @phpstan-type State array{sequence: int, worklogs: array<int, StoredWorklog>, issues: array<string, string>, requests: list<string>, calls: int, refused: list<string>, missing: list<string>}
 */
final readonly class FileJira
{
    private const string AUTHOR = 'file-jira';

    /**
     * @param int $createDelay milliseconds between booking a worklog and answering its create
     */
    public function __construct(private string $file, private int $createDelay = 0)
    {
    }

    /**
     * @return array<int, StoredWorklog>
     */
    public function worklogs(): array
    {
        return $this->change(static fn (array &$state): array => $state['worklogs']);
    }

    /**
     * @return list<string> method and path of every write, in the order Jira received them
     */
    public function requests(): array
    {
        return $this->change(static fn (array &$state): array => $state['requests']);
    }

    /** How often Jira was asked, reads included. */
    public function calls(): int
    {
        return $this->change(static fn (array &$state): int => $state['calls']);
    }

    /** From now on, Jira refuses these writes, named as in requests(), and no other. */
    public function refuse(string ...$requests): void
    {
        $this->change(static function (array &$state) use ($requests): void {
            $state['refused'] = array_values($requests);
        });
    }

    /** From now on, Jira has no issue with one of these keys, or does not show it to the user, and has every other one. */
    public function lacks(string ...$issueKeys): void
    {
        $this->change(static function (array &$state) use ($issueKeys): void {
            $state['missing'] = array_values($issueKeys);
        });
    }

    /** Changes a worklog as a person in Jira does. */
    public function editWorklog(int $id, string $comment, int $timeSpentSeconds): void
    {
        $this->change(static function (array &$state) use ($id, $comment, $timeSpentSeconds): void {
            $state['worklogs'][$id]['comment'] = $comment;
            $state['worklogs'][$id]['timeSpentSeconds'] = $timeSpentSeconds;
            $state['worklogs'][$id]['updated'] = self::moment(++$state['sequence']);
        });
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws JiraApiInvalidResourceException when the issue holds no such worklog
     * @throws JiraApiException                when Jira refuses the request
     */
    public function request(string $method, string $path, array $data): object
    {
        $this->receive(sprintf('%s %s', $method, $path));
        if (1 === preg_match('~^issue/([^/?]+)~', $path, $match) && $this->isMissing($match[1])) {
            throw self::noSuchIssue($method, $path);
        }

        if ('search/' === $path) {
            return $this->search(self::string($data, 'jql'));
        }

        if ('issue/' === $path) {
            return $this->createIssue($data);
        }

        if ('myself' === $path) {
            return (object) ['name' => self::AUTHOR];
        }

        if (1 === preg_match('~^issue/([^/?]+)$~', $path, $match)) {
            return (object) ['id' => (string) crc32($match[1]), 'key' => $match[1]];
        }

        if (1 === preg_match('~^issue/([^/?]+)/worklog(?:\?.*)?$~', $path, $match)) {
            return 'POST' === $method ? $this->createWorklog($match[1], $data) : $this->listWorklogs($match[1]);
        }

        if (1 === preg_match('~^issue/([^/?]+)/worklog/(\d+)$~', $path, $match)) {
            return $this->worklog($method, $match[1], (int) $match[2], $data);
        }

        throw new RuntimeException(sprintf('The file Jira does not serve %s %s.', $method, $path));
    }

    /**
     * The worklogs with these ids, on whichever issue they are.
     *
     * @param list<int> $ids
     *
     * @return list<object>
     */
    public function worklogsWithId(array $ids): array
    {
        $this->receive('POST worklog/list');

        return $this->change(static function (array &$state) use ($ids): array {
            $worklogs = [];
            foreach ($state['worklogs'] as $id => $worklog) {
                if (in_array($id, $ids, true)) {
                    $worklogs[] = self::answer($id, $worklog);
                }
            }

            return $worklogs;
        });
    }

    /**
     * @throws JiraApiException
     */
    private function receive(string $request): void
    {
        $isRefused = $this->change(static function (array &$state) use ($request): bool {
            ++$state['calls'];

            return in_array($request, $state['refused'], true);
        });
        if ($isRefused) {
            throw new JiraApiException(sprintf('%s is refused.', $request), 403);
        }
    }

    private function isMissing(string $issueKey): bool
    {
        return $this->change(static fn (array &$state): bool => in_array($issueKey, $state['missing'], true));
    }

    /** The refusal as JiraOAuthApiService builds it from the answer of a Jira. */
    private static function noSuchIssue(string $method, string $path): JiraApiInvalidResourceException
    {
        $body = '{"errorMessages":["Issue does not exist or you do not have permission to see it."],"errors":{}}';

        return new JiraApiInvalidResourceException(
            sprintf('404 - Resource is not available: (%s)', $path),
            404,
            null,
            new ClientException('404 Not Found', new Request($method, $path), new Response(404, ['Content-Type' => 'application/json'], $body)),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function createWorklog(string $issue, array $data): object
    {
        $answer = $this->change(static function (array &$state) use ($issue, $data): object {
            $id = ++$state['sequence'];
            $state['worklogs'][$id] = self::stored($issue, $data, $id);
            $state['requests'][] = sprintf('POST issue/%s/worklog', $issue);

            // A Jira Server on MySQL answers a create with milliseconds that its database does not keep.
            return self::answer($id, ['updated' => str_replace('.000', '.537', $state['worklogs'][$id]['updated'])] + $state['worklogs'][$id]);
        });
        usleep($this->createDelay * 1000);

        return $answer;
    }

    private function listWorklogs(string $issue): object
    {
        return $this->change(static function (array &$state) use ($issue): object {
            $worklogs = [];
            foreach ($state['worklogs'] as $id => $worklog) {
                if ($worklog['issue'] === $issue) {
                    $worklogs[] = self::answer($id, $worklog);
                }
            }

            return (object) ['worklogs' => $worklogs, 'total' => count($worklogs), 'startAt' => 0, 'maxResults' => 1000];
        });
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws JiraApiInvalidResourceException
     */
    private function worklog(string $method, string $issue, int $id, array $data): object
    {
        return $this->change(static function (array &$state) use ($method, $issue, $id, $data): object {
            // Jira takes the key of an issue and its id.
            $holder = $state['worklogs'][$id]['issue'] ?? null;
            if (null === $holder || !in_array($issue, [$holder, (string) crc32($holder)], true)) {
                throw new JiraApiInvalidResourceException(sprintf('404 - no worklog %d on %s', $id, $issue), 404);
            }

            if ('GET' !== $method) {
                $state['requests'][] = sprintf('%s issue/%s/worklog/%d', $method, $issue, $id);
            }

            if ('DELETE' === $method) {
                unset($state['worklogs'][$id]);

                return new stdClass();
            }

            if ('PUT' === $method) {
                $state['worklogs'][$id] = self::stored($issue, $data, ++$state['sequence']);
            }

            return self::answer($id, $state['worklogs'][$id]);
        });
    }

    private function search(string $jql): object
    {
        return $this->change(static function (array &$state) use ($jql): object {
            $issues = [];
            foreach ($state['issues'] as $key => $summary) {
                if (str_contains($jql, $summary)) {
                    $issues[] = (object) ['key' => $key];
                }
            }

            return (object) ['issues' => $issues];
        });
    }

    /**
     * @param array<string, mixed> $data
     */
    private function createIssue(array $data): object
    {
        $fields = $data['fields'] ?? null;
        $fields = is_array($fields) ? $fields : [];
        $project = is_array($fields['project'] ?? null) ? $fields['project'] : [];
        $key = sprintf('%s-%d', self::string($project, 'key'), 7);

        return $this->change(static function (array &$state) use ($fields, $key): object {
            $state['issues'][$key] = self::string($fields, 'summary');

            return (object) ['key' => $key];
        });
    }

    /**
     * Runs $change alone on the stored state and stores what it leaves.
     *
     * @template T
     *
     * @param Closure(State): T $change takes the state by reference
     *
     * @return T
     */
    private function change(Closure $change): mixed
    {
        $handle = fopen($this->file, 'c+');
        if (false === $handle || !flock($handle, LOCK_EX)) {
            throw new RuntimeException('The file Jira cannot open its file.');
        }

        try {
            $content = (string) stream_get_contents($handle);
            /** @var State $state */
            $state = '' === $content
                ? ['sequence' => 0, 'worklogs' => [], 'issues' => [], 'requests' => [], 'calls' => 0, 'refused' => [], 'missing' => []]
                : json_decode($content, true, 512, JSON_THROW_ON_ERROR);
            $result = $change($state);
            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, json_encode($state, JSON_THROW_ON_ERROR));

            return $result;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return StoredWorklog
     */
    private static function stored(string $issue, array $data, int $sequence): array
    {
        $seconds = $data['timeSpentSeconds'] ?? null;

        return [
            'issue' => $issue,
            'comment' => self::string($data, 'comment'),
            'started' => self::string($data, 'started'),
            'timeSpentSeconds' => is_int($seconds) ? $seconds : 0,
            'updated' => self::moment($sequence),
        ];
    }

    /**
     * @param StoredWorklog $worklog
     */
    private static function answer(int $id, array $worklog): object
    {
        return (object) ([
            'id' => (string) $id,
            'issueId' => (string) crc32($worklog['issue']),
            'author' => (object) ['name' => self::AUTHOR],
        ] + $worklog);
    }

    /** Every write gets its own moment, as the lease compares the text of it. */
    private static function moment(int $sequence): string
    {
        return sprintf('2023-10-24T12:%02d:%02d.000+0000', intdiv($sequence, 60), $sequence % 60);
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function string(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? $value : '';
    }
}
