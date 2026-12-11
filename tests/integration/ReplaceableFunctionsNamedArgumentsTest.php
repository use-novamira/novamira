<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * WordPress lets a drop-in or another plugin define these functions before core does. Its version may name
 * the parameters differently, and a named argument then stops PHP with "Unknown named parameter". Calls to
 * them pass arguments by position.
 */
final class ReplaceableFunctionsNamedArgumentsTest extends TestCase
{
    /** Functions of wp-includes/pluggable.php. The object cache API is matched by its wp_cache_ prefix. */
    private const PLUGGABLE = [
        'auth_redirect',
        'cache_users',
        'check_admin_referer',
        'check_ajax_referer',
        'get_avatar',
        'get_user_by',
        'get_userdata',
        'is_user_logged_in',
        'wp_authenticate',
        'wp_check_password',
        'wp_clear_auth_cookie',
        'wp_create_nonce',
        'wp_generate_auth_cookie',
        'wp_generate_password',
        'wp_get_current_user',
        'wp_hash',
        'wp_hash_password',
        'wp_logout',
        'wp_mail',
        'wp_new_user_notification',
        'wp_nonce_tick',
        'wp_notify_moderator',
        'wp_notify_postauthor',
        'wp_parse_auth_cookie',
        'wp_password_change_notification',
        'wp_password_needs_rehash',
        'wp_rand',
        'wp_redirect',
        'wp_safe_redirect',
        'wp_salt',
        'wp_sanitize_redirect',
        'wp_set_auth_cookie',
        'wp_set_current_user',
        'wp_set_password',
        'wp_text_diff',
        'wp_validate_auth_cookie',
        'wp_validate_redirect',
        'wp_verify_nonce',
    ];

    private const SOURCES = ['includes', 'novamira-visual/includes', 'novamira.php', 'uninstall.php'];

    public function testCallsPassArgumentsByPosition(): void
    {
        $root = dirname(__DIR__, 2);
        $found = [];
        $files = 0;
        foreach (self::SOURCES as $source) {
            foreach (self::phpFiles($root . '/' . $source) as $file) {
                $files++;
                foreach (self::namedArgumentCalls((string) file_get_contents($file)) as $call) {
                    $found[] = substr($file, strlen($root) + 1) . ':' . $call;
                }
            }
        }

        self::assertGreaterThan(100, $files, 'The plugin sources were not found.');
        self::assertSame([], $found, 'Pass these arguments by position: the function can be replaced.');
    }

    public function testTheScanRecognisesNamedArguments(): void
    {
        $code = <<<'PHP'
            <?php
            wp_cache_delete($key, group: 'options');
            \wp_generate_password(
                12,
                special_chars: false,
            );
            wp_cache_delete($key, 'options');
            wp_cache_delete($key, $flag ? GROUP_A : GROUP_B);
            get_option('name', default_value: false);
            $cache->wp_cache_delete(key: 1);
            Cache::wp_cache_delete(key: 1);
            wp_safe_redirect(admin_url(path: 'index.php'));
            PHP;

        self::assertSame(
            ['2 wp_cache_delete(group:)', '3 wp_generate_password(special_chars:)'],
            self::namedArgumentCalls($code),
        );
    }

    /** @return list<string> */
    private static function phpFiles(string $path): array
    {
        if (is_file($path)) {
            return [$path];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            $path,
            FilesystemIterator::SKIP_DOTS,
        ));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /**
     * Calls to a replaceable function that name an argument, as "line function(name:)".
     *
     * @return list<string>
     */
    private static function namedArgumentCalls(string $code): array
    {
        $tokens = token_get_all($code);
        $count = count($tokens);
        $calls = [];
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)) {
                continue;
            }
            $name = strtolower(ltrim($token[1], '\\'));
            if (!str_starts_with($name, 'wp_cache_') && !in_array($name, self::PLUGGABLE, true)) {
                continue;
            }
            $open = self::skipBlank($tokens, $i + 1, 1);
            $before = $tokens[self::skipBlank($tokens, $i - 1, -1)] ?? null;
            $before = is_array($before) ? $before[0] : $before;
            $is_function_call = !in_array(
                $before,
                [T_FUNCTION, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW],
                true,
            );
            if (($tokens[$open] ?? null) !== '(' || !$is_function_call) {
                continue;
            }
            $names = self::argumentNames($tokens, $open);
            if ($names !== []) {
                $calls[] = $token[2] . ' ' . $name . '(' . implode(',', $names) . ')';
            }
        }

        return $calls;
    }

    /**
     * Names given to the arguments of the call whose parenthesis opens at $open, nested calls left out.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     * @return list<string>
     */
    private static function argumentNames(array $tokens, int $open): array
    {
        $names = [];
        $depth = 0;
        $count = count($tokens);
        for ($i = $open; $i < $count; $i++) {
            $token = $tokens[$i];
            $text = is_array($token) ? $token[1] : $token;
            if (in_array($text, ['(', '[', '{'], true)) {
                $depth++;
                continue;
            }
            if (in_array($text, [')', ']', '}'], true)) {
                $depth--;
                if ($depth === 0) {
                    break;
                }
                continue;
            }
            if ($depth !== 1 || !is_array($token) || $token[0] !== T_STRING) {
                continue;
            }
            // A name sits right after the opening parenthesis or a comma, and a single colon follows it.
            $previous = $tokens[self::skipBlank($tokens, $i - 1, -1)] ?? null;
            $next = $tokens[self::skipBlank($tokens, $i + 1, 1)] ?? null;
            if (in_array($previous, ['(', ','], true) && $next === ':') {
                $names[] = $token[1] . ':';
            }
        }

        return $names;
    }

    /**
     * Index of the first token from $index, moving by $step, that is not whitespace or a comment.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     */
    private static function skipBlank(array $tokens, int $index, int $step): int
    {
        while (
            isset($tokens[$index])
            && is_array($tokens[$index])
            && in_array($tokens[$index][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ) {
            $index += $step;
        }

        return $index;
    }
}
