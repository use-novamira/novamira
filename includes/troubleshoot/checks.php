<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Novamira\Troubleshoot\Checks;

use Novamira\OAuth\Repositories\ClientRepository;

if (!defined('ABSPATH')) {
    exit();
}

const HTTP_TIMEOUT = 5;

/**
 * Options for the self-probe HTTP requests. TLS verification stays on for public sites; on a
 * local-only HTTPS host (self-signed or local-CA certs, see novamira_likely_self_signed_https)
 * it is relaxed, otherwise every probe would fail on the certificate instead of testing anything.
 *
 * @return array{timeout: int, sslverify: bool}
 */
function http_options(): array
{
    return ['timeout' => HTTP_TIMEOUT, 'sslverify' => !\novamira_likely_self_signed_https()];
}

/**
 * Run the diagnostics in dependency order. Failed prerequisites (abilities, transport, schema)
 * mark the checks that depend on them as skipped instead of piling redundant failures onto the
 * report.
 *
 * $method scopes the report to the connection method being troubleshot: 'oauth' drops the
 * Application Passwords check, 'password' drops the OAuth-only checks (and, with them, their
 * outbound probes). Null runs everything. Abilities, transport, permalinks, and anonymous REST
 * apply to both methods.
 *
 * @return list<array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string}>
 */
function run_all(?string $method = null): array
{
    $include_oauth = $method !== 'password';
    $include_password = $method !== 'oauth';

    $results = [];

    $abilities = check_abilities();
    $results[] = $abilities;
    $results[] = $abilities['status'] === 'ok'
        ? check_own_abilities()
        : skipped('own_abilities', __('Novamira abilities', domain: 'novamira'), $abilities);

    $transport = check_transport();
    $results[] = $transport;

    $results[] = check_permalinks();

    $results[] = check_rest_reachable();

    $results[] = check_security_edge();

    if ($include_oauth) {
        $schema = check_schema();
        $results[] = $schema;

        // With abilities off the OAuth endpoints are not registered at all (see
        // Novamira\OAuth\boot), so the probes would only restate that failure.
        $oauth_ok = $abilities['status'] !== 'fail' && $transport['status'] !== 'fail' && $schema['status'] !== 'fail';
        $discovery_headers = [];
        $discovery = $oauth_ok
            ? check_discovery($discovery_headers)
            : skipped('discovery', __('OAuth discovery', domain: 'novamira'), $abilities, $transport, $schema);
        $results[] = $discovery;

        $results[] = $oauth_ok
            ? check_registration()
            : skipped(
                'registration',
                __('OAuth client registration', domain: 'novamira'),
                $abilities,
                $transport,
                $schema,
            );

        $results[] = $oauth_ok && $discovery['status'] === 'ok'
            ? check_bot_filter()
            : skipped(
                'bot_filter',
                __('Hosting bot filter', domain: 'novamira'),
                $abilities,
                $transport,
                $schema,
                $discovery,
            );

        $results[] = $schema['status'] !== 'fail'
            ? check_limits()
            : skipped('limits', __('Registration limits', domain: 'novamira'), $schema);

        $results[] = check_environment($discovery_headers);
    }

    if ($include_password) {
        $results[] = check_app_passwords();
    }

    return $results;
}

/** @return array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string} */
function check_abilities(): array
{
    $label = __('AI Abilities', domain: 'novamira');
    if (\novamira_is_enabled()) {
        return ok(
            'abilities',
            $label,
            __('AI Abilities are turned on; the MCP endpoints are registered.', domain: 'novamira'),
        );
    }
    return fail(
        'abilities',
        $label,
        __(
            'AI Abilities are turned off, so no MCP endpoint exists and every client sees an empty or missing server.',
            domain: 'novamira',
        ),
        __(
            'Turn on AI Abilities in Step 1 of the Configuration page, then run these checks again.',
            domain: 'novamira',
        ),
    );
}

/**
 * The abilities every AI client needs from Novamira, in read mode too: neither the Features screen nor the
 * Abilities Hub can turn them off, so one that is missing was removed or never registered.
 */
const REQUIRED_ABILITIES = [
    'novamira/agent-context',
    'novamira/skill-get',
    'novamira-mcp-adapter/discover-abilities',
    'novamira-mcp-adapter/get-ability-info',
    'novamira-mcp-adapter/execute-ability',
];

/**
 * Whether Novamira's own abilities are in the WordPress abilities registry. AI Abilities can be turned on,
 * with the MCP endpoints registered, while another plugin removes or changes what Novamira registers: the
 * client then connects and finds no Novamira tools, and nothing on the client side can fix that.
 *
 * @return array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string}
 */
function check_own_abilities(): array
{
    $label = __('Novamira abilities', domain: 'novamira');
    // In read mode the registry is swept when a surface is entered: sweep it here too, so the check sees
    // what an AI client would.
    if (function_exists('novamira_enforce_read_mode_registry')) {
        \novamira_enforce_read_mode_registry();
    }
    $missing = [];
    foreach (REQUIRED_ABILITIES as $name) {
        if (function_exists('wp_has_ability') && \wp_has_ability($name)) {
            continue;
        }
        $missing[] = $name;
    }
    if ($missing === []) {
        return ok(
            'own_abilities',
            $label,
            __('The abilities every AI client needs from Novamira are registered.', domain: 'novamira'),
        );
    }

    return fail(
        'own_abilities',
        $label,
        sprintf(
            /* translators: %s: comma-separated list of ability names */
            __(
                'AI Abilities are turned on, but these Novamira abilities are missing from the WordPress abilities registry: %s. An AI client can connect and still find no Novamira tools. The cause is on this site, not in the client.',
                domain: 'novamira',
            ),
            implode(', ', $missing),
        ),
        function_exists('novamira_is_read_mode') && \novamira_is_read_mode()
            ? __(
                'Read Mode is on. Turn it off under Novamira > Read Mode and run these checks again: if this check then passes, another plugin is changing the abilities Novamira registers. Send this report to Novamira support and name the plugins you installed or updated recently.',
                domain: 'novamira',
            )
            : __(
                'Another plugin is removing the abilities Novamira registers, or stopping them from registering. Turn off the plugins you installed or updated recently, one at a time, and run these checks again. Send this report to Novamira support and name those plugins.',
                domain: 'novamira',
            ),
    );
}

/** @return array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string} */
// $action names a symptom key the UI can jump to (a report row's "Open the fix below" button),
// so a remedy that lives inside a symptom branch is one click away instead of a scavenger hunt.
// One positional parameter per key of the fixed result shape; an options array would just
// re-implement the shape without the type safety.
// @mago-expect lint:excessive-parameter-list
function result(
    string $id,
    string $status,
    string $label,
    string $message,
    string $remedy = '',
    string $action = '',
    string $copy = '',
): array {
    return [
        'id' => $id,
        'status' => $status,
        'label' => $label,
        'message' => $message,
        'remedy' => $remedy,
        'action' => $action,
        'copy' => $copy,
    ];
}

/** @return array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string} */
function ok(string $id, string $label, string $message): array
{
    return result($id, status: 'ok', label: $label, message: $message);
}

/** @return array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string} */
// Mirrors result(): one positional parameter per key of the fixed result shape.
// @mago-expect lint:excessive-parameter-list
function warn(
    string $id,
    string $label,
    string $message,
    string $remedy = '',
    string $action = '',
    string $copy = '',
): array {
    return result(
        $id,
        status: 'warning',
        label: $label,
        message: $message,
        remedy: $remedy,
        action: $action,
        copy: $copy,
    );
}

/** @return array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string} */
// Mirrors result(): one positional parameter per key of the fixed result shape.
// @mago-expect lint:excessive-parameter-list
function fail(
    string $id,
    string $label,
    string $message,
    string $remedy = '',
    string $action = '',
    string $copy = '',
): array {
    return result($id, status: 'fail', label: $label, message: $message, remedy: $remedy, action: $action, copy: $copy);
}

/** @return array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string} */
function info(string $id, string $label, string $message, string $remedy = ''): array
{
    return result($id, status: 'info', label: $label, message: $message, remedy: $remedy);
}

/**
 * A skipped entry naming the failed prerequisite(s), so the report explains the gap instead of
 * silently shortening.
 *
 * @param array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string} ...$failed
 * @return array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string}
 */
function skipped(string $id, string $label, array ...$failed): array
{
    $names = [];
    foreach ($failed as $f) {
        if ($f['status'] !== 'fail') {
            continue;
        }
        $names[] = $f['label'];
    }
    return result(
        $id,
        status: 'skipped',
        label: $label,
        message: sprintf(
            /* translators: %s: comma-separated list of failed prerequisite check names */
            __('Skipped: fix "%s" first.', domain: 'novamira'),
            implode('", "', $names),
        ),
    );
}

/** @return array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string} */
function check_transport(): array
{
    $label = __('Secure transport', domain: 'novamira');
    if (\novamira_oauth_transport_allowed()) {
        return ok(
            'transport',
            $label,
            __(
                'The site is served over HTTPS (or is a local dev environment), so both connection methods are available.',
                domain: 'novamira',
            ),
        );
    }
    return fail(
        'transport',
        $label,
        __(
            'This site is served over plain HTTP on a non-local environment. Novamira does not register any OAuth endpoint here, because authorization codes and tokens would travel in cleartext.',
            domain: 'novamira',
        ),
        __(
            'Serve the site over HTTPS. Application Passwords are equally unavailable on plain HTTP.',
            domain: 'novamira',
        ),
    );
}

/** @return array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string} */
function check_permalinks(): array
{
    $label = __('Permalink structure', domain: 'novamira');
    $structure = (string) get_option('permalink_structure', default_value: '');
    if ($structure !== '') {
        return ok(
            'permalinks',
            $label,
            __(
                'Pretty permalinks are enabled; MCP and OAuth URLs use the standard /wp-json/ path form.',
                domain: 'novamira',
            ),
        );
    }
    return warn(
        'permalinks',
        $label,
        __(
            'Permalinks are set to "Plain", so MCP URLs take the index.php?rest_route= form. Connections can work this way, but strictly spec-compliant clients can fail OAuth discovery on it, and path-based cache/WAF rules on managed hosts do not recognize these URLs as API traffic.',
            domain: 'novamira',
        ),
        sprintf(
            /* translators: %s: permalink settings URL */
            __(
                'Switch to "Post name" under %s, then reconnect your AI client. A client that refreshes its token on the first 401 recovers by itself; one that does not needs a manual reconnect.',
                domain: 'novamira',
            ),
            admin_url('options-permalink.php'),
        ),
    );
}

/**
 * Names the guard that is stopping the OAuth installer from ever running.
 *
 * The installer is not tied to activation: `boot()` in includes/oauth/bootstrap.php calls
 * `Schema\maybe_install()` on every request, but only after both of its guards pass. When either one
 * returns false the installer is never reached, and no amount of reactivating changes that.
 *
 * @return string|null The guard that is blocking the installer, or null when both guards pass and
 *                     the missing tables point at the installer itself.
 */
function schema_blocked_reason(): ?string
{
    if (!\novamira_is_enabled()) {
        return __(
            'AI Abilities are turned off, or locked to a domain other than this one, so the OAuth installer never runs. See the "AI Abilities" check above.',
            domain: 'novamira',
        );
    }
    if (!\novamira_oauth_transport_allowed()) {
        return __(
            'This site is not served over HTTPS, so OAuth is switched off here and its installer never runs. See the "Secure transport" check above.',
            domain: 'novamira',
        );
    }
    return null;
}

/**
 * The installer's own definition of a complete OAuth schema, loaded on demand.
 *
 * checks.php is loaded on every request; includes/oauth/schema.php is loaded by
 * Novamira\OAuth\boot(), which returns before that when the abilities or transport gate is closed —
 * exactly the sites this page is opened on. Loading it here keeps the required tables and columns a
 * single source of truth rather than a copy that can drift from the CREATE TABLE statements.
 *
 * The file declares definitions and functions only. Its garbage-collection schedule is registered
 * by boot() through Schema\schedule_gc(), so reading a definition from here cannot leave a
 * scheduled event behind on a site whose OAuth endpoints are switched off.
 */
function require_schema_definition(): void
{
    if (function_exists('Novamira\\OAuth\\Schema\\required_columns')) {
        return;
    }
    require_once dirname(__DIR__) . '/oauth/schema.php';
}

/**
 * The storage result for an install whose six tables all exist.
 *
 * A table can exist and still be missing a column a later schema version added. Every insert that
 * names the column is then refused while the reads that do not name it keep answering, so new
 * clients cannot register while the ones already connected work — and a check that only counts
 * table names calls that healthy. A table the database would not describe is not evidence of
 * either: it is reported as unverified rather than as installed.
 *
 * @param array{missing: array<string, list<string>>, unreadable: list<string>} $report
 * @return array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string}
 */
function schema_columns_result(string $label, string $prefix, array $report): array
{
    if ($report['unreadable'] !== []) {
        return fail(
            'schema',
            $label,
            sprintf(
                /* translators: %s: comma-separated list of database table names */
                __(
                    'The OAuth storage could not be verified: the database did not describe %s, so whether its columns are complete is unknown.',
                    domain: 'novamira',
                ),
                implode(', ', $report['unreadable']),
            ),
            __(
                'Look in the PHP error log for the database error behind it, then run these checks again. A database that answers again reports the storage as installed or names what is missing.',
                domain: 'novamira',
            ),
        );
    }
    if ($report['missing'] === []) {
        return ok('schema', $label, __('The OAuth tables are installed.', domain: 'novamira'));
    }

    $described = [];
    foreach ($report['missing'] as $suffix => $columns) {
        $described[] = $prefix . $suffix . ' (' . implode(', ', $columns) . ')';
    }
    // Which step breaks depends on the table: a clients table that cannot take the row refuses the
    // registration itself, while any other incomplete table lets registration through and fails at
    // the step that writes to it. The reason a broken connection has to be made again differs the
    // same way.
    $clients_incomplete = array_key_exists('clients', $report['missing']);
    $symptom = $clients_incomplete
        ? __(
            'No AI client can register on this site, while clients that connected before those columns were added keep working.',
            domain: 'novamira',
        )
        : __(
            'Registering an AI client still succeeds, but the sign-in step that writes to the incomplete table fails, so the connection cannot complete.',
            domain: 'novamira',
        );
    $reconnect = $clients_incomplete
        ? __(
            'a client ID handed out while the table was incomplete was never stored, so that connection cannot recover on its own.',
            domain: 'novamira',
        )
        : __('a sign-in that failed part-way does not resume on its own.', domain: 'novamira');

    return fail(
        'schema',
        $label,
        sprintf(
            /* translators: 1: list of database tables, each followed by the columns it is missing; 2: which step fails */
            __('The OAuth tables are installed but incomplete: %1$s. %2$s', domain: 'novamira'),
            implode('; ', $described),
            $symptom,
        ),
        sprintf(
            /* translators: %s: why an AI connection made while the storage was incomplete has to be made again */
            __(
                'Novamira could not add the missing column(s), which usually means the WordPress database user may not ALTER tables. 1. Send the message below to your hosting support: it contains the exact SQL that adds the missing column(s), or it asks them to grant the ALTER privilege to the WordPress database user instead. 2. Once they have done either, run these checks again: SQL they ran takes effect immediately, and with ALTER granted this check adds the columns itself. 3. Once this check passes, remove the AI connector from your AI client and add it again: %s',
                domain: 'novamira',
            ),
            $reconnect,
        ),
        copy: schema_repair_request($prefix, $report['missing']),
    );
}

/**
 * The statements that add the columns an incomplete install is missing, one per column.
 *
 * Built from the installer's own definitions — Schema\table_definitions() through
 * Schema\declared_column(), assembled by Schema\add_column_statement() — and never written out
 * here, so what an administrator hands to a host is exactly what Novamira would have run itself and
 * cannot drift from it. A column its statement does not declare gets no statement rather than a
 * guessed one.
 *
 * @param array<string, list<string>> $missing Table suffix => the required columns it does not have.
 * @return list<string>
 */
function schema_repair_statements(string $prefix, array $missing): array
{
    $definitions = \Novamira\OAuth\Schema\table_definitions($prefix);
    $statements = [];
    foreach ($missing as $suffix => $columns) {
        if (!array_key_exists($suffix, $definitions)) {
            continue;
        }
        foreach ($columns as $column) {
            $declared = \Novamira\OAuth\Schema\declared_column($definitions[$suffix], $column);
            if ($declared === null) {
                continue;
            }
            $statements[] = \Novamira\OAuth\Schema\add_column_statement($prefix . $suffix, $declared) . ';';
        }
    }

    return $statements;
}

/**
 * A message ready to send to hosting support for an incomplete OAuth storage: what is
 * wrong in plain terms, the exact statements that repair it, and the alternative of granting ALTER
 * so Novamira repairs it itself. The same pattern as the bot-filter check's support message.
 *
 * @param array<string, list<string>> $missing Table suffix => the required columns it does not have.
 */
function schema_repair_request(string $prefix, array $missing): string
{
    $paragraphs = [
        sprintf(
            /* translators: %s: site URL */
            __(
                'Hello, my WordPress site %s runs Novamira, a plugin that lets AI clients (Claude, ChatGPT and similar services) connect to the site through OAuth. Some of its database tables are missing columns, because the WordPress database user was not allowed to ALTER them, so AI clients cannot finish connecting.',
                domain: 'novamira',
            ),
            home_url(),
        ),
    ];
    $statements = schema_repair_statements($prefix, $missing);
    if ($statements === []) {
        $paragraphs[] = __(
            'Could you grant the ALTER privilege on the WordPress database to the WordPress database user? Novamira then adds the missing columns itself the next time an AI client registers or its Troubleshoot checks run. Thank you.',
            domain: 'novamira',
        );
        return implode("\n\n", $paragraphs);
    }

    $paragraphs[] = __('Could you run these statements on the WordPress database?', domain: 'novamira');
    $paragraphs[] = implode("\n", $statements);
    $paragraphs[] = __(
        'Alternatively, grant the ALTER privilege on the WordPress database to the WordPress database user: Novamira then adds the missing columns itself the next time an AI client registers or its Troubleshoot checks run. Thank you.',
        domain: 'novamira',
    );

    return implode("\n\n", $paragraphs);
}

/** @return array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string} */
function check_schema(): array
{
    $label = __('OAuth storage', domain: 'novamira');
    // @mago-expect lint:no-global
    global $wpdb;
    /** @var \wpdb $wpdb */
    require_schema_definition();
    $prefix = $wpdb->prefix . 'novamira_oauth_';
    if (\Novamira\OAuth\Schema\tables_installed($prefix)) {
        // A column the installer could not add is added here if the database now allows it — this
        // page runs for administrators only, and the repair can only add columns. The report is
        // taken again afterwards so the result describes the storage as it is now, not as it was.
        $report = \Novamira\OAuth\Schema\repair_missing_columns($prefix);
        if ($report['missing'] !== []) {
            $report = \Novamira\OAuth\Schema\column_report($prefix);
        }
        return schema_columns_result($label, $prefix, $report);
    }
    $blocked_reason = schema_blocked_reason();
    if ($blocked_reason !== null) {
        return fail(
            'schema',
            $label,
            $blocked_reason,
            __('Resolve the check named above, then run these checks again.', domain: 'novamira'),
        );
    }

    return fail(
        'schema',
        $label,
        __('The OAuth tables are missing, so no OAuth client can register or authenticate.', domain: 'novamira'),
        __(
            'AI Abilities are on and this site is served over HTTPS, so the installer runs on every request and the tables should exist. Look in the PHP error log for the database error it hit, then run these checks again. Reactivating Novamira runs the same installer and will not help on its own.',
            domain: 'novamira',
        ),
    );
}

/** @return array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string} */
function check_rest_reachable(): array
{
    $label = __('Anonymous REST API', domain: 'novamira');
    $response = wp_remote_get(rest_url(), http_options());
    if (is_wp_error($response)) {
        return fail(
            'rest',
            $label,
            sprintf(
                /* translators: %s: HTTP error message */
                __('The site could not fetch its own REST index: %s', domain: 'novamira'),
                $response->get_error_message(),
            ),
            __(
                'On a public site, ask your host why the server cannot reach its own public URL (loopback requests may be blocked).',
                domain: 'novamira',
            ),
        );
    }
    $code = (int) wp_remote_retrieve_response_code($response);
    if ($code === 401 || $code === 403) {
        return fail(
            'rest',
            $label,
            sprintf(
                /* translators: %d: HTTP status code */
                __(
                    'The REST API answers anonymous requests with HTTP %d. A security plugin is likely restricting REST access to logged-in users, which also blocks the OAuth registration step AI clients perform.',
                    domain: 'novamira',
                ),
                $code,
            ),
            __(
                'In your security plugin, do not require a prior login for the WordPress REST API (/wp-json/ and its subpaths). Do not cache or redirect those paths, serve bot challenges, JavaScript or CAPTCHA checks, block requests by IP reputation or bot score, or apply rate limits that reject these requests (403 or 429). Keep SQL injection, XSS, exploit-signature inspection, and every other protection active, then run these checks again.',
                domain: 'novamira',
            ),
        );
    }
    if ($code !== 200) {
        return warn(
            'rest',
            $label,
            sprintf(
                /* translators: %d: HTTP status code */
                __('The REST index answered HTTP %d instead of 200.', domain: 'novamira'),
                $code,
            ),
        );
    }
    return ok('rest', $label, __('The REST API answers anonymous requests.', domain: 'novamira'));
}

/**
 * Normalize a wp_remote_* headers value (array or CaseInsensitiveDictionary) into a flat
 * lowercase-keyed string map.
 *
 * @return array<string, string>
 */
function normalize_headers(mixed $raw): array
{
    if (is_object($raw) && method_exists($raw, 'getAll')) {
        // @mago-expect analysis:mixed-assignment
        $raw = $raw->getAll();
    }
    if (!is_array($raw)) {
        return [];
    }
    $headers = [];
    /** @var mixed $value */
    foreach ($raw as $name => $value) {
        if (is_array($value)) {
            $value = implode(', ', array_map(static fn(mixed $v): string => is_scalar($v) ? (string) $v : '', $value));
        }
        if (!is_scalar($value)) {
            continue;
        }
        $headers[strtolower((string) $name)] = (string) $value;
    }
    return $headers;
}

/**
 * @param array<string, string> $headers Filled with the last discovery response's headers, for
 *                                       the environment check.
 * @return array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string}
 */
function check_discovery(array &$headers, string $root = ABSPATH): array
{
    $label = __('OAuth discovery', domain: 'novamira');
    // Single source for the URL set, shared with the request handler (endpoints/discovery.php). URLs
    // are absolute (origin + path), never home_url($path), so a subdirectory is not prepended twice.
    // The advertised protected-resource URL is required; the authorization-server document is
    // reachable through several interchangeable forms, so its group only fails when they all do.
    $probes = \Novamira\OAuth\Endpoints\Discovery\discovery_probes(
        \Novamira\OAuth\issuer(),
        \Novamira\OAuth\resource_identifier(),
    );

    // group => whether any member answered; group => a failure to report if none did.
    $group_satisfied = [];
    $group_failure = [];

    foreach ($probes as $probe) {
        $outcome = probe_discovery_document($probe, $label, $headers, $root);
        if ($outcome['ok']) {
            if ($probe['group'] !== '') {
                $group_satisfied[$probe['group']] = true;
            }
            continue;
        }
        if ($probe['requirement'] === 'required') {
            return $outcome['failure'] ?? discovery_generic_failure($label);
        }
        if ($probe['requirement'] === 'any') {
            $group_satisfied[$probe['group']] ??= false;
            if ($outcome['failure'] !== null) {
                $group_failure[$probe['group']] ??= $outcome['failure'];
            }
        }

        // 'optional' probes never fail discovery.
    }

    foreach ($group_satisfied as $group => $satisfied) {
        if (!$satisfied) {
            return $group_failure[$group] ?? discovery_generic_failure($label);
        }
    }

    return ok(
        'discovery',
        $label,
        __(
            'The discovery documents answer with valid JSON on the paths this site advertises. Note: this probe runs from the server itself, so a firewall that blocks only external or datacenter IPs can still affect real AI clients.',
            domain: 'novamira',
        ),
    );
}

/**
 * Fetch one discovery URL and validate it: HTTP 200, an `application/json` content type (parameters
 * such as charset ignored), a JSON body, and the identifying field carrying this site's exact
 * resource or issuer. Failed responses carry useful cache/edge evidence too, so their headers are
 * captured before validation.
 *
 * @param array{url: string, field: string, expected: string, requirement: string, group: string, label: string} $probe
 * @param array<string, string> $headers
 * @return array{ok: bool, failure: ?array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string}}
 */
function probe_discovery_document(array $probe, string $label, array &$headers, string $root = ABSPATH): array
{
    // Redirects are NOT followed: a redirect on these URLs is itself the finding. Hosting platforms
    // (seen on WP Engine) ship edge rules that 301 the OAuth well-known paths to the homepage;
    // following the redirect would only report "200 but not JSON", while the redirect names the
    // actual problem and its owner.
    // WordPress recognizes JSON requests before loading plugins and keeps PHP diagnostics out of
    // their response body. This cannot repair a previously cached response or arbitrary plugin output.
    $response = wp_remote_get(
        $probe['url'],
        http_options()
        + [
            'redirection' => 0,
            'headers' => ['Accept' => 'application/json'],
        ],
    );
    if (is_wp_error($response)) {
        return [
            'ok' => false,
            'failure' => fail(
                'discovery',
                $label,
                sprintf(
                    /* translators: 1: discovery URL, 2: HTTP error message */
                    __('Fetching %1$s failed: %2$s', domain: 'novamira'),
                    $probe['url'],
                    $response->get_error_message(),
                ),
            ),
        ];
    }
    $headers = normalize_headers(wp_remote_retrieve_headers($response));
    $code = (int) wp_remote_retrieve_response_code($response);
    if ($code >= 300 && $code < 400) {
        return ['ok' => false, 'failure' => discovery_redirect_failure($probe, $label, $code, $response)];
    }
    $media_type = discovery_media_type(wp_remote_retrieve_header($response, header: 'content-type'));
    // @mago-expect analysis:mixed-assignment
    $body = json_decode(wp_remote_retrieve_body($response), associative: true);
    if ($code !== 200 || $media_type !== 'application/json' || !is_array($body)) {
        // Most specific evidence first. A .well-known/.htaccess missing the passthrough is a proven,
        // site-owner fix, so it wins even on a known host. A detected host does not prove its edge
        // produced the 403, so the hosting-support diagnosis also yields when the body shows PHP
        // generated the response; sending the owner to hosting for a fault on the site wastes a
        // support round-trip (see 0ee29b7 and #45).
        $failure = well_known_htaccess_failure($probe, $label, $code, $root);
        if (!has_php_diagnostic_output(discovery_body_prefix($response))) {
            $failure ??= discovery_edge_block_failure($probe['url'], $label, $code, detected_hosting());
        }
        $failure ??= discovery_response_failure($probe['url'], $label, $response);
        return ['ok' => false, 'failure' => $failure];
    }
    // The document must be ours: the identifying field present AND carrying the exact resource or
    // issuer this site advertises, so a stray OAuth document from another plugin is caught.
    if (($body[$probe['field']] ?? null) !== $probe['expected']) {
        return [
            'ok' => false,
            'failure' => fail(
                'discovery',
                $label,
                sprintf(
                    /* translators: 1: discovery URL, 2: JSON field name */
                    __(
                        '%1$s returned JSON whose "%2$s" field is missing or does not match this site. Another plugin may be serving its own OAuth metadata on this path.',
                        domain: 'novamira',
                    ),
                    $probe['url'],
                    $probe['field'],
                ),
            ),
        ];
    }
    return ['ok' => true, 'failure' => null];
}

/**
 * Report what the response actually establishes. A PHP diagnostic, a cached 404 and an HTML page
 * require different fixes. Never echo the response body: it may contain private paths or secrets.
 *
 * @param array<string, mixed> $response
 * @return array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string}
 */
function discovery_response_failure(string $url, string $label, array $response): array
{
    $code = (int) wp_remote_retrieve_response_code($response);
    $type = discovery_media_type(wp_remote_retrieve_header($response, header: 'content-type'));
    [$detail, $remedy] = discovery_response_problem($code, $type, discovery_body_prefix($response));

    $hits = discovery_cache_hits(normalize_headers(wp_remote_retrieve_headers($response)));
    if ($hits !== []) {
        $detail = implode(' ', [
            $detail,
            sprintf(
                /* translators: %s: names of HTTP headers reporting a cache hit */
                __('This response was served from cache (%s).', domain: 'novamira'),
                implode(', ', $hits),
            ),
        ]);
        $remedy .=
            ' '
            . __(
                'Purge the cached discovery URLs and exclude them from page caching, including their trailing-slash variants. Then rerun diagnostics on the original URLs.',
                domain: 'novamira',
            );
    }

    return fail(
        'discovery',
        $label,
        sprintf(
            /* translators: 1: discovery URL, 2: HTTP status code, 3: response diagnosis */
            __('%1$s answered HTTP %2$d. %3$s', domain: 'novamira'),
            $url,
            $code,
            $detail,
        ),
        $remedy,
    );
}

/**
 * The start of a response body with markup removed, enough to recognize PHP diagnostic output.
 *
 * @param array<array-key, mixed> $response
 */
function discovery_body_prefix(array $response): string
{
    return strip_tags(substr(wp_remote_retrieve_body($response), offset: 0, length: 4096));
}

/** Whether a body prefix opens with a PHP diagnostic, which proves PHP produced the response. */
function has_php_diagnostic_output(string $prefix): bool
{
    return (
        preg_match(
            '/\A\s*(?:PHP\s+)?(?:Deprecated|Warning|Notice|Fatal error|Parse error|Recoverable fatal error|Strict Standards):/i',
            $prefix,
        ) === 1
    );
}

/** @return array{string, string} Diagnosis and remedy, without any untrusted response content. */
function discovery_response_problem(int $code, string $type, string $prefix): array
{
    if (has_php_diagnostic_output($prefix)) {
        $detail = __(
            'PHP diagnostic output precedes the OAuth metadata, so the response is not valid JSON.',
            domain: 'novamira',
        );
        $remedy = __(
            'Check the PHP error log for the plugin or theme producing this output. Fix that error, or disable displaying PHP errors in HTTP responses while keeping error logging enabled.',
            domain: 'novamira',
        );
        return [$detail, $remedy];
    }
    if ($code !== 200) {
        $detail = __('The discovery endpoint did not return HTTP 200.', domain: 'novamira');
        $remedy = __(
            'Check that this exact URL reaches WordPress and is not replaced by an error page. Use the response status and hosting logs to identify the failing layer.',
            domain: 'novamira',
        );
        return [$detail, $remedy];
    }
    if ($type !== 'application/json') {
        $detail = __('The response Content-Type is not application/json.', domain: 'novamira');
        $remedy = __(
            'Check whether a plugin, redirect or hosting rule is serving a page instead of the OAuth metadata at this URL.',
            domain: 'novamira',
        );
        return [$detail, $remedy];
    }
    $detail = __('The response body is not a JSON object containing OAuth metadata.', domain: 'novamira');
    $remedy = __(
        'Check the PHP error log and any plugin that writes output into API responses. The entire response must be valid JSON.',
        domain: 'novamira',
    );
    return [$detail, $remedy];
}

/**
 * @param array<string, string> $headers
 * @return list<string>
 */
function discovery_cache_hits(array $headers): array
{
    $hits = [];
    foreach (['x-kinsta-cache', 'cf-cache-status', 'x-cache', 'x-litespeed-cache', 'x-proxy-cache'] as $name) {
        if (preg_match('/\bHIT\b/i', $headers[$name] ?? '') !== 1) {
            continue;
        }
        $hits[] = $name;
    }
    return $hits;
}

/**
 * Report a discovery URL swallowed by a physical `.well-known/` directory that carries its own
 * `.htaccess`.
 *
 * Hosts that validate SSL certificates or Cloudflare custom hostnames often create `.well-known/`
 * as a real directory in the document root. When that directory also holds an `.htaccess` with
 * `RewriteEngine On`, Apache stops inheriting the root rewrite rules inside it, so every request
 * under `/.well-known/` is answered by Apache alone (404 for a file that does not exist) and never
 * reaches `index.php`. The generic "cache or firewall" remedy sends the site owner to the wrong
 * party: the fix is a one-line passthrough in that same `.htaccess`, which is what the copyable
 * snippet carries.
 *
 * @param array{url: string, field: string, expected: string, requirement: string, group: string, label: string} $probe
 * @return ?array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string}
 */
function well_known_htaccess_failure(array $probe, string $label, int $code, string $root = ABSPATH): ?array
{
    $htaccess = rtrim($root, characters: '/') . '/.well-known/.htaccess';
    if (!is_file($htaccess)) {
        return null;
    }
    $contents = is_readable($htaccess) ? file_get_contents($htaccess) : false;
    if (is_string($contents) && has_discovery_passthrough($contents)) {
        return null;
    }
    $home_path = rtrim((string) parse_url(home_url(), PHP_URL_PATH), characters: '/');
    return fail(
        'discovery',
        $label,
        sprintf(
            /* translators: 1: discovery URL, 2: HTTP status code, 3: path of the .htaccess file */
            __(
                '%1$s answered HTTP %2$d. This site has a real .well-known directory with its own .htaccess file (%3$s). Apache does not apply the WordPress rewrite rules inside a directory that carries its own .htaccess, so requests under /.well-known/ are answered by the web server directly and never reach WordPress. AI clients cannot find the sign-in endpoints.',
                domain: 'novamira',
            ),
            $probe['url'],
            $code,
            $htaccess,
        ),
        __(
            'Add the lines below to that .htaccess file (via FTP or the hosting file manager), keeping everything already in it, then run these checks again. The rule only forwards the OAuth discovery URLs to WordPress; certificate validation files in the same directory keep being served as they are.',
            domain: 'novamira',
        ),
        copy: "RewriteEngine On\nRewriteRule ^(oauth-protected-resource|oauth-authorization-server|openid-configuration)(/.*)?$ "
        . $home_path
        . "/index.php [L]\n",
    );
}

/**
 * Whether a `.well-known/.htaccess` already forwards the OAuth discovery URLs to WordPress, so the
 * passthrough is not offered again when the failure lies elsewhere. Commented-out lines do not count.
 *
 * Only a rule shaped like the one well_known_htaccess_failure() suggests is recognized: its pattern
 * must match the bare `oauth-protected-resource` path (the name alone or as one branch of a group,
 * optionally anchored, optionally followed by an optional `(/.*)?` or `/?` sub-path), and its
 * destination must be exactly an `index.php` path, optionally followed by flags. Either may be
 * quoted, as Apache allows. A rule rewriting to `index.php.bak`, matching
 * `not-oauth-protected-resource`, or requiring a trailing slash does not forward the discovery URL
 * and must not hide the remedy.
 */
function has_discovery_passthrough(string $htaccess): bool
{
    $branch = '[\\w.\\\\-]+';
    $target =
        '(?:oauth-protected-resource|\\((?:\\?:)?(?:'
        . $branch
        . '\\|)*oauth-protected-resource(?:\\|'
        . $branch
        . ')*\\))';
    // Only suffixes that are themselves optional, so the bare discovery path still matches.
    $suffix = '(?:\\(/\\.\\*\\)\\?|/\\?)?\\$?';
    $pattern = '(["\']?)\\^?' . $target . $suffix . '\\1';
    $destination = '(["\']?)/?(?:[\\w.~%-]+/)*index\\.php\\2';
    $flags = '(?:[ \\t]+\\[[^\\]\\r\\n]*\\])?';

    return (
        preg_match(
            '#^[ \\t]*RewriteRule[ \\t]+' . $pattern . '[ \\t]+' . $destination . $flags . '[ \\t\\r]*$#im',
            $htaccess,
        ) === 1
    );
}

/**
 * The detected hosting environment, or null when the detector is not loaded.
 *
 * @return array{id: string, name: string, recommendation: 'oauth'|'password', edge: string}|null
 */
function detected_hosting(): ?array
{
    return class_exists(\Novamira\Hosting\Detector::class) ? \Novamira\Hosting\Detector::current() : null;
}

/**
 * Report a 403 on a discovery URL as a refusal by the hosting edge when the site runs on a host
 * whose security layer is known to block server-to-server OAuth traffic. A refusal at that layer
 * happens before the web server runs, so local rewrites and caches cannot change it and the remedy
 * points at hosting support. The caller only consults this once the local evidence is exhausted:
 * a `.well-known/.htaccess` missing the passthrough, or a body showing PHP produced the 403, is a
 * fault on the site itself and keeps its own diagnosis.
 *
 * @param array{id: string, name: string, recommendation: 'oauth'|'password', edge: string}|null $hosting
 * @return ?array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string}
 */
function discovery_edge_block_failure(string $url, string $label, int $code, ?array $hosting): ?array
{
    if ($code !== 403 || $hosting === null || $hosting['edge'] === '') {
        return null;
    }
    return fail(
        'discovery',
        $label,
        sprintf(
            /* translators: 1: discovery URL, 2: HTTP status code, 3: hosting provider name, 4: hosting edge/security layer name */
            __(
                '%1$s answered HTTP %2$d. This site runs on %3$s, which places %4$s in front of WordPress, and a 403 on this path typically comes from that layer refusing the request before WordPress runs. This probe runs from the server itself, so a browser or an AI client may be treated differently; an AI client that receives the same answer cannot find the sign-in endpoints. Rewrite rules in .htaccess and static files in /.well-known/ do not change a request refused at that layer.',
                domain: 'novamira',
            ),
            $url,
            $code,
            $hosting['name'],
            $hosting['edge'],
        ),
        $hosting['id'] === 'cloudflare'
            ? __(
                'Ask your hosting support, or whoever manages Cloudflare for this site, to keep /.well-known/oauth-* and the whole /wp-json/ path dynamic and uncached, with no redirects, bot challenges, JavaScript or CAPTCHA checks, IP-reputation or bot-score blocking, or rate limits that reject these requests (403 or 429). The change should be path-based, not User-Agent or IP-based. Keep SQL injection, XSS, exploit-signature inspection, and every other protection active, then run these checks again. For AI clients that support it, Application Password avoids this block.',
                domain: 'novamira',
            )
            : __(
                'Ask your hosting support to keep /.well-known/oauth-* and the whole /wp-json/ path dynamic and uncached, with no redirects, bot challenges, JavaScript or CAPTCHA checks, IP-reputation or bot-score blocking, or rate limits that reject these requests (403 or 429). The change should be path-based, not User-Agent or IP-based. Keep SQL injection, XSS, exploit-signature inspection, and every other protection active, then run these checks again. For AI clients that support it, Application Password avoids this block.',
                domain: 'novamira',
            ),
    );
}

/**
 * Report a redirect on a discovery URL, naming the layer that produced it.
 *
 * `wp_redirect()` stamps `X-Redirect-By` on everything it sends, so its presence proves the
 * redirect was decided by PHP inside this WordPress rather than by the web server, a CDN or a WAF.
 * The distinction decides who can fix it: an edge rule needs hosting support, while a redirect
 * plugin's rule is one the site owner removes themselves in wp-admin. Sending them to hosting for
 * a rule hosting cannot see costs a support round-trip and leaves the site broken, so each case
 * gets its own message and remedy.
 *
 * @param array{url: string, field: string, expected: string, requirement: string, group: string, label: string} $probe
 * @param array<array-key, mixed> $response
 * @return array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string}
 */
function discovery_redirect_failure(array $probe, string $label, int $code, array $response): array
{
    $location = wp_remote_retrieve_header($response, header: 'location');
    $location = is_string($location) && $location !== '' ? $location : __('another URL', domain: 'novamira');
    $redirect_by = wp_remote_retrieve_header($response, header: 'x-redirect-by');
    $redirect_by = is_string($redirect_by) ? trim($redirect_by) : '';

    if ($redirect_by !== '') {
        return fail(
            'discovery',
            $label,
            sprintf(
                /* translators: 1: discovery URL, 2: HTTP status code, 3: redirect target URL, 4: value of the X-Redirect-By header */
                __(
                    '%1$s is redirected from inside WordPress (HTTP %2$d to %3$s, sent by "%4$s") instead of being answered. AI clients follow the redirect, receive a web page instead of the OAuth metadata, and sign-in fails with a registration error. A plugin on this site is claiming this exact URL before Novamira can answer it — typically a redirection, SEO or security plugin, from a rule that was created while the path still returned 404.',
                    domain: 'novamira',
                ),
                $probe['url'],
                $code,
                $location,
                $redirect_by,
            ),
            __(
                'Open the redirect rules of the redirection, SEO and security plugins on this site, remove only the rule matching this path, and configure /.well-known/ not to trigger 404 handling or automatic redirects. Keep SQL injection, XSS, exploit-signature inspection, and every other protection active, then run these checks again. Hosting cannot help with this one: a server, CDN or firewall rule would not carry an X-Redirect-By header.',
                domain: 'novamira',
            ),
        );
    }

    if (is_trailing_slash_redirect($probe['url'], $location)) {
        $home_path = rtrim((string) parse_url(home_url(), PHP_URL_PATH), characters: '/');
        return fail(
            'discovery',
            $label,
            sprintf(
                /* translators: 1: discovery URL, 2: HTTP status code, 3: redirect target URL */
                __(
                    '%1$s is redirected by the server (HTTP %2$d to %3$s), which adds a trailing slash to the URL. Novamira answers both forms, so clients that follow the redirect still work, but a client that does not follow it cannot find the sign-in endpoints. The redirect is decided before WordPress runs, so it is a server rule, not something a plugin on this site controls.',
                    domain: 'novamira',
                ),
                $probe['url'],
                $code,
                $location,
            ),
            __(
                'Exclude /.well-known/ from the trailing slash rule of the server. On Apache, add the line below directly above the RewriteRule that adds the slash, in the .htaccess file (via FTP or the hosting file manager): the condition applies only to the rule that follows it. If the slash comes from nginx or a hosting setting, ask your hosting support to exclude /.well-known/ from it. Then run these checks again.',
                domain: 'novamira',
            ),
            copy: 'RewriteCond %{REQUEST_URI} !^' . preg_quote($home_path, delimiter: '#') . '/\.well-known/' . "\n",
        );
    }

    return fail(
        'discovery',
        $label,
        sprintf(
            /* translators: 1: discovery URL, 2: HTTP status code, 3: redirect target URL */
            __(
                '%1$s is redirected by the server (HTTP %2$d to %3$s) instead of being answered. AI clients follow the redirect, receive a web page instead of the OAuth metadata, and sign-in fails with a registration error. The redirect is decided before WordPress runs, so it is typically a hosting-level rule on the /.well-known/ paths, not something WordPress controls.',
                domain: 'novamira',
            ),
            $probe['url'],
            $code,
            $location,
        ),
        __(
            'Ask your hosting support to remove the redirect for this path and its subpaths, keep them uncached, and pass them to WordPress as dynamic requests. On these paths, do not serve bot challenges, JavaScript or CAPTCHA checks, block by IP reputation or bot score, or apply rate limits that reject these requests (403 or 429). Keep SQL injection, XSS, exploit-signature inspection, and every other protection active, then run these checks again.',
            domain: 'novamira',
        ),
    );
}

/**
 * Whether a redirect only adds a trailing slash to the probed URL: same host (or a relative
 * Location) and the same path plus "/". The Location header may be absolute or relative.
 */
function is_trailing_slash_redirect(string $url, string $location): bool
{
    $from = parse_url($url);
    $to = parse_url($location);
    if (!is_array($from) || !is_array($to) || ($from['path'] ?? null) === null || ($to['path'] ?? null) === null) {
        return false;
    }
    $same_host = ($to['host'] ?? null) === null || strcasecmp($to['host'], $from['host'] ?? '') === 0;

    return $same_host && $to['path'] === $from['path'] . '/';
}

/**
 * The media type of a Content-Type header, lowercased and without parameters, so
 * `application/json; charset=UTF-8` is recognized as `application/json`.
 */
function discovery_media_type(mixed $header): string
{
    if (!is_string($header)) {
        return '';
    }
    $type = strtolower(trim($header));
    $semicolon = strpos($type, needle: ';');
    return $semicolon === false ? $type : rtrim(substr($type, offset: 0, length: $semicolon));
}

/** @return array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string} */
function discovery_generic_failure(string $label): array
{
    return fail(
        'discovery',
        $label,
        __(
            'The OAuth discovery documents could not be reached. AI clients cannot find the sign-in endpoints.',
            domain: 'novamira',
        ),
        __(
            'On the /.well-known/oauth-* paths, do not cache or redirect responses, serve bot challenges, JavaScript or CAPTCHA checks, block by IP reputation or bot score, or apply rate limits that reject these requests (403 or 429). Keep SQL injection, XSS, exploit-signature inspection, and every other protection active, then run these checks again.',
            domain: 'novamira',
        ),
    );
}

/** @return array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string} */
function check_registration(): array
{
    $label = __('OAuth client registration', domain: 'novamira');
    // Single-use pass so the probe skips the per-IP registration limits: every self-test comes
    // from the server's own address, and counting it would let repeated diagnostics runs trip a
    // rate limit that has nothing to do with the AI clients (they use their own address buckets).
    // @mago-expect lint:literal-named-argument -- another plugin may replace this function and name its parameters differently.
    $token = wp_generate_password(32, false);
    set_transient('novamira_oauth_selftest_' . hash('sha256', $token), value: '1', expiration: MINUTE_IN_SECONDS);
    $response = wp_remote_post(rest_url('novamira/v1/oauth/register'), [
        'timeout' => HTTP_TIMEOUT,
        'sslverify' => !\novamira_likely_self_signed_https(),
        'headers' => ['Content-Type' => 'application/json', 'X-Novamira-Self-Test' => $token],
        'body' => (string) wp_json_encode([
            'client_name' => 'Novamira Self-Test',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        ]),
    ]);
    if (is_wp_error($response)) {
        return fail(
            'registration',
            $label,
            sprintf(
                /* translators: %s: HTTP error message */
                __('The registration test request failed: %s', domain: 'novamira'),
                $response->get_error_message(),
            ),
        );
    }
    $code = (int) wp_remote_retrieve_response_code($response);
    // @mago-expect analysis:mixed-assignment
    $body = json_decode(wp_remote_retrieve_body($response), associative: true);
    if ($code === 201 && is_array($body) && is_string($body['client_id'] ?? null)) {
        $client_id = $body['client_id'];
        $clients = new ClientRepository();
        // 201 says the endpoint was reached, not that the client exists: a clients table that
        // refuses the insert produces a registration for a client_id the next authorization
        // request cannot resolve, and this check used to call that a success. Read it back, then
        // delete it either way so the probe leaves nothing behind even when the row is partial.
        try {
            $stored = client_is_stored($clients, $client_id);
        } finally {
            // The probe must not leave a client behind on any exit, including one this read throws:
            // a storage layer that fails mid-read is exactly when a forgotten row would stay.
            $clients->revoke($client_id);
        }
        if (!$stored) {
            return fail(
                'registration',
                $label,
                __(
                    'The registration endpoint answered HTTP 201, but the client it reported is not in the OAuth storage: the write to the clients table failed. An AI client registers, then fails to sign in because the site does not know its client ID.',
                    domain: 'novamira',
                ),
                __(
                    'See the "OAuth storage" check above for an incomplete table (its message for your host contains the exact SQL), and the PHP error log for the database error the write hit. Once storage is fixed, run these checks again, then remove the AI connector from your AI client and add it again: the client ID it was given was never stored, so the old connection cannot recover.',
                    domain: 'novamira',
                ),
            );
        }
        return ok(
            'registration',
            $label,
            __(
                'A test registration succeeded and the client was read back from storage (the test client was deleted right away). If an AI client still cannot register, the block is between that client and this site — typically a firewall or bot filter on datacenter IPs — or its attempts exhausted the per-address limits; see the registration-error symptom below.',
                domain: 'novamira',
            ),
        );
    }
    if ($code === 429) {
        return warn(
            'registration',
            $label,
            __(
                'The test registration was rate-limited for the server’s own address. This does not affect AI clients (each connects from its own address with its own budget); it usually means the self-test pass was not honored, and it clears within the hour.',
                domain: 'novamira',
            ),
            __(
                'If an AI client reports "too many attempts", clear the limits from the registration-error symptom below, then connect it once.',
                domain: 'novamira',
            ),
            action: 'registration',
        );
    }
    // A registration that could not be stored now answers 500, so the generic diagnosis below —
    // which names an intercepted request — would be a cause this check has not established. A 500
    // does not establish one either way: it can come from the registration code or from a layer
    // answering in its place, so both are named and neither is asserted.
    if ($code === 500) {
        return fail(
            'registration',
            $label,
            __(
                'The registration endpoint answered HTTP 500. Either the registration ran and could not store the client, or a security plugin, firewall or the server answered for it — this check cannot tell which from the status alone.',
                domain: 'novamira',
            ),
            __(
                'Look at the "OAuth storage" check above: an incomplete table there is the cause (its message for your host contains the exact SQL), and the PHP error log carries the database error behind it. If storage is reported as installed, require no prior authentication for POST requests to /wp-json/novamira/v1/oauth/register; do not cache or redirect them, serve bot challenges, JavaScript or CAPTCHA checks, block by IP reputation or bot score, or apply rate limits that reject these requests (403 or 429). Keep SQL injection, XSS, exploit-signature inspection, and every other protection active. Once storage is fixed and this check passes, remove the AI connector from your AI client and add it again, so it registers afresh instead of reusing a registration that failed.',
                domain: 'novamira',
            ),
        );
    }

    return fail(
        'registration',
        $label,
        sprintf(
            /* translators: %d: HTTP status code */
            __(
                'The registration endpoint answered HTTP %d instead of 201. A security plugin or firewall is likely intercepting POST requests to the REST API.',
                domain: 'novamira',
            ),
            $code,
        ),
        __(
            'For POST requests to /wp-json/novamira/v1/oauth/register, require no prior authentication; do not cache or redirect them, serve bot challenges, JavaScript or CAPTCHA checks, block by IP reputation or bot score, or apply rate limits that reject these requests (403 or 429). Keep SQL injection, XSS, exploit-signature inspection, and every other protection active, then run these checks again.',
            domain: 'novamira',
        ),
    );
}

/**
 * How many times the registration probe looks for the client it has just registered, and how long
 * it waits between attempts.
 *
 * The registration happened in a separate HTTP request, which wrote; this request reads. Where
 * reads are answered by a replica, that replica can be a moment behind the write, and one missed
 * read is not evidence that the write failed — telling a working site that its storage is broken is
 * the same class of defect as the false success this check exists to catch. A healthy site pays for
 * the first read only.
 */
const STORE_READ_BACK_ATTEMPTS = 3;

const STORE_READ_BACK_WAIT = 250_000;

/** Whether the registered client can be read back from the store, allowing for a lagging replica. */
function client_is_stored(ClientRepository $clients, string $client_id): bool
{
    for ($attempt = 1; $attempt <= STORE_READ_BACK_ATTEMPTS; $attempt++) {
        if ($clients->getClientEntity($client_id) !== null) {
            return true;
        }
        if ($attempt < STORE_READ_BACK_ATTEMPTS) {
            usleep(STORE_READ_BACK_WAIT);
        }
    }

    return false;
}

/**
 * The HTTP-library user agents common AI clients connect with (Claude.ai's OAuth client sends
 * python-httpx). Hosts with edge bot protection often reject these signatures while letting
 * browser and WordPress user agents through, which strands connector sign-in before it reaches
 * PHP — the server-side checks all pass while every real client fails.
 *
 * @return list<string>
 */
function bot_filter_user_agents(): array
{
    /** @var mixed $agents */
    $agents = apply_filters('novamira_troubleshoot_bot_filter_user_agents', [
        'python-httpx/0.28.1',
        'python-requests/2.32.3',
        'node',
        'Go-http-client/2.0',
    ]);
    if (!is_array($agents)) {
        return [];
    }
    $clean = [];
    /** @var mixed $agent */
    foreach ($agents as $agent) {
        if (!is_string($agent) || $agent === '') {
            continue;
        }
        $clean[] = $agent;
    }
    return $clean;
}

/**
 * Names of the security / edge layers detected in front of the site, from response headers and the
 * active-plugin list. Presence only — this does not prove any of them is blocking.
 *
 * @param array<string, string> $headers        Lower-cased response headers from a self-probe.
 * @param list<string>          $active_plugins  Plugin basenames, e.g. "wordfence/wordfence.php".
 * @return list<string>
 */
function detect_security_edge(array $headers, array $active_plugins): array
{
    $found = [];

    $server = strtolower($headers['server'] ?? '');
    if (array_key_exists('cf-ray', $headers) || str_contains($server, 'cloudflare')) {
        $found[] = 'Cloudflare';
    }
    if (array_key_exists('x-sucuri-id', $headers) || array_key_exists('x-sucuri-cache', $headers)) {
        $found[] = 'Sucuri';
    }
    foreach ($headers as $name => $_value) {
        if (!str_starts_with($name, 'x-wpe-') && !str_starts_with($name, 'x-wpengine')) {
            continue;
        }
        $found[] = 'WP Engine';
        break;
    }
    if (str_contains($server, 'litespeed')) {
        $found[] = 'LiteSpeed';
    }

    $plugin_labels = [
        'wordfence/' => 'Wordfence',
        'better-wp-security/' => 'Solid Security',
        'ithemes-security-pro/' => 'Solid Security',
        'sucuri-scanner/' => 'Sucuri Security',
        'all-in-one-wp-security-and-firewall/' => 'All-In-One Security',
        'wp-cerber/' => 'WP Cerber',
        'wp-simple-firewall/' => 'Shield Security',
        'malcare-security/' => 'MalCare',
    ];
    foreach ($active_plugins as $plugin) {
        foreach ($plugin_labels as $slug => $label) {
            if (!str_starts_with($plugin, $slug)) {
                continue;
            }
            $found[] = $label;
        }
    }

    return array_values(array_unique($found));
}

/**
 * The security / edge layers detected in front of this site right now, cached for the duration of
 * the request so the diagnostics run and the support report share a single self-probe. Combines the
 * response headers of a self-request with the active-plugin list.
 *
 * @return list<string>
 */
function current_security_edge_layers(): array
{
    /** @var list<string>|null $cached */
    static $cached = null;
    if (is_array($cached)) {
        return $cached;
    }

    $headers = [];
    $response = wp_remote_get(home_url('/'), http_options() + ['redirection' => 0]);
    if (!is_wp_error($response)) {
        $headers = normalize_headers(wp_remote_retrieve_headers($response));
    }

    // @mago-expect analysis:mixed-assignment
    $raw_active = \get_option('active_plugins');
    $active = is_array($raw_active) ? $raw_active : [];
    $plugins = [];
    /** @var mixed $plugin */
    foreach ($active as $plugin) {
        if (!is_string($plugin)) {
            continue;
        }
        $plugins[] = $plugin;
    }

    // @mago-expect lint:inline-variable-return
    $cached = detect_security_edge($headers, $plugins);
    return $cached;
}

/**
 * Report which security / edge layers sit in front of the site. Presence only: this never asserts a
 * layer is blocking (the self-probe runs from the server's own IP, so an external block can be
 * invisible). Runs for both connection methods, since a CDN/WAF blocks App Password MCP traffic too.
 *
 * @return array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string}
 */
function check_security_edge(): array
{
    $label = __('Security & edge layers', domain: 'novamira');

    $found = current_security_edge_layers();
    if ($found === []) {
        return ok(
            'security_edge',
            $label,
            __('No CDN, WAF, or security plugin was detected in front of the site.', domain: 'novamira'),
        );
    }

    return info(
        'security_edge',
        $label,
        sprintf(
            /* translators: %s: comma-separated list of detected security/edge layer names */
            __(
                'Detected in front of your site: %s. These protect your site — keep them. Our checks pass from here, but such layers can still filter AI clients from the outside. If a client cannot connect, ask the host to apply the changes below on the whole /wp-json/ path and its subpaths, plus /.well-known/oauth-*. Keep SQL injection, XSS, exploit-signature inspection, and every other protection active.',
                domain: 'novamira',
            ),
            implode(', ', $found),
        ),
        __(
            'On the whole /wp-json/ REST path and its subpaths, plus /.well-known/oauth-*, do not cache or redirect responses, serve bot challenges, JavaScript or CAPTCHA checks, block by IP reputation or bot score, or apply rate limits that reject these requests (403 or 429). Make these changes by path (not by User-Agent or IP). Keep SQL injection, XSS, exploit-signature inspection, and every other protection active.',
            domain: 'novamira',
        ),
    );
}

/**
 * Probe the public discovery URL with the user agents above. The discovery check has already
 * proven the same URL answers the server's default user agent, so any signature rejected here
 * is the edge layer discriminating by client fingerprint — a warning, not a failure: the site
 * itself is healthy and the fix belongs to the host.
 *
 * @return array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string}
 */
function check_bot_filter(): array
{
    $label = __('Hosting bot filter', domain: 'novamira');
    $url = home_url('/.well-known/oauth-authorization-server');
    $blocked = [];
    foreach (bot_filter_user_agents() as $agent) {
        $response = wp_remote_get($url, array_merge(http_options(), ['user-agent' => $agent]));
        if (is_wp_error($response)) {
            $blocked[$agent] = $response->get_error_message();
            continue;
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        // 403 is the plain rejection, 503 the challenge page some bot filters serve instead.
        if ($code === 403 || $code === 503) {
            $blocked[$agent] = sprintf('HTTP %d', $code);
        }
    }
    if ($blocked === []) {
        return ok(
            'bot_filter',
            $label,
            __(
                'The tested non-browser user agents all reach the discovery URL. Note: this probe runs from the server\'s own address, so a filter acting only on external or datacenter IPs can still affect real AI clients.',
                domain: 'novamira',
            ),
        );
    }
    $list = [];
    foreach ($blocked as $agent => $reason) {
        $list[] = sprintf('"%s" (%s)', $agent, $reason);
    }
    $first_agent = array_key_first($blocked);
    return warn(
        'bot_filter',
        $label,
        sprintf(
            /* translators: %s: comma-separated list of blocked user agents with the response each received */
            __(
                'A security layer in front of this site rejects some non-browser user agents on the OAuth discovery URL: %s. AI clients connect with signatures like these, so their sign-in requests are likely blocked before they reach WordPress, even though every server-side check passes.',
                domain: 'novamira',
            ),
            implode(', ', $list),
        ),
        __(
            'Ask your hosting support to make the path-based changes listed in the message below. Keep SQL injection, XSS, exploit-signature inspection, and every other protection active. The message is ready to copy into a support ticket.',
            domain: 'novamira',
        ),
        copy: sprintf(
            /* translators: 1: site URL, 2: probed discovery URL, 3: blocked user agent, 4: response it received */
            __(
                'Hello, my WordPress site %1$s runs Novamira, a plugin that lets AI clients (Claude, ChatGPT and similar services) connect to the site through OAuth. Your edge layer is rejecting those clients\' requests before they reach WordPress, so the connection cannot complete. I can reproduce it: a request to %2$s with the user agent "%3$s" is rejected (%4$s), while the same request with a regular user agent goes through. Could you keep the whole /wp-json/ REST path and its subpaths, plus /.well-known/oauth-*, dynamic and uncached, with no redirects, bot challenges, JavaScript or CAPTCHA checks, IP-reputation or bot-score blocking, or rate limits that reject these requests (403 or 429)? Please make these changes by path, not by User-Agent or IP. Keep SQL injection, XSS, exploit-signature inspection, and every other protection active. Thank you.',
                domain: 'novamira',
            ),
            home_url(),
            $url,
            $first_agent,
            $blocked[$first_agent],
        ),
    );
}

/** @return array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string} */
function check_limits(): array
{
    $label = __('Registration limits', domain: 'novamira');
    // @mago-expect lint:no-global
    global $wpdb;
    /** @var \wpdb $wpdb */
    $active = \Novamira\OAuth\ClientValidation\active_client_count();
    $cap = \Novamira\OAuth\ClientValidation\max_clients_per_site();
    $pending_cutoff = gmdate('Y-m-d H:i:s', time() - \Novamira\OAuth\ClientValidation\STALE_UNUSED_CLIENT_TTL);
    // @mago-expect analysis:possibly-invalid-argument
    // @mago-expect analysis:possibly-invalid-argument
    $pending = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}novamira_oauth_clients
             WHERE last_used_at IS NULL AND admin_created = 0 AND created_at >= %s", $pending_cutoff));
    if ($active >= $cap) {
        return fail(
            'limits',
            $label,
            sprintf(
                /* translators: 1: active connection count, 2: connection cap */
                __(
                    'All %2$d connection slots are in use (%1$d active connections). New registrations are refused until one expires or is revoked.',
                    domain: 'novamira',
                ),
                $active,
                $cap,
            ),
            __(
                'Revoke unused connections from the Manage Connections page: each one frees its slot right away. A site that genuinely runs more simultaneous connections can raise the cap with the novamira_oauth_max_clients filter.',
                domain: 'novamira',
            ),
        );
    }
    if ($pending >= 5) {
        return warn(
            'limits',
            $label,
            sprintf(
                /* translators: %d: count of pending registrations from the last 24 hours */
                __(
                    '%d registrations from the last 24 hours never completed sign-in. Each failed connection attempt leaves one behind, and enough of them trip the per-address limits, so an AI client that keeps retrying can start receiving "too many attempts" errors even after the original problem is fixed. They are cleaned up automatically after 24 hours.',
                    domain: 'novamira',
                ),
                $pending,
            ),
            __(
                'Clear them from the registration-error symptom below, then connect the client once.',
                domain: 'novamira',
            ),
            action: 'registration',
        );
    }
    return ok(
        'limits',
        $label,
        sprintf(
            /* translators: 1: active connection count, 2: connection cap, 3: pending registration count */
            __(
                '%1$d of %2$d connection slots in use, %3$d pending registrations in the last 24 hours.',
                domain: 'novamira',
            ),
            $active,
            $cap,
            $pending,
        ),
    );
}

/**
 * Informational only: surface the serving stack seen on the discovery response so the
 * "server healthy but AI client blocked upstream" conversation has facts to start from.
 *
 * @param array<string, string> $headers
 * @return array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string}
 */
function check_environment(array $headers): array
{
    $label = __('Serving stack', domain: 'novamira');
    if ($headers === []) {
        return result(
            'environment',
            status: 'skipped',
            label: $label,
            message: __('No discovery response headers available (see the discovery check).', domain: 'novamira'),
        );
    }
    $seen = [];
    foreach (['server', 'x-powered-by', 'cf-ray', 'x-cache', 'x-cacheable'] as $name) {
        if (($headers[$name] ?? '') === '') {
            continue;
        }
        $seen[] = $name . ': ' . $headers[$name];
    }
    $stack = $seen === [] ? __('No identifying headers observed.', domain: 'novamira') : implode(' · ', $seen);
    $note = '';
    if (($headers['cf-ray'] ?? '') !== '' || stripos($headers['server'] ?? '', needle: 'cloudflare') !== false) {
        $note =
            ' '
            . __(
                'Cloudflare is in front of this site: its bot protection can challenge AI clients connecting from datacenter addresses even though this server-side probe passes. If registration keeps failing for clients only, configure the whole /wp-json/ REST path and its subpaths, plus /.well-known/oauth-*, with no caching, redirects, bot challenges, JavaScript or CAPTCHA checks, IP-reputation or bot-score blocking, or rate limits that reject these requests (403 or 429). Make these changes by path, not by User-Agent or IP. Keep SQL injection, XSS, exploit-signature inspection, and every other protection active.',
                domain: 'novamira',
            );
    }
    return ok('environment', $label, $stack . $note);
}

/**
 * A plain-text diagnostic report for support: site context, detected layers, and every check with
 * its status. No secrets.
 *
 * @param array{site_url: string, novamira_version: string, wp_version: string, php_version: string, method: string, hosting: string} $meta
 * @param list<string>                                                                                                $detected_layers
 * @param list<array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string}> $checks
 */
function build_support_report(array $meta, array $detected_layers, array $checks): string
{
    $lines = [];
    $lines[] = 'Novamira connection diagnostic';
    $lines[] = 'Site: ' . $meta['site_url'];
    if ($meta['hosting'] !== '') {
        $lines[] = 'Hosting detected: ' . $meta['hosting'];
    }
    $lines[] =
        'Novamira: '
        . $meta['novamira_version']
        . ' | WordPress: '
        . $meta['wp_version']
        . ' | PHP: '
        . $meta['php_version'];
    $lines[] = 'Connection method: ' . ($meta['method'] === '' ? 'all' : $meta['method']);
    $lines[] = 'Security/edge detected: ' . ($detected_layers === [] ? 'none' : implode(', ', $detected_layers));
    $lines[] = '';
    $lines[] = 'Checks:';

    // Every check, not just the failing ones: the full battery makes the report self-describing, and
    // since different Novamira versions ship different checks, the list itself shows what this
    // version verified.
    if ($checks === []) {
        $lines[] = '- none';
    }
    foreach ($checks as $check) {
        $lines[] = '- [' . strtoupper($check['status']) . '] ' . $check['label'] . ': ' . $check['message'];
    }

    return implode("\n", $lines);
}

/** @return array{id: string, status: string, label: string, message: string, remedy: string, action: string, copy: string} */
function check_app_passwords(): array
{
    $label = __('Application Passwords', domain: 'novamira');
    $status = \novamira_app_passwords_status();
    if ($status['available']) {
        return ok(
            'app_passwords',
            $label,
            __('Application Passwords are available for the password connection method.', domain: 'novamira'),
        );
    }
    if ($status['reason'] === 'filtered') {
        return fail('app_passwords', $label, $status['message']);
    }
    return warn('app_passwords', $label, $status['message']);
}
