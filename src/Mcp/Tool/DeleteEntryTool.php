<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Mcp\Tool;

use App\Controller\Tracking\DeleteEntryAction;
use App\Mcp\DecodesActionResponse;
use App\Mcp\ScopeGuard;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function is_array;
use function is_int;

/**
 * MCP tool: delete a time entry (ADR-021 Phase 5).
 *
 * Delegates to DeleteEntryAction so the ownership check (owner or admin/PL),
 * Jira worklog deletion and day-class recalc are the same code path as the web
 * UI — including the IDOR guard, so the entries:write token of a developer cannot
 * delete another user's entry.
 */
final readonly class DeleteEntryTool
{
    use DecodesActionResponse;

    public function __construct(
        private ScopeGuard $scopeGuard,
        private DeleteEntryAction $deleteEntryAction,
    ) {
    }

    /**
     * Delete a time entry by id. Only the entry's owner (or an admin / project
     * lead) may delete it. An entry that log_time wrote for agent work takes the
     * entries along that cannot stay without it (ADR-025, ADR-031); `deleted` lists
     * every id that is gone, and `recalculated` names a human entry that stays with
     * new minutes.
     *
     * @throws ToolCallException when the id is missing, unknown, or not deletable
     *                           by the caller
     *
     * @return array{success: bool, deleted: list<int>, recalculated?: array<array-key, mixed>}
     */
    #[McpTool(name: 'delete_entry', description: 'Delete a time entry by id: one of your own or, as an administrator or project lead, anybody\'s. Entries that log_time wrote for agent work go together: a human entry takes all its agent entries along, and the last agent entry takes its human entry along, except one of the booking rule that somebody changed. When other agent entries are left, the human entry stays and is calculated again. The result lists all deleted ids, and in "recalculated" the human entry with its new minutes.', annotations: new ToolAnnotations(title: 'Delete a time entry', readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: true))]
    public function deleteEntry(
        #[Schema(description: 'The id of the entry to delete.', minimum: 1)]
        int $id,
    ): array {
        $user = $this->scopeGuard->requireScope('entries:write');

        // DeleteEntryAction reads the id from the request payload; hand it a
        // minimal request carrying just that.
        $request = new Request(request: ['id' => (string) $id]);

        $response = ($this->deleteEntryAction)($request, $user);
        $body = $this->decodeBody($response);

        if ($response->getStatusCode() >= Response::HTTP_BAD_REQUEST) {
            throw new ToolCallException($this->errorMessage($body, 'Failed to delete the entry.'));
        }

        $deleted = [];
        foreach (is_array($body['deleted'] ?? null) ? $body['deleted'] : [$id] as $deletedId) {
            if (is_int($deletedId)) {
                $deleted[] = $deletedId;
            }
        }

        return ['success' => true, 'deleted' => $deleted, ...(is_array($body['recalculated'] ?? null) ? ['recalculated' => $body['recalculated']] : [])];
    }
}
