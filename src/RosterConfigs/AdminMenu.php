<?php

declare(strict_types=1);

namespace WicketAcc\RosterConfigs;

// No direct access
defined('ABSPATH') || exit;

/**
 * Register the Roster Management admin menu (WWID-3388).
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
     */
    public function register(): void
    {
        add_menu_page(
            __('Roster Management', 'wicket-acc'),
            __('Roster Management', 'wicket-acc'),
            self::CAPABILITY,
            self::MENU_SLUG,
            [$this, 'renderConfigsPage'],
            'dashicons-groups',
            self::MENU_POSITION,
        );

        // Re-add under its own slug so the highlighted item reads
        // "Configurations" instead of the duplicated top-level label.
        add_submenu_page(
            self::MENU_SLUG,
            __('Roster Configurations', 'wicket-acc'),
            __('Configurations', 'wicket-acc'),
            self::CAPABILITY,
            self::MENU_SLUG,
            [$this, 'renderConfigsPage'],
        );
    }

    /**
     * Configurations landing page.
     *
     * Minimal list on purpose: the full list-plus-form screen with the four
     * settings groups is M2 T1. This page only proves the menu, the
     * capability gate, and live config data.
     */
    public function renderConfigsPage(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to access this page.', 'wicket-acc'));
        }

        $service = new ConfigService();
        $configs = $service->all();
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Roster Configurations', 'wicket-acc'); ?></h1>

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
        </div>
        <?php
    }
}
