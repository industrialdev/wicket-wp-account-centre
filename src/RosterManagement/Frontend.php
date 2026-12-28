<?php

declare(strict_types=1);

namespace WicketAcc\RosterManagement;

// No direct access
defined('ABSPATH') || exit;

/**
 * Block-front controller: block-scoped asset enqueue at render time
 * (WWID-3033, plan M4 T3).
 *
 * The template calls boot() while rendering, so pages without the block
 * never load the stylesheet. The editor canvas gets the stylesheet for
 * preview fidelity but no runtime script.
 *
 * @see atlas://plans/feature-roster-manager-block.md
 */
final class Frontend
{
    public const STYLE_HANDLE = 'wicket-acc-roster-management';

    /**
     * Register the style handle on init so the block definition can pass it
     * to HyperBlocks setStyle() (the editor iframe loads it through the block
     * metadata).
     */
    public static function registerStyle(): void
    {
        if (wp_style_is(self::STYLE_HANDLE, 'registered')) {
            return;
        }

        $cssPath = WICKET_ACC_PATH . 'assets/css/blocks/roster-management.css';

        if (file_exists($cssPath)) {
            wp_register_style(
                self::STYLE_HANDLE,
                WICKET_ACC_URL . 'assets/css/blocks/roster-management.css',
                [],
                (string) filemtime($cssPath)
            );
        }
    }

    /**
     * Enqueue the block stylesheet once per page render. The template calls
     * boot() while rendering, so pages without the block never load it.
     */
    public static function boot(): void
    {
        static $booted = false;

        if ($booted) {
            return;
        }

        $booted = true;

        self::registerStyle();

        if (wp_style_is(self::STYLE_HANDLE, 'registered')) {
            wp_enqueue_style(self::STYLE_HANDLE);
        }

        // The editor canvas never loads a runtime: it renders the sample
        // preview only.
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return;
        }

        $jsPath = WICKET_ACC_PATH . 'assets/js/wicket-acc-roster-management.js';

        if (file_exists($jsPath)) {
            wp_enqueue_script(
                'wicket-acc-roster-management-js',
                WICKET_ACC_URL . 'assets/js/wicket-acc-roster-management.js',
                ['wp-api-fetch', 'wp-dom-ready'],
                (string) filemtime($jsPath),
                true
            );
        }
    }
}
