<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

/**
 * Copyright (c) 2018. Netresearch GmbH & Co. KG | Lufox Digital GmbH.
 */

/**
 * Netresearch Timetracker.
 *
 * PHP version 5
 *
 * @category   Netresearch
 *
 * @author     Various Artists
 * @license    http://www.gnu.org/licenses/agpl-3.0.html GNU AGPl 3
 *
 * @see       https://www.lufox.de/
 */

namespace App\Model;

/**
 * Class Response.
 *
 * Marker type for the JSON/AJAX replies of the controller actions.
 *
 * The replies carry no `Access-Control-Allow-Origin` header (php:S5122). The
 * SPA is served from the same origin as the API, and the userscript for Jira
 * Cloud leaves its request to the script manager, which needs no such header.
 * Cross-origin access, if it is ever needed, belongs in a CORS configuration
 * with an explicit origin list, not here.
 *
 * @category   Netresearch
 *
 * @author     Various Artists
 * @license    http://www.gnu.org/licenses/agpl-3.0.html GNU AGPl 3
 *
 * @see       https://www.lufox.de/
 */
class Response extends \Symfony\Component\HttpFoundation\Response
{
}
