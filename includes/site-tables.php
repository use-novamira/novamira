<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit();
}

/**
 * When a site of a network is deleted, WordPress drops the tables it knows for that site and asks which others belong
 * to it. Novamira names its own: the AI change history and the copies it keeps, the Chat conversations, the OAuth
 * tables. They are found by name, under the prefix of that site, so one made by a later version is covered too.
 *
 * @param mixed $tables The tables WordPress is about to drop.
 * @param mixed $site_id The site being deleted.
 * @return mixed
 */
function novamira_tables_of_deleted_site(mixed $tables, mixed $site_id = null): mixed
{
    if (!is_array($tables) || !is_numeric($site_id)) {
        return $tables;
    }
    // @mago-expect lint:no-global -- $wpdb is WordPress' database handle.
    global $wpdb;

    /** @var wpdb $wpdb */
    $query = $wpdb->prepare(
        'SHOW TABLES LIKE %s',
        $wpdb->esc_like($wpdb->get_blog_prefix((int) $site_id) . 'novamira_') . '%',
    );
    if (!is_string($query)) {
        return $tables;
    }
    // @mago-expect analysis:mixed-assignment
    foreach ($wpdb->get_col($query) as $table) {
        if (!is_string($table) || in_array($table, $tables, strict: true)) {
            continue;
        }
        $tables[] = $table;
    }

    return $tables;
}

add_filter('wpmu_drop_tables', callback: 'novamira_tables_of_deleted_site', priority: 10, accepted_args: 2);
