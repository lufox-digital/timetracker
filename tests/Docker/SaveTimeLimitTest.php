<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Docker;

use App\Controller\Tracking\SaveEntryAction;
use App\Service\Integration\Jira\JiraRequestDeadline;
use App\Service\SubticketSyncService;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

use function file_get_contents;
use function max;
use function min;
use function preg_match;
use function str_contains;

/**
 * The answer of a save waits for Jira. When PHP or nginx gives up first, the page shows an error
 * although the entry is stored. The subticket sync of the page and of a project save waits likewise.
 *
 * @internal
 */
#[CoversNothing]
final class SaveTimeLimitTest extends TestCase
{
    /** Seconds, https://www.php.net/manual/en/info.configuration.php#ini.max-execution-time */
    private const int PHP_DEFAULT = 30;

    /** Seconds, https://nginx.org/en/docs/http/ngx_http_fastcgi_module.html#fastcgi_read_timeout */
    private const int NGINX_DEFAULT = 60;

    /** Seconds for the save itself: the start of the application, the database, the answer. */
    private const int REST_OF_THE_SAVE = 10;

    /** Seconds for the database and the answer after a request to Jira that ended with the time. */
    private const int ANSWER_AFTER_THE_LAST_REQUEST = 5;

    public function testASaveStopsAskingJiraBeforePhpOrNginxGiveUp(): void
    {
        $php = $this->secondsIn('php/production.ini', 'max_execution_time', '/^\s*max_execution_time\s*=\s*(\d+)\s*$/m', self::PHP_DEFAULT);
        $nginx = $this->secondsIn('nginx/default.conf', 'fastcgi_read_timeout', '/^\s*fastcgi_read_timeout\s+(\d+)s?\s*;/m', self::NGINX_DEFAULT);
        // PHP reads 0 as "no limit".
        $limit = 0 === $php ? $nginx : min($php, $nginx);

        self::assertLessThanOrEqual($limit - self::REST_OF_THE_SAVE, max(SaveEntryAction::JIRA_SECONDS, SubticketSyncService::WEB_REQUEST_SECONDS));
        self::assertLessThanOrEqual($limit - self::ANSWER_AFTER_THE_LAST_REQUEST, JiraRequestDeadline::SECONDS_OF_THE_WEB_REQUEST);
    }

    private function secondsIn(string $file, string $setting, string $pattern, int $default): int
    {
        $config = file_get_contents(__DIR__ . '/../../docker/' . $file);
        self::assertNotFalse($config, $file . ' is not readable');
        if (1 === preg_match($pattern, $config, $match)) {
            return (int) $match[1];
        }

        self::assertFalse(str_contains($config, $setting), $file . ' sets ' . $setting . ' to a value that this test cannot read');

        return $default;
    }
}
