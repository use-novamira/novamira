<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Novamira\OAuth;

if (!defined('ABSPATH')) {
    exit();
}

// Loaded outside boot() on purpose: the transport and abilities gates below decide whether the
// OAuth *endpoints* exist, not whether its read-only helpers are callable. Diagnostics ask how
// many connections are active precisely when the gates are closed, and must not fatal doing so.
require_once __DIR__ . '/client-validation.php';

// Also outside boot(): the key-bootstrap command exists to repair an installation whose web PHP
// cannot create the OAuth keys at all, so it must not depend on the gates below. WP-CLI defines
// WP_CLI before plugins load, so nothing extra is read on a web request.
if (defined('WP_CLI') && constant('WP_CLI') === true) {
    require_once __DIR__ . '/keys.php';
    require_once __DIR__ . '/cli.php';
    Cli\register();
}

/**
 * RFC 8628 grant identifier, named once here because discovery advertises it, the registration
 * endpoint accepts it, and the grant answers to it — three files that must never disagree.
 */
const DEVICE_CODE_GRANT_TYPE = 'urn:ietf:params:oauth:grant-type:device_code';

/**
 * Canonical identifier of the OAuth-protected MCP resource: the audience minted into every access
 * token (RFC 8707) and validated by the middleware. Derived in one place so the signer and the
 * verifier cannot drift. Matches the server route registered in novamira.php and advertised by the
 * protected-resource metadata.
 */
function resource_identifier(): string
{
    return without_language_directory(resource_identifier_of_request());
}

/**
 * The resource identifier as WordPress builds it for this request. A multilingual plugin that puts languages in
 * directories adds the directory of the request's language to it: /uk/wp-json/mcp/novamira-oauth on a request
 * under /uk/.
 *
 * Compatibility with connections made under a language directory. Until the identifier stopped changing with the
 * language, this was the identifier itself. A connection set up with such an address still names it in three
 * places, and all three keep working so that it does not have to be set up again:
 *  - the audience of the tokens it holds (names_this_resource(), checked by the middleware);
 *  - the `resource` it sends when it asks for a token (resource_request_names_this_site());
 *  - the discovery paths it learned (Endpoints\Discovery\maybe_serve()).
 * Only the address of the language the request arrives in is accepted, never another language's, and what is
 * issued from now on carries resource_identifier().
 */
function resource_identifier_of_request(): string
{
    // Core's get_rest_url() dereferences $wp_rewrite when its permalink-structure condition is
    // truthy. Plugins that resolve the current user before wp-settings.php creates $wp_rewrite
    // cause a null dereference there. Mirror core's own predicate (multisite blog option then
    // single-site option, same truthiness) so the guard fires exactly when core would dereference.
    // WP_Rewrite reads permalink_structure from the database; the URL does not capture rest_url
    // or home_url filters registered later.
    // @mago-expect lint:no-global -- $wp_rewrite is WordPress' global rewrite object.
    if (
        // @mago-expect analysis:mixed-operand -- WordPress functions return mixed; truthiness mirrors core.
        // @mago-expect analysis:mixed-operand
        // @mago-expect analysis:null-argument -- WordPress's phpdoc says int but the function accepts null.
        // @mago-expect lint:literal-named-argument -- mirrors core's get_rest_url() call verbatim.
        (is_multisite() && get_blog_option(null, 'permalink_structure') || get_option('permalink_structure'))
        && class_exists('WP_Rewrite')
        && !($GLOBALS['wp_rewrite'] ?? null) instanceof \WP_Rewrite
    ) {
        // @mago-expect lint:no-global
        $GLOBALS['wp_rewrite'] = new \WP_Rewrite();
    }

    return rest_url('mcp/novamira-oauth');
}

/**
 * Whether a value names this site's resource: its identifier, or the address this request's language gives it,
 * which tokens issued under a language directory carry as their audience (see resource_identifier_of_request()).
 */
function names_this_resource(string $value): bool
{
    return $value === resource_identifier() || $value === resource_identifier_of_request();
}

/**
 * Whether a `resource` an authorization or token request carries is acceptable here: none, this site's identifier,
 * or the address this request's language gives it, which a client connected under a language directory sends
 * (see resource_identifier_of_request()).
 */
function resource_request_names_this_site(string $requested): bool
{
    return (
        resource_request_allowed($requested, resource_identifier())
        || resource_request_allowed($requested, resource_identifier_of_request())
    );
}

/**
 * The issuer of this authorization server: the site's home URL, the same in every language.
 */
function issuer(): string
{
    $home = home_url();
    $plain = without_language_directory($home);

    return $plain === $home ? $home : rtrim($plain, characters: '/');
}

/**
 * A URL of this site without the language directory a multilingual plugin adds to the home URL, such as /en/ after
 * the site's own path. OAuth has one issuer and one resource for the whole site, so its URLs must not change with
 * the language of the request. On a site whose home URL carries no such directory the URL comes back as it is.
 */
function without_language_directory(string $url): string
{
    $home = rtrim(home_url(), characters: '/');
    /** @var mixed $stored */
    $stored = get_option('home');
    if (!is_string($stored) || $stored === '') {
        return $url;
    }
    $stored_path = rtrim((string) parse_url($stored, PHP_URL_PATH), characters: '/');
    $home_path = rtrim((string) parse_url($home, PHP_URL_PATH), characters: '/');
    if (
        !str_starts_with($home_path, $stored_path . '/')
        || !str_ends_with($home, $home_path)
        || !str_starts_with($url, $home)
    ) {
        return $url;
    }
    $rest = substr($url, offset: strlen($home));
    if ($rest !== '' && !in_array($rest[0], ['/', '?', '#'], strict: true)) {
        return $url;
    }

    return substr($home, offset: 0, length: strlen($home) - strlen($home_path)) . $stored_path . $rest;
}

/**
 * RFC 8707: an authorization or token request MAY carry a `resource`. This server exposes exactly
 * one resource, so an empty value is accepted (the audience is bound regardless) and any present
 * value must name that resource (a trailing slash is ignored). Any other target is refused.
 */
function resource_request_allowed(string $requested, string $expected): bool
{
    if ($requested === '') {
        return true;
    }
    return rtrim($requested, characters: '/') === rtrim($expected, characters: '/');
}

/**
 * The one scope Novamira issues: full access to this site's REST API, with the consenting user's
 * capabilities, the same reach as an Application Password.
 */
const FULL_ACCESS_SCOPE = 'full_access';

/**
 * Scopes accepted by the authorization and token servers, all synonyms of `full_access`. `mcp` is
 * what earlier releases issued and advertised, so existing tokens and clients keep working; the
 * others are older aliases from before Novamira switched to one full-access grant.
 *
 * @return list<string>
 */
function supported_scopes(): array
{
    return [FULL_ACCESS_SCOPE, 'mcp', 'read', 'write', 'abilities:read', 'abilities'];
}

/**
 * Whether a set of granted or requested scopes names the full-access grant under any synonym.
 *
 * @param list<string> $scopes
 */
function grants_full_access(array $scopes): bool
{
    return array_intersect($scopes, supported_scopes()) !== [];
}

/**
 * Validate and normalize the scope string captured before consent.
 *
 * Every recognized request maps to the one `full_access` grant.
 */
function normalize_authorization_scope(string $requested): ?string
{
    $requested = trim($requested);
    if ($requested === '') {
        return FULL_ACCESS_SCOPE;
    }
    $parts = preg_split('/\s+/', $requested);
    if ($parts === false || $parts === []) {
        return null;
    }
    $parts = array_values(array_unique($parts));
    foreach ($parts as $scope) {
        if (!in_array($scope, supported_scopes(), strict: true)) {
            return null;
        }
    }

    return FULL_ACCESS_SCOPE;
}

function boot(): void
{
    if (!\novamira_is_enabled()) {
        return;
    }

    // Never expose the OAuth flow over a public plain-HTTP site: authorization codes and bearer
    // tokens would travel in cleartext. Registering nothing here means there is no token,
    // authorize, or revoke endpoint to hit at all. HTTPS and local dev sites are allowed.
    if (!\novamira_oauth_transport_allowed()) {
        return;
    }

    require_once __DIR__ . '/schema.php';
    Schema\maybe_install();
    Schema\schedule_gc();

    require_once __DIR__ . '/endpoints/discovery.php';
    Endpoints\Discovery\register();

    // Older MCP clients fall back to /authorize, /register and /token when authorization-server
    // metadata cannot be read. Serve those paths only when WordPress would otherwise return 404,
    // so existing pages and custom routes keep ownership of the generic slugs.
    require_once __DIR__ . '/endpoints/legacy-fallback.php';
    Endpoints\LegacyFallback\register();

    require_once __DIR__ . '/repositories/client-repository.php';
    require_once __DIR__ . '/repositories/PendingAuthorizationRepository.php';
    require_once __DIR__ . '/repositories/access-token-repository.php';
    require_once __DIR__ . '/repositories/auth-code-repository.php';
    require_once __DIR__ . '/repositories/refresh-token-repository.php';
    require_once __DIR__ . '/repositories/scope-repository.php';
    require_once __DIR__ . '/repositories/user-repository.php';
    require_once __DIR__ . '/repositories/device-code-repository.php';
    require_once __DIR__ . '/keys.php';
    // The device endpoint carries the shared code constants, so it is loaded before the factory
    // that reads the polling interval, not with the other REST routes below.
    require_once __DIR__ . '/endpoints/device.php';
    require_once __DIR__ . '/grants/device-code-grant.php';
    require_once __DIR__ . '/grants/refresh-token-grant.php';
    require_once __DIR__ . '/server-factory.php';
    require_once __DIR__ . '/bridge.php';

    require_once __DIR__ . '/endpoints/register.php';
    add_action('rest_api_init', __NAMESPACE__ . '\\Endpoints\\Register\\register');

    require_once __DIR__ . '/endpoints/authorize.php';
    // Repair a folded authorization URL now, on plugins_loaded, before admin.php resolves
    // $_GET['page'] and routes the request. See endpoints/authorize.php for the rationale.
    Endpoints\Authorize\repair_folded_request();
    // Registered as a hidden admin page (not a REST route) so the interactive login/consent
    // step authenticates with the wp-admin cookie, which works even where REST cookie auth
    // is disabled. See endpoints/authorize.php for the rationale.
    add_action('admin_menu', __NAMESPACE__ . '\\Endpoints\\Authorize\\register');
    // Every page of the browser flow is an admin_url() address, which wp_safe_redirect() rejects
    // when its host differs from home_url()'s. Registered site-wide, not around our own redirects,
    // because wp-login.php performs the post-login return to the authorize page.
    add_filter('allowed_redirect_hosts', __NAMESPACE__ . '\\Endpoints\\Authorize\\allow_admin_host');

    require_once __DIR__ . '/endpoints/token.php';
    add_action('rest_api_init', __NAMESPACE__ . '\\Endpoints\\Token\\register');

    add_action('rest_api_init', __NAMESPACE__ . '\\Endpoints\\Device\\register');

    require_once __DIR__ . '/middleware.php';
    Middleware\register();

    require_once __DIR__ . '/endpoints/revoke.php';
    add_action('rest_api_init', __NAMESPACE__ . '\\Endpoints\\Revoke\\register');

    require_once __DIR__ . '/endpoints/introspect.php';
    add_action('rest_api_init', __NAMESPACE__ . '\\Endpoints\\Introspect\\register');

    require_once __DIR__ . '/consent.php';
    add_action('admin_menu', __NAMESPACE__ . '\\Consent\\register');

    // The device verification page reuses the consent disclosure, so it loads after consent.php.
    require_once __DIR__ . '/device-verification.php';
    add_action('admin_menu', __NAMESPACE__ . '\\DeviceVerification\\register');
}

add_action('plugins_loaded', __NAMESPACE__ . '\\boot', priority: 20);
