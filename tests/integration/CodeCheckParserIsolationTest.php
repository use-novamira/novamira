<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Another plugin can load an older PHP-Parser under the library's original class names before
 * Novamira checks any code. The code check must keep using Novamira's own copy and stay available,
 * so calls are still rated by their code and not all sent to a person.
 */
final class CodeCheckParserIsolationTest extends TestCase
{
    public function testTheCodeCheckWorksBesideAnotherCopyOfTheParser(): void
    {
        $root = dirname(__DIR__, 2);
        $command = sprintf(
            '%s -d auto_prepend_file=%s %s %s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($root . '/tests/fixtures/older-php-parser.php'),
            escapeshellarg($root . '/tests/fixtures/confirmations.php'),
            escapeshellarg($root),
        );
        $pipes = [];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $stderr);

        /** @var array{check_available: bool} $result */
        $result = json_decode((string) $stdout, true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($result['check_available']);
    }
}
