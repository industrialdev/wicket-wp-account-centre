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
    public const DB_VERSION = '1.0';

    /**
     * wp_options key that stores the installed schema version.
     */
    public const DB_VERSION_OPTION = 'wicket_acc_db_version';

    /**
     * Config table name without the $wpdb prefix.
     */
    public const CONFIGS_TABLE = 'wicket_acc_roster_configs';

    public function __construct()
    {
        // Covers sites activated before the table existed: the version gate
        // migrates on the first admin request after a plugin update.
        add_action('admin_init', [$this, 'run']);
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

        update_option(self::DB_VERSION_OPTION, self::DB_VERSION);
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
}
