<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace App\Service\AgentBooking;

use App\Exception\OldValuesFileException;

use function chmod;
use function dirname;
use function fclose;
use function fflush;
use function file_exists;
use function fopen;
use function fsync;
use function fwrite;
use function is_dir;
use function is_link;
use function is_writable;
use function json_encode;
use function sprintf;
use function strlen;
use function umask;
use function unlink;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * The file from which a person can restore the entries that a recalculation changed (ADR-031). It
 * holds texts of a person, so only its owner can read it.
 */
final readonly class OldValuesFile
{
    public function __construct(private string $path)
    {
    }

    /** Why the file cannot be written; null when it can. */
    public function refusal(): ?string
    {
        $directory = dirname($this->path);

        return match (true) {
            file_exists($this->path) || is_link($this->path) => sprintf('The file %s exists already; name a new one.', $this->path),
            !is_dir($directory) => sprintf('The directory %s does not exist.', $directory),
            !is_writable($directory) => sprintf('The directory %s is not writable.', $directory),
            default => null,
        };
    }

    /**
     * Writes the whole file and closes it. It never replaces a file.
     *
     * @param array<string, mixed> $content
     *
     * @throws OldValuesFileException when the file is not complete on the disk
     */
    public function write(array $content): void
    {
        $json = json_encode($content, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        $mask = umask(0o077);
        $handle = @fopen($this->path, 'x');
        umask($mask);
        if (false === $handle) {
            throw new OldValuesFileException(sprintf('The file %s cannot be created.', $this->path));
        }

        $isStored = chmod($this->path, 0o600) && strlen($json) === fwrite($handle, $json) && fflush($handle) && fsync($handle);
        if (!fclose($handle) || !$isStored) {
            unlink($this->path);

            throw new OldValuesFileException(sprintf('The file %s cannot be written.', $this->path));
        }
    }
}
