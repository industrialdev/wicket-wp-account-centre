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
 * from WP-CLI); a run-once flag refuses a second run and is claimed
 * atomically so concurrent triggers cannot create two configs.
 *
 * AORM is not required: keys and defaults are literals here, never WicketAORM
 * class constants, so the migration works whether AORM is active, deactivated,
 * or never installed. If AORM activates later, the run-once flag keeps the
 * already-migrated config as the single record.
 *
 * KEY_MAP is the written key map: every one of AORM's 11 settings keys, its
 * destination in the config, and the default when the key is absent. Decision
 * strings are developer-facing diagnostics shown in the admin preview, not
 * translated UI copy; run warnings are translated.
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
     * Run-once flag. Holds a running marker while a run is in flight and the
     * final report once it has succeeded.
     */
    public const DONE_OPTION = 'wicket_acc_roster_migration_done';

    public const ADMIN_ACTION = 'wicket_acc_roster_migrate';

    public const NONCE_ACTION = 'wicket_acc_roster_migrate';

    /**
     * Error codes the admin notice is allowed to display.
     */
    private const NOTICE_ERROR_CODES = [
        'roster_migration_already_run',
        'roster_migration_flag_failed',
        'roster_config_name_required',
        'roster_config_name_too_long',
        'roster_config_invalid_type',
        'roster_config_invalid_json_field',
        'roster_config_create_failed',
        'roster_config_not_found',
        'roster_config_invalid_transition',
        'roster_config_update_failed',
    ];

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
     *   value; `groups` has no AORM path either. If the option carries one of
     *   them, the value passes through and the run reports that AORM itself
     *   ignores it (AORM routes anything but direct_assignment to
     *   relationship). Any other or absent value falls back to
     *   `relationship`, matching AORM's own fallback.
     * - merge_rules: merged onto the 5-field default map, each field default
     *   `imported`, matching MergeRules::DEFAULT_RULE.
     * - Legacy `wicket/org-roster/config` filter disagreement: the filter
     *   output is code, not stored data. The migrated config carries the
     *   stored option value; when a registered filter resolves a different
     *   membership.strategy at migration time, the run records a warning in
     *   its report and the filter keeps winning on the legacy path until M7.
     */
    public const KEY_MAP = [
        'roster_type' => [
            'destination' => 'roster_type',
            'default' => 'relationship',
            'decision' => '1:1 for relationship/direct_assignment; groups and membership_cycle pass through with a warning (AORM ignores them); absent/unknown falls back to relationship (AORM fallback)',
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
            'decision' => 'copied as stored, normalized to a string list',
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
            'decision' => 'copied as stored, normalized to a string list',
        ],
        'sync_batch_size' => [
            'destination' => 'settings.sync_batch_size',
            'default' => 50,
            'decision' => 'positive int; default matches SyncJobRunner::DEFAULT_BATCH_SIZE',
        ],
        'cleanup_ttl_days' => [
            'destination' => 'settings.cleanup_ttl_days',
            'default' => 30,
            'decision' => 'positive int; default matches SettingsPage::DEFAULT_CLEANUP_TTL_DAYS',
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
            'decision' => "merged onto the default map, each field matches MergeRules::DEFAULT_RULE ('imported')",
        ],
    ];

    private const MERGE_RULE_FIELDS = ['first_name', 'last_name', 'email', 'phone', 'title'];

    private const MERGE_RULE_VALUES = ['imported', 'original'];

    public function __construct(private ?ConfigService $configs = null)
    {
    }

    /**
     * Hook the manual admin-post trigger. Call once at plugin boot.
     */
    public function register(): void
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

        return is_array($done) && isset($done['config_id']) ? $done : null;
    }

    /**
     * Read-only preview for the admin screen: one row per AORM key with the
     * resolved value (normalized stored value or default), the destination,
     * and the decision.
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
                'value' => $this->resolveValue($key, $source),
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
        // WP-CLI and REST never fire admin_init, so the schema gate may not
        // have run yet on a freshly upgraded site.
        if (class_exists(Migrator::class) && method_exists(Migrator::class, 'run')) {
            (new Migrator())->run();
        }

        if (!$this->claimRun()) {
            return new WP_Error(
                'roster_migration_already_run',
                __('The settings migration has already run.', 'wicket-acc'),
            );
        }

        $source = $this->sourceSettings();
        $settings = [];
        $rosterType = ConfigService::TYPE_RELATIONSHIP;

        foreach (self::KEY_MAP as $key => $entry) {
            $value = $this->resolveValue($key, $source);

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
            delete_option(self::DONE_OPTION);

            return $created;
        }

        $published = $service->publish((int) $created['id']);

        if ($published instanceof WP_Error) {
            $this->rollbackDraft($service, (int) $created['id']);
            delete_option(self::DONE_OPTION);

            return $published;
        }

        $report = [
            'config_id' => (int) $created['id'],
            'migrated_at' => current_time('mysql', true),
            'source_present' => array_intersect_key($source, self::KEY_MAP) !== [],
            'roster_type' => $rosterType,
            'warnings' => $this->disagreements($rosterType, $source),
        ];

        if (update_option(self::DONE_OPTION, $report, false) === false) {
            $this->rollbackDraft($service, (int) $created['id']);
            delete_option(self::DONE_OPTION);

            return new WP_Error(
                'roster_migration_flag_failed',
                __('The migration run-once flag could not be stored.', 'wicket-acc'),
            );
        }

        return $report;
    }

    /**
     * Admin-post handler for the manual trigger button.
     */
    public function handleAdminPost(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die(
                esc_html__('This action requires POST.', 'wicket-acc'),
                '',
                ['response' => 405],
            );
        }

        if (!current_user_can(AdminMenu::CAPABILITY)) {
            wp_die(
                esc_html__('You do not have permission to run this migration.', 'wicket-acc'),
                '',
                ['response' => 403],
            );
        }

        check_admin_referer(self::NONCE_ACTION);

        $result = $this->run();
        $args = [
            'page' => AdminMenu::MENU_SLUG,
            'roster_migration' => $result instanceof WP_Error ? 'error' : 'done',
        ];

        if ($result instanceof WP_Error) {
            $args['roster_migration_code'] = $result->get_error_code();
        }

        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    /**
     * Whether a run error code is safe to display in the admin notice.
     */
    public static function isNoticeErrorCode(string $code): bool
    {
        return in_array($code, self::NOTICE_ERROR_CODES, true);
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
     * Claim the run-once flag atomically. False when a run already happened
     * or another run is in flight.
     */
    private function claimRun(): bool
    {
        if (get_option(self::DONE_OPTION) !== false) {
            return false;
        }

        return add_option(self::DONE_OPTION, ['status' => 'running'], '', 'no');
    }

    /**
     * Resolve one key's value from the stored option: normalized stored value
     * when present and usable, the key-map default otherwise.
     */
    private function resolveValue(string $key, array $source): mixed
    {
        $default = self::KEY_MAP[$key]['default'];
        $value = $source[$key] ?? null;

        if ($value === null) {
            return $default;
        }

        return match ($key) {
            'merge_rules' => $this->normalizeMergeRules($value, $default),
            'security_roles', 'protected_relationship_types' => $this->normalizeSlugList($value),
            'sync_batch_size', 'cleanup_ttl_days' => $this->normalizePositiveInt($value, $default),
            'roster_type', 'base_member_role', 'relationship_type', 'email_address_type', 'phone_number_type', 'phone_match_type' => is_scalar($value) ? trim((string) $value) : $default,
            default => $value,
        };
    }

    /**
     * Merge stored merge_rules onto the 5-field default map; invalid or
     * missing fields keep the default rule.
     */
    private function normalizeMergeRules(mixed $value, array $default): array
    {
        $value = is_array($value) ? $value : [];
        $out = [];

        foreach (self::MERGE_RULE_FIELDS as $field) {
            $rule = $value[$field] ?? null;
            $out[$field] = is_string($rule) && in_array($rule, self::MERGE_RULE_VALUES, true)
                ? $rule
                : $default[$field];
        }

        return $out;
    }

    /**
     * Slug list: arrays are filtered to non-empty strings; a comma-separated
     * string (how AORM's settings form posts security_roles) is split.
     *
     * @return string[]
     */
    private function normalizeSlugList(mixed $value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        if (!is_array($value)) {
            return [];
        }

        $out = [];

        foreach ($value as $item) {
            if (is_string($item) || is_int($item) || is_float($item)) {
                $item = trim((string) $item);
                if ($item !== '') {
                    $out[] = $item;
                }
            }
        }

        return array_values($out);
    }

    private function normalizePositiveInt(mixed $value, int $default): int
    {
        if (!is_numeric($value)) {
            return $default;
        }

        $int = (int) $value;

        return $int > 0 ? $int : $default;
    }

    /**
     * Remove a draft created by a failed run.
     */
    private function rollbackDraft(ConfigService $service, int $id): void
    {
        $deleted = $service->delete($id);

        if ($deleted instanceof WP_Error) {
            // Leave a trace: a stray draft would otherwise be silent.
            error_log(sprintf(
                'wicket-acc roster migration rollback failed for config %d: %s',
                $id,
                $deleted->get_error_code(),
            ));
        }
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
        $storedType = is_string($source['roster_type'] ?? null) ? $source['roster_type'] : '';

        if (in_array($storedType, [ConfigService::TYPE_MEMBERSHIP_CYCLE, ConfigService::TYPE_GROUPS], true)) {
            $warnings[] = sprintf(
                /* translators: %s: roster type value stored in AORM settings. */
                __('roster_type=%s was stored in AORM settings; AORM itself ignores it and routes to relationship.', 'wicket-acc'),
                $storedType,
            );
        }

        $legacyStrategy = $this->legacyFilterStrategy($warnings);

        if ($legacyStrategy !== null) {
            $expected = $this->strategyForType($rosterType);

            if ($legacyStrategy !== $expected) {
                $warnings[] = sprintf(
                    /* translators: 1: legacy strategy, 2: migrated config type, 3: expected legacy strategy. */
                    __('The wicket/org-roster/config filter resolves membership.strategy=%1$s but the migrated config type is %2$s (legacy strategy %3$s). The filter keeps winning on the legacy path until M7.', 'wicket-acc'),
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
     * it cannot be read: OrgMan disabled, no filter registered on either
     * legacy hook, absent class, or filter error.
     *
     * @param string[] $warnings Appended to when the legacy filter throws.
     */
    private function legacyFilterStrategy(array &$warnings): ?string
    {
        if (!apply_filters('wicket/org-roster/enabled', true)) {
            return null;
        }

        if (!has_filter('wicket/org-roster/config') && !has_filter('wicket/acc/orgman/config')) {
            return null;
        }

        $class = '\\WicketORM\\Config\\OrgManConfig';

        if (!class_exists($class) || !method_exists($class, 'get')) {
            return null;
        }

        try {
            $config = $class::get();
        } catch (\Throwable $e) {
            $warnings[] = sprintf(
                /* translators: %s: exception class name. */
                __('The legacy wicket/org-roster/config filter failed to evaluate (%s).', 'wicket-acc'),
                get_class($e),
            );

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
