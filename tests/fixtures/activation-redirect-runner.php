<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/**
 * Child-process runner for ActivationRedirectTest:
 * php activation-redirect-runner.php <plugin root> <world json>
 *
 * The world describes the site and the request that activates Novamira; every key is optional. With `activate` the
 * activation runs, then the redirect WordPress would send (`core_redirect`) goes through the filters the activation
 * added. The result is printed as JSON: where the redirect ends, the options and the hooks.
 */

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php activation-redirect-runner.php <plugin-root> <world-json>\n");
    exit(2);
}

$world = json_decode($argv[2], associative: true);
if (!is_array($world)) {
    fwrite(STDERR, "World is not valid JSON.\n");
    exit(2);
}
$GLOBALS['ar_world'] = $world + [
    'options' => [],
    'passwords' => [],
    'can_manage' => true,
    'ui_visible' => true,
    'activate' => true,
    'pagenow' => 'plugins.php',
    'get' => ['action' => 'activate', 'plugin' => 'novamira/novamira.php'],
    'network_wide' => false,
    'core_redirect' => 'https://example.test/wp-admin/plugins.php?activate=true&plugin_status=all&paged=1&s=',
];
$GLOBALS['ar_options'] = $GLOBALS['ar_world']['options'];
$GLOBALS['ar_option_autoload'] = [];
$GLOBALS['ar_hooks'] = [];
$GLOBALS['ar_filters'] = [];
$GLOBALS['pagenow'] = $GLOBALS['ar_world']['pagenow'];
$_GET = $GLOBALS['ar_world']['get'];

define('ABSPATH', '/');

function add_action(string $hook_name, mixed $callback, int $priority = 10, int $accepted_args = 1): bool
{
    $GLOBALS['ar_hooks'][] = [$hook_name, is_string($callback) ? $callback : 'closure', $priority];
    return true;
}

function add_filter(string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1): bool
{
    $GLOBALS['ar_filters'][$hook_name][] = $callback;
    return add_action($hook_name, $callback, $priority, $accepted_args);
}

function get_option(string $option, mixed $default_value = false): mixed
{
    return array_key_exists($option, $GLOBALS['ar_options']) ? $GLOBALS['ar_options'][$option] : $default_value;
}

/** Like the real one, it leaves an option that exists as it is. */
function add_option(string $option, mixed $value = '', string $deprecated = '', bool|null $autoload = null): bool
{
    if (array_key_exists($option, $GLOBALS['ar_options'])) {
        return false;
    }
    $GLOBALS['ar_options'][$option] = $value;
    $GLOBALS['ar_option_autoload'][$option] = $autoload;
    return true;
}

function admin_url(string $path = ''): string
{
    return 'https://example.test/wp-admin/' . $path;
}

/** The folder of the plugin and its main file, whatever the folder is called on disk. */
function plugin_basename(string $file): string
{
    return 'novamira/' . basename($file);
}

function novamira_current_user_can_manage(): bool
{
    return $GLOBALS['ar_world']['can_manage'] === true;
}

function novamira_admin_ui_visible(): bool
{
    return $GLOBALS['ar_world']['ui_visible'] === true;
}

/** @return array<int, array<string, mixed>> */
function novamira_get_mcp_passwords(): array
{
    return $GLOBALS['ar_world']['passwords'];
}

require $argv[1] . '/includes/activation-redirect.php';
$hooks_at_load = $GLOBALS['ar_hooks'];

if ($GLOBALS['ar_world']['activate'] === true) {
    \Novamira\ActivationRedirect\on_activation($GLOBALS['ar_world']['network_wide']);
}

/** @var mixed $location */
$location = $GLOBALS['ar_world']['core_redirect'];
foreach ($GLOBALS['ar_filters']['wp_redirect'] ?? [] as $filter) {
    /** @var mixed $location */
    $location = $filter($location);
}

echo json_encode([
    'location' => $location,
    'options' => $GLOBALS['ar_options'],
    'option_autoload' => $GLOBALS['ar_option_autoload'],
    'hooks_at_load' => $hooks_at_load,
    'hooks' => $GLOBALS['ar_hooks'],
]);
