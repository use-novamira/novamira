<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

use function Novamira\Troubleshoot\Checks\check_own_abilities;

use const Novamira\Troubleshoot\Checks\REQUIRED_ABILITIES;

/**
 * AI Abilities can be turned on and the MCP endpoints registered while Novamira's own abilities are
 * missing from the registry: the client connects and finds no Novamira tools. The report has to say so.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TroubleshootOwnAbilitiesTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/fixtures/client-store-stubs.php';
        require_once __DIR__ . '/fixtures/own-abilities-stubs.php';
        require_once __DIR__ . '/../../includes/troubleshoot/checks.php';
        $GLOBALS['nm_test_registered_abilities'] = REQUIRED_ABILITIES;
        $GLOBALS['nm_test_read_mode'] = false;
    }

    public function testPassesWhenEveryRequiredAbilityIsRegistered(): void
    {
        self::assertSame('ok', check_own_abilities()['status']);
    }

    public function testFailsAndNamesTheAbilitiesThatAreMissing(): void
    {
        $GLOBALS['nm_test_registered_abilities'] = ['novamira-mcp-adapter/discover-abilities'];

        $result = check_own_abilities();

        self::assertSame('fail', $result['status']);
        self::assertStringContainsString('novamira/agent-context', $result['message']);
        self::assertStringNotContainsString('novamira-mcp-adapter/discover-abilities', $result['message']);
        self::assertStringNotContainsString('Read Mode', $result['remedy']);
    }

    public function testTheRemedyPointsAtReadModeWhenItIsOn(): void
    {
        $GLOBALS['nm_test_registered_abilities'] = [];
        $GLOBALS['nm_test_read_mode'] = true;

        self::assertStringContainsString('Read Mode', check_own_abilities()['remedy']);
    }
}
