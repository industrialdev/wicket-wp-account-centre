<?php

declare(strict_types=1);

namespace WicketAcc\RosterConfigs;

use WP_Error;

// No direct access
defined('ABSPATH') || exit;

/**
 * Create, read, and transition roster configs (WWID-3033).
 *
 * Status is an explicit FSM: draft -> published -> archived, with publish /
 * unpublish / archive / restore as the only named transitions. Restore returns
 * an archived config to published, its prior status. Anything else is refused,
 * fail closed. Archive, unpublish, and delete refuse while the config is in use
 * (bindings plus block references).
 *
 * Also owns the org and group bindings: each bound UUID points at one
 * published config, and rebinding replaces the row in place.
 *
 * @see atlas://plans/feature-roster-manager-block.md
 */
final class ConfigService
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_ARCHIVED = 'archived';

    public const TYPE_CASCADING = 'cascading';
    public const TYPE_DIRECT_ASSIGNMENT = 'direct_assignment';
    public const TYPE_GROUPS = 'groups';
    public const TYPE_RELATIONSHIP = 'relationship';
    public const TYPE_MEMBERSHIP_CYCLE = 'membership_cycle';

    /**
     * Named transitions: action => [from status => to status].
     */
    private const TRANSITIONS = [
        'publish' => [self::STATUS_DRAFT => self::STATUS_PUBLISHED],
        'unpublish' => [self::STATUS_PUBLISHED => self::STATUS_DRAFT],
        'archive' => [self::STATUS_PUBLISHED => self::STATUS_ARCHIVED],
        'restore' => [self::STATUS_ARCHIVED => self::STATUS_PUBLISHED],
    ];

    /**
     * Roster types a config may declare. `relationship` mirrors the AORM
     * setting value so the M1 T4 key map can migrate 1:1; `cascading` is the
     * prototype name for connection-plus-seat behavior; `membership_cycle`
     * is a first-class type (plan open question 7) with no AORM option
     * counterpart.
     */
    private const TYPES = [
        self::TYPE_CASCADING,
        self::TYPE_DIRECT_ASSIGNMENT,
        self::TYPE_GROUPS,
        self::TYPE_RELATIONSHIP,
        self::TYPE_MEMBERSHIP_CYCLE,
    ];

    /**
     * Create a config. New configs always start as drafts.
     *
     * @return array|WP_Error The stored row, or an error on invalid input.
     */
    public function create(array $data): array|WP_Error
    {
        $name = sanitize_text_field(trim((string) ($data['name'] ?? '')));

        if ($name === '') {
            return new WP_Error(
                'roster_config_name_required',
                __('A config name is required.', 'wicket-acc'),
            );
        }

        if (mb_strlen($name) > 191) {
            return new WP_Error(
                'roster_config_name_too_long',
                __('A config name must be 191 characters or fewer.', 'wicket-acc'),
            );
        }

        $rosterType = (string) ($data['roster_type'] ?? self::TYPE_CASCADING);

        if (!in_array($rosterType, self::TYPES, true)) {
            return new WP_Error(
                'roster_config_invalid_type',
                __('Unknown roster type.', 'wicket-acc'),
            );
        }

        $settingsValidation = $this->validateJsonField($data['settings'] ?? null, 'settings');

        if ($settingsValidation instanceof WP_Error) {
            return $settingsValidation;
        }

        $devValidation = $this->validateJsonField($data['developer_settings'] ?? null, 'developer_settings');

        if ($devValidation instanceof WP_Error) {
            return $devValidation;
        }

        $developerSettings = $this->sanitizeDeveloperSettings($data['developer_settings'] ?? null);

        global $wpdb;

        $now = current_time('mysql', true);

        $inserted = $wpdb->insert(
            $this->table(),
            [
                'name' => $name,
                'roster_type' => $rosterType,
                'status' => self::STATUS_DRAFT,
                'settings' => $this->encode(SettingsSchema::sanitizeSubmitted(
                    is_array($data['settings'] ?? null) ? $data['settings'] : [],
                )),
                'developer_settings' => $this->encode($developerSettings),
                'created_at' => $now,
                'updated_at' => $now,
            ],
            ['%s', '%s', '%s', '%s', '%s', '%s', '%s'],
        );

        if ($inserted === false) {
            return new WP_Error(
                'roster_config_create_failed',
                __('The config could not be stored.', 'wicket-acc'),
            );
        }

        return $this->get((int) $wpdb->insert_id) ?? new WP_Error(
            'roster_config_create_failed',
            __('The config could not be read back.', 'wicket-acc'),
        );
    }

    /**
     * Update the provided fields of one config. Omitted fields stay untouched.
     *
     * @return array|WP_Error The updated row, or an error.
     */
    public function update(int $id, array $data): array|WP_Error
    {
        $existing = $this->get($id);

        if ($existing === null) {
            return new WP_Error(
                'roster_config_not_found',
                __('Config not found.', 'wicket-acc'),
            );
        }

        $columns = [];

        if (array_key_exists('name', $data)) {
            $name = sanitize_text_field(trim((string) $data['name']));

            if ($name === '' || mb_strlen($name) > 191) {
                return new WP_Error(
                    'roster_config_name_invalid',
                    __('A config name must be 1 to 191 characters.', 'wicket-acc'),
                );
            }

            $columns['name'] = $name;
        }

        if (array_key_exists('roster_type', $data)) {
            $rosterType = (string) $data['roster_type'];

            if (!in_array($rosterType, self::TYPES, true)) {
                return new WP_Error(
                    'roster_config_invalid_type',
                    __('Unknown roster type.', 'wicket-acc'),
                );
            }

            if ($rosterType !== $existing['roster_type']) {
                $inUse = $this->inUseError($id);

                if ($inUse !== null) {
                    return $inUse;
                }
            }

            $columns['roster_type'] = $rosterType;
        }

        foreach (['settings', 'developer_settings'] as $field) {
            if (array_key_exists($field, $data)) {
                $validation = $this->validateJsonField($data[$field], $field);

                if ($validation instanceof WP_Error) {
                    return $validation;
                }

                if ($field === 'developer_settings') {
                    $value = $this->sanitizeDeveloperSettings($data[$field]);
                } else {
                    $value = SettingsSchema::sanitizeSubmitted(is_array($data[$field]) ? $data[$field] : []);
                }

                $columns[$field] = $this->encode($value);
            }
        }

        if ($columns === []) {
            return $existing;
        }

        global $wpdb;

        $columns['updated_at'] = current_time('mysql', true);

        $updated = $wpdb->update(
            $this->table(),
            $columns,
            ['id' => $id],
            null,
            ['%d'],
        );

        if ($updated === false) {
            return new WP_Error(
                'roster_config_update_failed',
                __('The config could not be stored.', 'wicket-acc'),
            );
        }

        return $this->get($id) ?? new WP_Error(
            'roster_config_not_found',
            __('Config not found.', 'wicket-acc'),
        );
    }

    /**
     * Fetch one config row, or null when it does not exist.
     */
    public function get(int $id): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM ' . $this->table() . ' WHERE id = %d',
                $id,
            ),
            ARRAY_A,
        );

        return $row === null ? null : $this->decodeRow($row);
    }

    /**
     * List configs.
     *
     * @param array $args Optional status and roster_type filters.
     * @return array[] Newest-updated first.
     */
    public function all(array $args = []): array
    {
        global $wpdb;

        $where = [];
        $params = [];

        if (!empty($args['status'])) {
            $where[] = 'status = %s';
            $params[] = (string) $args['status'];
        }

        if (!empty($args['statuses']) && is_array($args['statuses'])) {
            $placeholders = implode(', ', array_fill(0, count($args['statuses']), '%s'));
            $where[] = "status IN ({$placeholders})";
            $params = array_merge($params, array_map('strval', $args['statuses']));
        }

        if (!empty($args['roster_type'])) {
            $where[] = 'roster_type = %s';
            $params[] = (string) $args['roster_type'];
        }

        $sql = 'SELECT * FROM ' . $this->table();

        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        $sql .= ' ORDER BY updated_at DESC, id DESC';

        $rows = $params === []
            ? $wpdb->get_results($sql, ARRAY_A)
            : $wpdb->get_results($wpdb->prepare($sql, ...$params), ARRAY_A);

        return array_map([$this, 'decodeRow'], $rows ?: []);
    }

    /**
     * Per-status totals for the list filters.
     *
     * @return array{live: int, draft: int, archived: int, all: int}
     */
    public function counts(?string $rosterType = null): array
    {
        global $wpdb;

        $sql = 'SELECT status, COUNT(*) AS total FROM ' . $this->table();
        $params = [];

        if ($rosterType !== null && $rosterType !== '') {
            $sql .= ' WHERE roster_type = %s';
            $params[] = $rosterType;
        }

        $sql .= ' GROUP BY status';
        $rows = $params === []
            ? $wpdb->get_results($sql, ARRAY_A)
            : $wpdb->get_results($wpdb->prepare($sql, ...$params), ARRAY_A);
        $byStatus = [];

        foreach ($rows ?: [] as $row) {
            $byStatus[(string) $row['status']] = (int) $row['total'];
        }

        return [
            'live' => $byStatus[self::STATUS_PUBLISHED] ?? 0,
            'draft' => $byStatus[self::STATUS_DRAFT] ?? 0,
            'archived' => $byStatus[self::STATUS_ARCHIVED] ?? 0,
            'all' => array_sum($byStatus),
        ];
    }

    /**
     * Delete a config that nothing references.
     */
    public function delete(int $id): bool|WP_Error
    {
        if ($this->get($id) === null) {
            return new WP_Error(
                'roster_config_not_found',
                __('Config not found.', 'wicket-acc'),
            );
        }

        $inUse = $this->inUseError($id);

        if ($inUse !== null) {
            return $inUse;
        }

        global $wpdb;

        $deleted = $wpdb->delete($this->table(), ['id' => $id], ['%d']);

        if ($deleted !== false) {
            // Scoping rows must not outlive the config they point at.
            $wpdb->delete($wpdb->prefix . Migrator::EMAIL_CONFIGS_TABLE, ['config_id' => $id], ['%d']);
        }

        if ($deleted === false) {
            return new WP_Error(
                'roster_config_delete_failed',
                __('The config could not be deleted.', 'wicket-acc'),
            );
        }

        return true;
    }

    public function publish(int $id): array|WP_Error
    {
        return $this->transition($id, 'publish');
    }

    public function unpublish(int $id): array|WP_Error
    {
        return $this->transition($id, 'unpublish');
    }

    public function archive(int $id): array|WP_Error
    {
        return $this->transition($id, 'archive');
    }

    public function restore(int $id): array|WP_Error
    {
        return $this->transition($id, 'restore');
    }

    /**
     * Build the org-scoped config and strategy pair for one org or group
     * (plan M4 T1).
     *
     * Looks up the org binding first, then the group binding. Returns:
     * - null when the UUID is unbound and the wicket/roster-config/resolve
     *   filter supplies no config;
     * - WP_Error('roster_config_unusable') when a binding exists but its
     *   config is missing or not published (callers must not fall back to
     *   the global config);
     * - WP_Error when the binding lookup itself failed.
     *
     * Never writes the global WicketORM ConfigService static cache: the
     * strategy pair reads an instance-only scoped config service.
     *
     * @return OrgScopedConfig|WP_Error|null
     */
    public function forOrg(string $uuid, ?int $configId = null): OrgScopedConfig|WP_Error|null
    {
        $uuid = strtolower(trim($uuid));

        if ($uuid === '' || !wp_is_uuid($uuid) || $uuid === '00000000-0000-0000-0000-000000000000') {
            return null;
        }

        // A block-selected config id drives the front end (plan: the block's
        // config drives the render; the binding drives sync and admin). The
        // config must still be published.
        if ($configId !== null && $configId <= 0) {
            return new WP_Error(
                'roster_config_unusable',
                __('The selected roster configuration is not usable.', 'wicket-acc'),
            );
        }

        if ($configId !== null) {
            $config = $this->get($configId);

            if ($config === null || $config['status'] !== self::STATUS_PUBLISHED) {
                return new WP_Error(
                    'roster_config_unusable',
                    __('The selected roster configuration is not published.', 'wicket-acc'),
                );
            }

            $kind = $config['roster_type'] === self::TYPE_GROUPS ? 'group' : 'org';
            $strategyName = $this->strategyNameForType((string) $config['roster_type']);
            $base = $this->buildScopedConfig($config, $strategyName, $uuid, $kind);
            $scoped = apply_filters('wicket/roster-config/resolve', $base, $uuid);

            if ($scoped === null) {
                return null;
            }

            if (!is_array($scoped)) {
                $scoped = $base;
            }

            $scopedStrategy = $scoped['membership']['strategy'] ?? null;
            $scopedStrategy = is_string($scopedStrategy) && $scopedStrategy !== '' ? $scopedStrategy : $strategyName;

            return new OrgScopedConfig($uuid, $kind, $scoped, $this->strategyForName($scopedStrategy, $scoped), $config);
        }

        $binding = $this->bindingForOrg($uuid);
        $kind = 'org';

        if ($binding === null) {
            $binding = $this->bindingForGroup($uuid);
            $kind = 'group';
        }

        if ($binding instanceof WP_Error) {
            return $binding;
        }

        if (!is_array($binding)) {
            // Unbound: the resolve filter may still supply a config (contract:
            // first argument is the config array or null).
            $resolved = apply_filters('wicket/roster-config/resolve', null, $uuid);

            if (!is_array($resolved)) {
                return null;
            }

            return $this->scopedFromConfig($resolved, $uuid, $kind, [
                'id' => 0,
                'name' => '',
                'roster_type' => '',
                'status' => self::STATUS_PUBLISHED,
                'settings' => [],
                'developer_settings' => [],
            ]);
        }

        $config = $this->get((int) ($binding['config_id'] ?? 0));

        if ($config === null || $config['status'] !== self::STATUS_PUBLISHED) {
            return new WP_Error(
                'roster_config_unusable',
                __('The bound roster configuration is not published.', 'wicket-acc'),
            );
        }

        $strategyName = $this->strategyNameForType((string) $config['roster_type']);
        $base = $this->buildScopedConfig($config, $strategyName, $uuid, $kind);

        // The resolve filter is consulted ONLY here, on the org-scoped path.
        $scoped = apply_filters('wicket/roster-config/resolve', $base, $uuid);

        if ($scoped === null) {
            return null;
        }

        if (!is_array($scoped)) {
            $scoped = $base;
        }

        $scopedStrategy = $scoped['membership']['strategy'] ?? null;
        $scopedStrategy = is_string($scopedStrategy) && $scopedStrategy !== '' ? $scopedStrategy : $strategyName;

        return new OrgScopedConfig(
            $uuid,
            $kind,
            $scoped,
            $this->strategyForName($scopedStrategy, $scoped),
            $config,
        );
    }

    /**
     * Build a scoped pair from a config supplied by the resolve filter for an
     * unbound UUID.
     *
     * @param array<string, mixed> $scoped
     * @param array<string, mixed> $rosterConfig
     */
    private function scopedFromConfig(array $scoped, string $uuid, string $kind, array $rosterConfig): OrgScopedConfig
    {
        $strategyName = $scoped['membership']['strategy'] ?? null;
        $strategyName = is_string($strategyName) && $strategyName !== '' ? $strategyName : 'cascade';

        return new OrgScopedConfig(
            $uuid,
            $kind,
            $scoped,
            $this->strategyForName($strategyName, $scoped),
            $rosterConfig,
        );
    }

    /**
     * Map a roster config type onto a WicketORM strategy name.
     */
    public function strategyNameForType(string $rosterType): string
    {
        return match ($rosterType) {
            self::TYPE_DIRECT_ASSIGNMENT => 'direct',
            self::TYPE_GROUPS => 'groups',
            self::TYPE_MEMBERSHIP_CYCLE => 'membership_cycle',
            // cascading and legacy relationship rely on the MDP cascade.
            default => 'cascade',
        };
    }

    /**
     * Build the WicketORM-shaped config array for one scope. Starts from the
     * global defaults (read-only) and overlays the roster config's values.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function buildScopedConfig(array $config, string $strategyName, string $uuid, string $kind): array
    {
        $scoped = \WicketORM\Config\OrgManConfig::get();
        $settings = is_array($config['settings'] ?? null) ? $config['settings'] : [];

        $scoped['membership']['strategy'] = $strategyName;

        $relationshipType = trim((string) ($settings['relationship_type'] ?? ''));

        if ($relationshipType !== '') {
            $scoped['relationships']['defaults']['type'] = $relationshipType;
            $scoped['relationships']['addition']['type'] = $relationshipType;
        }

        $baseMemberRole = trim((string) ($settings['base_member_role'] ?? ''));

        if ($baseMemberRole !== '') {
            $scoped['member_management']['addition']['base_member_role'] = $baseMemberRole;
        }

        $protectedTypes = [];

        if (isset($settings['protected_relationship_types']) && is_array($settings['protected_relationship_types'])) {
            $protectedTypes = array_values(array_map('strval', $settings['protected_relationship_types']));
            $scoped['member_management']['addition']['protected_relationship_types'] = $protectedTypes;
            $scoped['relationships']['protected_relationship_types'] = $protectedTypes;
        }

        // Allowed relationship types become the manageable set for the parallel
        // relationship mode: add and edit validate against labels.custom, and
        // edit can add or remove additional types without touching the default
        // or protected ones.
        $allowedTypes = [];

        foreach (['relationship_type', 'additional_relationship_types'] as $typeKey) {
            $raw = $settings[$typeKey] ?? '';

            if (is_string($raw)) {
                $raw = explode(',', $raw);
            }

            foreach (is_array($raw) ? $raw : [] as $type) {
                $type = trim((string) $type);

                if ($type !== '') {
                    $allowedTypes[] = $type;
                }
            }
        }

        $allowedTypes = array_values(array_unique($allowedTypes));

        if ($allowedTypes !== []) {
            $customLabels = [];

            foreach ($allowedTypes as $type) {
                $customLabels[$type] = $type;
            }

            $scoped['relationships']['labels']['custom'] = $customLabels;
            $scoped['member_management']['forms']['add_member']['relationship_management'] = 'additional';
        }

        // Front-end removal never removes the organization owner.
        $scoped['access']['permissions']['prevent_owner_removal'] = true;

        // Legacy site filters (wicket/org-roster/config) configured the
        // injected UI. Their policy overrides must not leak into a scoped
        // roster config: grants and auto-assign roles would bypass the
        // config allow-list and rank ladder, and the permissions modal
        // allow/deny lists would drop roles the config allows.
        $scoped['access']['permissions']['relationship_grants']['enabled'] = false;
        $scoped['member_management']['addition']['auto_assign_roles'] = [];
        $scoped['member_management']['permissions_modal'] = [];

        $scoped['roster'] = [
            'config_id' => (int) ($config['id'] ?? 0),
            'roster_type' => (string) ($config['roster_type'] ?? ''),
            'settings' => $settings,
            'developer_settings' => is_array($config['developer_settings'] ?? null) ? $config['developer_settings'] : [],
            'uuid' => $uuid,
            'kind' => $kind,
        ];

        return $scoped;
    }

    /**
     * Build the strategy for a scope, backed by an instance-only WicketORM
     * ConfigService carrying the scoped config. The global static cache is
     * never written.
     *
     * @param array<string, mixed> $scopedConfig
     */
    private function strategyForName(string $name, array $scopedConfig): \WicketORM\Services\Strategies\RosterManagementStrategy
    {
        $configService = new \WicketORM\Services\ConfigService($scopedConfig);

        return match ($name) {
            'direct' => new \WicketORM\Services\Strategies\DirectAssignmentStrategy($configService),
            'groups' => new \WicketORM\Services\Strategies\GroupsStrategy($configService),
            'membership_cycle' => new \WicketORM\Services\Strategies\MembershipCycleStrategy($configService),
            default => new \WicketORM\Services\Strategies\CascadeStrategy($configService),
        };
    }

    /**
     * Bind an org to a published config. Replaces an existing binding.
     *
     * @return array|WP_Error The stored binding row, or an error.
     */
    public function bindOrg(string $orgUuid, int $configId): array|WP_Error
    {
        return $this->bind('org_uuid', $orgUuid, $configId);
    }

    /**
     * Bind a group to a published config. Replaces an existing binding.
     *
     * @return array|WP_Error The stored binding row, or an error.
     */
    public function bindGroup(string $groupUuid, int $configId): array|WP_Error
    {
        return $this->bind('group_uuid', $groupUuid, $configId);
    }

    /**
     * Remove an org binding. A missing binding is a no-op.
     */
    public function unbindOrg(string $orgUuid): bool|WP_Error
    {
        return $this->unbind('org_uuid', $orgUuid);
    }

    /**
     * Remove a group binding. A missing binding is a no-op.
     */
    public function unbindGroup(string $groupUuid): bool|WP_Error
    {
        return $this->unbind('group_uuid', $groupUuid);
    }

    /**
     * Fetch the binding for an org. Null means unbound, including an invalid UUID.
     *
     * @return array|WP_Error|null A WP_Error means the lookup itself failed.
     */
    public function bindingForOrg(string $orgUuid): array|WP_Error|null
    {
        return $this->bindingBy('org_uuid', $orgUuid);
    }

    /**
     * Fetch the binding for a group. Null means unbound, including an invalid UUID.
     *
     * @return array|WP_Error|null A WP_Error means the lookup itself failed.
     */
    public function bindingForGroup(string $groupUuid): array|WP_Error|null
    {
        return $this->bindingBy('group_uuid', $groupUuid);
    }

    /**
     * List every org and group binding that points at one config.
     *
     * @return array[]|WP_Error
     */
    public function bindingsForConfig(int $configId): array|WP_Error
    {
        if (!$this->bindingsTableAvailable()) {
            return $this->lookupFailed();
        }

        global $wpdb;

        $wpdb->last_error = '';
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM ' . $this->bindingsTable() . ' WHERE config_id = %d ORDER BY id ASC',
                $configId,
            ),
            ARRAY_A,
        );

        if ($wpdb->last_error !== '') {
            return $this->lookupFailed();
        }

        return array_map([$this, 'decodeBindingRow'], $rows ?: []);
    }

    /**
     * Apply one named status transition, refusing anything off the FSM.
     */
    private function transition(int $id, string $action): array|WP_Error
    {
        $current = $this->get($id);

        if ($current === null) {
            return new WP_Error(
                'roster_config_not_found',
                __('Config not found.', 'wicket-acc'),
            );
        }

        $target = self::TRANSITIONS[$action][$current['status']] ?? null;

        if ($target === null) {
            return new WP_Error(
                'roster_config_invalid_transition',
                sprintf(
                    /* translators: 1: current status, 2: action. */
                    __('Cannot %2$s a %1$s config.', 'wicket-acc'),
                    $current['status'],
                    $action,
                ),
            );
        }

        if (in_array($action, ['unpublish', 'archive'], true)) {
            $inUse = $this->inUseError($id);

            if ($inUse !== null) {
                return $inUse;
            }
        }

        global $wpdb;

        $updated = $wpdb->query(
            $wpdb->prepare(
                'UPDATE ' . $this->table() . ' SET status = %s, updated_at = %s WHERE id = %d AND status = %s',
                $target,
                current_time('mysql', true),
                $id,
                $current['status'],
            )
        );

        if ($updated === false) {
            return new WP_Error(
                'roster_config_update_failed',
                __('The config could not be stored.', 'wicket-acc'),
            );
        }

        if ($updated === 0) {
            return new WP_Error(
                'roster_config_invalid_transition',
                __('The config status changed before this request completed.', 'wicket-acc'),
            );
        }

        return $this->get($id) ?? new WP_Error(
            'roster_config_not_found',
            __('Config not found.', 'wicket-acc'),
        );
    }

    /**
     * Refuse while any binding or block reference points at the config.
     */
    private function inUseError(int $id): ?WP_Error
    {
        $reasons = (new UsageGuard())->reasons($id);

        if ($reasons instanceof WP_Error) {
            return $reasons;
        }

        if ($reasons['bindings'] === 0 && $reasons['blocks'] === 0) {
            return null;
        }

        return new WP_Error(
            'roster_config_in_use',
            __('This config is in use by a binding or block reference.', 'wicket-acc'),
            ['reasons' => $reasons],
        );
    }

    /**
     * Write one binding row. Column is a private whitelist, never request input.
     *
     * @return array|WP_Error
     */
    private function bind(string $column, string $uuid, int $configId): array|WP_Error
    {
        $uuid = $this->normalizeUuid($uuid);

        if ($uuid === null) {
            return $this->invalidUuid();
        }

        $config = $this->get($configId);

        if ($config === null) {
            return new WP_Error(
                'roster_config_not_found',
                __('Config not found.', 'wicket-acc'),
            );
        }

        if ($config['status'] !== self::STATUS_PUBLISHED) {
            return $this->notPublished();
        }

        global $wpdb;

        $table = $this->bindingsTable();
        $now = current_time('mysql', true);
        $existing = $this->bindingBy($column, $uuid);

        if ($existing instanceof WP_Error) {
            return $existing;
        }

        if ($existing !== null) {
            if ($existing['config_id'] === $configId) {
                return $existing;
            }

            $updated = $wpdb->update(
                $table,
                ['config_id' => $configId, 'updated_at' => $now],
                ['id' => $existing['id']],
                ['%d', '%s'],
                ['%d'],
            );

            if ($updated === false) {
                return $this->saveFailed();
            }

            return $this->settleBinding($column, $uuid, $configId, $existing, 0);
        }

        $inserted = $wpdb->insert(
            $table,
            [
                'config_id' => $configId,
                $column => $uuid,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            ['%d', '%s', '%s', '%s'],
        );

        if ($inserted === false) {
            // A concurrent first bind can win the unique key; adopt its row.
            $raced = $this->bindingBy($column, $uuid);

            if ($raced instanceof WP_Error) {
                return $raced;
            }

            if ($raced === null) {
                return $this->saveFailed();
            }

            if ($raced['config_id'] === $configId) {
                return $raced;
            }

            $updated = $wpdb->update(
                $table,
                ['config_id' => $configId, 'updated_at' => $now],
                ['id' => $raced['id']],
                ['%d', '%s'],
                ['%d'],
            );

            if ($updated === false) {
                return $this->saveFailed();
            }

            return $this->settleBinding($column, $uuid, $configId, $raced, 0);
        }

        return $this->settleBinding($column, $uuid, $configId, null, (int) $wpdb->insert_id);
    }

    /**
     * Re-read the written row and its config. A concurrent unpublish can flip
     * the status between the pre-check and the write, so the write is undone
     * when the config is no longer published.
     *
     * @param array|null $previous Prior binding row, or null for a fresh insert.
     * @return array|WP_Error
     */
    private function settleBinding(string $column, string $uuid, int $configId, ?array $previous, int $insertedId): array|WP_Error
    {
        global $wpdb;

        $row = $this->bindingBy($column, $uuid);
        $config = $this->get($configId);

        if ($row instanceof WP_Error) {
            $this->rollbackBinding($previous, $insertedId);

            return $row;
        }

        if ($row === null) {
            return $this->saveFailed();
        }

        if ($config !== null && $config['status'] === self::STATUS_PUBLISHED) {
            return $row;
        }

        $this->rollbackBinding($previous, $insertedId);

        return $this->notPublished();
    }

    private function rollbackBinding(?array $previous, int $insertedId): void
    {
        global $wpdb;

        $table = $this->bindingsTable();

        if ($previous !== null) {
            $wpdb->update(
                $table,
                ['config_id' => $previous['config_id'], 'updated_at' => $previous['updated_at']],
                ['id' => $previous['id']],
                ['%d', '%s'],
                ['%d'],
            );

            return;
        }

        if ($insertedId > 0) {
            $wpdb->delete($table, ['id' => $insertedId], ['%d']);
        }
    }

    /**
     * @return bool|WP_Error
     */
    private function unbind(string $column, string $uuid): bool|WP_Error
    {
        $uuid = $this->normalizeUuid($uuid);

        if ($uuid === null) {
            return $this->invalidUuid();
        }

        global $wpdb;

        $deleted = $wpdb->delete($this->bindingsTable(), [$column => $uuid], ['%s']);

        if ($deleted === false) {
            return new WP_Error(
                'roster_binding_delete_failed',
                __('The binding could not be removed.', 'wicket-acc'),
            );
        }

        return true;
    }

    /**
     * @return array|WP_Error|null Null means unbound or an invalid UUID.
     */
    private function bindingBy(string $column, string $uuid): array|WP_Error|null
    {
        $uuid = $this->normalizeUuid($uuid);

        if ($uuid === null) {
            return null;
        }

        if (!$this->bindingsTableAvailable()) {
            return $this->lookupFailed();
        }

        global $wpdb;

        $wpdb->last_error = '';
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM ' . $this->bindingsTable() . " WHERE {$column} = %s",
                $uuid,
            ),
            ARRAY_A,
        );

        if ($wpdb->last_error !== '') {
            return $this->lookupFailed();
        }

        return $row === null ? null : $this->decodeBindingRow($row);
    }

    private function bindingsTableAvailable(): bool
    {
        global $wpdb;

        $table = $this->bindingsTable();
        $wpdb->last_error = '';
        $found = $wpdb->get_var(
            $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))
        );

        return $wpdb->last_error === '' && $found === $table;
    }

    private function normalizeUuid(string $uuid): ?string
    {
        $uuid = strtolower(trim($uuid));

        if ($uuid === '00000000-0000-0000-0000-000000000000' || !wp_is_uuid($uuid)) {
            return null;
        }

        return $uuid;
    }

    private function invalidUuid(): WP_Error
    {
        return new WP_Error(
            'roster_binding_invalid_uuid',
            __('A valid UUID is required.', 'wicket-acc'),
        );
    }

    private function notPublished(): WP_Error
    {
        return new WP_Error(
            'roster_config_not_published',
            __('Only a published config can be bound.', 'wicket-acc'),
        );
    }

    private function saveFailed(): WP_Error
    {
        return new WP_Error(
            'roster_binding_save_failed',
            __('The binding could not be stored.', 'wicket-acc'),
        );
    }

    private function lookupFailed(): WP_Error
    {
        return new WP_Error(
            'roster_binding_lookup_failed',
            __('The binding could not be read.', 'wicket-acc'),
        );
    }

    private function decodeBindingRow(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['config_id'] = (int) $row['config_id'];
        $row['org_uuid'] = $row['org_uuid'] !== null ? (string) $row['org_uuid'] : null;
        $row['group_uuid'] = $row['group_uuid'] !== null ? (string) $row['group_uuid'] : null;

        return $row;
    }

    /**
     * Custom CSS is sanitized at the storage layer too, so a save through
     * REST or the service can never store an injection payload. Other
     * developer settings pass through untouched.
     *
     * @param array<string, mixed>|null $developer
     * @return array<string, mixed>|null
     */
    private function sanitizeDeveloperSettings(?array $developer): ?array
    {
        if ($developer === null) {
            return null;
        }

        // Sanitize every submitted developer key the same way the screen
        // does, so REST writes cannot store "false" as a truthy toggle or
        // unsanitized config keys/classes.
        $sanitized = SettingsSchema::sanitizeDeveloperSubmitted($developer);

        return array_merge($developer, $sanitized);
    }

    /**
     * Settings fields must be arrays (or null) so they always round-trip as
     * JSON objects/arrays, never scalars or serialized surprises.
     */
    private function validateJsonField(mixed $value, string $field): ?WP_Error
    {
        if ($value !== null && !is_array($value)) {
            return new WP_Error(
                'roster_config_invalid_json_field',
                sprintf(
                    /* translators: %s: field name. */
                    __('The %s field must be an array.', 'wicket-acc'),
                    $field,
                ),
            );
        }

        return null;
    }

    private function encode(mixed $value): ?string
    {
        return $value === null ? null : wp_json_encode($value);
    }

    private function decodeRow(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['settings'] = $this->decode($row['settings'] ?? null);
        $row['developer_settings'] = $this->decode($row['developer_settings'] ?? null);

        return $row;
    }

    private function decode(?string $json): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }

        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . Migrator::CONFIGS_TABLE;
    }

    private function bindingsTable(): string
    {
        global $wpdb;

        return $wpdb->prefix . Migrator::BINDINGS_TABLE;
    }
}
