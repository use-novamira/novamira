<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/**
 * Child-process runner for UploadLinkTest: php upload-link-runner.php <plugin root>.
 */

if ($argc !== 2) {
    exit(2);
}

[, $root] = $argv;

require __DIR__ . '/read-mode-stubs.php';

class WP_User
{
    public function __construct(
        public int $ID,
    ) {}
}

/** The users of the site, by id, and whether each is an administrator. */
$GLOBALS['users'] = [7 => true, 8 => false];
$GLOBALS['current_user'] = 7;

function get_current_user_id(): int
{
    return $GLOBALS['current_user'];
}

function get_user_by(string $field, int|string $value): WP_User|false
{
    return $field === 'id' && array_key_exists((int) $value, $GLOBALS['users']) ? new WP_User((int) $value) : false;
}

function user_can(int|WP_User $user, string $capability): bool
{
    $id = $user instanceof WP_User ? $user->ID : $user;
    return $capability === 'manage_options' && ($GLOBALS['users'][$id] ?? false) === true;
}

function rest_url(string $path = ''): string
{
    return 'https://example.test/wp-json/' . $path;
}

function wp_json_encode(mixed $value, int $flags = 0): string|false
{
    return json_encode($value, $flags);
}

require $root . '/includes/helpers.php';
require $root . '/includes/upload-link.php';
require $root . '/includes/abilities/create-upload-link.php';

/** @param array<string, mixed> $changes */
function test_token(array $changes = []): string
{
    $payload = [
        'path' => '/tmp/novamira-upload-link-test.bin',
        'expires_at' => time() + 600,
        'max_bytes' => 10,
        'overwrite' => false,
        'create_directories' => true,
        'nonce' => str_repeat('a', 32),
        'user_id' => 7,
    ];
    foreach ($changes as $key => $value) {
        if ($value === null) {
            unset($payload[$key]);
            continue;
        }
        $payload[$key] = $value;
    }

    return (string) novamira_sign_upload_payload($payload);
}

/** The error a token is refused with, or '' when it is accepted. */
function test_refusal(string $token): string
{
    $result = novamira_verify_upload_token($token);
    return $result instanceof WP_Error ? $result->get_error_code() : '';
}

$out = [];

$created = novamira_create_upload_link(['path' => sys_get_temp_dir() . '/novamira-upload-link-test.bin']);
$out['created'] = test_export($created);
if (is_array($created)) {
    $body = explode('.', $created['upload_token'])[0];
    $out['created_payload'] = json_decode((string) novamira_base64url_decode($body), associative: true);
    $out['created_token_accepted'] = test_refusal($created['upload_token']);
}

$token = test_token();
$out['administrator'] = test_refusal($token);

$GLOBALS['users'][7] = false;
$out['no_longer_administrator'] = test_refusal($token);
$GLOBALS['users'][7] = true;
$out['administrator_again'] = test_refusal($token);

unset($GLOBALS['users'][7]);
$out['deleted'] = test_refusal($token);
$GLOBALS['users'][7] = true;

$out['never_administrator'] = test_refusal(test_token(['user_id' => 8]));
$out['no_user'] = test_refusal(test_token(['user_id' => null]));
$out['user_zero'] = test_refusal(test_token(['user_id' => 0]));
$out['user_as_text'] = test_refusal(test_token(['user_id' => '7']));
$out['expired'] = test_refusal(test_token(['expires_at' => time() - 1]));

// On a network, the people who manage Novamira are the super admins.
$GLOBALS['multisite'] = true;
$out['network_super_admin'] = test_refusal($token);
$GLOBALS['can_manage'] = false;
$out['network_not_super_admin'] = test_refusal($token);

echo json_encode($out);
