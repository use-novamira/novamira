<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/**
 * Shared helper functions for Novamira.
 */

if (!defined('ABSPATH')) {
    exit();
}

require_once __DIR__ . '/php-version-notice.php';

/**
 * Quote a value for display in a POSIX shell command.
 *
 * @internal Display only; never use to build a command that is executed. See novamira_build_wp_cli_shell_command().
 */
function novamira_shell_quote(string $value): string
{
    return "'" . str_replace(search: "'", replace: "'\\''", subject: $value) . "'";
}

/**
 * Resolve a filesystem path, ensuring it stays within the allowed base directory.
 *
 * @param string $path       The path to resolve. Relative paths are prepended with ABSPATH.
 * @param bool   $must_exist Whether the path must already exist.
 * @return string|WP_Error   The resolved absolute path, or WP_Error on failure.
 */
function novamira_resolve_path($path, $must_exist = false)
{
    // Prepend ABSPATH to relative paths.
    if (!novamira_path_is_absolute($path)) {
        $path = ABSPATH . $path;
    }

    /**
     * Filter the base directory for filesystem operations.
     * Return false to disable the base directory restriction entirely.
     *
     * @param string $base_dir The base directory. Defaults to ABSPATH.
     */
    /** @var string|false $base_dir */
    $base_dir = apply_filters('novamira_filesystem_base_dir', ABSPATH);

    // Resolve path that may not exist yet via parent directory.
    $resolved = novamira_resolve_candidate_path($path);

    // For paths that must exist, override with realpath.
    if ($must_exist) {
        $resolved = realpath($path);
        if ($resolved === false) {
            return new WP_Error('path_not_found', sprintf(__('Path does not exist: %s', domain: 'novamira'), $path));
        }
    }

    // Enforce base directory restriction.
    if ($base_dir !== false) {
        $real_base = realpath($base_dir);
        if ($real_base === false) {
            $real_base = rtrim($base_dir, characters: '/\\');
        }

        if (!novamira_path_is_within_directory($resolved, $real_base)) {
            return new WP_Error(
                'path_outside_base',
                sprintf(
                    __('Path "%s" is outside the allowed base directory "%s".', domain: 'novamira'),
                    $resolved,
                    $real_base,
                ),
                ['status' => 403],
            );
        }
    }

    return $resolved;
}

/**
 * Check whether a path is absolute on POSIX or Windows.
 *
 * Recognises a leading slash or backslash (which covers UNC paths) and Windows drive paths with either separator
 * (C:\ or C:/). WordPress core's path_is_absolute() only recognises C:\.
 */
function novamira_path_is_absolute(string $path): bool
{
    return (
        str_starts_with($path, '/')
        || str_starts_with($path, '\\')
        || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1
    );
}

/**
 * Resolve an absolute candidate path while preserving a non-existing final path.
 */
function novamira_resolve_candidate_path(string $path): string
{
    $resolved_parent = realpath(dirname($path));
    if ($resolved_parent !== false) {
        return novamira_normalize_absolute_path($resolved_parent . DIRECTORY_SEPARATOR . basename($path));
    }

    return novamira_normalize_missing_path($path);
}

/**
 * Normalize a path with missing parents from the nearest existing ancestor.
 */
function novamira_normalize_missing_path(string $path): string
{
    /** @var list<string> $tail */
    $tail = [basename($path)];
    $cursor = dirname($path);
    $found_existing_ancestor = false;

    while ($cursor !== '' && $cursor !== '.' && $cursor !== dirname($cursor)) {
        $real_cursor = realpath($cursor);
        if ($real_cursor !== false) {
            $tail[] = $real_cursor;
            $found_existing_ancestor = true;
            break;
        }

        $tail[] = basename($cursor);
        $cursor = dirname($cursor);
    }

    if (!$found_existing_ancestor) {
        $real_cursor = realpath($cursor);
        if ($real_cursor !== false) {
            $tail[] = $real_cursor;
        }
        if ($real_cursor === false && str_starts_with($path, DIRECTORY_SEPARATOR)) {
            $tail[] = DIRECTORY_SEPARATOR;
        }
    }

    return novamira_normalize_absolute_path(implode(DIRECTORY_SEPARATOR, array_reverse($tail)));
}

/**
 * Collapse "." and ".." path segments without requiring the path to exist.
 */
function novamira_normalize_absolute_path(string $path): string
{
    $path = str_replace(search: ['\\', '/'], replace: DIRECTORY_SEPARATOR, subject: $path);

    // Keep the root apart so ".." cannot climb above it.
    $root = novamira_path_root($path);
    $path = substr($path, offset: strlen($root));

    /** @var list<string> $parts */
    $parts = [];

    foreach (explode(DIRECTORY_SEPARATOR, $path) as $segment) {
        if ($segment === '' || $segment === '.') {
            continue;
        }

        if ($segment === '..') {
            array_pop($parts);
            continue;
        }

        $parts[] = $segment;
    }

    $normalized = $root . implode(DIRECTORY_SEPARATOR, $parts);

    return $normalized === '' ? '.' : $normalized;
}

/**
 * Get the root of a path with DIRECTORY_SEPARATOR separators: "/", a UNC "\\" on Windows, or a drive such as "C:\".
 */
function novamira_path_root(string $path): string
{
    if (DIRECTORY_SEPARATOR === '\\' && str_starts_with($path, '\\\\')) {
        return '\\\\';
    }

    if (preg_match('#^[A-Za-z]:#', $path) === 1) {
        $drive = substr($path, offset: 0, length: 2);

        return str_starts_with(substr($path, offset: 2), DIRECTORY_SEPARATOR) ? $drive . DIRECTORY_SEPARATOR : $drive;
    }

    return str_starts_with($path, DIRECTORY_SEPARATOR) ? DIRECTORY_SEPARATOR : '';
}

/**
 * Get the sandbox directory path for AI-written PHP plugins.
 *
 * The sandbox is an operational boundary for generated PHP: it gives Novamira
 * one place to load AI-written PHP files from, disable them, and recover from
 * crashes. It is not a security isolation boundary for all filesystem writes.
 * Authenticated Novamira administrators may intentionally read, write, edit,
 * upload, and delete non-PHP files elsewhere under the configured filesystem
 * base directory.
 *
 * @param bool $ensure_exists Whether to create the directory if it doesn't exist.
 * @return string Absolute path to the sandbox directory (with trailing slash).
 */
function novamira_get_sandbox_dir($ensure_exists = false)
{
    if ($ensure_exists && !is_dir(NOVAMIRA_SANDBOX_DIR)) {
        wp_mkdir_p(NOVAMIRA_SANDBOX_DIR);
    }

    return NOVAMIRA_SANDBOX_DIR;
}

/**
 * Return the sidecar marker used to disable a sandbox PHP file without renaming its source.
 */
function novamira_sandbox_disabled_marker_path(string $path): string
{
    return dirname($path) . DIRECTORY_SEPARATOR . '.' . basename($path) . '.disabled';
}

function novamira_sandbox_file_is_disabled(string $path): bool
{
    return is_file(novamira_sandbox_disabled_marker_path($path));
}

/**
 * Whether the sandbox loader runs this file on every request: a .php file at the top of the sandbox, not disabled.
 */
function novamira_sandbox_file_runs(string $path): bool
{
    if (!str_ends_with(strtolower($path), '.php') || !defined('NOVAMIRA_SANDBOX_DIR')) {
        return false;
    }
    $sandbox = novamira_get_sandbox_dir();
    return (
        rtrim(dirname($path), characters: '/\\') === rtrim($sandbox, characters: '/\\')
        && is_file($path)
        && !novamira_sandbox_file_is_disabled($path)
    );
}

/**
 * The fields a write adds when the file runs at once, so the AI does not describe enabling it as a later step.
 *
 * @return array<string, bool|string>
 */
function novamira_sandbox_write_result(string $path): array
{
    if (!novamira_sandbox_file_runs($path)) {
        return [];
    }
    return [
        'runs_on_every_request' => true,
        'note' => 'This sandbox PHP file is enabled and loads on every request from now on: novamira/enable-file is not needed.',
    ];
}

/**
 * Create a disabled marker without replacing an existing filesystem entry.
 */
function novamira_create_sandbox_disabled_marker(string $path): bool
{
    $marker = novamira_sandbox_disabled_marker_path($path);
    if (is_file($marker)) {
        return true;
    }

    $handle = fopen(filename: $marker, mode: 'x');
    if ($handle === false) {
        return false;
    }

    return fclose($handle);
}

/**
 * Remove a disabled marker without touching the sandbox PHP source.
 */
function novamira_remove_sandbox_disabled_marker(string $path): bool
{
    $marker = novamira_sandbox_disabled_marker_path($path);
    if (!is_file($marker)) {
        return true;
    }

    return unlink($marker);
}

/**
 * Identify files maintained by Novamira rather than user-authored sandbox files.
 */
function novamira_is_sandbox_internal_file_name(string $filename): bool
{
    if (in_array($filename, ['.loading', '.crashed', '.htaccess', 'web.config', 'index.html'], strict: true)) {
        return true;
    }

    return str_starts_with($filename, '.') && str_ends_with($filename, '.php.disabled');
}

/**
 * Restrict direct web access to static assets and migrate legacy plaintext .php.disabled files to sidecar markers.
 */
function novamira_prepare_sandbox_directory(): void
{
    $sandbox_dir = novamira_get_sandbox_dir(ensure_exists: true);
    if (!is_dir($sandbox_dir)) {
        return;
    }

    $legacy_protection_files = [
        '.htaccess' => "# Novamira sandbox: generated code and operational files are private.\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n",
        'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n    <system.webServer>\n        <security>\n            <authorization>\n                <remove users=\"*\" roles=\"\" verbs=\"\" />\n                <add accessType=\"Deny\" users=\"*\" />\n            </authorization>\n        </security>\n    </system.webServer>\n</configuration>\n",
    ];
    $protection_files = [
        '.htaccess' => <<<'HTACCESS'
            # Novamira sandbox: only CSS, JavaScript and the empty directory index may be served directly.
            <FilesMatch "(?i)(^(?!index[.]html$|.*[.](?:css|js)$).+$|[.](?:php[0-9]?|phtml|phar)(?:[.]|$))">
                <IfModule mod_authz_core.c>
                    Require all denied
                </IfModule>
                <IfModule !mod_authz_core.c>
                    Order Allow,Deny
                    Deny from all
                </IfModule>
            </FilesMatch>
            HTACCESS . "\n",
        'web.config' => <<<'WEB_CONFIG'
            <?xml version="1.0" encoding="UTF-8"?>
            <configuration>
                <system.webServer>
                    <security>
                        <requestFiltering>
                            <fileExtensions allowUnlisted="false">
                                <clear />
                                <add fileExtension=".css" allowed="true" />
                                <add fileExtension=".js" allowed="true" />
                            </fileExtensions>
                        </requestFiltering>
                    </security>
                </system.webServer>
            </configuration>
            WEB_CONFIG . "\n",
        'index.html' => '',
    ];

    foreach ($protection_files as $filename => $contents) {
        $path = $sandbox_dir . $filename;
        if (is_file($path)) {
            $legacy = $legacy_protection_files[$filename] ?? null;
            if ($legacy === null || filesize($path) !== strlen($legacy) || file_get_contents($path) !== $legacy) {
                continue;
            }
        }

        file_put_contents($path, $contents, LOCK_EX);
    }

    $legacy_files = glob($sandbox_dir . '*.php.disabled');
    foreach ($legacy_files !== false ? $legacy_files : [] as $legacy_path) {
        $enabled_path = substr($legacy_path, offset: 0, length: -9);
        if (file_exists($enabled_path) || !rename($legacy_path, $enabled_path)) {
            continue;
        }

        if (!novamira_create_sandbox_disabled_marker($enabled_path)) {
            rename($enabled_path, $legacy_path);
        }
    }
}

/**
 * Validate that a resolved path is inside the sandbox directory.
 *
 * @param string $resolved The resolved absolute path to check.
 * @return true|WP_Error True if inside the sandbox, WP_Error otherwise.
 */
function novamira_validate_sandbox_path($resolved)
{
    $sandbox_dir = novamira_get_sandbox_dir();
    $real_sandbox = realpath($sandbox_dir);
    if ($real_sandbox === false) {
        return new WP_Error('sandbox_not_found', __('The sandbox directory does not exist.', domain: 'novamira'));
    }

    $real_resolved = realpath($resolved);
    if ($real_resolved === false) {
        $real_resolved = $resolved;
    }

    if (!novamira_path_is_child_of_directory($real_resolved, $real_sandbox)) {
        return new WP_Error(
            'outside_sandbox',
            sprintf(
                /* translators: %s: sandbox directory path */
                __('Only files inside the sandbox (%s) can be modified.', domain: 'novamira'),
                $sandbox_dir,
            ),
            ['status' => 403],
        );
    }

    return true;
}

/**
 * Check that a resolved PHP-execution path is inside the sandbox directory.
 *
 * This is deliberately scoped to files that Novamira may execute as PHP or
 * files that can alter PHP execution. Non-PHP filesystem access outside the
 * sandbox is expected behavior, not a sandbox bypass.
 *
 * @param string $resolved Absolute resolved path to the PHP file.
 * @return bool|WP_Error True if valid, WP_Error if outside sandbox.
 */
function novamira_check_php_sandbox(string $resolved): bool|WP_Error
{
    $sandbox_dir = novamira_get_sandbox_dir(ensure_exists: false);
    $real_sandbox = realpath($sandbox_dir);
    $parent_dir = realpath(dirname($resolved));

    // Canonicalize the nearest existing ancestor so it matches the resolved candidate path.
    if ($real_sandbox === false) {
        $real_sandbox = novamira_normalize_missing_path(rtrim(string: $sandbox_dir, characters: '/\\'));
    }
    if ($parent_dir === false) {
        $parent_dir = dirname($resolved);
    }

    if (!novamira_path_is_within_directory($parent_dir, $real_sandbox)) {
        return new WP_Error(
            'php_sandbox_required',
            sprintf(
                'PHP files and PHP execution control files can only be written to the sandbox directory: %s. Use a path like "wp-content/novamira-sandbox/my-feature.php".',
                $sandbox_dir,
            ),
            ['status' => 403],
        );
    }

    return true;
}

/** Extensions a web server may be set up to run as PHP, not only .php. */
const NOVAMIRA_PHP_EXTENSIONS = ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phar'];

/**
 * Why a file a web server may run as PHP cannot be saved: it must stop at once when it is opened directly, outside
 * WordPress. Null when the path is not such a file or the content starts with that check.
 */
function novamira_php_guard_error(string $path, string $content): ?WP_Error
{
    if (
        !in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), NOVAMIRA_PHP_EXTENSIONS, strict: true)
        || novamira_has_abspath_guard($content)
    ) {
        return null;
    }
    return new WP_Error(
        'novamira_php_guard_required',
        "PHP files must start with if (!defined('ABSPATH')) { exit; }, right after <?php and any declare, namespace or "
        . 'use line, so they do nothing when opened directly in a browser. Nothing was saved: add it and send the file '
        . 'again.',
        ['status' => 400],
    );
}

/** Whether PHP code stops at once outside WordPress: its first statement checks ABSPATH or WPINC and exits. */
function novamira_has_abspath_guard(string $content): bool
{
    $tokens = token_get_all(str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, offset: 3) : $content);
    if (!is_array($tokens[0] ?? null) || $tokens[0][0] !== T_OPEN_TAG) {
        return false;
    }
    $code = novamira_guard_tokens(array_slice($tokens, offset: 1, length: 400));
    $at = novamira_skip_leading_statements($code);
    $guard = ($code[$at] ?? '') === 'if'
        ? ['if', '(', '!', 'defined', '(', 'CONSTANT', ')', ')']
        : ['defined', '(', 'CONSTANT', ')', 'OR'];
    foreach ($guard as $expected) {
        if (($code[$at] ?? '') !== $expected) {
            return false;
        }
        $at++;
    }
    if (($code[$at] ?? '') === '{' && $guard[0] === 'if') {
        $at++;
    }
    return ($code[$at] ?? '') === 'EXIT';
}

/**
 * The code of a PHP file as words to compare: keywords and punctuation as written, a call to defined() as "defined",
 * the ABSPATH or WPINC name as "CONSTANT", a real exit or die as "EXIT", || and "or" as "OR". Whitespace and comments
 * are left out.
 *
 * @param array<array-key, string|array{0: int, 1: string, 2: int}> $tokens
 * @return list<string>
 */
function novamira_guard_tokens(array $tokens): array
{
    $words = [];
    foreach ($tokens as $token) {
        if (is_string($token)) {
            $words[] = $token;
            continue;
        }
        [$id, $text] = [$token[0], $token[1]];
        if (in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], strict: true)) {
            continue;
        }
        $words[] = match (true) {
            $id === T_EXIT => 'EXIT',
            $id === T_BOOLEAN_OR || $id === T_LOGICAL_OR => 'OR',
            $id === T_CONSTANT_ENCAPSED_STRING
                && in_array(substr($text, offset: 1, length: -1), ['ABSPATH', 'WPINC'], strict: true)
                => 'CONSTANT',
            in_array(strtolower($text), ['defined', '\\defined'], strict: true) => 'defined',
            $id === T_IF => 'if',
            default => $text,
        };
    }
    return $words;
}

/**
 * Where the code starts after the statements PHP wants first: declare, namespace and use.
 *
 * @param list<string> $code
 */
function novamira_skip_leading_statements(array $code): int
{
    $at = 0;
    while (in_array(strtolower($code[$at] ?? ''), ['declare', 'namespace', 'use'], strict: true)) {
        $declare = strtolower($code[$at]) === 'declare';
        $ends = match (strtolower($code[$at])) {
            'declare' => [')'],
            'namespace' => [';', '{'],
            default => [';'],
        };
        while ($at < count($code) && !in_array($code[$at], $ends, strict: true)) {
            $at++;
        }
        $at++;
        // A declare that applies to a statement or block of its own is code that runs first, not a directive.
        if ($declare && ($code[$at++] ?? '') !== ';') {
            return count($code);
        }
    }
    return $at;
}

/**
 * Check whether a path can directly affect PHP execution and must stay in the sandbox.
 *
 * Do not broaden this to every writable file path unless the product model
 * changes. The sandbox is not intended to isolate all filesystem operations.
 */
function novamira_path_requires_php_sandbox(string $resolved): bool
{
    $filename = strtolower(basename($resolved));
    $extension = strtolower(pathinfo($resolved, PATHINFO_EXTENSION));

    if (in_array($extension, NOVAMIRA_PHP_EXTENSIONS, strict: true)) {
        return true;
    }

    return in_array($filename, NOVAMIRA_SERVER_CONFIGURATION_FILES, strict: true);
}

/** Server configuration files. */
const NOVAMIRA_SERVER_CONFIGURATION_FILES = ['.htaccess', '.php.ini', '.user.ini', 'php.ini', 'web.config'];

/**
 * Enforce the sandbox boundary for files that can affect PHP execution.
 *
 * Server configuration files are left to a person. Returning true for ordinary non-PHP files is intentional.
 */
function novamira_check_php_execution_sandbox(string $resolved): bool|WP_Error
{
    if (in_array(strtolower(basename($resolved)), NOVAMIRA_SERVER_CONFIGURATION_FILES, strict: true)) {
        return new WP_Error(
            'server_configuration_file',
            sprintf('Novamira does not write server configuration files (%s). A person changes them on the server. '
            . 'Nothing was saved.', implode(', ', NOVAMIRA_SERVER_CONFIGURATION_FILES)),
            ['status' => 403],
        );
    }
    if (!novamira_path_requires_php_sandbox($resolved)) {
        return true;
    }

    return novamira_check_php_sandbox($resolved);
}

/**
 * Reject writes through a final path symlink.
 */
function novamira_reject_final_path_symlink(string $resolved): bool|WP_Error
{
    if (!is_link($resolved)) {
        return true;
    }

    return new WP_Error('symlink_write_rejected', sprintf('Refusing to write through symlink path: %s', $resolved), [
        'status' => 403,
    ]);
}

/**
 * Check whether a path is equal to or contained by a directory boundary.
 */
function novamira_path_is_within_directory(string $path, string $directory): bool
{
    $normalized_path = novamira_normalize_boundary_path($path);
    $normalized_directory = novamira_normalize_boundary_path($directory);

    if ($normalized_path === $normalized_directory) {
        return true;
    }

    return novamira_path_is_child_of_normalized_directory($normalized_path, $normalized_directory);
}

/**
 * Check whether a path is contained by a directory boundary, excluding the directory itself.
 */
function novamira_path_is_child_of_directory(string $path, string $directory): bool
{
    return novamira_path_is_child_of_normalized_directory(
        novamira_normalize_boundary_path($path),
        novamira_normalize_boundary_path($directory),
    );
}

/**
 * Normalize path separators for directory-boundary comparisons.
 */
function novamira_normalize_boundary_path(string $path): string
{
    $normalized = rtrim(string: str_replace(search: '\\', replace: '/', subject: $path), characters: '/');

    return $normalized === '' ? '/' : $normalized;
}

/**
 * Check whether a normalized path is contained by a normalized directory.
 */
function novamira_path_is_child_of_normalized_directory(string $normalized_path, string $normalized_directory): bool
{
    if ($normalized_directory === '/') {
        return str_starts_with($normalized_path, '/');
    }

    return str_starts_with($normalized_path, $normalized_directory . '/');
}

/**
 * Create a parent directory and return the list of directories that were created.
 *
 * @param string $parent_dir Absolute path to the parent directory.
 * @return array|WP_Error List of directories created, or WP_Error on failure.
 */
function novamira_ensure_parent_dir(string $parent_dir): array|WP_Error
{
    if (is_dir($parent_dir)) {
        return [];
    }

    // Collect which directories will be created.
    $dir_to_check = $parent_dir;
    $dirs_to_create = [];
    while (!is_dir($dir_to_check)) {
        $dirs_to_create[] = $dir_to_check;
        $dir_to_check = dirname($dir_to_check);
    }
    $directories_created = array_reverse($dirs_to_create);

    if (!mkdir(directory: $parent_dir, permissions: 0755, recursive: true)) {
        return new WP_Error('mkdir_failed', sprintf('Failed to create directory: %s', $parent_dir));
    }

    return $directories_created;
}

/**
 * Replace a file's content so a request reading it at the same time sees either the old content or
 * the new, never a partly written file. A PHP file required mid-write otherwise loads truncated: a
 * parse error, or valid code missing its second half.
 *
 * The new content is staged in a hidden file beside the target and renamed over it. Wherever that
 * would change more than the content, or the staging step fails, the file is written in place.
 *
 * @return int|false Bytes written, or false when the write failed.
 */
function novamira_replace_file_contents(string $path, string $content): int|false
{
    if (!novamira_can_replace_file_by_rename($path)) {
        return file_put_contents($path, $content, LOCK_EX);
    }

    $staging = dirname($path) . DIRECTORY_SEPARATOR . '.' . basename($path) . '.tmp-' . bin2hex(random_bytes(6));
    $bytes_written = file_put_contents($staging, $content, LOCK_EX);
    if ($bytes_written === false) {
        if (file_exists($staging)) {
            unlink($staging);
        }
        return file_put_contents($path, $content, LOCK_EX);
    }

    $permissions = file_exists($path) ? fileperms($path) : false;
    if ($permissions !== false) {
        chmod(filename: $staging, permissions: $permissions & 0777);
    }

    if (!rename($staging, $path)) {
        unlink($staging);
        return file_put_contents($path, $content, LOCK_EX);
    }

    // Hosts that skip timestamp checks would otherwise keep running the compiled previous version.
    if (function_exists('opcache_invalidate')) {
        opcache_invalidate($path, force: true);
    }

    return $bytes_written;
}

/**
 * Whether renaming a staged file over $path changes nothing but its content: a link would be
 * replaced by a plain file, and a file owned by another user would pass to the web server's user.
 */
function novamira_can_replace_file_by_rename(string $path): bool
{
    if (is_link($path) || !is_writable(dirname($path))) {
        return false;
    }
    if (!file_exists($path)) {
        return true;
    }

    $stat = stat($path);
    if ($stat === false || $stat['nlink'] > 1) {
        return false;
    }

    return !function_exists('posix_geteuid') || $stat['uid'] === posix_geteuid();
}

/**
 * Check whether a filename ends with the ".disabled" suffix.
 *
 * @param string $path File path to check.
 * @return bool
 */
function novamira_is_disabled_file($path)
{
    return str_ends_with($path, '.disabled');
}

/**
 * The host AI Abilities are locked to.
 *
 * Reads the stored home option first, so per-request home_url filters cannot make the host that was
 * saved differ from the host read back on the next request.
 */
function novamira_ai_abilities_site_host(): string
{
    $stored_home = trim((string) get_option('home'));
    $host = $stored_home !== '' ? (string) wp_parse_url($stored_home, PHP_URL_HOST) : '';

    return $host !== '' ? $host : (string) wp_parse_url(home_url(), PHP_URL_HOST);
}

/**
 * Whether a saved lock still names this site: the stored home host, or the host home_url() reports,
 * which is what earlier versions saved.
 */
function novamira_ai_abilities_domain_matches(string $locked_domain): bool
{
    return (
        $locked_domain === novamira_ai_abilities_site_host()
        || $locked_domain === (string) wp_parse_url(home_url(), PHP_URL_HOST)
    );
}

/**
 * Check whether the AI abilities are enabled via the settings option.
 *
 * @return bool
 */
function novamira_is_enabled()
{
    /** @var mixed $value */
    $value = get_option('novamira_ai_abilities_enabled', default_value: false);
    if ($value !== '1' && $value !== true) {
        return false;
    }

    // Abilities are locked to the domain they were enabled on.
    /** @var string $locked_domain */
    $locked_domain = get_option('novamira_ai_abilities_domain', default_value: '');

    return novamira_ai_abilities_domain_matches($locked_domain);
}

/**
 * Heuristic: does this site look like a production environment?
 *
 * Default to production when in doubt — the warning's job is to prompt the user to think
 * twice before enabling AI Abilities on something live. Hostnames and `wp_get_environment_type()`
 * results that strongly suggest staging/dev/local short-circuit to `false`.
 *
 * @return bool
 */
function novamira_looks_like_production(): bool
{
    $host = novamira_normalized_home_host();
    if ($host === '') {
        return true;
    }

    if (!str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_IP) !== false) {
        return false;
    }

    return (
        !novamira_host_has_non_production_tld($host)
        && !novamira_host_has_non_production_subdomain_segment($host)
        && !novamira_host_has_non_production_keyword($host)
        && !novamira_host_has_non_production_suffix($host)
        && !novamira_wp_environment_is_non_production()
    );
}

function novamira_normalized_home_host(): string
{
    $host = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));

    // Strip an eventual port suffix.
    $colon_pos = strpos(haystack: $host, needle: ':');
    if ($colon_pos === false) {
        return $host;
    }

    return substr($host, offset: 0, length: $colon_pos);
}

function novamira_host_has_non_production_tld(string $host): bool
{
    $segments = explode('.', $host);
    $tld = end($segments);

    /** @var array<int, string> $non_prod_tlds */
    $non_prod_tlds = apply_filters('novamira_non_production_tlds', [
        'dev',
        'local',
        'staging',
        'test',
        'example',
        'invalid',
        'backup',
    ]);

    return in_array($tld, $non_prod_tlds, strict: true);
}

function novamira_host_has_non_production_subdomain_segment(string $host): bool
{
    /** @var array<int, string> $non_prod_subdomain_segments */
    $non_prod_subdomain_segments = apply_filters('novamira_non_production_subdomain_segments', [
        'dev',
        'local',
        'test',
        'staging',
        'stage',
        'stg',
        'wp-staging',
        'wpstaging',
        'development',
        'wptest',
        'backup',
        'preview',
        'preprod',
        'qa',
        'uat',
        'sandbox',
        'demo',
        'beta',
        'mirror',
    ]);

    foreach (explode('.', $host) as $segment) {
        if (in_array($segment, $non_prod_subdomain_segments, strict: true)) {
            return true;
        }
    }

    return false;
}

function novamira_host_has_non_production_keyword(string $host): bool
{
    /** @var array<int, string> $non_prod_keyword_regex_words */
    $non_prod_keyword_regex_words = apply_filters('novamira_non_production_keyword_words', [
        'test',
        'dev',
        'staging',
        'stage',
        'stg',
        'local',
        'wp-staging',
        'development',
        'wptest',
        'backup',
        'preview',
        'preprod',
        'sandbox',
        'demo',
        'beta',
    ]);

    $alternation = implode('|', array_map(static fn(string $w): string => preg_quote(
        str: $w,
        delimiter: '/',
    ), $non_prod_keyword_regex_words));

    return $alternation !== '' && preg_match('/\b(?:' . $alternation . ')[0-9]*\b/i', $host) === 1;
}

function novamira_host_has_non_production_suffix(string $host): bool
{
    /** @var array<int, string> $non_prod_host_suffixes */
    $non_prod_host_suffixes = apply_filters('novamira_production_host_patterns', [
        'wpengine.com',
        'wpenginepowered.com',
        'sg-host.com',
        'cloudwaysapps.com',
        'closte.com',
        'runcloud.link',
        'kinsta.cloud',
        'pantheonsite.io',
        'onrocket.site',
        'pressdns.com',
        'bigscoots-staging.com',
        'flywheelstaging.com',
        'wpstage.net',
        'wpserveur.net',
        'myftpupload.com',
        'myraidbox.de',
        'elementor.cloud',
        'lndo.site',
        'ddev.site',
        'instawp.co',
        'instawp.link',
        'instawp.xyz',
        'tastewp.com',
        'mystagingwebsite.com',
        'wpcomstaging.com',
        'convesio.cloud',
        '10web.io',
        'plesk.page',
    ]);

    foreach ($non_prod_host_suffixes as $suffix) {
        if ($suffix !== '' && str_ends_with($host, $suffix)) {
            return true;
        }
    }

    return false;
}

function novamira_wp_environment_is_non_production(): bool
{
    if (!function_exists('wp_get_environment_type')) {
        return false;
    }

    return in_array(wp_get_environment_type(), ['staging', 'development', 'local'], strict: true);
}

/**
 * Heuristic: is this site likely served over plain HTTP on a local hostname?
 *
 * WordPress core blocks Application Passwords on HTTP unless `WP_ENVIRONMENT_TYPE` is set to
 * 'local'. Detecting this lets us surface the exact wp-config snippet the user needs.
 */
function novamira_likely_local_http(): bool
{
    $home = home_url();
    if (!str_starts_with(strtolower($home), 'http://')) {
        return false;
    }

    $host = strtolower((string) wp_parse_url($home, PHP_URL_HOST));
    if ($host === '') {
        return false;
    }

    /** @var array<int, string> $local_substrings */
    $local_substrings = apply_filters('novamira_self_signed_host_patterns', [
        '.local',
        '.test',
        'localhost',
        '.lndo.site',
        '.ddev.site',
    ]);

    foreach ($local_substrings as $needle) {
        if ($needle !== '' && str_contains($host, $needle)) {
            return true;
        }
    }

    return false;
}

/**
 * Heuristic: is this site likely served over HTTPS with a certificate the mcp-remote bridge will
 * not trust (a self-signed cert, or a local CA like mkcert that Node ignores by default)?
 *
 * LocalWP, DDEV, Lando and similar dev tools commonly serve local hostnames over HTTPS with such
 * certs, which the bridge rejects unless `NODE_TLS_REJECT_UNAUTHORIZED=0` is passed in the env.
 * Any HTTPS host that is only reachable locally is treated this way, mirroring the bridge decision
 * in novamira_build_oauth_configs(): this covers single-label hosts (e.g. "site") and private-IP
 * literals too, not only the `.local` / `.test`-style suffixes, so no local HTTPS site is left
 * without the bypass it needs.
 */
function novamira_likely_self_signed_https(): bool
{
    return str_starts_with(strtolower(home_url()), 'https://') && novamira_host_unreachable_from_cloud();
}

/**
 * Runtime permission check for privileged Novamira administration.
 */
function novamira_current_user_can_manage(): bool
{
    return is_multisite() ? is_super_admin() : current_user_can('manage_options');
}

/**
 * Runtime permission check for a specific user.
 */
function novamira_user_can_manage(int|WP_User $user): bool
{
    $user_id = $user instanceof WP_User ? $user->ID : $user;
    if ($user_id <= 0) {
        return false;
    }

    $manage_capability = 'manage_options';

    return is_multisite() ? is_super_admin($user_id) : user_can($user, $manage_capability);
}

/**
 * Capability string for WordPress APIs that cannot accept a boolean callback.
 */
function novamira_manage_capability(): string
{
    return is_multisite() ? 'manage_network_options' : 'manage_options';
}

/**
 * Register an admin page that has no menu entry, reachable only via admin.php?page={slug}.
 *
 * WordPress cannot derive the title of a page registered without a parent, so the page title is
 * set on the load hook, which fires before the admin header is sent.
 *
 * @return string|false The page hook, or false when the current user lacks the capability.
 */
function novamira_add_hidden_admin_page(string $page_title, string $menu_slug, callable $callback): string|false
{
    $hook = add_submenu_page(
        parent_slug: '',
        page_title: $page_title,
        menu_title: '',
        capability: novamira_manage_capability(),
        menu_slug: $menu_slug,
        callback: $callback,
    );
    if (is_string($hook) && $hook !== '') {
        add_action('load-' . $hook, static function () use ($page_title): void {
            // @mago-expect lint:no-global -- $title is the global admin-header.php reads.
            global $title;
            $title = $page_title;
        });
    }

    return $hook;
}

/**
 * Whether an Application Password belongs to Novamira.
 *
 * @param array<string, mixed> $password Application Password record.
 */
function novamira_is_application_password(array $password): bool
{
    $name = is_string($password['name'] ?? null) ? $password['name'] : '';
    return str_starts_with($name, 'Novamira');
}

/**
 * Return the persisted per-ability hub rules.
 *
 * @return array<string, array{disabled: bool}>
 */
function novamira_get_ability_rules(): array
{
    /** @var mixed $stored */
    $stored = get_option('novamira_ability_rules', default_value: []);
    if (!is_array($stored)) {
        return [];
    }

    $rules = [];
    /** @var mixed $rule */
    foreach ($stored as $ability_name => $rule) {
        if (!is_string($ability_name) || !is_array($rule) || !novamira_is_valid_ability_name($ability_name)) {
            continue;
        }
        $rules[$ability_name] = [
            'disabled' => in_array($rule['disabled'] ?? false, [true, '1', 1], strict: true),
        ];
    }

    return $rules;
}

/**
 * Persist the per-ability hub rules.
 *
 * @param array<string, array{disabled?: bool}> $rules
 */
function novamira_update_ability_rules(array $rules): void
{
    $clean = [];
    foreach ($rules as $ability_name => $rule) {
        if (!novamira_is_valid_ability_name($ability_name)) {
            continue;
        }
        if (!($rule['disabled'] ?? false)) {
            continue;
        }
        $clean[$ability_name] = ['disabled' => true];
    }

    update_option('novamira_ability_rules', $clean, autoload: false);
}

/** Whether the Abilities Hub holds a rule that turns an ability off, registered or not. */
function novamira_ability_has_disabled_rule(string $ability_name): bool
{
    return (novamira_get_ability_rules()[$ability_name]['disabled'] ?? false) === true;
}

function novamira_is_valid_ability_name(string $ability_name): bool
{
    return preg_match('/^[a-z0-9-]+\/[a-z0-9-\/]+$/', $ability_name) === 1;
}

/**
 * Normalize an ability name received from a request before validating it.
 *
 * PHP normally URL-decodes form fields while populating $_POST. Some proxies
 * and security plugins can re-encode a value, leaving the namespacing slash as
 * "%2F". Decode that transport encoding before sanitize_text_field() removes
 * percent-encoded octets altogether. The strict ability-name validator remains
 * the authority on whether the resulting value is accepted.
 */
function novamira_sanitize_requested_ability_name(string $ability_name): string
{
    return sanitize_text_field(rawurldecode(wp_unslash($ability_name)));
}

function novamira_ability_can_be_managed_individually(string $ability_name): bool
{
    $ability = function_exists('wp_get_ability') ? wp_get_ability($ability_name) : null;
    $category = $ability instanceof WP_Ability ? $ability->get_category() : '';

    // While read mode is on the Abilities Hub lists only read abilities, and each one it does not require
    // can be turned off and on by itself, whatever feature owns it: the Features screen is locked then. A rule
    // that turns an ability off can always be removed, because the request that removes it no longer finds the
    // ability in the registry. Removing a rule allows nothing: read mode refuses what is not on its list.
    if (novamira_is_read_mode()) {
        return (
            novamira_read_mode_ability_is_choosable($ability_name)
            && \Novamira\Features\features()->is_ability_active($ability_name, $category)
            || novamira_ability_has_disabled_rule($ability_name)
        );
    }

    return \Novamira\Features\features()->feature_for_ability($ability_name, $category) === null;
}

/**
 * Whether the current request is rendering a screen that needs the complete ability registry.
 *
 * The Abilities and Features screens include resources that are currently off,
 * so the disable policy is not enforced while either screen renders.
 */
function novamira_is_ability_management_screen(): bool
{
    if (!is_admin()) {
        return false;
    }

    $page = is_string($_GET['page'] ?? null) ? sanitize_key(wp_unslash($_GET['page'])) : '';

    return in_array($page, ['novamira-abilities', 'novamira-features'], strict: true);
}

/**
 * Apply persisted Abilities Hub rules after all providers have registered.
 */
function novamira_apply_ability_policy(): void
{
    if (!function_exists('wp_get_abilities') || !function_exists('wp_unregister_ability')) {
        return;
    }

    // Read mode is enforced on every request, the management screens included: the screen check
    // only reads a query argument, which any admin-ajax.php or admin-post.php request can carry.
    if (novamira_is_read_mode()) {
        novamira_apply_read_mode_policy();
    }

    // The Hub screen lists disabled abilities with their full metadata, so do not
    // unregister them there. Enforcement still runs on REST/MCP and front-end
    // requests, which is where ability exposure actually matters.
    if (novamira_is_ability_management_screen()) {
        return;
    }

    $rules = novamira_get_ability_rules();
    foreach (wp_get_abilities() as $ability) {
        novamira_apply_ability_policy_rule($ability, $rules);
    }
}

/**
 * @param array<string, array{disabled: bool}> $rules
 */
function novamira_apply_ability_policy_rule(WP_Ability $ability, array $rules): void
{
    $ability_name = $ability->get_name();
    if (novamira_is_read_mode() && novamira_read_mode_retains_upstream_ability($ability)) {
        return;
    }
    $category = $ability->get_category();
    if (!\Novamira\Features\features()->is_ability_active($ability_name, $category)) {
        wp_unregister_ability($ability_name);
        return;
    }
    $rule = $rules[$ability_name] ?? null;
    if ($rule === null) {
        return;
    }

    // Read mode lets each read ability it does not require be turned off by itself, whatever feature owns it.
    $turnable_off = novamira_is_read_mode()
        ? !novamira_read_mode_is_mandatory_ability($ability_name)
        : \Novamira\Features\features()->feature_for_ability($ability_name, $category) === null;
    if ($rule['disabled'] && $turnable_off) {
        wp_unregister_ability($ability_name);
    }
}

/**
 * Explain why an unregistered WP-CLI ability is unavailable when an agent requests it by name.
 *
 * @param mixed $result The raw tool result.
 * @param mixed $args   The tool arguments; carries ability_name for the ability meta-tools.
 * @return mixed
 */
function novamira_enrich_unavailable_wp_cli_error(mixed $result, mixed $args): mixed
{
    if (!is_array($result) || ($result['success'] ?? null) !== false) {
        return $result;
    }

    $name = is_array($args) && is_string($args['ability_name'] ?? null) ? $args['ability_name'] : '';
    if ($name === '' || ($result['error'] ?? null) !== "Ability '{$name}' not found") {
        return $result;
    }

    $message = function_exists('novamira_wp_cli_unavailable_message')
        ? novamira_wp_cli_unavailable_message($name)
        : null;
    if ($message !== null) {
        $result['error'] = $message;
    }

    return $result;
}

/**
 * Turn the MCP adapter's generic "ability not found" result into a clear "switched off" message
 * when the requested ability is one an admin disabled in the Abilities screen. A disabled ability is
 * unregistered, so the adapter cannot otherwise tell it apart from one that was never installed.
 *
 * Filters mcp_adapter_tool_call_result (the execute-ability / get-ability-info result).
 *
 * @param mixed $result The raw tool result.
 * @param mixed $args   The tool arguments; carries ability_name for the ability meta-tools.
 * @return mixed
 */
// The adapter result has several independently guarded shapes and two distinct enriched error variants.
function novamira_enrich_disabled_ability_error(mixed $result, mixed $args): mixed
{
    if (!is_array($result) || ($result['success'] ?? null) !== false) {
        return $result;
    }

    $name = is_array($args) && is_string($args['ability_name'] ?? null) ? $args['ability_name'] : '';
    if ($name === '' || ($result['error'] ?? null) !== "Ability '{$name}' not found") {
        return $result;
    }

    $rules = novamira_get_ability_rules();
    $features = \Novamira\Features\features();
    $feature = $features->feature_for_ability($name);
    $feature_inactive = $feature !== null && !$features->is_active($feature->id);
    $standalone_disabled = $feature === null && ($rules[$name]['disabled'] ?? false) === true;
    if (!$standalone_disabled && !$feature_inactive) {
        return $result;
    }

    if ($feature_inactive) {
        $result['error'] = sprintf(
            /* translators: 1: ability name, 2: feature label */
            __(
                "Ability '%1\$s' is managed by the %2\$s feature, which is currently inactive. Ask the site admin to enable it under Novamira → Features, then retry.",
                domain: 'novamira',
            ),
            $name,
            $feature->label(),
        );
        return $result;
    }

    $result['error'] = sprintf(
        /* translators: %s: the ability name, e.g. novamira/execute-php */
        __(
            "Ability '%s' exists but is switched off in Novamira's AI Abilities settings. Ask the site admin to re-enable it there, then retry.",
            domain: 'novamira',
        ),
        $name,
    );

    return $result;
}

/**
 * Check whether abilities are nominally enabled but inactive due to a domain mismatch.
 *
 * @return bool
 */
function novamira_is_domain_mismatch()
{
    /** @var mixed $value */
    $value = get_option('novamira_ai_abilities_enabled', default_value: false);
    if ($value !== '1' && $value !== true) {
        return false;
    }

    /** @var string $locked_domain */
    $locked_domain = get_option('novamira_ai_abilities_domain', default_value: '');

    return !novamira_ai_abilities_domain_matches($locked_domain);
}

/**
 * Report whether WordPress Application Passwords are available, and why not if not.
 *
 * Distinguishes between the HTTPS/local-env requirement (`wp_is_application_passwords_supported()`)
 * and a filter-based override (typical of security plugins hooking `wp_is_application_passwords_available`).
 * `blocker` is the name of the plugin behind that override when it can be told, otherwise ''.
 *
 * @return array{available: bool, reason: 'available'|'unsupported'|'filtered', message: string, blocker: string}
 */
function novamira_app_passwords_status(): array
{
    if (wp_is_application_passwords_available()) {
        return ['available' => true, 'reason' => 'available', 'message' => '', 'blocker' => ''];
    }

    if (!wp_is_application_passwords_supported()) {
        return [
            'available' => false,
            'reason' => 'unsupported',
            'message' => __(
                'Application Passwords require HTTPS or WP_ENVIRONMENT_TYPE set to "local".',
                domain: 'novamira',
            ),
            'blocker' => '',
        ];
    }

    $blocker = novamira_app_passwords_blocker();

    return [
        'available' => false,
        'reason' => 'filtered',
        'message' => $blocker !== ''
            ? sprintf(
                /* translators: %s: name of the plugin that turned Application Passwords off */
                __(
                    'Application Passwords are a WordPress feature, and %s has turned them off on this site. To connect with an application password, turn them back on in the %s settings, then reload this page.',
                    domain: 'novamira',
                ),
                $blocker,
                $blocker,
            )
            : __(
                'Application Passwords are a WordPress feature, and they have been turned off on this site, likely by a security plugin. To connect with an application password, turn them back on in your security plugin settings (e.g. Solid Security, Wordfence, All In One WP Security), then reload this page.',
                domain: 'novamira',
            ),
        'blocker' => $blocker,
    ];
}

/**
 * Name of the plugin that turned Application Passwords off, or '' when it cannot be told.
 *
 * Some plugins hook WordPress's own `__return_false`, which carries no trace of who added it, so
 * those are recognised by what they set up alongside it. Any other callback that answers false is
 * attributed to the plugin whose file defines it.
 */
function novamira_app_passwords_blocker(): string
{
    if (has_action('show_user_profile', callback: 'wordfence::showDisabledApplicationPasswordsMessage') !== false) {
        return 'Wordfence';
    }

    /** @var mixed $aios_configs */
    $aios_configs = class_exists('AIO_WP_Security') ? get_option('aio_wp_security_configs') : null;
    if (
        is_array($aios_configs)
        && in_array($aios_configs['aiowps_disable_application_password'] ?? null, ['1', 1, true], strict: true)
    ) {
        return 'All-In-One Security';
    }

    return novamira_app_passwords_hooked_blocker();
}

/**
 * Name of the plugin whose own callback answers false on the Application Passwords filter, or ''.
 */
function novamira_app_passwords_hooked_blocker(): string
{
    // @mago-expect lint:no-global -- $wp_filter is the only place WordPress lists the callbacks of a hook.
    global $wp_filter;
    /** @var mixed $hook */
    $hook = is_array($wp_filter) ? $wp_filter['wp_is_application_passwords_available'] ?? null : null;
    if (!$hook instanceof WP_Hook) {
        return '';
    }

    /** @var mixed $callbacks */
    foreach ($hook->callbacks as $callbacks) {
        /** @var mixed $entry */
        foreach (is_array($callbacks) ? $callbacks : [] as $entry) {
            /** @var mixed $callback */
            $callback = is_array($entry) ? $entry['function'] ?? null : null;
            if (!is_callable($callback) || $callback(true) !== false) {
                continue;
            }
            $name = novamira_plugin_name_for_callback($callback);
            if ($name !== '') {
                return $name;
            }
        }
    }

    return '';
}

/**
 * Name of the plugin whose files define a callback, or '' when it lives outside the plugins directory.
 */
function novamira_plugin_name_for_callback(callable $callback): string
{
    $reflection = new ReflectionFunction(Closure::fromCallable($callback));
    $file = $reflection->getFileName();
    $plugins_dir = trailingslashit(wp_normalize_path(WP_PLUGIN_DIR));
    $file = $file === false ? '' : wp_normalize_path($file);
    if (!str_starts_with($file, $plugins_dir)) {
        return '';
    }

    $folder = explode('/', substr($file, strlen($plugins_dir)), limit: 2)[0];
    if ($folder === '' || !function_exists('get_plugins')) {
        return '';
    }

    foreach (get_plugins(plugin_folder: '/' . $folder) as $plugin) {
        /** @var mixed $name */
        $name = $plugin['Name'] ?? null;
        if (is_string($name) && $name !== '') {
            return $name;
        }
    }

    return '';
}

/**
 * Build a combined date/time format string from WordPress settings.
 *
 * Falls back to 'Y-m-d H:i:s' if either format is empty.
 *
 * @param string $fallback Optional fallback format.
 * @return string
 */
function novamira_get_datetime_format($fallback = 'Y-m-d H:i:s')
{
    $date_format = (string) get_option('date_format');
    $time_format = (string) get_option('time_format');

    if ($date_format === '' || $time_format === '') {
        return $fallback;
    }

    return $date_format . ' ' . $time_format;
}

/**
 * Permission callback for privileged Novamira administration.
 *
 * @return bool
 */
function novamira_permission_callback()
{
    if (!novamira_is_enabled()) {
        return false;
    }

    return novamira_current_user_can_manage();
}

/**
 * Return a bearer token from a REST request header.
 */
function novamira_rest_header_token(WP_REST_Request $request, string $header_name): string
{
    $header_token = $request->get_header($header_name);
    if (is_string($header_token) && trim($header_token) !== '') {
        return trim($header_token);
    }

    $authorization = $request->get_header('authorization');
    if (!is_string($authorization)) {
        return '';
    }

    $matches = [];
    if (preg_match('/^\s*Bearer\s+(.+?)\s*$/i', $authorization, $matches) !== 1) {
        return '';
    }

    return trim($matches[1]);
}

/**
 * Detect active languages from multilingual plugins (WPML, Polylang, TranslatePress).
 *
 * @return array{plugin: string, languages: string[]}|null Plugin name and language codes, or null if no multilingual plugin is active.
 */
function novamira_get_active_languages()
{
    // WPML.
    if (function_exists('icl_get_languages')) {
        /** @var array<string, array{language_code: string}>|false $wpml_languages */
        $wpml_languages = icl_get_languages('skip_missing=0');
        if (is_array($wpml_languages)) {
            return ['plugin' => 'WPML', 'languages' => array_column($wpml_languages, 'language_code')];
        }
    }

    // Polylang.
    if (function_exists('pll_languages_list')) {
        /** @var string[]|false $languages */
        $languages = pll_languages_list();
        if (is_array($languages)) {
            return ['plugin' => 'Polylang', 'languages' => $languages];
        }
    }

    // TranslatePress.
    if (class_exists('TRP_Translate_Press')) {
        /** @var array{translation-languages?: string[]} $trp_settings */
        $trp_settings = get_option('trp_settings', default_value: []);
        return ['plugin' => 'TranslatePress', 'languages' => $trp_settings['translation-languages'] ?? []];
    }

    return null;
}

/**
 * Markdown lines that report the active theme and ask the user to choose a
 * working mode before content/layout work. Page builders and block libraries
 * are intentionally not hardcoded: the AI identifies them from the
 * installed-plugins inventory above, which stays correct as new ones ship.
 *
 * @return list<string>
 */
function novamira_build_building_context_lines(): array
{
    $theme = wp_get_theme();
    $theme_desc = $theme->get('Name');
    if ($theme->get_template() !== $theme->get_stylesheet()) {
        $parent = $theme->parent();
        $theme_desc .=
            ' (child theme of ' . ($parent instanceof WP_Theme ? $parent->get('Name') : $theme->get_template()) . ')';
    }

    $lines = [
        '## Building pages and layout',
        '',
        'Active theme: ' . $theme_desc . '.',
    ];
    /** @var mixed $filtered_lines */
    $filtered_lines = apply_filters('novamira_building_context_lines', $lines);
    if (is_array($filtered_lines)) {
        $lines = array_values(array_map(static fn(mixed $line): string => is_string($line)
            ? $line
            : '', $filtered_lines));
    }

    return array_values(array_merge($lines, [
        '',
        'Before building or restructuring a page\'s content or layout, check the installed-plugins inventory above for page builders (which replace the editor) and block libraries (which extend Gutenberg), then ask the user which approach to use: a page builder, Gutenberg, classic theme templates, a child theme, or a custom theme. Ask once and follow that choice; do not mix approaches (e.g. Gutenberg blocks in a page-builder page).',
    ]));
}

/**
 * Build the MCP server instructions sent to AI agents during initialization.
 *
 * Includes environment info (PHP/WP versions, plugins) and guidance on using
 * WordPress-native features instead of hardcoding data in PHP.
 *
 * @return string
 */
/**
 * What keeps the AI from cutting its own connection. Approvals do not replace it: removing the connected user or its
 * credentials is not always one of the calls that wait for a person.
 *
 * @return list<string>
 */
function novamira_connection_safety_lines(): array
{
    $lines = [
        '',
        '## Connection safety',
        '',
        'IMPORTANT: Never update, replace, modify, deactivate, uninstall, or delete the Novamira plugin itself, because doing so would interrupt the connection you are currently using.',
    ];
    $user_id = wp_get_current_user()->ID;
    if ($user_id > 0) {
        $lines[] =
            'You are connected through WordPress user ID '
            . $user_id
            . '. Be careful when modifying this user or its authentication credentials: never revoke or delete its Novamira OAuth connections or Novamira WordPress Application Passwords, because doing so may interrupt the connection you are currently using.';
    }
    return $lines;
}

/**
 * This site's approval rules and their code, from the start of the conversation, when approvals are on and the site
 * has rules.
 *
 * @return list<string>
 */
// @mago-expect lint:no-boolean-flag-parameter -- Whether approvals are on, already worked out by the caller.
function novamira_site_rules_lines(bool $approvals_on): array
{
    $rules = $approvals_on ? \Novamira\Confirmations\site_approval_instructions() : '';
    if ($rules === '') {
        return [];
    }
    return ['', "## This site's approval rules", '', $rules, \Novamira\Confirmations\rules_code_line()];
}

/** Server instructions for Novamira Chat and Novamira Visual, which ask for approvals their own way, without a rules code. */
function novamira_without_rules_code(string $instructions): string
{
    $line = function_exists('Novamira\\Confirmations\\rules_code_line')
        ? \Novamira\Confirmations\rules_code_line()
        : '';
    return $line === '' ? $instructions : str_replace("\n" . $line, replace: '', subject: $instructions);
}

function novamira_build_server_instructions(): string
{
    // In read mode agents get read-mode guidance only, without the environment or building guidance.
    if (novamira_is_read_mode()) {
        return novamira_read_mode_instructions();
    }

    $approvals_on = function_exists('Novamira\\Confirmations\\active') && \Novamira\Confirmations\active();
    $lines = [
        'Novamira gives you unrestricted control over this WordPress installation.'
            . (
                $approvals_on
                    ? ' AI approvals are on: a call that changes the site carries your rating and a one-sentence summary, and from the level the administrator chose it waits for a person in Novamira > AI Activity.'
                    : ''
            ),
        ...novamira_connection_safety_lines(),
        ...novamira_site_rules_lines($approvals_on),
    ];

    $lines = array_merge($lines, [
        '',
        '## Environment',
        '',
        'WordPress ' . get_bloginfo('version') . ' — PHP ' . PHP_VERSION . ' — Locale: ' . get_locale(),
    ]);

    // Detect active languages from multilingual plugins.
    $multilingual = novamira_get_active_languages();
    if ($multilingual !== null && $multilingual['languages'] !== []) {
        $lines[] = 'Multilingual (' . $multilingual['plugin'] . '): ' . implode(', ', $multilingual['languages']);
    }

    $lines[] = '';

    if (function_exists('get_plugins')) {
        /** @var array<string, array{Name?: string, Version?: string}> $all_plugins */
        $all_plugins = get_plugins();
        if ($all_plugins !== []) {
            $lines[] = 'Installed plugins:';
            foreach ($all_plugins as $plugin_file => $plugin_data) {
                $name = $plugin_data['Name'] ?? $plugin_file;
                $version = $plugin_data['Version'] ?? '';
                $version_suffix = $version !== '' ? ' v' . $version : '';
                $active = is_plugin_active($plugin_file) ? 'active' : 'inactive';
                $lines[] = '- ' . $name . $version_suffix . ' (' . $active . ')';
            }
            $lines[] = '';
        }
    }

    $php_notice_lines = novamira_php_version_notice_lines();
    if ($php_notice_lines !== []) {
        $lines = array_merge($lines, $php_notice_lines, ['']);
    }

    $lines = array_merge($lines, [
        '## WordPress-native development',
        '',
        'IMPORTANT: Prefer WordPress-native features to store and manage data.',
        'Do not hardcode content in PHP arrays when WordPress has a better mechanism:',
        '- Custom post types (register_post_type) for structured content (unless a data-modeling plugin owns it — see below)',
        '- Taxonomies (register_taxonomy) for categorization (same caveat)',
        '- Post meta / custom fields (update_post_meta) for additional data on posts (same caveat)',
        '- Options API (update_option) for settings and configuration',
        '- Custom database tables via $wpdb only when the above are insufficient',
        '',
        'Take advantage of active plugins. If a data-modeling plugin is in the',
        'installed-plugins inventory above (ACF / ACF Pro, JetEngine, Pods, ACPT,',
        'Meta Box, Toolset, Custom Post Type UI, WooCommerce, etc.), use it for the',
        'task it owns — never write a custom register_post_type / register_taxonomy /',
        'register_meta call in PHP for content the active plugin can model through its',
        'own UI/API. Splitting the source of truth between custom PHP and a plugin UI',
        'produces broken slugs, labels, and capabilities the next time the user touches',
        'either side, and that recovery is hard. If two or more such plugins are active,',
        'ask the user which one to use before persisting anything.',
        '',
        'Use WordPress hooks (actions/filters), template hierarchy, and REST API',
        'conventions. Write code that integrates with WordPress, not code that ignores it.',
        '',
        'Create new posts and pages as drafts unless the user asks to publish them, then tell the user where to',
        'preview them.',
        '',
        ...novamira_php_writing_style_lines(),
    ]);

    $lines = array_merge($lines, novamira_build_building_context_lines());

    return implode("\n", $lines);
}

/**
 * Where the AI reads how to write the PHP sent to execute-php: in the ability's own instructions, so the rules sit
 * with the ability and leave with it when it is turned off.
 *
 * @return list<string>
 */
function novamira_php_writing_style_lines(): array
{
    if (novamira_ability_has_disabled_rule('novamira/execute-php')) {
        return [];
    }
    return [
        '## Writing PHP for execute-php',
        '',
        'Before your first execute-php call, read its ability info: it says how to write code that can be checked before it runs and does not end in a fatal error.',
        '',
    ];
}

/**
 * The agent instructions as Novamira's agent-facing surfaces send them (agent-context,
 * discover-abilities, Chat): the server instructions passed through the
 * novamira_discover_abilities_instructions filter, which adds the skill catalog, the administrator's
 * Context, and extensions' guidance. In read mode the filter is not applied. Connection guidance
 * is included in either mode only for the MCP request that needs it.
 */
function novamira_agent_instructions(): string
{
    $instructions = novamira_build_server_instructions();
    if (!novamira_is_read_mode()) {
        $instructions = (string) apply_filters('novamira_discover_abilities_instructions', $instructions);
    }

    $connection_notice = function_exists('novamira_legacy_mcp_connection_notice')
        ? novamira_legacy_mcp_connection_notice()
        : '';

    return $connection_notice === '' ? $instructions : $connection_notice . "\n\n" . $instructions;
}

/**
 * Render the branded admin header with logo and background color.
 */
function novamira_render_admin_header(
    string $logo_file = 'novamira_logo.svg',
    string $logo_alt = 'Novamira',
    int $logo_width = 200,
    int $logo_height = 40,
): void { ?>
    <style>
        .novamira-admin-header-wrap {
            background: #000;
            margin: -1px 0 0 -20px;
            padding: 20px 20px 20px 22px;
        }
        .novamira-admin-header {
            margin: 0 auto;
            display: flex;
            align-items: center;
        }
        .novamira-admin-header img {
            max-height: 40px;
        }
        @media screen and (max-width: 782px) {
            .novamira-admin-header-wrap {
                margin: -1px 0 0 -10px;
                padding: 15px;
            }
            .novamira-admin-header {
                flex-direction: column;
                text-align: center;
            }
        }
    </style>
    <div class="novamira-admin-header-wrap">
        <div class="novamira-admin-header">
            <img src="<?php echo esc_url(
                (string) NOVAMIRA_PLUGIN_URL . 'assets/' . $logo_file,
            ); ?>" alt="<?php echo esc_attr($logo_alt); ?>" width="<?php echo esc_attr(
                (string) $logo_width,
            ); ?>" height="<?php echo esc_attr((string) $logo_height); ?>">
        </div>
    </div>
    <?php }

/**
 * Prompt a site owner can paste into their AI client to get out of sandbox safe mode.
 */
function novamira_sandbox_safe_mode_prompt(): string
{
    return 'Novamira is in safe mode: a sandbox file caused a fatal error. Read the error details with get_site_option(\'novamira_sandbox_crash\'), fix the file that failed, then delete .crashed to exit safe mode and confirm the site works.';
}

/**
 * Body of the safe-mode notice, shared by the dashboard-wide notice and the Sandbox page.
 */
function novamira_sandbox_safe_mode_notice_html(): string
{
    return sprintf(
        '<p>%s</p><p>%s</p><p><code>%s</code></p>',
        esc_html__(
            'A file written by your AI in the sandbox caused a fatal error, so all sandbox files are paused to keep the site working.',
            domain: 'novamira',
        ),
        esc_html__('The easiest fix is to send this to your AI:', domain: 'novamira'),
        esc_html(novamira_sandbox_safe_mode_prompt()),
    );
}

/**
 * The details of the crash that started safe mode, as the sandbox loader stored them, or null when none were stored.
 * `sandbox_file` is relative to the sandbox folder, as the Sandbox page lists it.
 *
 * @return array{sandbox_file: string, message: string, file: string, line: int}|null
 */
function novamira_sandbox_crash_details(): ?array
{
    /** @var mixed $details */
    $details = get_site_option(NOVAMIRA_SANDBOX_CRASH_OPTION);
    if (!is_array($details) || !is_string($details['sandbox_file'] ?? null) || $details['sandbox_file'] === '') {
        return null;
    }

    $sandbox_file = str_replace('\\', replace: '/', subject: $details['sandbox_file']);
    $sandbox_dir = str_replace('\\', replace: '/', subject: NOVAMIRA_SANDBOX_DIR);

    return [
        'sandbox_file' => str_starts_with($sandbox_file, $sandbox_dir)
            ? substr($sandbox_file, strlen($sandbox_dir))
            : basename($sandbox_file),
        'message' => is_string($details['message'] ?? null) ? $details['message'] : '',
        'file' => is_string($details['file'] ?? null) ? $details['file'] : '',
        'line' => is_int($details['line'] ?? null) ? $details['line'] : 0,
    ];
}

/**
 * The file that failed and its error, for the safe-mode notice of the Sandbox page.
 *
 * @param array{sandbox_file: string, message: string, file: string, line: int}|null $details
 */
function novamira_sandbox_crash_details_html(?array $details): string
{
    if ($details === null) {
        return '';
    }

    $html = sprintf(
        '<p>%s <code>%s</code></p>',
        esc_html__('The file that failed:', domain: 'novamira'),
        esc_html($details['sandbox_file']),
    );
    if ($details['message'] !== '') {
        $html .= sprintf(
            '<p>%s <code>%s</code></p>',
            esc_html__('Error:', domain: 'novamira'),
            esc_html($details['message']),
        );
    }
    if ($details['file'] !== '') {
        $html .= sprintf(
            '<p>%s</p>',
            $details['line'] > 0
                ? sprintf(
                    /* translators: 1: path of the file where PHP reported the error, 2: line number */
                    esc_html__('Reported in %1$s on line %2$s.', domain: 'novamira'),
                    '<code>' . esc_html($details['file']) . '</code>',
                    esc_html((string) $details['line']),
                )
                : sprintf(
                    /* translators: %s: path of the file where PHP reported the error */
                    esc_html__('Reported in %s.', domain: 'novamira'),
                    '<code>' . esc_html($details['file']) . '</code>',
                ),
        );
    }

    $html .= sprintf('<p>%s</p>', esc_html__(
        'Fix or disable this file in the list below, then press Exit Safe Mode.',
        domain: 'novamira',
    ));

    return $html;
}

/**
 * Closing line of the dashboard-wide safe-mode notice, pointing at the Sandbox page.
 */
function novamira_sandbox_safe_mode_notice_link_html(): string
{
    $link = sprintf(
        '<a href="%s">%s</a>',
        esc_url(novamira_sandbox_url()),
        esc_html__('Sandbox page', domain: 'novamira'),
    );

    return sprintf('<p>%s</p>', sprintf(
        /* translators: %s: link to the Sandbox admin page */
        esc_html__('You can also review the files and exit safe mode from the %s.', domain: 'novamira'),
        $link,
    ));
}

/** The address of the Sandbox tab of AI Activity. */
function novamira_sandbox_url(): string
{
    return admin_url('admin.php?page=novamira-ai-activity&tab=sandbox');
}

/** Whether this request shows a tab of AI Activity. */
function novamira_is_ai_activity_tab(string $tab): bool
{
    return ($_GET['page'] ?? '') === 'novamira-ai-activity' && ($_GET['tab'] ?? '') === $tab;
}
