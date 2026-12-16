<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/** The Abilities registry and read mode state TroubleshootOwnAbilitiesTest sets per test. */
function wp_has_ability(string $name): bool
{
    return in_array($name, $GLOBALS['nm_test_registered_abilities'] ?? [], true);
}

function novamira_is_read_mode(): bool
{
    return (bool) ($GLOBALS['nm_test_read_mode'] ?? false);
}
