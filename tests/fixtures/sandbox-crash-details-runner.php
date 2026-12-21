<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

// Prints, as JSON, what the safe-mode notice of the Sandbox page makes of the crash details stored for each case.

define('ABSPATH', __DIR__ . '/');
define('NOVAMIRA_SANDBOX_DIR', '/srv/site/wp-content/novamira-sandbox/');

function get_site_option(string $name): mixed
{
    return $GLOBALS['runner_options'][$name] ?? false;
}

function esc_html(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES);
}

function esc_html__(string $text, string $domain): string
{
    return esc_html($text);
}

require dirname(__DIR__, 2) . '/includes/helpers.php';
require dirname(__DIR__, 2) . '/includes/sandbox-loader.php';

$cases = [
    'stored by the loader' => [
        'type' => 1,
        'message' => 'Call to undefined function <b>missing()</b>',
        'file' => '/srv/site/wp-content/novamira-sandbox/shop-tweaks.php',
        'line' => 12,
        'sandbox_file' => '/srv/site/wp-content/novamira-sandbox/shop-tweaks.php',
    ],
    'exit while loading' => [
        'type' => 0,
        'message' => 'Sandbox file terminated PHP during loading.',
        'file' => '/srv/site/wp-content/novamira-sandbox/redirect.php',
        'line' => 0,
        'sandbox_file' => '/srv/site/wp-content/novamira-sandbox/redirect.php',
    ],
    'outside the folder as stored' => ['sandbox_file' => '/var/real/sandbox/linked.php'],
    'nothing stored' => false,
    'not an array' => 'broken',
];

$results = [];
foreach ($cases as $label => $stored) {
    $GLOBALS['runner_options'] = [NOVAMIRA_SANDBOX_CRASH_OPTION => $stored];
    $details = novamira_sandbox_crash_details();
    $results[$label] = ['details' => $details, 'html' => novamira_sandbox_crash_details_html($details)];
}

echo json_encode($results);
