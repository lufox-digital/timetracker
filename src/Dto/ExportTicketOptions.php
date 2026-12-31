<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Dto;

/**
 * What the billing export takes from the tickets of its entries. Build it with
 * named arguments: the three flags have the same type.
 */
final readonly class ExportTicketOptions
{
    public function __construct(
        /** Show whether the ticket carries the "billable" label. */
        public bool $billableColumn = false,
        /** Leave out the entries that are known to be not billable. */
        public bool $onlyBillable = false,
        /** Show the ticket titles. */
        public bool $ticketTitles = false,
    ) {
    }

    public function needsLabels(): bool
    {
        return $this->billableColumn || $this->onlyBillable;
    }

    /**
     * The Jira issue fields to ask for; an empty list needs no Jira request.
     *
     * @return list<string>
     */
    public function jiraFields(): array
    {
        $fields = [];
        if ($this->needsLabels()) {
            $fields[] = 'labels';
        }

        if ($this->ticketTitles) {
            $fields[] = 'summary';
        }

        return $fields;
    }
}
