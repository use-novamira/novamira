<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Novamira\OAuth\Repositories;

use DateTimeImmutable;
use Novamira\Vendor\League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use Novamira\Vendor\League\OAuth2\Server\Entities\ScopeEntityInterface;
use Novamira\Vendor\League\OAuth2\Server\Entities\Traits\AuthCodeTrait;
use Novamira\Vendor\League\OAuth2\Server\Entities\Traits\EntityTrait;
use Novamira\Vendor\League\OAuth2\Server\Entities\Traits\TokenEntityTrait;
use Novamira\Vendor\League\OAuth2\Server\Exception\OAuthServerException;
use Novamira\Vendor\League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;

if (!defined('ABSPATH')) {
    exit();
}

final class AuthCodeEntity implements AuthCodeEntityInterface
{
    use AuthCodeTrait;
    use EntityTrait;
    use TokenEntityTrait;
}

// @mago-expect lint:single-class-per-file
final class AuthCodeRepository implements AuthCodeRepositoryInterface
{
    public function getNewAuthCode(): AuthCodeEntityInterface
    {
        return new AuthCodeEntity();
    }

    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        // @mago-expect lint:no-global
        global $wpdb;
        /** @var \wpdb $wpdb */
        $wpdb->insert($wpdb->prefix . 'novamira_oauth_auth_codes', [
            'identifier_hash' => hash('sha256', $authCodeEntity->getIdentifier()),
            'client_id' => $authCodeEntity->getClient()->getIdentifier(),
            'user_id' => (int) $authCodeEntity->getUserIdentifier(),
            'expires_at' => $authCodeEntity->getExpiryDateTime()->format('Y-m-d H:i:s'),
            'scopes' => wp_json_encode(array_map(
                static fn(ScopeEntityInterface $s): string => $s->getIdentifier(),
                $authCodeEntity->getScopes(),
            )),
            'redirect_uri' => $authCodeEntity->getRedirectUri() ?? '',
            'revoked' => 0,
        ]);
    }

    public function revokeAuthCode(mixed $codeId): void
    {
        // @mago-expect analysis:redundant-cast -- The interface leaves this parameter untyped.
        $codeId = (string) $codeId;
        // @mago-expect lint:no-global
        global $wpdb;
        /** @var \wpdb $wpdb */
        // Atomically claim the code for single use. league calls this once, at the end of a valid
        // exchange; the compare-and-swap on revoked = 0 (serialized by InnoDB's row lock) lets only
        // the first redemption win, so a concurrent or repeated exchange of the same code updates
        // zero rows and is rejected here instead of yielding a second token.
        $claimed = $wpdb->update(
            $wpdb->prefix . 'novamira_oauth_auth_codes',
            ['revoked' => 1],
            ['identifier_hash' => hash('sha256', $codeId), 'revoked' => 0],
        );
        if ($claimed !== 1) {
            throw OAuthServerException::invalidGrant('Authorization code has already been redeemed');
        }
    }

    public function isAuthCodeRevoked(mixed $codeId): bool
    {
        // A pure check with no side effects: league calls this before the client, redirect URI, and
        // PKCE code_verifier are validated, so it must not consume the code. Single-use is enforced
        // atomically in revokeAuthCode(), which league calls after a valid exchange.
        // @mago-expect analysis:redundant-cast -- The interface leaves this parameter untyped.
        $codeId = (string) $codeId;
        // @mago-expect lint:no-global
        global $wpdb;
        /** @var \wpdb $wpdb */
        // @mago-expect analysis:possibly-invalid-argument
        // @mago-expect analysis:non-existent-constant
        // @mago-expect analysis:mixed-argument
        // @mago-expect analysis:possibly-invalid-argument
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT revoked, expires_at FROM {$wpdb->prefix}novamira_oauth_auth_codes WHERE identifier_hash = %s",
                hash('sha256', $codeId),
            ),
            ARRAY_A,
        );
        if ($row === null) {
            return true;
        }
        // @mago-expect analysis:invalid-array-access
        if ((int) $row['revoked'] === 1) {
            return true;
        }
        // @mago-expect analysis:invalid-array-access
        return new DateTimeImmutable((string) $row['expires_at'] . ' UTC') < new DateTimeImmutable('now');
    }
}
