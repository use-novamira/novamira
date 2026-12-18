<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/**
 * Child-process runner for ExecutePhpOutputTest: php execute-php-output-runner.php <plugin root>.
 */

if ($argc !== 2) {
    exit(2);
}

[, $root] = $argv;

require __DIR__ . '/read-mode-stubs.php';

define('NOVAMIRA_MAX_EXECUTION_TIME', 30);

require $root . '/includes/abilities/execute-php.php';

/**
 * Runs code as the ability does inside a request that has its own output buffer, and says what came back, what
 * stayed in the request's buffer, and whether the request's buffer is still the innermost one.
 *
 * @return array{output: mixed, success: mixed, in_request: string, levels: int}
 */
function test_run(string $code): array
{
    $before = ob_get_level();
    ob_start();
    $result = novamira_execute_php(['code' => $code]);
    $levels = ob_get_level() - $before;
    $in_request = '';
    while (ob_get_level() > $before) {
        $in_request = (string) ob_get_clean() . $in_request;
    }

    return [
        'output' => is_array($result) ? $result['output'] : null,
        'success' => is_array($result) ? $result['success'] : null,
        'in_request' => $in_request,
        'levels' => $levels,
    ];
}

echo json_encode([
    'plain' => test_run('echo "hello"; return 1;'),
    'opens_one' => test_run('echo "A"; ob_start(); echo "B";'),
    'opens_two' => test_run('echo "A"; ob_start(); echo "B"; ob_start(); echo "C";'),
    'throws_inside_one' => test_run('echo "A"; ob_start(); echo "B"; throw new RuntimeException("stop");'),
    'closes_its_own' => test_run('ob_start(); echo "hidden"; ob_end_clean(); echo "shown";'),
    'closes_one_too_many' => test_run('echo "A"; ob_end_clean(); echo "B";'),
]);
