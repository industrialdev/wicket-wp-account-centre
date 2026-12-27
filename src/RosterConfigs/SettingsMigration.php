<?php

declare(strict_types=1);

namespace WicketAcc\RosterConfigs;

use WP_Error;

// No direct access
defined('ABSPATH') || exit;

/**
 * Manual, run-once migration of AORM's global settings into one published
 * roster config (WWID-3033, plan M1 T4).
 *
 * Additive only: AORM's `wicket_aorm_settings` option is read and never
 * modified, so the legacy read path stays intact and no site changes on
 * upgrade. The trigger is an explicit admin action (or a direct run() call
 * from WP-CLI); a run-once flag refuses a second run.
 *
 * AORM is not required: keys and defaults are literals here, never WicketAORM
 * class constants, so the migration works whether AORM is active, deactivated,
 * or never installed. If AORM activates later, the run-once flag keeps the
 * already-migrated config as the single record.
 *
 * KEY_MAP is the written key map: every one of AORM's 11 settings keys, its
 * destination in the config, and the default when the key is absent.
 *
 * @see atlas://plans/feature-roster-manager-block.md
 */
final class SettingsMigration
{
    /**
     * AORM's global settings option. Read-only source.
     */
    public const SOURCE_OPTION = 'wicket_aorm_settings';

    /**
     * Run-once flag. Stores the run report once the migration has succeeded.
     */
    public const DONE_OPTION = 'wicket_acc_roster_migration_done';

    public const ADMIN_ACTION = 'wicket_acc_roster_migrate';

    public const NONCE_ACTION = 'wicket_acc_roster_migrate';

    /**
     * Name of the single config a run creates.
     */
    public const CONFIG_NAME = 'AORM settings (migrated)';

    /**
     * Written key map: AORM key => destination, default, and the decision
     * taken where the value needs interpretation.
     *
     * Destination `roster_type` is the config column; `settings.<key>` is a
     * key inside the config's settings JSON. Config settings use the same
     * snake_case key names as AORM so the map is a straight, auditable copy.
     *
     * Decisions:
     * - roster_type: `relationship` and `direct_assignment` copy 1:1.
     *   `membership_cycle` is a first-class config type with no AORM source
     *   value; if the option ever carries it, it copies through as
     *   membership_cycle and the run reports that AORM itself ignores it
     *   (AORM routes anything but direct_assignment to relationship).
     *   Any other or absent value falls back to `relationship`, matching
     *   AORM's own fallback.
     * - merge_rules: every field defaults to `imported`, matching
     *   MergeRules::DEFAULT_RULE.
     * - Legacy `wicket/org-roster/config` filter disagreement: the filter
     *   output is code, not stored data. The migrated config carries the
     *   stored option value; when the filter resolves a different
     *   membership.strategy at migration time, the run records a warning in
     *   its report and the filter keeps winning on the legacy path until M7.
     */
    public const KEY_MAP = [
        'roster_type' => [
            'destination' => 'roster_type',
            'default' => 'relationship',
            'decision' => '1:1; membership_cycle passes through; absent/unknown falls back to relationship (AORM fallback)',
        ],
        'base_member_role' => [
            'destination' => 'settings.base_member_role',
            'default' => '',
            'decision' => 'copied as stored',
        ],
        'relationship_type' => [
            'destination' => 'settings.relationship_type',
            'default' => '',
            'decision' => "'' means the Account Centre default relationship type",
        ],
        'protected_relationship_types' => [
            'destination' => 'settings.protected_relationship_types',
            'default' => [],
            'decision' => 'copied as stored',
        ],
        'email_address_type' => [
            'destination' => 'settings.email_address_type',
            'default' => 'work',
            'decision' => 'default matches SyncService::DEFAULT_EMAIL_TYPE',
        ],
        'phone_number_type' => [
            'destination' => 'settings.phone_number_type',
            'default' => 'work',
            'decision' => 'default matches SyncService::DEFAULT_PHONE_TYPE',
        ],
        'phone_match_type' => [
            'destination' => 'settings.phone_match_type',
            'default' => '',
            'decision' => "'' means Any type (MatchingService::DEFAULT_PHONE_MATCH_TYPE)",
        ],
        'security_roles' => [
            'destination' => 'settings.security_roles',
            'default' => [],
            'decision' => 'copied as stored',
        ],
        'sync_batch_size' => [
            'destination' => 'settings.sync_batch_size',
            'default' => 50,
            'decision' => 'default matches SyncJobRunner::DEFAULT_BATCH_SIZE',
        ],
        'cleanup_ttl_days' => [
            'destination' => 'settings.cleanup_ttl_days',
            'default' => 30,
            'decision' => 'default matches SettingsPage::DEFAULT_CLEANUP_TTL_DAYS',
        ],
        'merge_rules' => [
            'destination' => 'settings.merge_rules',
            'default' => [
                'first_name' => 'imported',
                'last_name' => 'imported',
                'email' => 'imported',
                'phone' => 'imported',
                'title' => 'imported',
            ],
            'decision' => "default matches MergeRules::DEFAULT_RULE ('imported' per field)",
        ],
    ];

    public function __construct(private ?ConfigService $configs = null)
    {
        add_action('admin_post_' . self::ADMIN_ACTION, [$this, 'handleAdminPost']);
    }

    /**
     * True once a run has succeeded.
     */
    public function isDone(): bool
    {
        $done = get_option(self::DONE_OPTION);

        return is_array($done) && isset($done['config_id']);
    }

    /**
     * The stored run report, or null when the migration has not run.
     */
    public function report(): ?array
    {
        $done = get_option(self::DONE_OPTION);

        return is_array($done) ? $done : null;
    }

    /**
     * Read-only preview for the admin screen: one row per AORM key with the
     * stored value (or the default), the destination, and the decision.
     *
     * @return array<int, array{key: string, destination: string, value: mixed, default: mixed, decision: string}>
     */
    public function preview(): array
    {
        $source = $this->sourceSettings();
        $rows = [];

        foreach (self::KEY_MAP as $key => $entry) {
            $rows[] = [
                'key' => $key,
                'destination' => $entry['destination'],
                'value' => array_key_exists($key, $source) ? $source[$key] : $entry['default'],
                'default' => $entry['default'],
                'decision' => $entry['decision'],
            ];
        }

        return $rows;
    }

    /**
     * Run the migration once: create one published config from the key map.
     *
     * @return array|WP_Error The run report, or an error.
     */
    public function run(): array|WP_Error
    {
        if ($this->isDone()) {
            return new WP_Error(
                'roster_migration_already_run',
                __('The settings migration has already run.', 'wicket-acc'),
            );
        }

        $source = $this->sourceSettings();
        $settings = [];
        $rosterType = ConfigService::TYPE_RELATIONSHIP;

        foreach (self::KEY_MAP as $key => $entry) {
            $value = array_key_exists($key, $source) ? $source[$key] : $entry['default'];

            if ($entry['destination'] === 'roster_type') {
                $rosterType = $this->mapRosterType($value);
                continue;
            }

            $settings[substr($entry['destination'], strlen('settings.'))] = $value;
        }

        $service = $this->configs ?? new ConfigService();

        $created = $service->create([
            'name' => self::CONFIG_NAME,
            'roster_type' => $rosterType,
            'settings' => $settings,
        ]);

        if ($created instanceof WP_Error) {
            return $created;
        }

        $published = $service->publish((int) $created['id']);

        if ($published instanceof WP_Error) {
            // Roll the draft back so a failed run leaves no stray config.
            $service->delete((int) $created['id']);

            return $published;
        }

        $report = [
            'config_id' => (int) $created['id'],
            'migrated_at' => current_time('mysql', true),
            'source_present' => $source !== [],
            'roster_type' => $rosterType,
            'warnings' => $this->disagreements($rosterType, $source),
        ];

        update_option(self::DONE_OPTION, $report, false);

        return $report;
    }

    /**
     * Admin-post handler for the manual trigger button.
     */
    public function handleAdminPost(): void
    {
        if (!current_user_can(AdminMenu::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to run this migration.', 'wicket-acc'));
        }

        check_admin_referer(self::NONCE_ACTION);

        $result = $this->run();
        $status = $result instanceof WP_Error ? 'error' : 'done';

        wp_safe_redirect(
            add_query_arg(
                [
                    'page' => AdminMenu::MENU_SLUG,
                    'roster_migration' => $status,
                    'roster_migration_code' => $result instanceof WP_Error ? $result->get_error_code() : '',
                ],
                admin_url('admin.php'),
            )
        );
        exit;
    }

    /**
     * Map the AORM roster_type value onto a config type. Unknown or absent
     * values fall back to relationship, matching AORM's own fallback.
     */
    public function mapRosterType(mixed $value): string
    {
        $value = is_string($value) ? $value : '';

        return match ($value) {
            ConfigService::TYPE_DIRECT_ASSIGNMENT => ConfigService::TYPE_DIRECT_ASSIGNMENT,
            ConfigService::TYPE_MEMBERSHIP_CYCLE => ConfigService::TYPE_MEMBERSHIP_CYCLE,
            ConfigService::TYPE_GROUPS => ConfigService::TYPE_GROUPS,
            default => ConfigService::TYPE_RELATIONSHIP,
        };
    }

    /**
     * Legacy-path warnings recorded in the run report. Never alters the
     * migrated config: the legacy filter keeps winning until M7.
     *
     * @return string[]
     */
    private function disagreements(string $rosterType, array $source): array
    {
        $warnings = [];

        if (($source['roster_type'] ?? null) === ConfigService::TYPE_MEMBERSHIP_CYCLE) {
            $warnings[] = 'roster_type=membership_cycle was stored in AORM settings; AORM itself ignores it and routes to relationship.';
        }

        $legacyStrategy = $this->legacyFilterStrategy();

        if ($legacyStrategy !== null) {
            $expected = $this->strategyForType($rosterType);

            if ($legacyStrategy !== $expected) {
                $warnings[] = sprintf(
                    'The wicket/org-roster/config filter resolves membership.strategy=%s but the migrated config type is %s (legacy strategy %s). The filter keeps winning on the legacy path until M7.',
                    $legacyStrategy,
                    $rosterType,
                    $expected,
                );
            }
        }

        return $warnings;
    }

    /**
     * Strategy the legacy read path resolves at migration time, or null when
     * it cannot be read (absent class, disabled, or filter error).
     */
    private function legacyFilterStrategy(): ?string
    {
        $class = '\\WicketORM\\Config\\OrgManConfig';

        if (!class_exists($class) || !method_exists($class, 'get')) {
            return null;
        }

        try {
            $config = $class::get();
        } catch (\Throwable) {
            return null;
        }

        if (!is_array($config)) {
            return null;
        }

        $strategy = $config['membership']['strategy'] ?? null;

        return is_string($strategy) && $strategy !== '' ? $strategy : null;
    }

    private function strategyForType(string $type): string
    {
        return match ($type) {
            ConfigService::TYPE_DIRECT_ASSIGNMENT => 'direct',
            ConfigService::TYPE_GROUPS => 'groups',
            ConfigService::TYPE_MEMBERSHIP_CYCLE => 'membership_cycle',
            // AORM's relationship path relies on the MDP cascade.
            default => 'cascade',
        };
    }

    /**
     * @return array The stored AORM settings, or an empty array when absent.
     */
    private function sourceSettings(): array
    {
        $raw = get_option(self::SOURCE_OPTION, []);

        return is_array($raw) ? $raw : [];
    }
}
