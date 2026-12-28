<?php

declare(strict_types=1);

namespace WicketAcc\RosterConfigs;

use WP_Error;

// No direct access
defined('ABSPATH') || exit;

/**
 * Storage for Wicket Notifications emails (WWID-3033, plan M2 T2).
 *
 * One table of emails plus a join table for config scoping. Each email
 * carries a source, a trigger, sender, subject, body, template, and a
 * master enable toggle. Scoping lives in the join table, never in a list
 * column, with an explicit `scope_all` mode: an email is either "all
 * configurations" or scoped to one or more non-archived configs. Reads
 * always exclude archived or deleted configs, and a save never silently
 * widens a scope.
 *
 *
 * @see atlas://plans/feature-roster-manager-block.md
 */
final class NotificationStore
{
    public const SOURCE_ROSTER_MANAGER = 'roster_manager';

    public const TRIGGER_ADDED = 'member_added';
    public const TRIGGER_REMOVED = 'member_removed';

    public const TEMPLATE_PLAIN = 'plain';
    public const TEMPLATE_WOOCOMMERCE = 'woocommerce';

    private const MAX_NAME = 191;
    private const MAX_SENDER = 191;
    private const MAX_SUBJECT = 255;

    /**
     * Tag panel entries available in the body editor (resolved at send time).
     */
    public const TAGS = [
        'member_name',
        'member_email',
        'org_name',
        'tier',
        'membership_end_date',
        'association_name',
        'manager_name',
        'action_date',
    ];

    /**
     * @return array<string, string>
     */
    public static function sources(): array
    {
        return [
            self::SOURCE_ROSTER_MANAGER => __('Roster Manager', 'wicket-acc'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function triggers(): array
    {
        return [
            self::TRIGGER_ADDED => __('Member added', 'wicket-acc'),
            self::TRIGGER_REMOVED => __('Member removed', 'wicket-acc'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function templates(): array
    {
        return [
            self::TEMPLATE_PLAIN => __('Plain', 'wicket-acc'),
            self::TEMPLATE_WOOCOMMERCE => __('WooCommerce', 'wicket-acc'),
        ];
    }

    /**
     * Templates selectable in the form: WooCommerce only when the plugin is
     * active.
     *
     * @return array<string, string>
     */
    public static function selectableTemplates(): array
    {
        $templates = self::templates();

        if (!class_exists('WooCommerce')) {
            unset($templates[self::TEMPLATE_WOOCOMMERCE]);
        }

        return $templates;
    }

    /**
     * @return array<string, string>
     */
    public static function tagLabels(): array
    {
        return [
            'member_name' => __('Member name', 'wicket-acc'),
            'member_email' => __('Member email', 'wicket-acc'),
            'org_name' => __('Organization name', 'wicket-acc'),
            'tier' => __('Tier', 'wicket-acc'),
            'membership_end_date' => __('Membership end date', 'wicket-acc'),
            'association_name' => __('Association name', 'wicket-acc'),
            'manager_name' => __('Manager name', 'wicket-acc'),
            'action_date' => __('Action date', 'wicket-acc'),
        ];
    }

    public function defaultSender(): string
    {
        $admin = (string) get_option('admin_email', '');

        return is_email($admin) && !preg_match('/[\r\n\0]/', $admin) ? $admin : '';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        global $wpdb;

        $rows = $wpdb->get_results('SELECT * FROM ' . $this->emailsTable() . ' ORDER BY id DESC', ARRAY_A);

        return array_map([$this, 'hydrate'], $rows ?: []);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }

        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM ' . $this->emailsTable() . ' WHERE id = %d', $id),
            ARRAY_A,
        );

        return $row === null ? null : $this->hydrate($row);
    }

    /**
     * Create or update an email.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>|WP_Error
     */
    public function save(array $data, int $id = 0): array|WP_Error
    {
        if ($id < 0) {
            return new WP_Error('roster_email_not_found', __('Email not found.', 'wicket-acc'));
        }

        $name = sanitize_text_field(trim((string) ($data['name'] ?? '')));

        if ($name === '' || mb_strlen($name) > self::MAX_NAME) {
            return new WP_Error(
                'roster_email_name_invalid',
                __('An email name must be 1 to 191 characters.', 'wicket-acc'),
            );
        }

        $trigger = sanitize_key((string) ($data['trigger_type'] ?? ''));

        if (!array_key_exists($trigger, self::triggers())) {
            return new WP_Error(
                'roster_email_invalid_trigger',
                __('Choose a valid trigger.', 'wicket-acc'),
            );
        }

        $template = sanitize_key((string) ($data['template'] ?? self::TEMPLATE_PLAIN));

        if (!array_key_exists($template, self::templates())) {
            return new WP_Error(
                'roster_email_invalid_template',
                __('Choose a valid template.', 'wicket-acc'),
            );
        }

        $sender = $this->validateSender((string) ($data['sender'] ?? ''));

        if ($sender instanceof WP_Error) {
            return $sender;
        }

        $subject = sanitize_text_field((string) ($data['subject'] ?? ''));

        if (mb_strlen($subject) > self::MAX_SUBJECT) {
            return new WP_Error(
                'roster_email_subject_too_long',
                __('The subject must be 255 characters or fewer.', 'wicket-acc'),
            );
        }

        $body = wp_kses_post((string) ($data['body'] ?? ''));
        $enabled = !empty($data['enabled']) ? 1 : 0;
        $scopeAll = !empty($data['scope_all']) ? 1 : 0;

        $configIds = [];

        if ($scopeAll === 0) {
            $configIds = $this->validateConfigIds($data['config_ids'] ?? []);

            if ($configIds instanceof WP_Error) {
                return $configIds;
            }
        }

        global $wpdb;
        $now = current_time('mysql', true);

        $row = [
            'name' => $name,
            'source' => self::SOURCE_ROSTER_MANAGER,
            'trigger_type' => $trigger,
            'sender' => $sender,
            'subject' => $subject,
            'body' => $body,
            'template' => $template,
            'enabled' => $enabled,
            'scope_all' => $scopeAll,
            'updated_at' => $now,
        ];
        $formats = ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s'];

        $isNew = $id === 0;
        $previousConfigIds = [];

        if ($id > 0) {
            $existing = $this->get($id);

            if ($existing === null) {
                return new WP_Error('roster_email_not_found', __('Email not found.', 'wicket-acc'));
            }

            $previousConfigIds = is_array($existing['config_ids'] ?? null) ? $existing['config_ids'] : [];
            $previousRow = [
                'name' => $existing['name'],
                'trigger_type' => $existing['trigger_type'],
                'sender' => $existing['sender'],
                'subject' => $existing['subject'],
                'body' => $existing['body'],
                'template' => $existing['template'],
                'enabled' => $existing['enabled'] ? 1 : 0,
                'scope_all' => $existing['scope_all'] ? 1 : 0,
                'updated_at' => $existing['updated_at'] ?? $now,
            ];

            $updated = $wpdb->update($this->emailsTable(), $row, ['id' => $id], $formats, ['%d']);

            if ($updated === false) {
                return new WP_Error('roster_email_save_failed', __('The email could not be stored.', 'wicket-acc'));
            }
        } else {
            $row['created_at'] = $now;
            $inserted = $wpdb->insert($this->emailsTable(), $row, array_merge($formats, ['%s']));

            if ($inserted === false) {
                return new WP_Error('roster_email_save_failed', __('The email could not be stored.', 'wicket-acc'));
            }

            $id = (int) $wpdb->insert_id;
        }

        if (!$this->syncConfigScoping($id, $configIds)) {
            // Roll back: a failed scope write must not leave a live email
            // with partial or missing scope.
            if ($isNew) {
                $wpdb->delete($this->emailsTable(), ['id' => $id], ['%d']);
            } else {
                $this->syncConfigScoping($id, $previousConfigIds);

                if (isset($previousRow)) {
                    $wpdb->update(
                        $this->emailsTable(),
                        $previousRow,
                        ['id' => $id],
                        ['%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s'],
                        ['%d'],
                    );
                }
            }

            return new WP_Error(
                'roster_email_save_failed',
                __('The email scope could not be stored.', 'wicket-acc'),
            );
        }

        return $this->get($id) ?? new WP_Error('roster_email_save_failed', __('The email could not be read back.', 'wicket-acc'));
    }

    /**
     * Delete an email and its scoping rows.
     */
    public function delete(int $id): bool|WP_Error
    {
        if ($this->get($id) === null) {
            return new WP_Error('roster_email_not_found', __('Email not found.', 'wicket-acc'));
        }

        global $wpdb;

        // Delete the parent row first: if that fails the scoping stays intact.
        $deleted = $wpdb->delete($this->emailsTable(), ['id' => $id], ['%d']);

        if ($deleted === false) {
            return new WP_Error('roster_email_delete_failed', __('The email could not be deleted.', 'wicket-acc'));
        }

        $wpdb->delete($this->configsTable(), ['email_id' => $id], ['%d']);

        return true;
    }

    /**
     * True when the stored scope points at a config that is archived or gone,
     * so the form can warn before a save drops it.
     */
    public function hasStaleScope(int $emailId): bool
    {
        global $wpdb;

        $configs = $wpdb->prefix . Migrator::CONFIGS_TABLE;

        $count = (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM ' . $this->configsTable() . ' j'
                . ' LEFT JOIN ' . $configs . ' c ON c.id = j.config_id'
                . ' WHERE j.email_id = %d AND (c.id IS NULL OR c.status = %s)',
                $emailId,
                ConfigService::STATUS_ARCHIVED,
            ),
        );

        return $count > 0;
    }

    /**
     * Live (non-archived) config ids scoped to one email.
     *
     * @return int[]
     */
    public function scopedConfigIds(int $emailId): array
    {
        global $wpdb;

        $configs = $wpdb->prefix . Migrator::CONFIGS_TABLE;

        $rows = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT j.config_id FROM ' . $this->configsTable() . ' j'
                . ' INNER JOIN ' . $configs . ' c ON c.id = j.config_id'
                . ' WHERE j.email_id = %d AND c.status <> %s ORDER BY j.config_id',
                $emailId,
                ConfigService::STATUS_ARCHIVED,
            ),
        );

        return array_map('intval', $rows ?: []);
    }

    /**
     * Validate submitted config ids: every id must exist, be non-archived,
     * and at least one must be chosen. Returns the ids or an error; never
     * drops ids silently (which could widen the scope).
     *
     * @return int[]|WP_Error
     */
    private function validateConfigIds(mixed $raw): array|WP_Error
    {
        $ids = [];

        foreach (is_array($raw) ? $raw : [$raw] as $item) {
            if (is_int($item) && $item > 0) {
                $ids[] = $item;
            } elseif (is_string($item) && ctype_digit(trim($item)) && (int) trim($item) > 0) {
                $ids[] = (int) trim($item);
            } else {
                return new WP_Error(
                    'roster_email_invalid_config',
                    __('A chosen configuration does not exist or is archived.', 'wicket-acc'),
                );
            }
        }

        $ids = array_values(array_unique($ids));

        if ($ids === []) {
            return new WP_Error(
                'roster_email_scope_required',
                __('Choose at least one configuration, or select All configurations.', 'wicket-acc'),
            );
        }

        $service = new ConfigService();

        foreach ($ids as $id) {
            $config = $service->get($id);

            if ($config === null || $config['status'] === ConfigService::STATUS_ARCHIVED) {
                return new WP_Error(
                    'roster_email_invalid_config',
                    __('A chosen configuration does not exist or is archived.', 'wicket-acc'),
                );
            }
        }

        return $ids;
    }

    /**
     * Validate a sender address without mangling it: reject header-injection
     * characters and anything that is not already a valid address.
     */
    private function validateSender(string $raw): string|WP_Error
    {
        $invalid = new WP_Error(
            'roster_email_invalid_sender',
            __('Enter a valid sender email address.', 'wicket-acc'),
        );

        if (preg_match('/[\r\n\0]/', $raw) === 1) {
            return $invalid;
        }

        $trimmed = trim($raw);

        if ($trimmed === '') {
            $sender = $this->defaultSender();

            return $sender === '' ? $invalid : $sender;
        }

        if (strlen($trimmed) > self::MAX_SENDER || !is_email($trimmed) || sanitize_email($trimmed) !== $trimmed) {
            return $invalid;
        }

        return $trimmed;
    }

    /**
     * Replace the scoping rows for an email.
     *
     * @param int[] $configIds
     */
    private function syncConfigScoping(int $emailId, array $configIds): bool
    {
        global $wpdb;

        $deleted = $wpdb->delete($this->configsTable(), ['email_id' => $emailId], ['%d']);

        if ($deleted === false) {
            return false;
        }

        foreach ($configIds as $configId) {
            $inserted = $wpdb->insert($this->configsTable(), [
                'email_id' => $emailId,
                'config_id' => $configId,
            ], ['%d', '%d']);

            if ($inserted === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['enabled'] = (bool) $row['enabled'];
        $row['scope_all'] = (bool) ($row['scope_all'] ?? false);
        $row['config_ids'] = $row['scope_all'] ? [] : $this->scopedConfigIds((int) $row['id']);

        return $row;
    }

    private function emailsTable(): string
    {
        global $wpdb;

        return $wpdb->prefix . Migrator::EMAILS_TABLE;
    }

    private function configsTable(): string
    {
        global $wpdb;

        return $wpdb->prefix . Migrator::EMAIL_CONFIGS_TABLE;
    }
}
