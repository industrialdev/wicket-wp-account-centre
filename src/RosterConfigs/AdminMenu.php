<?php

declare(strict_types=1);

namespace WicketAcc\RosterConfigs;

use HyperFields\HyperFields;

// No direct access
defined('ABSPATH') || exit;

/**
 * Register the Roster Management admin menu (WWID-3033).
 *
 * Configurations is the landing page. The AORM tether (plan M3 T1) gates on
 * MENU_PRIORITY plus the ACC version, so both values are contract: do not
 * change them without the handshake review in that plan.
 *
 * @see atlas://plans/feature-roster-manager-block.md
 */
final class AdminMenu
{
    /**
     * Top-level menu slug — also the Configurations landing page. AORM's
     * tethered screens become submenus of this slug in M3.
     */
    public const MENU_SLUG = 'wicket-acc-roster-management';

    /**
     * Explicit admin_menu priority. AORM skips its own top-level registration
     * when this ACC menu wins the slot, so the ordering must be deterministic.
     */
    public const MENU_PRIORITY = 9;

    /**
     * Sidebar position. Takes the slot AORM used so the menu does not jump.
     */
    public const MENU_POSITION = 30;

    public const CAPABILITY = 'manage_options';

    public function __construct()
    {
        add_action('admin_menu', [$this, 'register'], self::MENU_PRIORITY);
    }

    /**
     * Tether handshake marker for AORM: true when this ACC build owns the
     * Roster Management slot. AORM checks this before yielding its own
     * top-level registration (plan M3 T1).
     */
    public static function is_active(): bool
    {
        return class_exists(self::class) && defined('WICKET_ACC_VERSION');
    }

    /**
     * Register the top-level menu with Configurations as the landing page.
     *
     * Every Roster Management admin screen builds on the HyperFields
     * AdminPage shell (shared sticky header, notice relocation, tab nav);
     * no screen hand-rolls its own chrome.
     */
    public function register(): void
    {
        HyperFields::makeAdminPage(__('Roster Management', 'wicket-acc'), self::MENU_SLUG)
            ->setMenuTitle(__('Roster Management', 'wicket-acc'))
            ->setCapability(self::CAPABILITY)
            ->setParentSlug('menu')
            ->setIconUrl('dashicons-groups')
            ->setPosition(self::MENU_POSITION)
            ->addTab('configurations', __('Configurations', 'wicket-acc'), [$this, 'renderConfigsTab'])
            ->register();
    }

    /**
     * Configurations tab body. The AdminPage shell owns the wrap, H1, and
     * tab nav; this renders only the list.
     *
     * Minimal list on purpose: the full list-plus-form screen with the four
     * settings groups is M2 T1. This page only proves the menu, the
     * capability gate, and live config data.
     */
    public function renderConfigsTab(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to access this page.', 'wicket-acc'));
        }

        $service = new ConfigService();
        $configs = $service->all();
        ?>
        <?php if ($configs === []) : ?>
                <p><?php esc_html_e('No configurations yet.', 'wicket-acc'); ?></p>
            <?php else : ?>
                <table class="widefat striped">
                    <thead>
                        <tr>
                            <th><?php esc_html_e('Name', 'wicket-acc'); ?></th>
                            <th><?php esc_html_e('Roster type', 'wicket-acc'); ?></th>
                            <th><?php esc_html_e('Status', 'wicket-acc'); ?></th>
                            <th><?php esc_html_e('Updated', 'wicket-acc'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($configs as $config) : ?>
                            <tr>
                                <td><?php echo esc_html($config['name']); ?></td>
                                <td><?php echo esc_html($config['roster_type']); ?></td>
                                <td><?php echo esc_html($config['status']); ?></td>
                                <td><?php echo esc_html($config['updated_at']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
        <?php endif; ?>

        <p class="description">
            <?php esc_html_e('The configuration editor ships with the next release of this screen.', 'wicket-acc'); ?>
        </p>
        <?php $this->renderMigrationPanel(); ?>
        <?php
    }

    /**
     * Manual AORM settings migration panel (plan M1 T4). The trigger stays
     * manual on purpose so the team can review the key map before any site
     * migrates.
     */
    private function renderMigrationPanel(): void
    {
        $migration = new SettingsMigration();
        $report = $migration->report();

        if (isset($_GET['roster_migration']) && is_string($_GET['roster_migration'])) {
            $status = sanitize_key(wp_unslash($_GET['roster_migration']));
            $rawCode = isset($_GET['roster_migration_code']) && is_string($_GET['roster_migration_code'])
                ? sanitize_key(wp_unslash($_GET['roster_migration_code']))
                : '';
            $code = SettingsMigration::isNoticeErrorCode($rawCode) ? $rawCode : '';
            if ($status === 'done' && $migration->isDone()) {
                echo '<div class="notice notice-success"><p>' . esc_html__('Settings migration complete.', 'wicket-acc') . '</p></div>';
            } elseif ($status === 'error') {
                echo '<div class="notice notice-error"><p>' . esc_html(sprintf(
                    /* translators: %s: error code. */
                    __('Settings migration failed: %s', 'wicket-acc'),
                    $code !== '' ? $code : __('unknown error', 'wicket-acc'),
                )) . '</p></div>';
            }
        }
        ?>
        <hr />
        <h2><?php esc_html_e('AORM settings migration', 'wicket-acc'); ?></h2>
        <?php if ($migration->isDone() && is_array($report)) : ?>
            <p>
                <?php echo esc_html(sprintf(
                    /* translators: 1: config id, 2: timestamp. */
                    __('Migration already ran. Config #%1$d was created at %2$s UTC.', 'wicket-acc'),
                    (int) $report['config_id'],
                    (string) ($report['migrated_at'] ?? ''),
                )); ?>
            </p>
            <?php if (!empty($report['warnings']) && is_array($report['warnings'])) : ?>
                <div class="notice notice-warning"><p><?php esc_html_e('Run warnings:', 'wicket-acc'); ?></p><ul>
                    <?php foreach ($report['warnings'] as $warning) : ?>
                        <li><?php echo esc_html((string) $warning); ?></li>
                    <?php endforeach; ?>
                </ul></div>
            <?php endif; ?>
        <?php else : ?>
            <?php if (is_array($report) && ($report['source_present'] ?? false) === false) : ?>
                <div class="notice notice-info"><p>
                    <?php echo esc_html(sprintf(
                        /* translators: %d: config id. */
                        __('No AORM settings were found, so config #%d was created from key-map defaults only. This run is not final: once AORM settings exist, running again migrates them into the same config.', 'wicket-acc'),
                        (int) $report['config_id'],
                    )); ?>
                </p></div>
            <?php endif; ?>
            <p><?php esc_html_e('Creates one published roster configuration from the AORM global settings. AORM settings stay untouched and the legacy read path keeps working. Runs once; the trigger is manual so you can review the key map first.', 'wicket-acc'); ?></p>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th><?php esc_html_e('AORM key', 'wicket-acc'); ?></th>
                        <th><?php esc_html_e('Destination', 'wicket-acc'); ?></th>
                        <th><?php esc_html_e('Current / default value', 'wicket-acc'); ?></th>
                        <th><?php esc_html_e('Decision', 'wicket-acc'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($migration->preview() as $row) : ?>
                        <?php $encoded = wp_json_encode($row['value']); ?>
                        <tr>
                            <td><code><?php echo esc_html($row['key']); ?></code></td>
                            <td><code><?php echo esc_html($row['destination']); ?></code></td>
                            <td><code><?php echo esc_html($encoded !== false ? $encoded : ''); ?></code></td>
                            <td><?php echo esc_html($row['decision']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(SettingsMigration::ADMIN_ACTION); ?>" />
                <?php wp_nonce_field(SettingsMigration::NONCE_ACTION); ?>
                <?php submit_button(__('Run settings migration', 'wicket-acc'), 'secondary'); ?>
            </form>
        <?php endif; ?>
        <?php
    }
}
