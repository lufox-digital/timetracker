<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Entity;

use App\Enum\BillingType;
use App\Model\Base;
use App\Repository\ProjectRepository;
use App\Service\Util\TimeCalculationService;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Override;

use function in_array;

use const FILTER_VALIDATE_INT;

#[ORM\Entity(repositoryClass: ProjectRepository::class)]
#[ORM\Table(name: 'projects')]
class Project extends Base implements AdminVersioned
{
    use AdminVersionTrait;

    /**
     * @var int|null
     */
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    protected $id;

    #[ORM\Column(type: 'string', length: 127)]
    protected string $name = '';

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    protected bool $active = false;

    /**
     * @var Customer|null
     */
    #[ORM\ManyToOne(targetEntity: Customer::class, inversedBy: 'projects')]
    #[ORM\JoinColumn(name: 'customer_id', referencedColumnName: 'id')]
    protected $customer;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    protected bool $global = false;

    /**
     * @var string|null
     */
    #[ORM\Column(name: 'jira_id', type: 'string', length: 63, nullable: true)]
    protected $jiraId;

    /**
     * @var string|null
     */
    #[ORM\Column(name: 'jira_ticket', type: 'string', length: 255, nullable: true)]
    protected $jiraTicket;

    /**
     * Ticket numbers that are subtickets of $jiraTicket
     * Gets calculated automatically.
     * Comma-separated string.
     *
     * @var string|null
     */
    // TEXT in every schema (sql/full.sql + the 004_ticketproject migration): a
    // project's subtickets list can exceed 255 chars, and it now drives ticket→
    // project resolution, so the mapping must not cap it at 255.
    #[ORM\Column(name: 'subtickets', type: 'text', nullable: true)]
    protected $subtickets;

    /**
     * When the subtickets column was last refreshed from the ticket system.
     * Null means it has never been synced. Set by SubticketSyncService.
     */
    #[ORM\Column(name: 'subtickets_synced_at', type: 'datetime_immutable', nullable: true)]
    protected ?DateTimeImmutable $subticketsSyncedAt = null;

    /**
     * @var TicketSystem|null
     */
    #[ORM\ManyToOne(targetEntity: TicketSystem::class)]
    #[ORM\JoinColumn(name: 'ticket_system', referencedColumnName: 'id')]
    protected $ticketSystem;

    /**
     * @var Collection<int, Entry>
     */
    #[ORM\OneToMany(targetEntity: Entry::class, mappedBy: 'project')]
    protected $entries;

    /**
     * @var Collection<int, Preset>
     */
    #[ORM\OneToMany(targetEntity: Preset::class, mappedBy: 'project')]
    protected $presets;

    /**
     * Estimated project duration in minutes; the column allows NULL, which counts as 0.
     */
    #[ORM\Column(name: 'estimation', type: 'integer', nullable: true)]
    protected ?int $estimation = 0;

    /**
     * Offer number.
     */
    #[ORM\Column(name: 'offer', length: 31, nullable: true)]
    protected ?string $offer = null;

    /**
     * Used billing method.
     */
    #[ORM\Column(name: 'billing', type: 'smallint', nullable: true, enumType: BillingType::class, options: ['default' => 0])]
    protected ?BillingType $billing = BillingType::NONE;

    /**
     * cost center (number or name).
     */
    #[ORM\Column(name: 'cost_center', length: 31, nullable: true)]
    protected ?string $costCenter = null;

    /**
     * internal reference number.
     *
     * @var string|null
     */
    #[ORM\Column(name: 'internal_ref', length: 31, nullable: true)]
    protected $internalReference;

    /**
     * external (clients) reference number.
     *
     * @var string|null
     */
    #[ORM\Column(name: 'external_ref', length: 31, nullable: true)]
    protected $externalReference;

    /**
     * project manager user.
     */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'project_lead_id', referencedColumnName: 'id', nullable: true)]
    protected ?User $projectLead = null;

    /**
     * lead developer.
     */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'technical_lead_id', referencedColumnName: 'id', nullable: true)]
    protected ?User $technicalLead = null;

    /**
     * invoice number, reserved for future use.
     */
    #[ORM\Column(name: 'invoice', length: 31, nullable: true)]
    protected ?string $invoice = null;

    #[ORM\Column(name: 'additional_information_from_external', type: 'boolean', options: ['default' => false])]
    protected bool $additionalInformationFromExternal = false;

    /** the internal key of the project the current ticket should be booked to. */
    #[ORM\Column(name: 'internal_jira_project_key', type: 'string', length: 255, nullable: true)]
    protected ?string $internalJiraProjectKey = null;

    /**
     * the id of the internal jira ticket system.
     *
     * Mapped as the INT column it is: mapped as a string, the int the driver
     * returns for a non-NULL value never equalled the string the property held,
     * so every flush rewrote each such loaded project and concurrent entry
     * saves deadlocked on that row (#1121). The accessors keep the string
     * interface.
     */
    #[ORM\Column(name: 'internal_jira_ticket_system', type: 'integer', nullable: true)]
    protected ?int $internalJiraTicketSystem = null;

    /**
     * Sets the additional Information.
     */
    public function setAdditionalInformationFromExternal(bool $additionalInformationFromExternal): static
    {
        $this->additionalInformationFromExternal = $additionalInformationFromExternal;

        return $this;
    }

    /**
     * Sets the internal Jira project key.
     *
     * @param string $strInternalJiraProjectKey the internal jira project key
     */
    public function setInternalJiraProjectKey(?string $strInternalJiraProjectKey): static
    {
        // Normalize blank/whitespace-only input to null: a stray " " would
        // otherwise read as a configured key and divert worklog booking/deletion
        // to a non-existent internal ticket system (see hasInternalJiraProjectKey).
        $trimmed = null === $strInternalJiraProjectKey ? '' : trim($strInternalJiraProjectKey);
        $this->internalJiraProjectKey = '' === $trimmed ? null : $trimmed;

        return $this;
    }

    /**
     * Sets the id internal Jira ticket system.
     *
     * @param string|null $nInternalJiraTicketSystem the id of internal jira ticketsystem
     */
    public function setInternalJiraTicketSystem(?string $nInternalJiraTicketSystem): static
    {
        // Normalize empty string to null for nullable DB column
        if ('' === $nInternalJiraTicketSystem || null === $nInternalJiraTicketSystem) {
            $this->internalJiraTicketSystem = null;

            return $this;
        }

        // An id, as the INT column always required: a cast would store a
        // name as 0 ("none") where the column refused it.
        $id = filter_var($nInternalJiraTicketSystem, FILTER_VALIDATE_INT);
        if (false === $id) {
            throw new InvalidArgumentException('The internal Jira ticket system must be given by its id.');
        }

        $this->internalJiraTicketSystem = $id;

        return $this;
    }

    public function getAdditionalInformationFromExternal(): ?bool
    {
        return $this->additionalInformationFromExternal;
    }

    public function __construct()
    {
        $this->entries = new ArrayCollection();
        $this->presets = new ArrayCollection();
    }

    /**
     * Convert to array and add additional properties.
     *
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(): array
    {
        $data = parent::toArray();
        $data['estimationText'] = new TimeCalculationService()->minutesToReadable($this->getEstimation(), false);
        // Serialize the sync timestamp as ISO-8601 (or null) rather than leaking a
        // DateTimeImmutable object into the JSON payload.
        $data['subticketsSyncedAt'] = $this->subticketsSyncedAt?->format(DateTimeInterface::ATOM);

        return $data;
    }

    /**
     * Retrieve the id from the object, useful for hydration, etc.
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Set the id of the object, useful for hydration, etc.
     */
    public function setId(?int $id): static
    {
        $this->id = $id;

        return $this;
    }

    /**
     * Returns the project's name.
     *
     * @return string the name
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Sets the project's name.
     *
     * @param string $name the name to be set
     */
    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    /**
     * Returns the project's active status.
     *
     * @return bool active or not
     */
    public function getActive(): bool
    {
        return $this->active;
    }

    /**
     * Sets the project's active status.
     *
     * @param bool $active the status to be set
     */
    public function setActive(bool $active): static
    {
        $this->active = $active;

        return $this;
    }

    /**
     * Returns the project's customer.
     *
     * @return Customer|null the customer
     */
    public function getCustomer(): ?Customer
    {
        return $this->customer;
    }

    /**
     * Sets the project's customer.
     *
     * @param Customer|null $customer the customer to be set
     */
    public function setCustomer(?Customer $customer): static
    {
        $this->customer = $customer;

        return $this;
    }

    /**
     * Returns the project's global status.
     *
     * @return bool global or not
     */
    public function getGlobal(): bool
    {
        return $this->global;
    }

    /**
     * Whether an entry or preset may pair this project with the customer: a
     * global project goes with every customer, any other only with its own.
     */
    public function isValidForCustomer(Customer $customer): bool
    {
        if ($this->global) {
            return true;
        }

        $ownCustomerId = $this->customer?->getId();

        return null !== $ownCustomerId && $ownCustomerId === $customer->getId();
    }

    /**
     * Sets the project's global status.
     *
     * @param bool $global the status to be set
     */
    public function setGlobal(bool $global): static
    {
        $this->global = $global;

        return $this;
    }

    /**
     * Returns the project's jira ID.
     *
     * @return string|null the jira ID
     */
    public function getJiraId(): ?string
    {
        return $this->jiraId;
    }

    /**
     * Sets the project's Jira ID.
     *
     * @param string|null $jiraId the Jira ID to be set
     */
    public function setJiraId(?string $jiraId): static
    {
        $this->jiraId = $jiraId;

        return $this;
    }

    /**
     * The Jira project keys the jira_id lists: split at commas and trimmed,
     * without empty entries. Booking, the sync resolver and the project import
     * all match a ticket prefix against this list.
     *
     * @return list<string>
     */
    public function getJiraPrefixes(): array
    {
        $jiraId = $this->getJiraId();
        if (null === $jiraId) {
            return [];
        }

        return array_values(array_filter(
            array_map(trim(...), explode(',', $jiraId)),
            static fn (string $prefix): bool => '' !== $prefix,
        ));
    }

    /**
     * Whether $prefix is one of the project's Jira prefixes (exact match).
     */
    public function claimsJiraPrefix(string $prefix): bool
    {
        return in_array($prefix, $this->getJiraPrefixes(), true);
    }

    /**
     * Returns the project's jira ticket.
     *
     * @return string|null the jira ticket
     */
    public function getJiraTicket(): ?string
    {
        return $this->jiraTicket;
    }

    /**
     * Sets the project's jira ticket.
     *
     * @param string|null $jiraTicket the jira ticket to be set; an empty one is stored as null
     */
    public function setJiraTicket(?string $jiraTicket): static
    {
        $this->jiraTicket = '' === $jiraTicket ? null : $jiraTicket;

        return $this;
    }

    /**
     * Returns the project's subtickets.
     *
     * @return string|null the subtickets
     */
    public function getSubtickets(): ?string
    {
        return $this->subtickets;
    }

    /**
     * Sets the project's subtickets.
     *
     * @param string|null $subtickets the subtickets to be set
     */
    public function setSubtickets(?string $subtickets): static
    {
        $this->subtickets = $subtickets;

        return $this;
    }

    /**
     * When the subtickets were last synced from the ticket system (null = never).
     */
    public function getSubticketsSyncedAt(): ?DateTimeImmutable
    {
        return $this->subticketsSyncedAt;
    }

    public function setSubticketsSyncedAt(?DateTimeImmutable $subticketsSyncedAt): static
    {
        $this->subticketsSyncedAt = $subticketsSyncedAt;

        return $this;
    }

    /**
     * Returns the project's ticketSystem.
     *
     * @return TicketSystem|null the ticketSystem
     */
    public function getTicketSystem(): ?TicketSystem
    {
        return $this->ticketSystem;
    }

    /**
     * Sets the project's ticketSystem.
     *
     * @param TicketSystem|null $ticketSystem the ticketSystem to be set
     */
    public function setTicketSystem(?TicketSystem $ticketSystem): static
    {
        $this->ticketSystem = $ticketSystem;

        return $this;
    }

    /**
     * @return Collection<int, Entry>
     */
    public function getEntries(): Collection
    {
        return $this->entries;
    }

    /**
     * Returns the project's estimated duration.
     *
     * @return int the estimation in minutes
     */
    public function getEstimation(): int
    {
        return $this->estimation ?? 0;
    }

    /**
     * Sets the project's estimated duration.
     *
     * @param int $estimation the estimation in minutes
     */
    public function setEstimation(int $estimation): static
    {
        $this->estimation = $estimation;

        return $this;
    }

    /**
     * Returns the project's offer number.
     *
     * @return string|null the offer number
     */
    public function getOffer(): ?string
    {
        return $this->offer;
    }

    /**
     * Sets the project's offer number.
     *
     * @param string|null $offer the offer number
     */
    public function setOffer(?string $offer): static
    {
        $this->offer = $offer;

        return $this;
    }

    /**
     * Returns the project's billing method.
     *
     * @return BillingType the billing method
     */
    public function getBilling(): BillingType
    {
        return $this->billing ?? BillingType::NONE;
    }

    /**
     * Sets the project's billing method.
     *
     * @param BillingType $billingType the billing method
     */
    public function setBilling(BillingType $billingType): static
    {
        $this->billing = $billingType;

        return $this;
    }

    /**
     * Returns the project's cost center.
     *
     * @return string|null the cost center
     */
    public function getCostCenter(): ?string
    {
        return $this->costCenter;
    }

    /**
     * Sets the project's cost center.
     *
     * @param string|null $costCenter the cost center
     */
    public function setCostCenter(?string $costCenter): static
    {
        $this->costCenter = $costCenter;

        return $this;
    }

    /**
     * Returns the project's internal reference number.
     *
     * @return string|null the internal reference number
     */
    public function getInternalReference(): ?string
    {
        return $this->internalReference;
    }

    /**
     * Sets the project's internal reference number.
     *
     * @param string|null $internalReference the internal reference number
     */
    public function setInternalReference(?string $internalReference): static
    {
        $this->internalReference = $internalReference;

        return $this;
    }

    /**
     * Returns the project's external reference number.
     *
     * @return string|null the external reference number
     */
    public function getExternalReference(): ?string
    {
        return $this->externalReference;
    }

    /**
     * Sets the project's external reference number.
     *
     * @param string|null $externalReference the external reference number
     */
    public function setExternalReference(?string $externalReference): static
    {
        $this->externalReference = $externalReference;

        return $this;
    }

    /**
     * Returns the project lead user.
     *
     * @return User|null the project lead
     */
    public function getProjectLead(): ?User
    {
        return $this->projectLead;
    }

    /**
     * Sets the project lead user.
     *
     * @param User|null $user the project lead
     */
    public function setProjectLead(?User $user): static
    {
        $this->projectLead = $user;

        return $this;
    }

    /**
     * Returns the technical lead user.
     *
     * @return User|null the technical lead
     */
    public function getTechnicalLead(): ?User
    {
        return $this->technicalLead;
    }

    /**
     * Sets the technical lead user.
     *
     * @param User|null $user the technical lead
     */
    public function setTechnicalLead(?User $user): static
    {
        $this->technicalLead = $user;

        return $this;
    }

    /**
     * Returns the project's invoice number.
     *
     * @return string|null the invoice number
     */
    public function getInvoice(): ?string
    {
        return $this->invoice;
    }

    /**
     * Sets the project's invoice number.
     *
     * @param string|null $invoice the invoice number
     */
    public function setInvoice(?string $invoice): static
    {
        $this->invoice = $invoice;

        return $this;
    }

    /**
     * Get internal Jira project key.
     *
     * @return string|null $internalJiraProjectKey
     */
    public function getInternalJiraProjectKey(): ?string
    {
        return $this->internalJiraProjectKey;
    }

    /**
     * Get internal Jira ticket system.
     *
     * @return string|null $internalJiraTicketSystem
     */
    public function getInternalJiraTicketSystem(): ?string
    {
        return null === $this->internalJiraTicketSystem ? null : (string) $this->internalJiraTicketSystem;
    }

    /**
     * Check if this project has an internal JIRA project key configured.
     */
    public function hasInternalJiraProjectKey(): bool
    {
        // A project mirrors to an internal Jira only when it has at least one
        // usable key AND a real (positive) internal ticket-system id. A blank or
        // separator-only key (" , ") yields no key, and the > 0 check rejects a
        // "0"/blank system id — either of which would otherwise divert delete to
        // a null internal system and orphan the worklog booked on the project's
        // own ticket system, or send "project in ()" to Jira.
        return [] !== $this->getInternalJiraProjectKeys()
            && (int) $this->internalJiraTicketSystem > 0;
    }

    /**
     * Check if a given JIRA project key matches the internal JIRA project configuration.
     */
    public function matchesInternalJiraProject(string $jiraId): bool
    {
        if (!$this->hasInternalJiraProjectKey()) {
            return false;
        }

        // Tickets are upper-cased on save while the key is stored as typed, so
        // compare case-insensitively.
        return in_array(strtoupper($jiraId), $this->getInternalJiraProjectKeys(), true);
    }

    /**
     * True when the project books the tickets of its internal Jira project on
     * a ticket system other than its own one. The own ticket system must then
     * neither book nor sync those tickets (ADR-023 §7, #937).
     */
    public function hasSeparateInternalJiraTicketSystem(): bool
    {
        return $this->hasInternalJiraProjectKey()
            && (int) $this->internalJiraTicketSystem !== $this->ticketSystem?->getId();
    }

    /**
     * True when the ticket belongs to the internal Jira project and is booked
     * on the separate internal ticket system, not on the project's own one.
     */
    public function isInternalJiraTicket(string $ticket): bool
    {
        return $this->hasSeparateInternalJiraTicketSystem() && $this->hasInternalJiraTicketPrefix($ticket);
    }

    /**
     * True when the project part of the ticket, the text before its first "-", is
     * one of the internal Jira project keys (as the sync queries compare it).
     */
    public function hasInternalJiraTicketPrefix(string $ticket): bool
    {
        $dash = strpos($ticket, '-');
        if (false === $dash || 0 === $dash) {
            return false;
        }

        return $this->matchesInternalJiraProject(substr($ticket, 0, $dash));
    }

    /**
     * The internal Jira project keys, from the comma-separated setting:
     * trimmed, upper-cased, without empty or duplicate entries, in the order
     * configured. The first one receives newly created mirror issues.
     *
     * @return list<string>
     */
    public function getInternalJiraProjectKeys(): array
    {
        if (null === $this->internalJiraProjectKey) {
            return [];
        }

        $keys = [];
        foreach (explode(',', $this->internalJiraProjectKey) as $key) {
            $key = strtoupper(trim($key));
            if ('' !== $key && !in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * @return Collection<int, Preset>
     */
    public function getPresets(): Collection
    {
        return $this->presets;
    }
}
