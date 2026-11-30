<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A multilingual plugin that puts languages in directories adds the directory of the request's language to
 * home_url() and rest_url(). The issuer and the resource of the site must stay the same in every language.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class LanguageDirectoryTest extends TestCase
{
    protected function setUp(): void
    {
        if (!defined('ABSPATH')) {
            define('ABSPATH', '/');
        }
        require_once __DIR__ . '/fixtures/early-rewrite-stubs.php';
        require_once __DIR__ . '/../../includes/oauth/bootstrap.php';
        $GLOBALS['novamira_test_realistic_rest_url'] = true;
        $GLOBALS['novamira_test_permalink_structure'] = '/%postname%/';
        $GLOBALS['novamira_test_options']['permalink_structure'] = '/%postname%/';
        $GLOBALS['wp_rewrite'] = new \WP_Rewrite();
    }

    private function site(string $stored_home, string $home_of_request): void
    {
        $GLOBALS['novamira_test_options']['home'] = $stored_home;
        $GLOBALS['novamira_test_home'] = $home_of_request;
    }

    public function testTheIssuerAndTheResourceAreTheSameInEveryLanguage(): void
    {
        foreach (['https://example.test/uk/', 'https://example.test/ru/', 'https://example.test'] as $home) {
            $this->site('https://example.test', $home);

            self::assertSame('https://example.test', \Novamira\OAuth\issuer());
            self::assertSame(
                'https://example.test/wp-json/mcp/novamira-oauth',
                \Novamira\OAuth\resource_identifier(),
            );
        }
    }

    public function testASiteInASubdirectoryKeepsItsPath(): void
    {
        $this->site('https://example.com/subsite', 'https://example.com/subsite');
        self::assertSame('https://example.com/subsite', \Novamira\OAuth\issuer());
        self::assertSame(
            'https://example.com/subsite/wp-json/mcp/novamira-oauth',
            \Novamira\OAuth\resource_identifier(),
        );

        $this->site('https://example.com/subsite', 'https://example.com/subsite/uk/');
        self::assertSame('https://example.com/subsite', \Novamira\OAuth\issuer());
        self::assertSame(
            'https://example.com/subsite/wp-json/mcp/novamira-oauth',
            \Novamira\OAuth\resource_identifier(),
        );
    }

    public function testOnlyUrlsUnderTheHomeOfTheRequestChange(): void
    {
        $this->site('https://example.test', 'https://example.test/uk/');

        self::assertSame(
            'https://example.test/?novamira_oauth=authorize',
            \Novamira\OAuth\without_language_directory('https://example.test/uk/?novamira_oauth=authorize'),
        );
        self::assertSame(
            'https://example.test/ukraine/page',
            \Novamira\OAuth\without_language_directory('https://example.test/ukraine/page'),
        );
        self::assertSame(
            'https://other.test/uk/page',
            \Novamira\OAuth\without_language_directory('https://other.test/uk/page'),
        );
    }

    public function testWithoutAStoredHomeAddressNothingChanges(): void
    {
        $GLOBALS['novamira_test_home'] = 'https://example.test/uk';
        unset($GLOBALS['novamira_test_options']['home']);

        self::assertSame('https://example.test/uk', \Novamira\OAuth\issuer());
    }

    public function testTheResourceIsStillRecognizedUnderTheLanguageOfTheRequest(): void
    {
        $this->site('https://example.test', 'https://example.test/uk/');

        self::assertTrue(\Novamira\OAuth\names_this_resource('https://example.test/wp-json/mcp/novamira-oauth'));
        self::assertTrue(\Novamira\OAuth\names_this_resource('https://example.test/uk/wp-json/mcp/novamira-oauth'));
        self::assertFalse(\Novamira\OAuth\names_this_resource('https://example.test/ru/wp-json/mcp/novamira-oauth'));
        self::assertFalse(\Novamira\OAuth\names_this_resource('https://other.test/wp-json/mcp/novamira-oauth'));

        self::assertTrue(\Novamira\OAuth\resource_request_names_this_site(''));
        self::assertTrue(\Novamira\OAuth\resource_request_names_this_site(
            'https://example.test/wp-json/mcp/novamira-oauth/',
        ));
        self::assertTrue(\Novamira\OAuth\resource_request_names_this_site(
            'https://example.test/uk/wp-json/mcp/novamira-oauth',
        ));
        self::assertFalse(\Novamira\OAuth\resource_request_names_this_site(
            'https://example.test/other/wp-json/mcp/novamira-oauth',
        ));
    }
}
