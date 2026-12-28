<?php

declare(strict_types=1);

namespace WicketAcc\RosterConfigs;

use WP_Error;

// No direct access
defined('ABSPATH') || exit;

/**
 * Detects whether a roster config is in use (WWID-3033).
 *
 * In use means bound to any org or group in the bindings table, or referenced
 * by a wicket-acc/roster-management block instance in post content. The block
 * name and config attribute are contract: the M4 block registers with them.
 * Fails closed: a missing table or database error returns WP_Error.
 *
 * @see atlas://plans/feature-roster-manager-block.md
 */
final class UsageGuard
{
    public const BLOCK_NAME = 'wicket-acc/roster-management';

    public const CONFIG_ATTRIBUTE = 'config_id';

    /**
     * In-use counts per source.
     *
     * @return array{bindings: int, blocks: int}|WP_Error
     */
    public function reasons(int $id): array|WP_Error
    {
        $bindings = $this->bindingCount($id);

        if ($bindings instanceof WP_Error) {
            return $bindings;
        }

        $blocks = $this->blockReferenceCount($id);

        if ($blocks instanceof WP_Error) {
            return $blocks;
        }

        return [
            'bindings' => $bindings,
            'blocks' => $blocks,
        ];
    }

    public function isInUse(int $id): bool
    {
        $reasons = $this->reasons($id);

        return $reasons instanceof WP_Error || $reasons['bindings'] > 0 || $reasons['blocks'] > 0;
    }

    private function bindingCount(int $id): int|WP_Error
    {
        global $wpdb;

        $table = $wpdb->prefix . Migrator::BINDINGS_TABLE;
        $wpdb->last_error = '';

        $found = $wpdb->get_var(
            $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))
        );

        if ($wpdb->last_error !== '' || $found !== $table) {
            return $this->unavailable();
        }

        $count = $wpdb->get_var(
            $wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE config_id = %d", $id)
        );

        if ($wpdb->last_error !== '') {
            return $this->unavailable();
        }

        return (int) $count;
    }

    private function blockReferenceCount(int $id): int|WP_Error
    {
        global $wpdb;

        $wpdb->last_error = '';

        $contents = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT post_content FROM {$wpdb->posts} WHERE post_content LIKE %s AND post_type <> 'revision' AND post_status NOT IN ('trash', 'auto-draft')",
                '%' . $wpdb->esc_like('wp:' . self::BLOCK_NAME) . '%'
            )
        );

        if ($wpdb->last_error !== '') {
            return $this->unavailable();
        }

        $count = 0;

        foreach ($contents ?: [] as $content) {
            foreach ($this->findBlocks((array) parse_blocks((string) $content)) as $block) {
                if (($block['blockName'] ?? null) !== self::BLOCK_NAME) {
                    continue;
                }

                $configId = $block['attrs'][self::CONFIG_ATTRIBUTE] ?? null;

                if ($configId !== null && (int) $configId === $id) {
                    $count++;
                }
            }
        }

        // Reusable block widgets live in an option, not in wp_posts.
        $widgets = get_option('widget_block', []);
        $widgetContents = [];

        foreach (is_array($widgets) ? $widgets : [] as $widget) {
            if (is_array($widget) && isset($widget['content']) && is_string($widget['content'])) {
                $widgetContents[] = $widget['content'];
            }
        }

        foreach ($widgetContents as $content) {
            if (strpos($content, 'wp:' . self::BLOCK_NAME) === false) {
                continue;
            }

            foreach ($this->findBlocks((array) parse_blocks($content)) as $block) {
                if (($block['blockName'] ?? null) !== self::BLOCK_NAME) {
                    continue;
                }

                $configId = $block['attrs'][self::CONFIG_ATTRIBUTE] ?? null;

                if ($configId !== null && (int) $configId === $id) {
                    $count++;
                }
            }
        }

        return $count;
    }

    private function unavailable(): WP_Error
    {
        return new WP_Error(
            'roster_config_guard_unavailable',
            __('The roster config usage check is unavailable.', 'wicket-acc'),
        );
    }

    /**
     * @param array[] $blocks
     * @return array[]
     */
    private function findBlocks(array $blocks): array
    {
        $found = [];

        foreach ($blocks as $block) {
            $found[] = $block;

            if (!empty($block['innerBlocks'])) {
                $found = array_merge($found, $this->findBlocks((array) $block['innerBlocks']));
            }
        }

        return $found;
    }
}
