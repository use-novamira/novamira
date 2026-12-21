<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class SandboxCrashDetailsTest extends TestCase
{
    public function testTheNoticeNamesTheFileThatFailedAndItsError(): void
    {
        $result = $this->runRunner()['stored by the loader'];

        self::assertSame([
            'sandbox_file' => 'shop-tweaks.php',
            'message' => 'Call to undefined function <b>missing()</b>',
            'file' => '/srv/site/wp-content/novamira-sandbox/shop-tweaks.php',
            'line' => 12,
        ], $result['details']);
        self::assertStringContainsString('The file that failed: <code>shop-tweaks.php</code>', $result['html']);
        self::assertStringContainsString('<code>Call to undefined function &lt;b&gt;missing()&lt;/b&gt;</code>', $result['html']);
        self::assertStringContainsString(
            'Reported in <code>/srv/site/wp-content/novamira-sandbox/shop-tweaks.php</code> on line 12.',
            $result['html'],
        );
        self::assertStringContainsString('then press Exit Safe Mode.', $result['html']);
    }

    public function testAnErrorWithoutALineIsReportedWithoutOne(): void
    {
        $html = $this->runRunner()['exit while loading']['html'];

        self::assertStringContainsString('Reported in <code>/srv/site/wp-content/novamira-sandbox/redirect.php</code>.', $html);
        self::assertStringNotContainsString('on line', $html);
    }

    public function testAFileStoredByAnotherPathIsNamedByItsFileName(): void
    {
        $details = $this->runRunner()['outside the folder as stored']['details'];

        self::assertSame('linked.php', $details['sandbox_file']);
        self::assertSame('', $details['message']);
    }

    public function testNoDetailsAddNothingToTheNotice(): void
    {
        $results = $this->runRunner();

        foreach (['nothing stored', 'not an array'] as $case) {
            self::assertNull($results[$case]['details'], $case);
            self::assertSame('', $results[$case]['html'], $case);
        }
    }

    /**
     * @return array<string, array{details: array<string, mixed>|null, html: string}>
     */
    private function runRunner(): array
    {
        $output = [];
        $exitCode = 0;
        exec(
            sprintf(
                '%s -d display_errors=stderr %s',
                escapeshellarg(PHP_BINARY),
                escapeshellarg(__DIR__ . '/../fixtures/sandbox-crash-details-runner.php'),
            ),
            $output,
            $exitCode,
        );
        self::assertSame(0, $exitCode);

        /** @var array<string, array{details: array<string, mixed>|null, html: string}> */
        return json_decode(implode("\n", $output), associative: true, flags: JSON_THROW_ON_ERROR);
    }
}
