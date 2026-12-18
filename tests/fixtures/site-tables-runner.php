<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/**
 * Child-process runner for SiteTablesTest: php site-tables-runner.php <plugin root>.
 */

if ($argc !== 2) {
    exit(2);
}

[, $root] = $argv;

const ABSPATH = '/tmp/';

$GLOBALS['filters'] = [];

function add_filter(string $hook, string $callback, int $priority = 10, int $accepted_args = 1): void
{
    $GLOBALS['filters'][$hook] = ['callback' => $callback, 'accepted_args' => $accepted_args];
}

/** A network whose database holds the tables of three sites. */
class wpdb
{
    /** @var list<string> */
    public array $tables = [
        'wp_posts',
        'wp_novamira_journal',
        'wp_2_posts',
        'wp_2_novamira_journal',
        'wp_2_novamira_bak_0123456789ab',
        'wp_2_novamira_chat_sessions',
        'wp_2_novamira_oauth_clients',
        'wp_2_novamiracle',
        'wp_20_novamira_journal',
        'wp_2xnovamira_journal',
    ];

    public function get_blog_prefix(int $site_id): string
    {
        return $site_id === 1 ? 'wp_' : 'wp_' . $site_id . '_';
    }

    public function esc_like(string $text): string
    {
        return addcslashes($text, '_%\\');
    }

    public function prepare(string $query, string $value): string
    {
        return str_replace('%s', "'" . $value . "'", $query);
    }

    /** @return list<string> */
    public function get_col(string $query): array
    {
        preg_match("/LIKE '(.*)'$/", $query, $matches);
        $pattern = '';
        $like = $matches[1];
        for ($i = 0, $length = strlen($like); $i < $length; $i++) {
            if ($like[$i] === '\\') {
                $pattern .= preg_quote($like[++$i], '/');
                continue;
            }
            $pattern .= match ($like[$i]) {
                '%' => '.*',
                '_' => '.',
                default => preg_quote($like[$i], '/'),
            };
        }

        return array_values(array_filter(
            $this->tables,
            static fn(string $table): bool => preg_match('/^' . $pattern . '$/', $table) === 1,
        ));
    }
}

$GLOBALS['wpdb'] = new wpdb();

require $root . '/includes/site-tables.php';

$filter = $GLOBALS['filters']['wpmu_drop_tables'];
$drop = static fn(mixed $tables, mixed $site_id): mixed => ($filter['callback'])($tables, $site_id);

echo json_encode([
    'accepted_args' => $filter['accepted_args'],
    'site_2' => $drop(['wp_2_posts'], 2),
    'site_2_as_text' => $drop(['wp_2_posts'], '2'),
    'already_listed' => $drop(['wp_2_posts', 'wp_2_novamira_journal'], 2),
    'site_3' => $drop(['wp_3_posts'], 3),
    'not_a_list' => $drop('wp_2_posts', 2),
    'no_site' => $drop(['wp_2_posts'], null),
]);
