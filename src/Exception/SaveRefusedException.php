<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Exception;

use App\Model\Response;
use App\Response\Error;
use Exception;

/**
 * Ends the transaction of a save that answers with an error, so that nothing of it is stored.
 */
final class SaveRefusedException extends Exception
{
    public function __construct(public readonly Response|Error $response)
    {
        parent::__construct('The save was refused.');
    }
}
