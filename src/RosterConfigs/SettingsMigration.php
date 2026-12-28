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
 * or never installed. When no AORM settings exist, the run creates a
 * defaults-only config and does NOT consume the run: once AORM settings
 * appear (AORM activates later, or the option is written), a later run
 * migrates them into that same config.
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
     * Seconds after which an in-flight marker is treated as abandoned (a
     * crashed request must not block the migration forever).
     */
    public const RUN_STALE_SECONDS = 600;

    /**
     * Error codes the admin notice is allowed to display.
     */
    private const NOTICE_ERROR_CODES = [
        'roster_migration_already_run',
        'roster_migration_flag_failed',
        'roster_migration_failed',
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
     *   stored option value. When a registered filter CHANGES the resolved
     *   membership.strategy to a value that disagrees with the migrated
     *   config type, the run records a warning and the filter keeps winning
     *   on the legacy path until M7. A filter that leaves the strategy alone
     *   never produces a warning, even when the ORM default differs.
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
            'decision' => 'copied as stored, normalized to a unique string list',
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
            'decision' => 'copied as stored, normalized to a unique string list',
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

    private const LEGACY_HOOKS = ['wicket/org-roster/config', 'wicket/acc/orgman/config'];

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
     * True once a run migrated real AORM settings. A defaults-only run does
     * not count, so AORM activating later can still be migrated.
     */
    public function isDone(): bool
    {
        $report = $this->report();

        return $report !== null && ($report['source_present'] ?? false) === true;
    }

    /**
     * The stored run report, or null when the migration has not produced one.
     */
    public function report(): ?array
    {
        $done = get_option(self::DONE_OPTION);

        return is_array($done) && isset($done['config_id']) ? $done : null;
    }

    /**
     * Read-only preview for the admin screen: one row per AORM key with the
     * value that will be written (normalized, roster_type mapped), the
     * destination, and the decision.
     *
     * @return array<int, array{key: string, destination: string, value: mixed, default: mixed, decision: string}>
     */
    public function preview(): array
    {
        $source = $this->sourceSettings();
        $rows = [];

        foreach (self::KEY_MAP as $key => $entry) {
            $value = $this->resolveValue($key, $source);

            if ($key === 'roster_type') {
                $value = $this->mapRosterType($value);
            }

            $rows[] = [
                'key' => $key,
                'destination' => $entry['destination'],
                'value' => $value,
                'default' => $entry['default'],
                'decision' => $entry['decision'],
            ];
        }

        return $rows;
    }

    /**
     * Run the migration once: create (or refresh) one published config from
     * the key map.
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

        if ($this->isDone()) {
            return $this->alreadyRun();
        }

        $raw = get_option(self::DONE_OPTION, null);

        if (is_array($raw) && ($raw['status'] ?? '') === 'running') {
            if ((int) ($raw['started_at'] ?? 0) >= time() - self::RUN_STALE_SECONDS) {
                return $this->alreadyRun();
            }

            // Abandoned marker from a crashed run: reclaim it.
            delete_option(self::DONE_OPTION);
            $raw = null;
        }

        $existingReport = is_array($raw) && isset($raw['config_id']) ? $raw : null;

        if (!$this->claimRun($existingReport, $raw)) {
            return $this->alreadyRun();
        }

        $createdId = null;
        $service = $this->configs ?? new ConfigService();

        try {
            $source = $this->sourceSettings();
            $sourcePresent = array_intersect_key($source, self::KEY_MAP) !== [];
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

            // Compute warnings before writing anything: a legacy filter
            // callback can throw or be slow.
            $warnings = $this->disagreements($rosterType, $source);

            $configId = $this->writeConfig($service, $existingReport, $rosterType, $settings, $createdId);

            if ($configId instanceof WP_Error) {
                delete_option(self::DONE_OPTION);

                return $configId;
            }

            $report = [
                'config_id' => $configId,
                'migrated_at' => current_time('mysql', true),
                'source_present' => $sourcePresent,
                'roster_type' => $rosterType,
                'warnings' => $warnings,
            ];

            if (update_option(self::DONE_OPTION, $report, false) === false) {
                if ($createdId !== null) {
                    $this->rollbackDraft($service, $createdId);
                }
                delete_option(self::DONE_OPTION);

                return new WP_Error(
                    'roster_migration_flag_failed',
                    __('The migration run-once flag could not be stored.', 'wicket-acc'),
                );
            }

            return $report;
        } catch (\Throwable $e) {
            if ($createdId !== null) {
                $this->rollbackDraft($service, $createdId);
            }
            delete_option(self::DONE_OPTION);

            return new WP_Error(
                'roster_migration_failed',
                sprintf(
                    /* translators: %s: exception class name. */
                    __('The migration failed: %s', 'wicket-acc'),
                    get_class($e),
                ),
            );
        }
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

    private function alreadyRun(): WP_Error
    {
        return new WP_Error(
            'roster_migration_already_run',
            __('The settings migration has already run.', 'wicket-acc'),
        );
    }

    /**
     * Write the config: refresh the config from an earlier defaults-only run
     * (or create one when missing), and ensure it is published.
     *
     * @param int|null $createdId Set to the new config id when this call created one.
     * @return int|WP_Error The config id, or an error.
     */
    private function writeConfig(
        ConfigService $service,
        ?array $existingReport,
        string $rosterType,
        array $settings,
        ?int &$createdId,
    ): int|WP_Error {
        if ($existingReport !== null) {
            $id = (int) $existingReport['config_id'];
            $existing = $service->get($id);

            if ($existing !== null) {
                $updated = $service->update($id, [
                    'roster_type' => $rosterType,
                    'settings' => $settings,
                ]);

                if ($updated instanceof WP_Error) {
                    return $updated;
                }

                if ($updated['status'] === ConfigService::STATUS_DRAFT) {
                    $published = $service->publish($id);

                    return $published instanceof WP_Error ? $published : $id;
                }

                if ($updated['status'] === ConfigService::STATUS_ARCHIVED) {
                    $restored = $service->restore($id);

                    return $restored instanceof WP_Error ? $restored : $id;
                }

                return $id;
            }
        }

        $created = $service->create([
            'name' => self::CONFIG_NAME,
            'roster_type' => $rosterType,
            'settings' => $settings,
        ]);

        if ($created instanceof WP_Error) {
            return $created;
        }

        $createdId = (int) $created['id'];
        $published = $service->publish($createdId);

        if ($published instanceof WP_Error) {
            $this->rollbackDraft($service, $createdId);
            $createdId = null;

            return $published;
        }

        return $createdId;
    }

    /**
     * Claim the run-once flag atomically: INSERT IGNORE for a first run, a
     * conditional replace for reclaiming a defaults-only report. False when
     * another run holds the flag.
     */
    private function claimRun(?array $existingReport, mixed $raw): bool
    {
        global $wpdb;

        $marker = maybe_serialize(['status' => 'running', 'started_at' => time()]);

        if ($existingReport === null) {
            $wpdb->last_error = '';
            $inserted = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                self::DONE_OPTION,
                $marker,
            ));

            return $wpdb->last_error === '' && $inserted === 1;
        }

        // Defaults-only report: only reclaim if nobody replaced it since we
        // read it.
        $wpdb->last_error = '';
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s, autoload = 'no' WHERE option_name = %s AND option_value = %s",
            $marker,
            self::DONE_OPTION,
            maybe_serialize($raw),
        ));

        return $wpdb->last_error === '' && $updated === 1;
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
            'email_address_type', 'phone_number_type' => is_scalar($value) && trim((string) $value) !== ''
                ? trim((string) $value)
                : $default,
            'roster_type', 'base_member_role', 'relationship_type', 'phone_match_type' => is_scalar($value)
                ? trim((string) $value)
                : $default,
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
     * Duplicates are dropped, matching AORM's sanitizer.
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

        return array_values(array_unique($out));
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
     * Strategy the legacy filter path resolves, but ONLY when a registered
     * filter actually changes it relative to the unfiltered baseline. Returns
     * null when OrgMan is disabled, no filter is registered, or the filter
     * leaves the strategy alone.
     *
     * @param string[] $warnings Appended to when the legacy filter throws.
     */
    private function legacyFilterStrategy(array &$warnings): ?string
    {
        try {
            if (!apply_filters('wicket/org-roster/enabled', true)) {
                return null;
            }
        } catch (\Throwable $e) {
            $warnings[] = sprintf(
                /* translators: %s: exception class name. */
                __('The wicket/org-roster/enabled filter failed to evaluate (%s).', 'wicket-acc'),
                get_class($e),
            );

            return null;
        }

        $hasFilter = false;

        foreach (self::LEGACY_HOOKS as $hook) {
            if (has_filter($hook)) {
                $hasFilter = true;
                break;
            }
        }

        if (!$hasFilter) {
            return null;
        }

        $class = '\\WicketORM\\Config\\OrgManConfig';

        if (!class_exists($class) || !method_exists($class, 'get')) {
            return null;
        }

        try {
            $baseline = $this->strategyWithLegacyHooks(function () use ($class): ?string {
                return $this->readLegacyStrategy($class);
            }, false);

            $filtered = $this->readLegacyStrategy($class);
        } catch (\Throwable $e) {
            $warnings[] = sprintf(
                /* translators: %s: exception class name. */
                __('The legacy wicket/org-roster/config filter failed to evaluate (%s).', 'wicket-acc'),
                get_class($e),
            );

            return null;
        }

        // Only a filter that changes the strategy is a disagreement worth
        // reporting; the ORM default alone is not the filter's doing.
        return $filtered !== null && $filtered !== $baseline ? $filtered : null;
    }

    private function readLegacyStrategy(string $class): ?string
    {
        $config = $class::get();

        if (!is_array($config)) {
            return null;
        }

        $strategy = $config['membership']['strategy'] ?? null;

        return is_string($strategy) && $strategy !== '' ? $strategy : null;
    }

    /**
     * Call $fn with the legacy filter hooks temporarily removed ($enabled
     * false) or in place ($enabled true), restoring the hook state after.
     */
    private function strategyWithLegacyHooks(callable $fn, bool $enabled): ?string
    {
        if ($enabled) {
            return $fn();
        }

        $saved = [];

        foreach (self::LEGACY_HOOKS as $hook) {
            if (isset($GLOBALS['wp_filter'][$hook])) {
                $saved[$hook] = $GLOBALS['wp_filter'][$hook];
                unset($GLOBALS['wp_filter'][$hook]);
            }
        }

        try {
            return $fn();
        } finally {
            foreach ($saved as $hook => $wpHook) {
                $GLOBALS['wp_filter'][$hook] = $wpHook;
            }
        }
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
