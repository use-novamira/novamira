<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Novamira\Features;

if (!defined('ABSPATH')) {
    exit();
}

const OPTION_STATES = 'novamira_feature_preferences';

/**
 * The stored choices, read as booleans: those for features that can be turned on and off, and those for features
 * nothing registers in this request. A choice for a feature that cannot be turned off is dropped.
 *
 * @param array<array-key, mixed> $raw
 * @return array{array<string, bool>, array<string, bool>}
 */
function stored_choices(array $raw, FeatureRegistry $registry): array
{
    $states = [];
    $unregistered = [];
    /** @var mixed $active */
    foreach ($raw as $id => $active) {
        if (!is_string($id)) {
            continue;
        }
        $chosen = in_array($active, [true, 1, '1'], strict: true);
        $definition = $registry->get($id);
        if ($definition === null) {
            $unregistered[$id] = $chosen;
            continue;
        }
        if ($definition->toggleable) {
            $states[$id] = $chosen;
        }
    }

    return [$states, $unregistered];
}

// @mago-expect lint:file-name -- includes/ uses lowercase module filenames rather than PSR-4 filenames.
final class StateStore
{
    /** @var array<int, array<string, bool>> */
    private array $cache = [];

    /** @var array<int, bool> */
    private array $needsReconciliation = [];

    /**
     * Choices stored for features nothing registers in this request, as when the plugin that provides them is
     * deactivated for a while. They are kept as they are and written back with the others.
     *
     * @var array<int, array<string, bool>>
     */
    private array $unregistered = [];

    public function __construct(
        private FeatureRegistry $registry,
        private Resolver $resolver,
    ) {}

    /** @return array<string, bool> */
    public function all(): array
    {
        $site = $this->siteId();
        if (array_key_exists($site, $this->cache)) {
            return $this->cache[$site];
        }
        /** @var mixed $stored */
        $stored = get_option(OPTION_STATES, default_value: []);
        $raw = is_array($stored) ? $stored : [];
        [$states, $unregistered] = stored_choices($raw, $this->registry);
        $states = $this->migrateLegacyPreferences($states);
        $this->cache[$site] = $states;
        $this->unregistered[$site] = $unregistered;
        $this->needsReconciliation[$site] = ($states + $unregistered) !== $raw;

        return $states;
    }

    public function reconcile(): void
    {
        $site = $this->siteId();
        $states = $this->all();
        $normalized = $this->resolver->normalize($states);
        if (($this->needsReconciliation[$site] ?? false) || $normalized !== $states) {
            update_option(OPTION_STATES, $normalized + $this->unregistered[$site], autoload: false);
        }
        $this->cache[$site] = $normalized;
        $this->needsReconciliation[$site] = false;
    }

    /** @param array<string, bool> $states */
    public function replace(array $states): void
    {
        $clean = [];
        foreach ($states as $id => $active) {
            $definition = $this->registry->get($id);
            if ($definition === null || !$definition->toggleable) {
                continue;
            }
            $clean[$id] = $active;
        }
        $clean = $this->resolver->normalize($clean);
        $site = $this->siteId();
        $this->all();
        update_option(OPTION_STATES, $clean + $this->unregistered[$site], autoload: false);
        $this->cache[$site] = $clean;
        $this->needsReconciliation[$site] = false;
    }

    private function siteId(): int
    {
        return function_exists('get_current_blog_id') ? get_current_blog_id() : 0;
    }

    /**
     * Import each domain-specific toggle only while its central feature key is absent.
     * Once imported, the feature store is the sole source of truth.
     *
     * @param array<string, bool> $states
     * @return array<string, bool>
     */
    private function migrateLegacyPreferences(array $states): array
    {
        $missing = new \stdClass();
        foreach ($this->registry->definitions() as $id => $definition) {
            if (!$definition->toggleable || array_key_exists($id, $states)) {
                continue;
            }
            foreach ($definition->legacyOptions as $option) {
                /** @var mixed $legacy */
                $legacy = get_option($option, default_value: $missing);
                if ($legacy === $missing) {
                    continue;
                }
                $states[$id] = filter_var($legacy, FILTER_VALIDATE_BOOLEAN);
                break;
            }
        }

        return $states;
    }
}
