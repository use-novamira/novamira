<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/**
 * Opens Configuration for someone who has just activated Novamira alone on a new installation, once for the site. It
 * happens inside the request that activates Novamira, by changing where WordPress goes when the activation is over:
 * nothing waits for a later request, and the option only records that it happened.
 */

namespace Novamira\ActivationRedirect;

if (!defined('ABSPATH')) {
    exit();
}

const OPTION = 'novamira_configuration_opened';

function on_activation(mixed $network_wide = false): void
{
    if (!\novamira_current_user_can_manage() || !\novamira_admin_ui_visible()) {
        return;
    }
    if ($network_wide === true || !activated_alone_from_plugins_screen()) {
        return;
    }
    if (get_option(OPTION, default_value: false) !== false || site_in_use()) {
        return;
    }
    add_filter('wp_redirect', __NAMESPACE__ . '\\to_configuration');
}

/**
 * Whether this request is the Activate link of Novamira, which the Plugins screen carries out: the link in the list of
 * plugins and the button WordPress shows after installing a plugin. An activation with other plugins, in the
 * background, from WP-CLI or from code is not, and neither is the activation of another plugin that activates Novamira
 * on its way.
 */
function activated_alone_from_plugins_screen(): bool
{
    // @mago-expect lint:no-global
    global $pagenow;
    return (
        $pagenow === 'plugins.php'
        && ($_GET['action'] ?? null) === 'activate'
        && ($_GET['plugin'] ?? null) === plugin_basename(dirname(__DIR__) . '/novamira.php')
    );
}

/**
 * Whether the site has lasting evidence of use: AI Abilities on (whatever the domain it is locked to now), a request an
 * AI made to the MCP server, or an application password of the person looking that was used.
 */
function site_in_use(): bool
{
    /** @var mixed $enabled */
    $enabled = get_option('novamira_ai_abilities_enabled', default_value: false);
    if ($enabled === '1' || $enabled === true) {
        return true;
    }

    /** @var mixed $requests */
    $requests = get_option('novamira_mcp_last_request', default_value: []);
    if (is_array($requests) && $requests !== []) {
        return true;
    }

    foreach (\novamira_get_mcp_passwords() as $password) {
        /** @var mixed $last_used */
        $last_used = $password['last_used'] ?? null;
        if (is_int($last_used) && $last_used > 0) {
            return true;
        }
    }
    return false;
}

/**
 * WordPress ends a successful activation by going back to the Plugins screen with `activate=true`: that is the one
 * redirect changed. When the activation ends anywhere else, on an error for example, nothing changes and nothing is
 * recorded.
 */
function to_configuration(mixed $location): mixed
{
    if (!is_string($location) || !str_contains($location, '/plugins.php?activate=true')) {
        return $location;
    }
    add_option(OPTION, value: '1', autoload: false);
    return admin_url('admin.php?page=novamira-connect');
}
