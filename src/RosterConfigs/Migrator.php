<?php

declare(strict_types=1);

namespace WicketAcc\RosterConfigs;

// No direct access
defined('ABSPATH') || exit;

/**
 * Schema create/upgrade for the roster config tables (WWID-3033).
 *
 * Version-gated: the installed schema version lives in wp_options and a run
 * is a no-op while it matches DB_VERSION. Bump DB_VERSION whenever the schema
 * changes so existing sites migrate on the next admin request, and fresh
 * installs get the table from the activation hook.
 *
 * @see atlas://plans/feature-roster-manager-block.md
 */
final class Migrator
{
    /**
     * Current database schema version.
     */
    public const DB_VERSION = '1.1';

    /**
     * wp_options key that stores the installed schema version.
     */
    public const DB_VERSION_OPTION = 'wicket_acc_db_version';

    /**
     * Config table name without the $wpdb prefix.
     */
    public const CONFIGS_TABLE = 'wicket_acc_roster_configs';

    /**
     * Bindings table name without the $wpdb prefix.
     */
    public const BINDINGS_TABLE = 'wicket_acc_roster_bindings';

    public function __construct()
    {
        // Covers sites activated before the table existed: the version gate
        // migrates on the first admin request after a plugin update. REST
        // requests never fire admin_init, so the routes also trigger the gate.
        add_action('admin_init', [$this, 'run']);
        add_action('rest_api_init', [$this, 'run']);
    }

    /**
     * Create or update the roster config tables.
     */
    public function run(): void
    {
        if (get_option(self::DB_VERSION_OPTION, '') === self::DB_VERSION) {
            return;
        }

        if (!function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }

        global $wpdb;

        dbDelta($this->buildConfigsSql($wpdb->prefix . self::CONFIGS_TABLE));
        dbDelta($this->buildBindingsSql($wpdb->prefix . self::BINDINGS_TABLE));

        // Never record the version when a table is missing: the next request
        // would skip the migration and the tables would stay absent.
        if (!$this->tableExists($wpdb->prefix . self::CONFIGS_TABLE)
            || !$this->tableExists($wpdb->prefix . self::BINDINGS_TABLE)) {
            return;
        }

        update_option(self::DB_VERSION_OPTION, self::DB_VERSION);
    }

    private function tableExists(string $table): bool
    {
        global $wpdb;
        $wpdb->last_error = '';

        $found = $wpdb->get_var(
            $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))
        );

        return $wpdb->last_error === '' && $found === $table;
    }

    /**
     * CREATE TABLE for the roster configs.
     *
     * Config rows carry their own default settings and Developer Settings as
     * JSON blobs; shared settings stay in the AORM settings option until the
     * M1 T4 key map decides their home.
     */
    private function buildConfigsSql(string $table): string
    {
        global $wpdb;
        $charsetCollate = $wpdb->get_charset_collate();

        return "CREATE TABLE {$table} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(191) NOT NULL,
  roster_type VARCHAR(32) NOT NULL DEFAULT 'cascading',
  status VARCHAR(20) NOT NULL DEFAULT 'draft',
  settings LONGTEXT NULL DEFAULT NULL,
  developer_settings LONGTEXT NULL DEFAULT NULL,
  created_at DATETIME NULL DEFAULT NULL,
  updated_at DATETIME NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY status (status),
  KEY roster_type (roster_type)
) {$charsetCollate};";
    }

    /**
     * CREATE TABLE for the org and group bindings.
     *
     * One active binding per bound UUID: unique keys on org_uuid and
     * group_uuid, with the unused column NULL for the other binding kind.
     */
    private function buildBindingsSql(string $table): string
    {
        global $wpdb;
        $charsetCollate = $wpdb->get_charset_collate();

        return "CREATE TABLE {$table} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  config_id BIGINT UNSIGNED NOT NULL,
  org_uuid VARCHAR(64) NULL DEFAULT NULL,
  group_uuid VARCHAR(64) NULL DEFAULT NULL,
  created_at DATETIME NULL DEFAULT NULL,
  updated_at DATETIME NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY org_uuid (org_uuid),
  UNIQUE KEY group_uuid (group_uuid),
  KEY config_id (config_id)
) {$charsetCollate};";
    }
}
