<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Tests\Util;

use App\Util\AttachmentHeader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(AttachmentHeader::class)]
#[Group('unit')]
final class AttachmentHeaderTest extends TestCase
{
    #[DataProvider('names')]
    public function testFor(string $filename, string $header): void
    {
        self::assertSame($header, AttachmentHeader::for($filename));
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function names(): iterable
    {
        yield 'ASCII' => ['2026_11_developer.xlsx', 'attachment; filename=2026_11_developer.xlsx'];
        yield 'umlaut' => ['max.müller.csv', "attachment; filename=max.m_ller.csv; filename*=utf-8''max.m%C3%BCller.csv"];
        yield 'characters the header does not allow' => ['a/b\\c%d.csv', "attachment; filename=a-b-c_d.csv; filename*=utf-8''a-b-c%25d.csv"];
    }
}
