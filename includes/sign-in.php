<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Novamira\SignIn;

if (!defined('ABSPATH')) {
    exit();
}

/**
 * Whether an address is the login page WordPress builds for this site when nothing changes it:
 * wp-login.php under the site address, carrying the return address and at most the reauth flag core
 * adds. Anyone can build that address, so sending a visitor there tells them nothing. Any other
 * address was set by the site (a renamed login page, a secret parameter, a sign-in service) and may
 * be meant to stay private, so when in doubt the answer is no.
 *
 * The site address is read from the `siteurl` option, not from site_url(): login-hiding plugins
 * rewrite site_url(), and comparing against it would call their private address the stock one.
 */
function is_stock_login_url(string $url, string $return_url): bool
{
    /** @var mixed $site_address */
    $site_address = get_option('siteurl');
    /** @var mixed $parts */
    $parts = wp_parse_url($url);
    /** @var mixed $site */
    $site = wp_parse_url(is_string($site_address) ? $site_address : '');
    if (!is_array($parts) || !is_array($site)) {
        return false;
    }

    return is_login_file_of_site($parts, $site) && has_stock_login_query(url_part($parts, name: 'query'), $return_url);
}

/**
 * Whether a parsed address is wp-login.php directly under the parsed site address, over http or
 * https, with no fragment and no credentials.
 *
 * @param array<array-key, mixed> $parts
 * @param array<array-key, mixed> $site
 */
function is_login_file_of_site(array $parts, array $site): bool
{
    foreach (['fragment', 'user', 'pass'] as $part) {
        if (array_key_exists($part, $parts)) {
            return false;
        }
    }
    if (!in_array(strtolower(url_part($parts, name: 'scheme')), ['http', 'https'], strict: true)) {
        return false;
    }
    if (
        strtolower(url_part($parts, name: 'host')) !== strtolower(url_part($site, name: 'host'))
        || ($parts['port'] ?? null) !== ($site['port'] ?? null)
    ) {
        return false;
    }

    // Core builds the address as the site address followed by "/wp-login.php", so the same is expected here.
    return url_part($parts, name: 'path') === url_part($site, name: 'path') . '/wp-login.php';
}

/**
 * Whether a query string holds exactly what core adds to the login address: the return address,
 * once, and at most one reauth flag.
 */
function has_stock_login_query(string $query, string $return_url): bool
{
    $seen = ['redirect_to' => 0, 'reauth' => 0];
    foreach (explode('&', $query) as $pair) {
        $pieces = explode('=', $pair, limit: 2);
        $name = urldecode($pieces[0]);
        $value = $pieces[1] ?? '';
        if ($name === 'redirect_to' && urldecode($value) === $return_url) {
            $seen['redirect_to']++;
            continue;
        }
        if ($name === 'reauth' && $value === '1') {
            $seen['reauth']++;
            continue;
        }

        return false;
    }

    return $seen['redirect_to'] === 1 && $seen['reauth'] <= 1;
}

/**
 * One part of a parsed address, or an empty string when the address has none.
 *
 * @param array<array-key, mixed> $parts
 */
function url_part(array $parts, string $name): string
{
    /** @var mixed $value */
    $value = $parts[$name] ?? '';

    return is_string($value) ? $value : '';
}

/**
 * Send a signed-out visitor to the login page and back to $return_url, unless that would tell them
 * an address other than the stock one. Always ends the request.
 *
 * A signed-out visitor has given no proof of who they are, and the pages that call this can be
 * opened by anyone. Login-hiding plugins answer wp-admin with a 404 for exactly that reason. So
 * only the stock login address is sent; for any other address the visitor is asked to sign in
 * first and come back.
 */
function send_signed_out_visitor_to_login(string $return_url): void
{
    nocache_headers();
    // A `login_url` filter can return anything.
    /** @var mixed $filtered */
    $filtered = wp_login_url($return_url);
    $login_url = is_string($filtered) ? $filtered : '';

    /**
     * Filter whether the login address of this site is public: a shop or a membership site sends its
     * own visitors to it, and a multilingual plugin can give it an address per language. Signed-out
     * visitors are then redirected to it whatever it is, as far as WordPress accepts it as a redirect.
     *
     * @param bool $is_public Whether the login address may be shown to anyone. Default false. Read as a
     *                        setting would be: 1, "1", "yes" and "on" count as true.
     */
    if (filter_var(apply_filters('novamira_login_address_is_public', value: false), FILTER_VALIDATE_BOOLEAN)) {
        if (!wp_safe_redirect($login_url)) {
            ask_to_sign_in_first();
        }
        exit();
    }

    if (!is_stock_login_url($login_url, $return_url) || !redirect_to_stock_login($login_url, $return_url)) {
        ask_to_sign_in_first();
    }
    exit();
}

/**
 * Redirect to a login address that is_stock_login_url() accepts for $return_url. Returns whether
 * the redirect went out.
 *
 * WordPress has the last word on a redirect, so the address is checked again as it leaves: a plugin
 * can rewrite the login address only at that point (the `wp_redirect` filter), and
 * wp_safe_redirect() sends another address in place of a destination it does not accept. Nothing
 * goes out unless it is the stock address, as text: WordPress would read an object as the text it
 * stands for.
 *
 * wp_safe_redirect() accepts the host of the home address. The login file is under the site
 * address, which can be on another host, so the host of the address is accepted for this one
 * redirect.
 */
function redirect_to_stock_login(string $login_url, string $return_url): bool
{
    /** @var mixed $login_host */
    $login_host = wp_parse_url($login_url, PHP_URL_HOST);
    // Whatever another filter returned in place of the list is left alone.
    $accept_host = static fn(mixed $hosts): mixed => (
        is_array($hosts) && is_string($login_host) ? array_merge($hosts, [$login_host]) : $hosts
    );
    $guard = static fn(mixed $location): string => is_string($location) && is_stock_login_url($location, $return_url)
        ? $location
        : '';

    add_filter('allowed_redirect_hosts', $accept_host);
    add_filter('wp_redirect', $guard, PHP_INT_MAX);
    try {
        return wp_safe_redirect($login_url);
    } finally {
        remove_filter('wp_redirect', $guard, PHP_INT_MAX);
        remove_filter('allowed_redirect_hosts', $accept_host);
    }
}

/**
 * Ask a signed-out visitor to sign in and return, without naming the login page. Always ends the
 * request.
 *
 * The page holds nothing from the request: its link reloads the address it was opened with, which
 * leads on once the visitor is signed in. On a GET request a script does the same, once, when the
 * visitor comes back to the tab; other methods are left to the link, so nothing is sent twice.
 *
 * WordPress draws the frame of the page, so the Novamira logo says whose page it is; without it the
 * page reads as a message from WordPress itself.
 */
function ask_to_sign_in_first(): void
{
    nocache_headers();
    // Honoured by the page-cache plugins: the answer depends on who is asking.
    if (!defined('DONOTCACHEPAGE')) {
        define(constant_name: 'DONOTCACHEPAGE', value: true);
    }
    // The page only asks for a reload; even so, another site has no reason to show it in a frame.
    if (!headers_sent()) {
        header('X-Frame-Options: SAMEORIGIN');
    }

    $title = esc_html__('Sign in to WordPress to continue', domain: 'novamira');
    // The logo file is white, so it sits on the black band of the Novamira admin pages.
    $message =
        '<div style="background:#000;color:#fff;line-height:1;padding:20px 22px"><img src="'
        . esc_url((string) NOVAMIRA_PLUGIN_URL . 'assets/novamira_logo.svg')
        . '" alt="Novamira" width="200" height="26" style="display:block;height:auto;max-width:100%"></div><h1>'
        . $title
        . '</h1><p>'
        . esc_html__(
            'You are not signed in to this site. Sign in to WordPress as an administrator in another tab of this browser, then return here. If this page does not continue by itself, select Continue.',
            domain: 'novamira',
        )
        . '</p><p><a class="button button-large" href="">'
        . esc_html__('Continue', domain: 'novamira')
        . '</a></p>';
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        // Reload once when the visitor comes back to this tab after leaving it. A tab opened in the
        // background becomes visible without anyone having left it, so its first showing does not count.
        // wp_get_inline_script_tag() lets a Content Security Policy plugin add its nonce.
        $message .= wp_get_inline_script_tag(
            '(function(){var shown=!document.hidden,done=false;'
            . 'function again(){if(done){return;}done=true;location.reload();}'
            . 'document.addEventListener("visibilitychange",function(){if(document.hidden){return;}if(shown){again();}else{shown=true;}});'
            . 'window.addEventListener("pageshow",function(e){if(e.persisted){again();}});})();',
        );
    }

    wp_die($message, title: $title, args: ['response' => 200]);
    exit();
}
