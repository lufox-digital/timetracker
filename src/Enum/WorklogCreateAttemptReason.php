<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Enum;

/**
 * Why a worklog create whose answer may have been lost (#1110) is still open.
 */
enum WorklogCreateAttemptReason: string
{
    /** Neither the sender nor the entry's author has a usable connection to the ticket system. */
    case NO_TOKEN = 'no_token';

    /** The issue answers 404, and no second token confirms it is gone: the token may only lack access. */
    case NOT_VISIBLE = 'not_visible';

    /** A worklog carries the entry's marker, but who wrote it cannot be told. */
    case UNATTRIBUTABLE = 'unattributable';

    /** Several worklogs of the sender carry the entry's marker. */
    case SEVERAL = 'several';

    /** The worklog was changed in Jira after it was booked. */
    case EDITED = 'edited';

    /** Another entry is linked to the worklog. */
    case LINKED_ELSEWHERE = 'linked_elsewhere';

    /** Jira refused to update the worklog the entry takes over. */
    case PUT_REFUSED = 'put_refused';

    /** Jira refused to delete the worklog the entry does not take over. */
    case DELETE_REFUSED = 'delete_refused';

    /** The update of the worklog the entry takes over got no answer; it may have landed. */
    case PUT_FAILED = 'put_failed';

    /** The delete of the worklog the entry does not take over got no answer; it may have landed. */
    case DELETE_FAILED = 'delete_failed';

    /** The issue's worklogs could not be read; transient, the attempt stays pending. */
    case LOOKUP_FAILED = 'lookup_failed';

    /** The issue holds more worklogs than a save reads; the sync run checks it. */
    case LEFT_TO_SYNC = 'left_to_sync';

    /** Another request is checking the attempt or its create is still in flight. */
    case BUSY = 'busy';

    public function message(): string
    {
        return match ($this) {
            self::NO_TOKEN => 'neither the user who sent the create nor the entry\'s author has a usable Jira connection',
            self::NOT_VISIBLE => 'the issue answers 404, which Jira also answers to a user who may not see it, and no second token confirms it is gone; check the issue in Jira',
            self::UNATTRIBUTABLE => 'a worklog carries the entry\'s marker, but it cannot be told whether the sender wrote it',
            self::SEVERAL => 'several worklogs of the sender carry the entry\'s marker; delete the extra ones in Jira',
            self::EDITED => 'the worklog was changed in Jira after it was booked; delete it in Jira to have the entry booked anew',
            self::LINKED_ELSEWHERE => 'another entry is linked to the worklog that carries this entry\'s marker',
            self::PUT_REFUSED => 'Jira refused to update the worklog the entry takes over',
            self::DELETE_REFUSED => 'Jira refused to delete the worklog the entry no longer books',
            self::PUT_FAILED => 'the update of the worklog the entry takes over got no answer; it is tried again',
            self::DELETE_FAILED => 'the delete of the worklog the entry no longer books got no answer; it is tried again',
            self::LOOKUP_FAILED => 'the issue\'s worklogs could not be read',
            self::LEFT_TO_SYNC => 'the issue holds more worklogs than a save reads; the next sync run checks it',
            self::BUSY => 'another request is checking it, or its create is still in flight',
        };
    }
}
