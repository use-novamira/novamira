<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

if ($argc !== 3) {
    exit(2);
}

define('ABSPATH', __DIR__ . '/');
define('NOVAMIRA_SANDBOX_DIR', rtrim($argv[1], '/') . '/');

if ($argv[2] === 'activation') {
    define('WP_SANDBOX_SCRAPING', true);
}

/** Keeps the callbacks, so a request can run the ones sandbox files registered. */
function add_action(string $hook_name, callable $callback): bool
{
    $GLOBALS['runner_hooks'][$hook_name][] = $callback;
    return true;
}

function did_action(string $hook_name): int
{
    return $GLOBALS['runner_done'][$hook_name] ?? 0;
}

function doing_action(string $hook_name): bool
{
    return ($GLOBALS['runner_doing'] ?? '') === $hook_name;
}

/** Runs a hook as WordPress does: counted as done from the moment it starts. */
function runner_do_action(string $hook_name): void
{
    $GLOBALS['runner_done'][$hook_name] = ($GLOBALS['runner_done'][$hook_name] ?? 0) + 1;
    $GLOBALS['runner_doing'] = $hook_name;
    foreach ($GLOBALS['runner_hooks'][$hook_name] ?? [] as $callback) {
        $callback();
    }
    $GLOBALS['runner_doing'] = '';
}

function wp_json_encode(mixed $value): string|false
{
    return json_encode($value);
}

/** Options are kept in the sandbox folder, where the test reads them. */
function update_site_option(string $name, mixed $value): bool
{
    return file_put_contents(NOVAMIRA_SANDBOX_DIR . 'option-' . $name . '.json', json_encode($value)) !== false;
}

function wp_mkdir_p(string $path): bool
{
    return is_dir($path) || mkdir($path, permissions: 0755, recursive: true);
}

require dirname(__DIR__, 2) . '/includes/helpers.php';

if ($argv[2] === 'prepare') {
    novamira_prepare_sandbox_directory();
    echo 'runner-complete';
    exit();
}

// Stands in for a response that is already being buffered while sandbox files load: WordPress and
// several hosts keep an output buffer open across the request. The loader must leave that buffer,
// and only that buffer, exactly as it found it.
if ($argv[2] === 'safe-mode-query') {
    $_GET['novamira_safe_mode'] = '1';
}

$buffered = $argv[2] === 'buffered-request';
if ($buffered) {
    ob_start();
    echo 'response-body';
}

require dirname(__DIR__, 2) . '/includes/sandbox-loader.php';

if ($buffered) {
    $level = ob_get_level();
    $body = $level > 0 ? (string) ob_get_clean() : '<<outer-buffer-destroyed>>';
    echo $body . '|ob-level:' . $level . '|';
}

// The rest of the request, after the sandbox files are loaded: WordPress finishes starting, then builds the page.
if ($argv[2] === 'request-with-hooks') {
    runner_do_action('init');
    runner_do_action('wp_loaded');
    runner_do_action('wp_footer');
}
if ($argv[2] === 'fatal-elsewhere') {
    runner_function_that_does_not_exist();
}

echo 'runner-complete';
