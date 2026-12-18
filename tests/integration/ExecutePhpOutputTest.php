<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * What the executed code prints comes back as its output, whatever the code does with output buffers, and the
 * buffers of the request around it are as they were.
 */
final class ExecutePhpOutputTest extends TestCase
{
    public function testOutputComesBackWhole(): void
    {
        $r = self::runRunner();

        self::assertSame('hello', $r['plain']['output']);
        self::assertSame('AB', $r['opens_one']['output']);
        self::assertSame('ABC', $r['opens_two']['output']);
        self::assertSame('shown', $r['closes_its_own']['output']);
    }

    public function testCodeThatThrowsInsideABufferKeepsWhatItPrinted(): void
    {
        $r = self::runRunner()['throws_inside_one'];

        self::assertFalse($r['success']);
        self::assertSame('AB', $r['output']);
        self::assertSame('', $r['in_request']);
    }

    public function testNothingIsLeftInTheBuffersOfTheRequest(): void
    {
        foreach (['plain', 'opens_one', 'opens_two', 'throws_inside_one', 'closes_its_own'] as $case) {
            $r = self::runRunner()[$case];
            self::assertSame('', $r['in_request'], $case);
            self::assertSame(1, $r['levels'], $case);
        }
    }

    public function testABufferOfTheRequestIsNotClosed(): void
    {
        $r = self::runRunner()['closes_one_too_many'];

        self::assertSame(1, $r['levels']);
        self::assertSame('', $r['output']);
    }

    /** @return array<string, array{output: mixed, success: mixed, in_request: string, levels: int}> */
    private static function runRunner(): array
    {
        static $result = null;
        if (is_array($result)) {
            return $result;
        }

        $root = dirname(__DIR__, levels: 2);
        $command = sprintf(
            '%s %s %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($root . '/tests/fixtures/execute-php-output-runner.php'),
            escapeshellarg($root),
        );
        exec($command, $output, $code);
        $stdout = implode("\n", $output);
        self::assertSame(0, $code, $stdout);
        $decoded = json_decode($stdout, associative: true);
        self::assertIsArray($decoded, $stdout);
        $result = $decoded;

        return $result;
    }
}
