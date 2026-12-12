<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\Sync;

use App\Entity\Entry;
use App\Enum\WorklogCreateAttemptReason;
use App\Enum\WorklogCreateAttemptState;
use App\Exception\Integration\Jira\JiraApiException;
use App\Exception\Integration\Jira\JiraWorklogCreateOpenException;
use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use LogicException;
use Psr\Clock\ClockInterface;
use Throwable;
use UnexpectedValueException;

use function array_filter;
use function array_map;
use function array_values;
use function bin2hex;
use function hash;
use function is_numeric;
use function is_string;
use function json_encode;
use function ltrim;
use function preg_match;
use function random_bytes;
use function sprintf;
use function strcasecmp;

use const JSON_THROW_ON_ERROR;

/**
 * The outbox of worklog creates (#1110). A row is committed before a create is sent, so a
 * create whose answer is lost (timeout, reset) is never forgotten; it is deleted once the
 * create's outcome is known. While a row exists, nothing else is created for its entry and the
 * worklog carrying the entry's marker on its issue is not imported.
 *
 * Every change to a row that a request or a run is working on goes through its lease: the
 * token written when the lease was taken must still be there, or the change does not happen.
 */
class WorklogCreateAttempts
{
    /**
     * Lease of a sent create or a claimed row: longer than two Jira calls with their timeout
     * (JiraOAuthApiService::REQUEST_TIMEOUT) plus margin, so no other request looks for a
     * worklog whose create may still land.
     */
    public const int LEASE_SECONDS = 150;

    /** How the lease and try times are written to and compared with DATETIME columns. */
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    private const string MARKER_PATTERN = '/^#(\d+): /';

    /** @var array<int, string> rows "local wins" holds aside while its forced push runs (#1130): id => lease token */
    private array $setAside = [];

    /**
     * @param int $allowedOuterTransactions transactions a caller may hold open around open():
     *                                      0 in production, where the row must be committed
     *                                      before the create is sent; the test environment
     *                                      runs each test inside one transaction
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly int $allowedOuterTransactions = 0,
    ) {
    }

    /**
     * Writes the row for a create about to be sent and returns its lease token. Refused (409,
     * nothing is sent) when the entry is gone, when its row was linked to another worklog since
     * the request loaded it (a create would book a second one), or when an earlier create of
     * the entry is still open.
     *
     * @throws JiraApiException
     * @throws LogicException   when called inside a transaction: the row would not be durable
     *                          before the create is sent
     *
     * @return array{int, string} the row id and its lease token
     */
    public function open(Entry $entry, int $ticketSystemId, string $issueKey, ?string $issueId, ?int $senderId, ?int $loadedLink): array
    {
        $connection = $this->connection();
        if ($connection->getTransactionNestingLevel() > $this->allowedOuterTransactions) {
            throw new LogicException('A worklog create must not be sent inside a transaction: its outbox row would not be committed before the create.');
        }

        $entryId = (int) $entry->getId();
        $authorId = $entry->getUser()?->getId();

        return $connection->transactional(function (Connection $connection) use ($entryId, $ticketSystemId, $issueKey, $issueId, $senderId, $authorId, $loadedLink): array {
            $row = $connection->fetchAssociative('SELECT worklog_id FROM entries WHERE id = ? FOR UPDATE', [$entryId], [ParameterType::INTEGER]);
            if (false === $row) {
                throw new JiraApiException(sprintf('Entry %d no longer exists; no worklog is booked for it.', $entryId), 409);
            }

            $stored = self::intOrNull($row['worklog_id'] ?? null);
            if ($stored !== $loadedLink) {
                throw new JiraWorklogCreateOpenException(sprintf('Entry %d was linked to worklog %d meanwhile; no second worklog is booked.', $entryId, (int) $stored));
            }

            $open = $this->rowNotSetAside($connection, $entryId);
            if (null !== $open) {
                throw new JiraWorklogCreateOpenException(sprintf('An earlier worklog create of entry %d may have reached Jira without an answer and is not resolved; nothing is booked until it is.', $entryId), $open);
            }

            $token = $this->newToken();
            $connection->insert('worklog_create_attempts', [
                'entry_ref' => $entryId,
                'ticket_system_id' => $ticketSystemId,
                'issue_key' => $issueKey,
                'issue_id' => $issueId,
                'sent_by_user_id' => $senderId,
                'author_user_id' => $authorId,
                'state' => WorklogCreateAttemptState::PENDING->value,
                'link_before' => $stored,
                'lease_token' => $token,
                'lease_until' => $this->leaseEnd(),
            ]);

            return [(int) $connection->lastInsertId(), $token];
        });
    }

    /**
     * Jira answered the create with this worklog. The row stays until the entry's link to it is
     * stored (deleteAnswered()), so a link that is never stored leaves it to the reconciler. The
     * sender keeps the lease meanwhile: a decision must not delete the worklog the sender is
     * about to link. When the link is never stored, the lease runs out.
     */
    public function answered(int $id, string $token, int $worklogId): void
    {
        $this->connection()->executeStatement(
            'UPDATE worklog_create_attempts SET answered_worklog_id = ? WHERE id = ? AND lease_token = ?',
            [$worklogId, $id, $token],
            [ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::STRING],
        );
    }

    /**
     * The create got no usable answer: Jira may have booked it, the reconciler finds out. The
     * request may still reach Jira after the client gave up, so no decision may claim the row
     * before LEASE_SECONDS have passed.
     */
    public function answerLost(int $id, string $token): void
    {
        $this->connection()->executeStatement(
            'UPDATE worklog_create_attempts SET lease_token = NULL, lease_until = ? WHERE id = ? AND lease_token = ?',
            [$this->leaseEnd(), $id, $token],
            [ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING],
        );
    }

    /** Jira refused the create: nothing was booked. */
    public function refused(int $id, string $token): void
    {
        $this->resolve($id, $token);
    }

    /** The entry's link to the worklog its create booked is stored: the create is done. */
    public function deleteAnswered(int $entryId, int $worklogId): void
    {
        $this->connection()->executeStatement(
            'DELETE FROM worklog_create_attempts WHERE entry_ref = ? AND answered_worklog_id = ?',
            [$entryId, $worklogId],
            [ParameterType::INTEGER, ParameterType::INTEGER],
        );
    }

    /**
     * Deletes the entry's rows whose answered worklog its stored link names. The link is read
     * without a lock, so no entry row is locked after an outbox row.
     */
    public function forgetLinked(int $entryId): void
    {
        $link = self::intOrNull($this->connection()->fetchOne('SELECT worklog_id FROM entries WHERE id = ?', [$entryId], [ParameterType::INTEGER]));
        if (null !== $link) {
            $this->deleteAnswered($entryId, $link);
        }
    }

    /**
     * Whether the entry has an open row, read under a shared lock, which sees a row committed
     * since the transaction's first read. For a caller that holds the entry's row lock: open()
     * takes that lock before it writes its row, so no row can be opened until it commits.
     */
    public function hasOpenLocked(int $entryRef): bool
    {
        return false !== $this->connection()->fetchOne('SELECT id FROM worklog_create_attempts WHERE entry_ref = ? LIMIT 1 LOCK IN SHARE MODE', [$entryRef], [ParameterType::INTEGER]);
    }

    /**
     * @return list<OpenWorklogCreate> without the rows set aside (setAside())
     */
    public function openFor(int $entryRef): array
    {
        return array_values(array_filter(
            $this->rows('SELECT * FROM worklog_create_attempts WHERE entry_ref = ? ORDER BY id', [$entryRef]),
            fn (OpenWorklogCreate $row): bool => !isset($this->setAside[$row->id]),
        ));
    }

    /**
     * Whether the row is set aside (setAside()) and still holds the lease it was set aside under.
     * A row without a lease token (released, or waiting out a lost answer) is never set aside.
     */
    private function isSetAside(int $id, mixed $leaseToken): bool
    {
        return is_string($leaseToken) && ($this->setAside[$id] ?? null) === $leaseToken;
    }

    /** A row of the entry other than those set aside under their lease (setAside()), for the refusal to name (#1154). */
    private function rowNotSetAside(Connection $connection, int $entryId): ?int
    {
        foreach ($connection->fetchAllAssociative('SELECT id, lease_token FROM worklog_create_attempts WHERE entry_ref = ?', [$entryId], [ParameterType::INTEGER]) as $row) {
            $id = self::int($row['id'] ?? null);
            if (!$this->isSetAside($id, $row['lease_token'] ?? null)) {
                return $id;
            }
        }

        return null;
    }

    /**
     * Open rows of a ticket system for a sync run, those tried longest ago (or never) first, so
     * rows a person has to resolve do not starve newer ones; with $authorUserId only those of
     * that user's entries.
     *
     * @return list<OpenWorklogCreate>
     */
    public function oldestTried(int $ticketSystemId, int $limit, ?int $authorUserId = null): array
    {
        if (null !== $authorUserId) {
            return $this->rows(sprintf('SELECT * FROM worklog_create_attempts WHERE ticket_system_id = ? AND author_user_id = ? ORDER BY last_tried_at IS NOT NULL, last_tried_at, id LIMIT %d', $limit), [$ticketSystemId, $authorUserId]);
        }

        return $this->rows(sprintf('SELECT * FROM worklog_create_attempts WHERE ticket_system_id = ? ORDER BY last_tried_at IS NOT NULL, last_tried_at, id LIMIT %d', $limit), [$ticketSystemId]);
    }

    /**
     * Open rows of the entries of one author on a ticket system, oldest first.
     *
     * @return list<OpenWorklogCreate>
     */
    public function openOfAuthor(int $ticketSystemId, int $authorUserId, int $limit): array
    {
        return $this->rows(sprintf('SELECT * FROM worklog_create_attempts WHERE ticket_system_id = ? AND author_user_id = ? ORDER BY id LIMIT %d', $limit), [$ticketSystemId, $authorUserId]);
    }

    public function countOpen(int $ticketSystemId): int
    {
        return self::int($this->connection()->fetchOne('SELECT COUNT(*) FROM worklog_create_attempts WHERE ticket_system_id = ?', [$ticketSystemId], [ParameterType::INTEGER]));
    }

    /**
     * The open create that may have booked this worklog: its comment opens with the marker
     * "#<entry id>: " of an entry with an open row on this ticket system and this issue. Asked
     * per worklog when the import or the sync's pool looks at it, so a row opened during a run
     * is seen.
     */
    public function holdingAttempt(int $ticketSystemId, string $issueKey, ?string $issueId, ?string $comment): ?OpenWorklogCreate
    {
        $entryRef = self::entryRefInComment($comment);
        if (null === $entryRef) {
            return null;
        }

        foreach ($this->rows('SELECT * FROM worklog_create_attempts WHERE ticket_system_id = ? AND entry_ref = ? ORDER BY id', [$ticketSystemId, $entryRef]) as $attempt) {
            if ($attempt->isOnIssue($issueKey, $issueId)) {
                return $attempt;
            }
        }

        return null;
    }

    /** The entry id of the marker "#<entry id>: " a worklog comment opens with. */
    public static function entryRefInComment(?string $comment): ?int
    {
        if (null === $comment || 1 !== preg_match(self::MARKER_PATTERN, ltrim($comment), $matches)) {
            return null;
        }

        return (int) $matches[1];
    }

    /**
     * Takes the row's lease for a decision, unless a create is in flight or another request
     * holds it.
     *
     * @return string|null the lease token; null when the lease is held
     */
    public function claim(int $id): ?string
    {
        $token = $this->newToken();
        $now = $this->now();
        $claimed = $this->connection()->executeStatement(
            'UPDATE worklog_create_attempts SET lease_token = ?, lease_until = ?, last_tried_at = ? WHERE id = ? AND (lease_until IS NULL OR lease_until < ?)',
            [$token, $this->leaseEnd(), $now->format(self::DATETIME_FORMAT), $id, $now->format(self::DATETIME_FORMAT)],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING],
        );

        return 1 === $claimed ? $token : null;
    }

    /**
     * Whether another request works on the row right now: a create or a decision in flight holds
     * its lease under a token (#1144). A row waiting out a lost answer holds its lease without a
     * token; one released, or whose lease ran out, is held by nobody; one closed meanwhile is
     * gone (#1154).
     */
    public function isWorkedOnNow(int $id): bool
    {
        return false !== $this->connection()->fetchOne(
            'SELECT id FROM worklog_create_attempts WHERE id = ? AND lease_token IS NOT NULL AND lease_until >= ?',
            [$id, $this->now()->format(self::DATETIME_FORMAT)],
            [ParameterType::INTEGER, ParameterType::STRING],
        );
    }

    /**
     * Whether the row was last tried (claimed) before the given number of seconds ago, or never:
     * the moment is the one claim() wrote, read the way it wrote it.
     */
    public function triedBefore(OpenWorklogCreate $attempt, int $seconds): bool
    {
        return null === $attempt->lastTriedAt || $attempt->lastTriedAt <= $this->now()->modify(sprintf('-%d seconds', $seconds))->format(self::DATETIME_FORMAT);
    }

    /**
     * The row as it is under a held lease: what a decision goes by, since the copy read before
     * the claim may lack what the creator recorded meanwhile (its answer); null when the lease
     * is lost.
     */
    public function claimed(int $id, string $token): ?OpenWorklogCreate
    {
        return $this->rows('SELECT * FROM worklog_create_attempts WHERE id = ? AND lease_token = ?', [$id, $token])[0] ?? null;
    }

    /**
     * Extends a held lease before the next Jira call; false when it was lost meanwhile.
     *
     * @phpstan-impure another process may have taken the lease since the last call
     */
    public function renew(int $id, string $token): bool
    {
        $renewed = $this->connection()->executeStatement(
            'UPDATE worklog_create_attempts SET lease_until = ? WHERE id = ? AND lease_token = ?',
            [$this->leaseEnd(), $id, $token],
            [ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING],
        );

        // MariaDB counts changed rows only: a lease renewed within the second it was taken
        // keeps its end and counts 0, though it is still held.
        return 1 === $renewed || false !== $this->connection()->fetchOne('SELECT id FROM worklog_create_attempts WHERE id = ? AND lease_token = ?', [$id, $token], [ParameterType::INTEGER, ParameterType::STRING]);
    }

    /**
     * Sets a held row aside while "local wins" pushes the entry (#1130): openFor() leaves it out,
     * and open() books the entry beside it. Only for the process that holds the row's lease.
     */
    public function setAside(int $id, string $token): void
    {
        $this->setAside[$id] = $token;
    }

    /** Ends setAside() for the row. */
    public function putBack(int $id): void
    {
        unset($this->setAside[$id]);
    }

    /** The create's outcome is known: the row goes. */
    public function resolve(int $id, string $token): bool
    {
        return 1 === $this->connection()->executeStatement(
            'DELETE FROM worklog_create_attempts WHERE id = ? AND lease_token = ?',
            [$id, $token],
            [ParameterType::INTEGER, ParameterType::STRING],
        );
    }

    /**
     * Records, while the lease holds, the fingerprint of the values a decision is about to write
     * to the worklog; false when the lease was lost.
     */
    public function recordOwnWrite(int $id, string $token, ?string $fingerprint): bool
    {
        $this->connection()->executeStatement(
            'UPDATE worklog_create_attempts SET own_write = ? WHERE id = ? AND lease_token = ?',
            [$fingerprint, $id, $token],
            [ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING],
        );

        // MariaDB counts changed rows only: the same fingerprint again counts 0.
        return false !== $this->connection()->fetchOne('SELECT id FROM worklog_create_attempts WHERE id = ? AND lease_token = ?', [$id, $token], [ParameterType::INTEGER, ParameterType::STRING]);
    }

    /**
     * Records what the decision left open while a write it sent got no answer: that write may
     * still land, so the row stays leased for LEASE_SECONDS, held by nobody.
     */
    public function holdAfterUnknownWrite(int $id, string $token, WorklogCreateAttemptState $state, ?WorklogCreateAttemptReason $reason, ?string $decidedFor): bool
    {
        return 1 === $this->connection()->executeStatement(
            'UPDATE worklog_create_attempts SET state = ?, reason = ?, decided_for = ?, lease_token = NULL, lease_until = ? WHERE id = ? AND lease_token = ?',
            [$state->value, $reason?->value, $decidedFor, $this->leaseEnd(), $id, $token],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING],
        );
    }

    /**
     * Whether Jira refused a write outright (a 4xx other than 408): it changed nothing. Any other
     * failure (no answer, 408, 5xx, an unreadable answer) may have changed Jira.
     */
    public static function isRefusal(Throwable $throwable): bool
    {
        $code = $throwable instanceof JiraApiException ? $throwable->getCode() : 0;

        return $code >= 400 && $code < 500 && 408 !== $code;
    }

    /**
     * The fingerprint of a worklog's comment, start and duration, the values TimeTracker writes;
     * null when the start cannot be read. The start counts as an instant, whatever time zone
     * Jira answers it in.
     */
    public static function fingerprint(mixed $comment, mixed $started, mixed $timeSpentSeconds): ?string
    {
        if (!is_string($started)) {
            return null;
        }

        try {
            $instant = new DateTimeImmutable($started)->getTimestamp();
        } catch (Exception) {
            return null;
        }

        // A fingerprint, not a secret: a fast non-cryptographic hash is enough.
        return hash('xxh128', json_encode([is_string($comment) ? $comment : null, $instant, is_numeric($timeSpentSeconds) ? (int) $timeSpentSeconds : null], JSON_THROW_ON_ERROR));
    }

    /** Releases the lease and records what the decision left open. */
    public function release(int $id, string $token, WorklogCreateAttemptState $state, ?WorklogCreateAttemptReason $reason, ?string $decidedFor): bool
    {
        return 1 === $this->connection()->executeStatement(
            'UPDATE worklog_create_attempts SET state = ?, reason = ?, decided_for = ?, lease_token = NULL, lease_until = NULL WHERE id = ? AND lease_token = ?',
            [$state->value, $reason?->value, $decidedFor, $id, $token],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING],
        );
    }

    /**
     * Links the entry to the worklog its lost create booked and deletes the row, in one
     * transaction, while the lease holds. The link is stored only over the link the row had
     * when the create was sent (link_before): a request that linked the entry since keeps its
     * link. A link already pointing at the worklog counts as stored. Nothing is stored for an
     * entry that no longer names $ticket, the issue the worklog was just written to, or whose
     * version is no longer $version, the one whose values were just written: a request that
     * changed the entry meanwhile leaves the worklog to the next decision, which writes the
     * entry's current values.
     *
     * @param (Closure(Connection): void)|null $withTheLink writes what has to change with the link
     *                                                      (the entry's sync state), in the same
     *                                                      transaction
     */
    public function linkAndResolve(OpenWorklogCreate $attempt, string $token, int $worklogId, string $ticket, int $version, ?Closure $withTheLink = null): bool
    {
        return $this->connection()->transactional(static function (Connection $connection) use ($attempt, $token, $worklogId, $ticket, $version, $withTheLink): bool {
            // The entry first, as open() and WorklogWriteService::storeLink() lock them: two
            // transactions locking both tables never wait for each other.
            $row = $connection->fetchAssociative('SELECT worklog_id, ticket, version FROM entries WHERE id = ? FOR UPDATE', [$attempt->entryRef], [ParameterType::INTEGER]);
            if (false === $row || !is_string($row['ticket'] ?? null) || 0 !== strcasecmp($row['ticket'], $ticket) || self::intOrNull($row['version'] ?? null) !== $version) {
                return false;
            }

            if (false === $connection->fetchOne('SELECT id FROM worklog_create_attempts WHERE id = ? AND lease_token = ? FOR UPDATE', [$attempt->id, $token], [ParameterType::INTEGER, ParameterType::STRING])) {
                return false;
            }

            $stored = self::intOrNull($row['worklog_id'] ?? null);
            if ($stored !== $worklogId) {
                if ($stored !== $attempt->linkBefore) {
                    return false;
                }

                $connection->executeStatement(
                    'UPDATE entries SET worklog_id = ?, synced_to_ticketsystem = 1 WHERE id = ?',
                    [$worklogId, $attempt->entryRef],
                    [ParameterType::INTEGER, ParameterType::INTEGER],
                );
            }

            if ($withTheLink instanceof Closure) {
                $withTheLink($connection);
            }

            $connection->executeStatement('DELETE FROM worklog_create_attempts WHERE id = ?', [$attempt->id], [ParameterType::INTEGER]);

            return true;
        });
    }

    /**
     * Deletes the row after its decision deleted the worklog, while the lease holds, unless the
     * entry names the row's issue again with a version other than $version, the one the decision
     * read: a save that moved it back meanwhile leaves the row to the next decision, which finds
     * no worklog there and lets the entry be booked anew. Locks the entry first, as
     * linkAndResolve() does.
     */
    public function resolveUnlessEntryReturned(OpenWorklogCreate $attempt, string $token, int $version): bool
    {
        return $this->connection()->transactional(static function (Connection $connection) use ($attempt, $token, $version): bool {
            $row = $connection->fetchAssociative('SELECT ticket, version FROM entries WHERE id = ? FOR UPDATE', [$attempt->entryRef], [ParameterType::INTEGER]);
            if (false !== $row && is_string($row['ticket'] ?? null) && 0 === strcasecmp($row['ticket'], $attempt->issueKey) && self::intOrNull($row['version'] ?? null) !== $version) {
                return false;
            }

            $connection->executeStatement('DELETE FROM worklog_create_attempts WHERE id = ? AND lease_token = ?', [$attempt->id, $token], [ParameterType::INTEGER, ParameterType::STRING]);

            return true;
        });
    }

    /** The worklog link the entry's row holds; false when the row is gone. */
    public function storedLink(int $entryId): int|false|null
    {
        $row = $this->connection()->fetchAssociative('SELECT worklog_id FROM entries WHERE id = ?', [$entryId], [ParameterType::INTEGER]);

        return false === $row ? false : self::intOrNull($row['worklog_id'] ?? null);
    }

    /**
     * @param list<int|string> $params
     *
     * @return list<OpenWorklogCreate>
     */
    private function rows(string $sql, array $params): array
    {
        return array_map(
            static fn (array $row): OpenWorklogCreate => new OpenWorklogCreate(
                id: self::int($row['id'] ?? null),
                entryRef: self::int($row['entry_ref'] ?? null),
                ticketSystemId: self::int($row['ticket_system_id'] ?? null),
                issueKey: self::string($row['issue_key'] ?? null),
                issueId: is_string($row['issue_id'] ?? null) ? $row['issue_id'] : null,
                sentByUserId: self::intOrNull($row['sent_by_user_id'] ?? null),
                authorUserId: self::intOrNull($row['author_user_id'] ?? null),
                state: WorklogCreateAttemptState::from(self::string($row['state'] ?? null)),
                answeredWorklogId: self::intOrNull($row['answered_worklog_id'] ?? null),
                linkBefore: self::intOrNull($row['link_before'] ?? null),
                reason: is_string($row['reason'] ?? null) ? WorklogCreateAttemptReason::tryFrom($row['reason']) : null,
                decidedFor: is_string($row['decided_for'] ?? null) ? $row['decided_for'] : null,
                ownWrite: is_string($row['own_write'] ?? null) ? $row['own_write'] : null,
                lastTriedAt: is_string($row['last_tried_at'] ?? null) ? $row['last_tried_at'] : null,
            ),
            $this->connection()->fetchAllAssociative($sql, $params),
        );
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }

    private function now(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($this->clock->now());
    }

    private function leaseEnd(): string
    {
        return $this->now()->modify(sprintf('+%d seconds', self::LEASE_SECONDS))->format(self::DATETIME_FORMAT);
    }

    private function newToken(): string
    {
        return bin2hex(random_bytes(16));
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private static function int(mixed $value): int
    {
        return self::intOrNull($value) ?? throw new UnexpectedValueException('worklog_create_attempts holds a non-numeric id');
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : throw new UnexpectedValueException('worklog_create_attempts holds a non-string value');
    }
}
