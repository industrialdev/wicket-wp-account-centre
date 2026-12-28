<?php

declare(strict_types=1);

namespace WicketAcc\RosterConfigs;

// No direct access
defined('ABSPATH') || exit;

/**
 * Validates a roster config's named roles and relationship types against the
 * client's MDP environment (WWID-3033, plan M2 T1).
 *
 * A confirmed mismatch returns a warning. Publish and restore refuse while
 * warnings exist, and a published config refuses a save with mismatches;
 * saving a draft stays allowed so an admin can fix the values. A stale lookup
 * cache is refreshed once before a mismatch is reported, and an unavailable
 * lookup produces a non-blocking notice instead of a warning.
 *
 * @see atlas://plans/feature-roster-manager-block.md
 */
final class ConfigValidator
{
    public function __construct(private ?MdpLookup $lookup = null)
    {
    }

    /**
     * Blocking mismatch warnings.
     *
     * @param array<string, mixed> $settings
     * @return string[] Human-readable warnings; empty when clean.
     */
    public function warnings(array $settings): array
    {
        $lookup = $this->lookup ?? new MdpLookup();
        $warnings = [];

        $namedRoles = SettingsSchema::namedRoles($settings);

        if ($namedRoles !== []) {
            $roles = $lookup->roles();
            $mismatch = $roles === null ? [] : $this->unknown($namedRoles, $roles);

            // A mismatch may be a stale cache; refresh once before reporting.
            if ($mismatch !== []) {
                $fresh = $lookup->roles(true);
                $mismatch = $fresh === null ? [] : $this->unknown($namedRoles, $fresh);
            }

            foreach ($mismatch as $role) {
                $warnings[] = sprintf(
                    /* translators: %s: role slug. */
                    __('Security role "%s" does not exist in MDP.', 'wicket-acc'),
                    $role,
                );
            }
        }

        $namedTypes = SettingsSchema::namedRelationshipTypes($settings);

        if ($namedTypes !== []) {
            $types = $lookup->relationshipTypes();
            $mismatch = $types === null ? [] : $this->unknown($namedTypes, $types);

            if ($mismatch !== []) {
                $fresh = $lookup->relationshipTypes(true);
                $mismatch = $fresh === null ? [] : $this->unknown($namedTypes, $fresh);
            }

            foreach ($mismatch as $type) {
                $warnings[] = sprintf(
                    /* translators: %s: relationship type slug. */
                    __('Relationship type "%s" does not exist in MDP.', 'wicket-acc'),
                    $type,
                );
            }
        }

        return $warnings;
    }

    /**
     * Non-blocking notices: say when a lookup could not run so the admin
     * knows the check was skipped.
     *
     * @param array<string, mixed> $settings
     * @return string[]
     */
    public function notices(array $settings): array
    {
        $lookup = $this->lookup ?? new MdpLookup();
        $notices = [];

        if (SettingsSchema::namedRoles($settings) !== [] && $lookup->roles() === null) {
            $notices[] = __('Could not check security roles against MDP right now.', 'wicket-acc');
        }

        if (SettingsSchema::namedRelationshipTypes($settings) !== [] && $lookup->relationshipTypes() === null) {
            $notices[] = __('Could not check relationship types against MDP right now.', 'wicket-acc');
        }

        return $notices;
    }

    /**
     * @param string[] $named
     * @param string[] $known
     * @return string[]
     */
    private function unknown(array $named, array $known): array
    {
        $known = array_map('strtolower', $known);
        $out = [];

        foreach ($named as $name) {
            if (!in_array(strtolower($name), $known, true)) {
                $out[] = $name;
            }
        }

        return $out;
    }
}
