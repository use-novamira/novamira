<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/**
 * Runs the compare-and-swap of the approval rows against a real MySQL database, once per connection character set.
 * Usage: php confirmation-swap-mysql.php <plugin root> <host> <port> <user> <password> <database>
 */

namespace {
    [, $root, $host, $port, $user, $password, $database] = $argv;

    define('ABSPATH', '/');
    mysqli_report(MYSQLI_REPORT_OFF);

    class wpdb
    {
        public string $options = 'novamira_test_swap_options';

        public function __construct(
            public mysqli $dbh,
        ) {}

        public function prepare(string $query, mixed ...$args): string
        {
            $index = 0;
            return (string) preg_replace_callback(
                '/%[is]/',
                function (array $m) use (&$index, $args): string {
                    $value = (string) $args[$index++];
                    return $m[0] === '%i'
                        ? '`' . str_replace('`', '``', $value) . '`'
                        : "'" . $this->dbh->real_escape_string($value) . "'";
                },
                $query,
            );
        }

        public function query(string $query): int|bool
        {
            return $this->dbh->query($query) === false ? false : $this->dbh->affected_rows;
        }

        public function get_var(string $query): ?string
        {
            $result = $this->dbh->query($query);
            $row = $result instanceof mysqli_result ? $result->fetch_row() : null;
            return is_array($row) && is_string($row[0]) ? $row[0] : null;
        }

        public function get_col_charset(string $table, string $column): string|false
        {
            $result = $this->dbh->query('SHOW FULL COLUMNS FROM `' . $table . '`');
            foreach ($result instanceof mysqli_result ? $result->fetch_all(MYSQLI_ASSOC) : [] as $row) {
                if ($row['Field'] === $column && is_string($row['Collation'])) {
                    return explode('_', $row['Collation'])[0];
                }
            }
            return false;
        }
    }
}

namespace Novamira\Confirmations {
    function database(): \wpdb
    {
        return $GLOBALS['wpdb'];
    }

    require $root . '/includes/confirmations/blocks.php';

    function stored(string $name): ?string
    {
        $wpdb = database();
        return $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name));
    }

    $out = [];
    foreach (['utf8mb4', 'latin1'] as $charset) {
        $dbh = new \mysqli($host, $user, $password, $database, (int) $port);
        $dbh->set_charset($charset);
        $wpdb = new \wpdb($dbh);
        $GLOBALS['wpdb'] = $wpdb;
        $dbh->query('DROP TABLE IF EXISTS `' . $wpdb->options . '`');
        $dbh->query(
            'CREATE TABLE `'
            . $wpdb->options
            . '` (option_name varchar(191) NOT NULL PRIMARY KEY, option_value longtext NOT NULL, autoload varchar(20))'
            . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci',
        );

        $waiting = serialize(['state' => 'pending_confirmation', 'summary' => 'Crème brûlée à 8 €']);
        $approved = serialize(['state' => 'approved', 'summary' => 'Crème brûlée à 8 €']);
        $other_case = serialize(['state' => 'pending_confirmation', 'summary' => 'CRÈME brûlée à 8 €']);

        insert_row('request', $waiting);
        $out[$charset] = [
            'reads_back' => stored('request') === $waiting,
            'other_value_refused' => !swap_row('request', $other_case, $approved),
            'swapped' => swap_row('request', $waiting, $approved),
            'holds_new_value' => stored('request') === $approved,
            'old_value_refused' => !swap_row('request', $waiting, $approved),
            'plain_swapped' => insert_row('header', 'open') && swap_row('header', 'open', 'decided:1'),
        ];
        $dbh->query('DROP TABLE IF EXISTS `' . $wpdb->options . '`');
        $dbh->close();
    }

    echo json_encode($out, JSON_THROW_ON_ERROR);
}
