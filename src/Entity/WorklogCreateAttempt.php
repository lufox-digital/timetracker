<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Entity;

use App\Enum\WorklogCreateAttemptReason;
use App\Enum\WorklogCreateAttemptState;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * A worklog create whose outcome is not known yet (#1110), written right before the create is
 * sent and deleted once the outcome is known. Rows are read and changed through
 * App\Service\Sync\WorklogCreateAttempts; the mapping keeps the schema in Doctrine's view.
 */
#[ORM\Entity]
#[ORM\Table(name: 'worklog_create_attempts')]
#[ORM\Index(name: 'idx_wca_ticket_system_entry', columns: ['ticket_system_id', 'entry_ref'])]
#[ORM\Index(name: 'idx_wca_entry', columns: ['entry_ref'])]
#[ORM\Index(name: 'idx_wca_sent_by', columns: ['sent_by_user_id'])]
#[ORM\Index(name: 'idx_wca_author', columns: ['author_user_id'])]
class WorklogCreateAttempt
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    protected ?int $id = null;

    /** The entry id the worklog's comment marker carries; the row outlives the entry. */
    #[ORM\Column(name: 'entry_ref', type: 'integer')]
    protected int $entryRef = 0;

    #[ORM\ManyToOne(targetEntity: TicketSystem::class)]
    #[ORM\JoinColumn(name: 'ticket_system_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    protected ?TicketSystem $ticketSystem = null;

    #[ORM\Column(name: 'issue_key', type: 'string', length: 50)]
    protected string $issueKey = '';

    #[ORM\Column(name: 'issue_id', type: 'string', length: 32, nullable: true)]
    protected ?string $issueId = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'sent_by_user_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    protected ?User $sentBy = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'author_user_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    protected ?User $author = null;

    #[ORM\Column(type: 'string', length: 16, enumType: WorklogCreateAttemptState::class)]
    protected WorklogCreateAttemptState $state = WorklogCreateAttemptState::PENDING;

    #[ORM\Column(name: 'answered_worklog_id', type: 'integer', nullable: true)]
    protected ?int $answeredWorklogId = null;

    #[ORM\Column(name: 'link_before', type: 'integer', nullable: true)]
    protected ?int $linkBefore = null;

    #[ORM\Column(type: 'string', length: 32, nullable: true, enumType: WorklogCreateAttemptReason::class)]
    protected ?WorklogCreateAttemptReason $reason = null;

    #[ORM\Column(name: 'decided_for', type: 'string', length: 40, nullable: true)]
    protected ?string $decidedFor = null;

    /** Fingerprint of the values a decision last wrote to the worklog (WorklogCreateAttempts::fingerprint()). */
    #[ORM\Column(name: 'own_write', type: 'string', length: 40, nullable: true)]
    protected ?string $ownWrite = null;

    #[ORM\Column(name: 'last_tried_at', type: 'datetime_immutable', nullable: true)]
    protected ?DateTimeImmutable $lastTriedAt = null;

    #[ORM\Column(name: 'lease_token', type: 'string', length: 32, nullable: true)]
    protected ?string $leaseToken = null;

    #[ORM\Column(name: 'lease_until', type: 'datetime_immutable', nullable: true)]
    protected ?DateTimeImmutable $leaseUntil = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEntryRef(): int
    {
        return $this->entryRef;
    }

    public function getState(): WorklogCreateAttemptState
    {
        return $this->state;
    }

    public function getReason(): ?WorklogCreateAttemptReason
    {
        return $this->reason;
    }
}
