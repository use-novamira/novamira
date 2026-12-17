<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Configuration opens once after Novamira is activated alone with its Activate link on a new installation, for someone
 * who manages Novamira, and never on a site that already uses it.
 */
final class ActivationRedirectTest extends TestCase
{
    private const CONFIGURATION = 'https://example.test/wp-admin/admin.php?page=novamira-connect';
    private const PLUGINS_SCREEN = 'https://example.test/wp-admin/plugins.php?activate=true&plugin_status=all&paged=1&s=';
    private const OPTION = 'novamira_configuration_opened';

    public function testNewInstallationOpensConfigurationOnce(): void
    {
        $r = self::runWorld([]);
        self::assertSame(self::CONFIGURATION, $r['location']);
        self::assertSame('1', $r['options'][self::OPTION]);
        self::assertFalse($r['option_autoload'][self::OPTION]);
    }

    public function testActivatingAgainDoesNotOpenItAgain(): void
    {
        $r = self::runWorld(['options' => [self::OPTION => '1']]);
        self::assertSame(self::PLUGINS_SCREEN, $r['location']);
        self::assertSame([], $r['hooks']);
    }

    /** @param array<string, mixed> $world */
    #[DataProvider('sitesInUse')]
    public function testSiteAlreadyInUseIsLeftWhereItIs(array $world): void
    {
        $r = self::runWorld($world);
        self::assertSame(self::PLUGINS_SCREEN, $r['location']);
        self::assertArrayNotHasKey(self::OPTION, $r['options']);
        self::assertSame([], $r['hooks']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function sitesInUse(): iterable
    {
        yield 'AI Abilities on' => [['options' => ['novamira_ai_abilities_enabled' => '1']]];
        yield 'AI Abilities on, saved as a boolean' => [['options' => ['novamira_ai_abilities_enabled' => true]]];
        yield 'an AI made a request' => [['options' => ['novamira_mcp_last_request' => ['password' => 1_797_000_000]]]];
        yield 'an application password was used' => [['passwords' => [['name' => 'x', 'last_used' => 1_797_000_000]]]];
    }

    /** @param array<string, mixed> $world */
    #[DataProvider('sitesNotInUse')]
    public function testSiteWithoutTraceOfUseCountsAsNew(array $world): void
    {
        $r = self::runWorld($world);
        self::assertSame(self::CONFIGURATION, $r['location']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function sitesNotInUse(): iterable
    {
        yield 'AI Abilities turned off' => [['options' => ['novamira_ai_abilities_enabled' => '0']]];
        yield 'no request recorded' => [['options' => ['novamira_mcp_last_request' => []]]];
        yield 'request record damaged' => [['options' => ['novamira_mcp_last_request' => 'x']]];
        yield 'a password never used' => [['passwords' => [['name' => 'x', 'last_used' => null]]]];
        yield 'a password with last use at zero' => [['passwords' => [['name' => 'x', 'last_used' => 0]]]];
    }

    public function testTheActivateButtonShownAfterInstallingCountsToo(): void
    {
        $r = self::runWorld([
            'get' => ['action' => 'activate', 'plugin' => 'novamira/novamira.php', '_wpnonce' => 'abc'],
        ]);
        self::assertSame(self::CONFIGURATION, $r['location']);
        self::assertSame('1', $r['options'][self::OPTION]);
    }

    /** @param array<string, mixed> $world */
    #[DataProvider('otherActivations')]
    public function testOnlyTheActivateLinkOfNovamiraCounts(array $world): void
    {
        $r = self::runWorld($world);
        self::assertSame(self::PLUGINS_SCREEN, $r['location']);
        self::assertSame([], $r['options'], 'A redirect that did not happen is not recorded.');
        self::assertSame([], $r['hooks'], 'Nothing is left listening.');
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function otherActivations(): iterable
    {
        yield 'network-wide' => [['network_wide' => true]];
        yield 'several plugins at once' => [['get' => ['action' => 'activate-selected']]];
        yield 'the check WordPress runs after an activation error' => [[
            'get' => ['action' => 'error_scrape', 'plugin' => 'novamira/novamira.php'],
        ]];
        yield 'an activation in the background' => [['pagenow' => 'admin-ajax.php', 'get' => []]];
        yield 'another admin screen' => [['pagenow' => 'admin.php']];
        yield 'WP-CLI or code, with no screen' => [['pagenow' => null, 'get' => []]];
        yield 'the Activate link of another plugin' => [['get' => ['action' => 'activate', 'plugin' => 'other/other.php']]];
        yield 'someone who cannot manage Novamira' => [['can_manage' => false]];
        yield 'someone who cannot see Novamira' => [['ui_visible' => false]];
    }

    #[DataProvider('otherEndings')]
    public function testAnActivationThatEndsElsewhereIsLeftAlone(mixed $ending): void
    {
        $r = self::runWorld(['core_redirect' => $ending]);
        self::assertSame($ending, $r['location']);
        self::assertSame([], $r['options'], 'Configuration did not open, so the site still counts as new.');
    }

    /** @return iterable<string, array{mixed}> */
    public static function otherEndings(): iterable
    {
        $admin = 'https://example.test/wp-admin/';
        yield 'an activation error' => [$admin . 'plugins.php?error=true&charsout=12&plugin=novamira%2Fnovamira.php'];
        yield 'an importer' => [$admin . 'import.php?import=wordpress'];
        yield 'a deactivation' => [$admin . 'plugins.php?deactivate=true&plugin_status=all&paged=1&s='];
        yield 'another page that names the screen' => [$admin . 'admin.php?page=x&next=plugins.php%3Factivate%3Dtrue'];
        yield 'a redirect another filter cancelled' => [false];
    }

    public function testNothingRunsOnOrdinaryRequests(): void
    {
        $r = self::runWorld(['activate' => false]);
        self::assertSame([], $r['hooks_at_load']);
        self::assertSame([], $r['hooks']);
        self::assertSame(self::PLUGINS_SCREEN, $r['location']);
    }

    public function testTheRedirectIsChangedOnlyInTheRequestThatActivates(): void
    {
        $r = self::runWorld([]);
        self::assertSame([], $r['hooks_at_load']);
        self::assertSame([['wp_redirect', 'Novamira\\ActivationRedirect\\to_configuration', 10]], $r['hooks']);
    }

    public function testThePluginListensToItsOwnActivation(): void
    {
        $main = (string) file_get_contents(dirname(__DIR__, levels: 2) . '/novamira.php');
        self::assertStringContainsString("require_once __DIR__ . '/includes/activation-redirect.php';", $main);
        self::assertStringContainsString(
            "register_activation_hook(__FILE__, callback: 'Novamira\\\\ActivationRedirect\\\\on_activation');",
            $main,
        );
    }

    /**
     * @param array<string, mixed> $world
     * @return array<array-key, mixed>
     */
    private static function runWorld(array $world): array
    {
        $root = dirname(__DIR__, levels: 2);
        $command = [
            PHP_BINARY,
            $root . '/tests/fixtures/activation-redirect-runner.php',
            $root,
            (string) json_encode($world),
        ];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit_code = proc_close($process);

        self::assertSame(0, $exit_code, "stdout:\n{$stdout}\nstderr:\n{$stderr}");
        self::assertSame('', $stderr, $stderr);

        $decoded = json_decode($stdout, associative: true);
        self::assertIsArray($decoded, $stdout);

        return $decoded;
    }
}
