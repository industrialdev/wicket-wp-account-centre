<?php

declare(strict_types=1);

namespace WicketAcc\Blocks;

use HyperBlocks\Block\Block;
use HyperBlocks\Block\Field;
use HyperBlocks\Config as HyperBlocksConfig;
use HyperBlocks\Registry as HyperBlocksRegistry;
use WicketAcc\RosterConfigs\ConfigService;
use WicketAcc\RosterManagement\Settings;

// No direct access
defined('ABSPATH') || exit;

/**
 * HyperBlocks Block: ACC Roster Management (WWID-3033, plan M4 T2).
 *
 * Member-facing roster block. Selects its roster configuration through the
 * config_id block attribute, which the in-use guard pins. Renders through
 * templates-wicket/blocks/roster-management.hb.php; the hb_sample branch
 * returns before any data access so the editor preview never leaks real
 * members.
 *
 * @see atlas://plans/feature-roster-manager-block.md
 */
class RosterManagement
{
    public const BLOCK_NAME = 'wicket-acc/roster-management';

    public const OPTIONS_TTL = 12 * HOUR_IN_SECONDS;

    private const GROUPS_CACHE_KEY = 'wicket_acc_roster_group_options';
    private const GROUPS_MISS_KEY = 'wicket_acc_roster_group_options_miss';
    private const GROUPS_LOCK_KEY = 'wicket_acc_roster_group_options_lock';
    private const GROUPS_MISS_TTL = 5 * MINUTE_IN_SECONDS;
    private const GROUPS_LOCK_TTL = 60;

    public function __construct()
    {
        add_action('init', [\WicketAcc\RosterManagement\Frontend::class, 'registerStyle']);
        add_action('init', [$this, 'registerBlock'], 9);
        add_action('rest_api_init', [new \WicketAcc\RosterManagement\RestController(), 'registerRoutes']);
    }

    public function registerBlock(): void
    {
        HyperBlocksConfig::registerTemplatePath(WICKET_ACC_PATH . 'templates-wicket/blocks');

        $fields = [];

        foreach (Settings::schema() as $name => $meta) {
            $field = Field::make($meta['type'], $name, $meta['label'])
                ->setTab($meta['tab'])
                ->setSection($meta['section'])
                ->setDefault($meta['default']);

            if (!empty($meta['dynamic_options'])) {
                if ($name === 'config_id') {
                    $field->setOptions($this->configOptions());
                } elseif ($name === 'group_id') {
                    $field->setOptions($this->groupOptions());
                }
            } elseif (!empty($meta['options'])) {
                $field->setOptions($meta['options']);
            }

            $fields[] = $field;
        }

        $block = Block::make(__('ACC Roster Management', 'wicket-acc'))
            ->setName(self::BLOCK_NAME)
            ->setIcon('groups')
            ->addFields($fields)
            ->setDescription(__('Renders the member roster for the organization the viewer manages.', 'wicket-acc'))
            ->setCategory('wicket-account-center')
            ->setKeywords([__('account-centre', 'wicket-acc'), __('roster', 'wicket-acc'), __('members', 'wicket-acc')])
            ->setRenderTemplateFile('roster-management.hb.php')
            ->setStyle(\WicketAcc\RosterManagement\Frontend::STYLE_HANDLE)
            ->setEditorSidebar();

        HyperBlocksRegistry::getInstance()->registerFluentBlock($block);
    }

    /**
     * Published roster configs offered in the inspector.
     *
     * @return array<string, string> config id => name
     */
    public function configOptions(): array
    {
        // Editor-only option list. The empty placeholder MUST be the first
        // option: HyperFields coerces a value outside the option list to the
        // first option, so a missing or stale id falls back to "no selection"
        // (fail closed), never to another published config.
        // Front-end renders get NO option list on purpose: HyperFields keeps
        // a raw select value when the options are empty, while a non-empty
        // list coerces unknown values to its first entry. The template then
        // validates the config id and published status itself.
        $servingRest = (defined('REST_REQUEST') && REST_REQUEST)
            || (function_exists('wp_is_serving_rest_request') && wp_is_serving_rest_request())
            || (isset($_SERVER['REQUEST_URI']) && strpos((string) $_SERVER['REQUEST_URI'], '/wp-json/') !== false);

        if (!is_admin() && !$servingRest) {
            return [];
        }

        // Before the migrator ran (fresh upgrade), the configs table may not
        // exist yet: return only the placeholder rather than a DB error.
        if (get_option(\WicketAcc\RosterConfigs\Migrator::DB_VERSION_OPTION, '') !== \WicketAcc\RosterConfigs\Migrator::DB_VERSION) {
            return ['' => __('Select a configuration', 'wicket-acc')];
        }

        $options = ['' => __('Select a configuration', 'wicket-acc')];
        $service = new ConfigService();

        foreach ($service->all(['statuses' => [ConfigService::STATUS_PUBLISHED]]) as $config) {
            // Groups configs cannot render through this block (state and
            // mutations refuse them): never offer them in the inspector.
            if ((string) ($config['roster_type'] ?? '') === ConfigService::TYPE_GROUPS) {
                continue;
            }

            $options[(string) $config['id']] = (string) $config['name'];
        }

        return $options;
    }

    /**
     * Groups offered for Groups configurations (transient-cached, never a
     * per-request MDP call on the hot path).
     *
     * @return array<string, string> group uuid => name
     */
    public function groupOptions(): array
    {
        // Front-end renders get no option list (see configOptions()).
        if (!is_admin()) {
            return [];
        }

        $placeholder = ['' => __('Select a group', 'wicket-acc')];

        $cached = get_transient(self::GROUPS_CACHE_KEY);

        if (is_array($cached)) {
            return $placeholder + $cached;
        }

        $miss = get_transient(self::GROUPS_MISS_KEY);

        if ($miss !== false) {
            return $placeholder;
        }

        // One in-flight lock absorbs concurrent primes during an MDP outage.
        if (get_transient(self::GROUPS_LOCK_KEY) !== false) {
            return $placeholder;
        }

        set_transient(self::GROUPS_LOCK_KEY, 1, self::GROUPS_LOCK_TTL);

        $options = [];

        if (function_exists('wicket_get_groups')) {
            try {
                $groups = wicket_get_groups();
            } catch (\Throwable) {
                $groups = [];
            }

            $items = is_array($groups) && isset($groups['data']) && is_array($groups['data'])
                ? $groups['data']
                : (is_array($groups) ? $groups : []);

            foreach ($items as $group) {
                if (!is_array($group)) {
                    continue;
                }

                $attributes = is_array($group['attributes'] ?? null) ? $group['attributes'] : [];
                $uuid = (string) ($group['uuid'] ?? $group['id'] ?? $attributes['uuid'] ?? '');
                $name = (string) ($attributes['name'] ?? $group['name'] ?? $group['title'] ?? '');

                if ($name === '' && isset($attributes['name_en'])) {
                    $name = (string) $attributes['name_en'];
                }

                if ($uuid !== '' && $name !== '') {
                    $options[$uuid] = $name;
                }
            }
        }

        delete_transient(self::GROUPS_LOCK_KEY);

        if ($options !== []) {
            set_transient(self::GROUPS_CACHE_KEY, $options, self::OPTIONS_TTL);

            return $placeholder + $options;
        }

        // Negative cache: an outage must not put a synchronous MDP call on
        // every admin request.
        set_transient(self::GROUPS_MISS_KEY, 1, self::GROUPS_MISS_TTL);

        return $placeholder;
    }
}
