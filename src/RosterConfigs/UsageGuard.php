<?php

declare(strict_types=1);

namespace WicketAcc\RosterConfigs;

// No direct access
defined('ABSPATH') || exit;

/**
 * Detects whether a roster config is in use (WWID-3033).
 *
 * In use means bound to any org or group in the bindings table, or referenced
 * by a wicket-acc/roster-management block instance in post content. The block
 * name and config attribute are contract: the M4 block registers with them.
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
     * @return array{bindings: int, blocks: int}
     */
    public function reasons(int $id): array
    {
        return [
            'bindings' => $this->bindingCount($id),
            'blocks' => $this->blockReferenceCount($id),
        ];
    }

    public function isInUse(int $id): bool
    {
        $reasons = $this->reasons($id);

        return $reasons['bindings'] > 0 || $reasons['blocks'] > 0;
    }

    private function bindingCount(int $id): int
    {
        global $wpdb;

        $table = $wpdb->prefix . Migrator::BINDINGS_TABLE;

        if ($wpdb->get_var("SHOW TABLES LIKE '{$table}'") !== $table) {
            return 0;
        }

        return (int) $wpdb->get_var(
            $wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE config_id = %d", $id)
        );
    }

    private function blockReferenceCount(int $id): int
    {
        global $wpdb;

        $contents = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT post_content FROM {$wpdb->posts} WHERE post_content LIKE %s AND post_status NOT IN ('trash', 'auto-draft')",
                '%' . $wpdb->esc_like('wp:' . self::BLOCK_NAME) . '%'
            )
        );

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

        return $count;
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
