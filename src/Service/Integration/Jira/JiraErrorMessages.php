<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Integration\Jira;

use App\Exception\Integration\Jira\JiraApiException;
use GuzzleHttp\Exception\ResponseException;
use JsonException;

use function is_array;
use function is_string;
use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * Jira's own words in the answer behind a failure.
 */
final class JiraErrorMessages
{
    /**
     * The non-empty texts of the errorMessages list and the errors map of a Jira error
     * answer, in that order. None for an answer that is no JSON object with such texts,
     * which something else than Jira gave, and none without an answer.
     *
     * @return list<string>
     */
    public static function of(JiraApiException $jiraApiException): array
    {
        $previous = $jiraApiException->getPrevious();
        if (!$previous instanceof ResponseException) {
            return [];
        }

        try {
            $decoded = json_decode((string) $previous->getResponse()->getBody(), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        if (!is_array($decoded)) {
            return [];
        }

        $messages = [];
        foreach ([$decoded['errorMessages'] ?? [], $decoded['errors'] ?? []] as $list) {
            foreach (is_array($list) ? $list : [] as $message) {
                if (is_string($message) && '' !== $message) {
                    $messages[] = $message;
                }
            }
        }

        return $messages;
    }
}
