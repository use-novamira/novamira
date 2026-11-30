<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the compare-and-swap of the approval rows against a real MySQL database. Skipped unless NOVAMIRA_TEST_MYSQL is
 * set to "host:port:user:password:database", as for JournalMysqlTest. It only creates and drops a table of its own.
 */
final class ConfirmationSwapMysqlTest extends TestCase
{
    private static array $result;

    public static function setUpBeforeClass(): void
    {
        $dsn = getenv('NOVAMIRA_TEST_MYSQL');
        if (!is_string($dsn) || $dsn === '') {
            return;
        }
        $root = dirname(__DIR__, 2);
        $command =
            escapeshellarg(PHP_BINARY)
            . ' '
            . escapeshellarg($root . '/tests/fixtures/confirmation-swap-mysql.php')
            . ' '
            . escapeshellarg($root);
        foreach (explode(':', $dsn, 5) as $part) {
            $command .= ' ' . escapeshellarg($part);
        }
        $pipes = [];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $stderr . $stdout);
        self::$result = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
    }

    protected function setUp(): void
    {
        if (!isset(self::$result)) {
            self::markTestSkipped('Set NOVAMIRA_TEST_MYSQL=host:port:user:password:database to run against MySQL.');
        }
    }

    /** @return list<array{string}> */
    public static function connectionCharsets(): array
    {
        return [['utf8mb4'], ['latin1']];
    }

    #[DataProvider('connectionCharsets')]
    public function testARowWithAccentedTextIsSwappedOnlyFromTheValueItHolds(string $charset): void
    {
        self::assertSame(
            [
                'reads_back' => true,
                'other_value_refused' => true,
                'swapped' => true,
                'holds_new_value' => true,
                'old_value_refused' => true,
                'plain_swapped' => true,
            ],
            self::$result[$charset],
        );
    }
}
