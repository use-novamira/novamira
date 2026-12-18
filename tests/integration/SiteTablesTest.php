<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * When a site of a network is deleted, Novamira's tables of that site go with the ones WordPress drops.
 */
final class SiteTablesTest extends TestCase
{
    private const OURS = [
        'wp_2_novamira_journal',
        'wp_2_novamira_bak_0123456789ab',
        'wp_2_novamira_chat_sessions',
        'wp_2_novamira_oauth_clients',
    ];

    public function testNovamirasTablesOfTheDeletedSiteAreAddedAndNoOthers(): void
    {
        $result = self::runRunner();

        self::assertSame(2, $result['accepted_args']);
        // Not the main site's, not site 20's, not a table whose name only starts alike.
        self::assertSame(['wp_2_posts', ...self::OURS], $result['site_2']);
        self::assertSame(['wp_2_posts', ...self::OURS], $result['site_2_as_text']);
    }

    public function testATableAlreadyListedIsNotAddedTwice(): void
    {
        self::assertSame(
            ['wp_2_posts', 'wp_2_novamira_journal', ...array_slice(self::OURS, offset: 1)],
            self::runRunner()['already_listed'],
        );
    }

    public function testTheListIsLeftAsItIsWhereThereIsNothingToAdd(): void
    {
        $result = self::runRunner();

        self::assertSame(['wp_3_posts'], $result['site_3']);
        self::assertSame('wp_2_posts', $result['not_a_list']);
        self::assertSame(['wp_2_posts'], $result['no_site']);
    }

    /** @return array<string, mixed> */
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
            escapeshellarg($root . '/tests/fixtures/site-tables-runner.php'),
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
