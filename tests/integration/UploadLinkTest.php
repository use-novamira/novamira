<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * An upload link is created for a user, and it is good for as long as that user can manage Novamira.
 */
final class UploadLinkTest extends TestCase
{
    public function testALinkIsCreatedForTheUserWhoAskedForIt(): void
    {
        $result = self::runRunner();

        self::assertArrayNotHasKey('error', $result['created']);
        self::assertSame(7, $result['created_payload']['user_id']);
        self::assertSame('', $result['created_token_accepted']);
    }

    public function testALinkIsGoodWhileItsUserCanManageNovamira(): void
    {
        $result = self::runRunner();

        self::assertSame('', $result['administrator']);
        self::assertSame('invalid_upload_token', $result['no_longer_administrator']);
        self::assertSame('', $result['administrator_again']);
        self::assertSame('invalid_upload_token', $result['deleted']);
        self::assertSame('invalid_upload_token', $result['never_administrator']);
        self::assertSame('', $result['network_super_admin']);
        self::assertSame('invalid_upload_token', $result['network_not_super_admin']);
    }

    public function testALinkThatNamesNoUserIsRefused(): void
    {
        $result = self::runRunner();

        self::assertSame('invalid_upload_token', $result['no_user']);
        self::assertSame('invalid_upload_token', $result['user_zero']);
        self::assertSame('invalid_upload_token', $result['user_as_text']);
    }

    public function testAnExpiredLinkIsStillToldApart(): void
    {
        self::assertSame('upload_token_expired', self::runRunner()['expired']);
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
            escapeshellarg($root . '/tests/fixtures/upload-link-runner.php'),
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
