<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/**
 * Sandbox Loader
 * Loads AI-written PHP plugins from the sandbox directory. Includes automatic crash recovery in dev mode.
 */

if (!defined('ABSPATH')) {
    exit();
}

/** Where the details of the last sandbox crash are kept. */
const NOVAMIRA_SANDBOX_CRASH_OPTION = 'novamira_sandbox_crash';

const NOVAMIRA_SANDBOX_CRASH_MARKER_TEXT = 'Novamira sandbox safe mode. The error details are in the novamira_sandbox_crash option.';

/**
 * Writes the .crashed marker, which keeps sandbox files in safe mode from the next request onward.
 *
 * @param string               $crashed_file Path to the .crashed marker file.
 * @param string               $sandbox_file The sandbox file that failed.
 * @param array<string, mixed> $error        Error details (type, message, file, line).
 */
function novamira_sandbox_write_crash_marker(string $crashed_file, string $sandbox_file, array $error): void
{
    // The marker first: it is what keeps the site up. Its name is known and web servers that ignore .htaccess and
    // web.config may serve it, so it says nothing about the error; the details, which name paths on the server, go in
    // an option, when the database can still be reached. Nothing here runs on a request that does not crash.
    file_put_contents($crashed_file, NOVAMIRA_SANDBOX_CRASH_MARKER_TEXT, LOCK_EX);
    if (!function_exists('update_site_option')) {
        return;
    }
    $error['sandbox_file'] = $sandbox_file;
    // After running out of memory, PHP keeps the same limit for shutdown: raise it, as WordPress does for admin work.
    if (function_exists('wp_raise_memory_limit')) {
        wp_raise_memory_limit('admin');
    }
    try {
        // A network option: on a multisite network the sandbox folder, and so its safe mode, is shared by every site.
        update_site_option(NOVAMIRA_SANDBOX_CRASH_OPTION, $error);

        // @mago-expect lint:no-empty-catch-clause -- The site stays up without the details: the marker is written.
    } catch (\Throwable) {
    }
}

/**
 * Loads one sandbox file, keeping what it prints and how it fails to itself.
 *
 * Locals here are prefixed because the required file shares this scope and its own top-level
 * variables would otherwise be free to overwrite the buffer bookkeeping below.
 *
 * @param string $crashed_file Path to the .crashed marker file.
 * @param string $file         The sandbox file to load.
 */
function novamira_sandbox_load_file(string $crashed_file, string $file): void
{
    // Sandbox files exist to register hooks and functions, not to print while being required.
    // Nothing used to contain what they printed anyway, so one leftover `echo` landed in whatever
    // response happened to be building — and these files load on every request, so that meant
    // front-end pages, admin screens, and the REST/MCP JSON that AI clients parse from byte zero
    // alike. Give each file its own buffer and throw away what it prints.
    $novamira_ob_level = ob_get_level();
    ob_start();

    try {
        require_once $file;
    } catch (\Throwable $novamira_error) {
        // Keep one broken file from ending the request: arm safe mode for the next request, then
        // carry on with the remaining sandbox files and the rest of WordPress's bootstrap. A failure
        // `require_once` cannot survive is not catchable here and still reaches the shutdown handler.
        novamira_sandbox_write_crash_marker($crashed_file, $file, [
            'type' => E_ERROR,
            'message' => $novamira_error->getMessage(),
            'file' => $novamira_error->getFile(),
            'line' => $novamira_error->getLine(),
        ]);
    }

    // Unwind only the levels this call opened. A sandbox file may leave a buffer of its own open, or
    // close one it never opened, and a bare ob_end_clean() would then delete a buffer belonging to
    // WordPress or the host — discarding the very response this is meant to keep clean. A file that
    // serves its own response and calls exit() never arrives here at all: PHP flushes its buffered
    // output at shutdown, so that pattern still works.
    $novamira_printed = '';
    while (ob_get_level() > $novamira_ob_level) {
        $novamira_printed = (string) ob_get_clean() . $novamira_printed;
    }

    if ($novamira_printed !== '' && defined('WP_DEBUG') && constant('WP_DEBUG') === true) {
        error_log(sprintf('Novamira Sandbox: discarded output printed while loading %s: %s', $file, $novamira_printed));
    }
}

/**
 * Whether a path PHP reports is inside the sandbox folder. PHP names a loaded file by its resolved path, so a folder
 * reached through a symbolic link is compared in both forms.
 */
function novamira_sandbox_contains(string $sandbox_dir, string $file): bool
{
    $file = str_replace('\\', replace: '/', subject: $file);
    $resolved = realpath($sandbox_dir);
    foreach ([$sandbox_dir, $resolved === false ? '' : $resolved] as $dir) {
        $dir = rtrim(str_replace('\\', replace: '/', subject: $dir), characters: '/');
        if ($dir !== '' && str_starts_with($file, $dir . '/')) {
            return true;
        }
    }

    return false;
}

/**
 * Shutdown handler that creates a .crashed marker when a sandbox file brings PHP down.
 *
 * While a file is loading, any end of the request counts, wherever the error is reported: only a failure that
 * `require_once` cannot survive reaches this — out of memory, a parse error, a timeout, an exit. A thrown Throwable
 * does not: the load loop below catches it and the request continues.
 *
 * Once the files are loaded, their code still runs in the hooks they registered. A fatal error there counts while
 * WordPress is still starting, up to `wp_loaded`, when PHP reports it in a file of the sandbox folder: those hooks run
 * on every request, so the whole site is down, the MCP endpoint included. A later one breaks the pages that reach it
 * and leaves the sandbox as it is, and so does one reported in another plugin, the theme or WordPress.
 *
 * @param string      $crashed_file        Path to the .crashed marker file.
 * @param string|null $current_sandbox_file The sandbox file currently being loaded, or null if loading is complete.
 * @param string      $sandbox_dir          The sandbox folder.
 */
function novamira_sandbox_crash_handler(string $crashed_file, ?string $current_sandbox_file, string $sandbox_dir): void
{
    $error = error_get_last();
    $fatal = $error !== null && ($error['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR)) !== 0;

    if ($current_sandbox_file === null) {
        $starting = did_action('wp_loaded') === 0 || doing_action('wp_loaded');
        if ($fatal && $starting && novamira_sandbox_contains($sandbox_dir, $error['file'])) {
            novamira_sandbox_write_crash_marker($crashed_file, $error['file'], $error);
        }
        return;
    }

    if (!$fatal) {
        $error = [
            'type' => 0,
            'message' => 'Sandbox file terminated PHP during loading.',
            'file' => $current_sandbox_file,
            'line' => 0,
        ];
    }

    novamira_sandbox_write_crash_marker($crashed_file, $current_sandbox_file, $error);
}

(static function () {
    $sandbox_dir = NOVAMIRA_SANDBOX_DIR;

    // Ensure sandbox directory exists.
    if (!is_dir($sandbox_dir)) {
        return;
    }

    // WordPress includes a plugin once in a sandboxed probe before activation. Loading generated
    // extensions there lets one stale exit(), redirect, or request-method guard block Novamira itself.
    if (defined('WP_SANDBOX_SCRAPING') && constant('WP_SANDBOX_SCRAPING') === true) {
        return;
    }

    $loading_file = $sandbox_dir . '.loading';
    $crashed_file = $sandbox_dir . '.crashed';

    // Clean up legacy .loading marker if present.
    if (file_exists($loading_file)) {
        unlink($loading_file);
    }

    // Crash recovery: .crashed exists → stay in safe mode.
    $is_safe_mode = file_exists($crashed_file);

    // Dashboard warnings.
    add_action('admin_notices', static function () use ($crashed_file) {
        if (!novamira_current_user_can_manage() || !novamira_admin_ui_visible()) {
            return;
        }
        if (file_exists($crashed_file)) {
            wp_admin_notice(
                sprintf(
                    '<p><strong>%s</strong></p>%s%s',
                    esc_html__('Novamira Sandbox: safe mode is active.', domain: 'novamira'),
                    novamira_sandbox_safe_mode_notice_html(),
                    novamira_sandbox_safe_mode_notice_link_html(),
                ),
                [
                    'type' => 'error',
                    'dismissible' => false,
                    'paragraph_wrap' => false,
                ],
            );
        }
    });

    // Safe mode: skip loading all sandbox files.
    if ($is_safe_mode) {
        return;
    }

    // Normal load with shutdown-based crash detection.
    $files = glob($sandbox_dir . '*.php');
    if (!$files) {
        return;
    }
    $files = array_values(array_filter(
        $files,
        static fn(string $file): bool => !novamira_sandbox_file_is_disabled($file),
    ));
    if ($files === []) {
        return;
    }

    // Tracks which sandbox file is currently being loaded. The shutdown handler uses this to
    // detect crashes even when the fatal error is thrown from a core or third-party file in the
    // call chain (e.g. sandbox file → get_header() → wp_head() → fatal in wp-includes/).
    // Set to null after the loop completes: from then on the handler looks at where the error is reported.
    $current_sandbox_file = null;

    register_shutdown_function(static function () use ($crashed_file, &$current_sandbox_file, $sandbox_dir) {
        novamira_sandbox_crash_handler($crashed_file, $current_sandbox_file, $sandbox_dir);
    });

    foreach ($files as $file) {
        $current_sandbox_file = $file;
        novamira_sandbox_load_file($crashed_file, $file);
    }
    $current_sandbox_file = null;
})();
