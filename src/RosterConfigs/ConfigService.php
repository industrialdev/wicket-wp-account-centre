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
     * prototype name for connection-plus-seat behavior.
     */
    private const TYPES = [
        self::TYPE_CASCADING,
        self::TYPE_DIRECT_ASSIGNMENT,
        self::TYPE_GROUPS,
        self::TYPE_RELATIONSHIP,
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

        global $wpdb;

        $now = current_time('mysql', true);

        $inserted = $wpdb->insert(
            $this->table(),
            [
                'name' => $name,
                'roster_type' => $rosterType,
                'status' => self::STATUS_DRAFT,
                'settings' => $this->encode($data['settings'] ?? null),
                'developer_settings' => $this->encode($data['developer_settings'] ?? null),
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

                $columns[$field] = $this->encode($data[$field]);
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

        return $this->get($id);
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

        return $this->get($id);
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
}
