<?php

declare(strict_types=1);

namespace WicketAcc\RosterConfigs;

use WP_Error;

// No direct access
defined('ABSPATH') || exit;

/**
 * Configurations list and per-config form (WWID-3033, plan M2 T1).
 *
 * Server-rendered screens under the Configurations tab of the Roster
 * Management menu. All writes go through ConfigService; every admin-post
 * action checks manage_options and a nonce. Publish refuses while the config
 * names roles or relationship types that do not exist in MDP; saving stays
 * allowed and shows the mismatch warnings.
 *
 * @see atlas://plans/feature-roster-manager-block.md
 */
final class ConfigScreen
{
    public const ACTION_SAVE = 'wicket_acc_roster_config_save';
    public const ACTION_TRANSITION = 'wicket_acc_roster_config_action';
    public const NONCE_SAVE = 'wicket_acc_roster_config_save';
    public const NONCE_TRANSITION = 'wicket_acc_roster_config_action';

    private const NOTICE_TRANSIENT_PREFIX = 'wicket_acc_roster_notice_';

    private const FILTERS = ['default', 'live', 'archived', 'all'];

    public function __construct(
        private ?ConfigService $service = null,
        private ?ConfigValidator $validator = null,
    ) {}

    /**
     * Hook the admin-post handlers. Call once at plugin boot.
     */
    public function register(): void
    {
        add_action('admin_post_' . self::ACTION_SAVE, [$this, 'handleSave']);
        add_action('admin_post_' . self::ACTION_TRANSITION, [$this, 'handleTransition']);
    }

    /**
     * List view (default Configurations screen).
     */
    public function renderList(): void
    {
        $filter = $this->currentFilter();
        $service = $this->service();

        $statuses = match ($filter) {
            'live' => [ConfigService::STATUS_PUBLISHED],
            'archived' => [ConfigService::STATUS_ARCHIVED],
            'all' => [],
            default => [ConfigService::STATUS_DRAFT, ConfigService::STATUS_PUBLISHED],
        };

        $configs = $service->all($statuses === [] ? [] : ['statuses' => $statuses]);
        $counts = $service->counts();

        $this->renderNotice();

        $baseUrl = admin_url('admin.php?page=' . AdminMenu::MENU_SLUG);
        ?>
        <div class="wp-headrow" style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin:12px 0;">
            <h2><?php esc_html_e('Roster Management Config', 'wicket-acc'); ?></h2>
            <a class="button button-primary" href="<?php echo esc_url(add_query_arg(['view' => 'form', 'config_id' => 0], $baseUrl)); ?>">
                <?php esc_html_e('Add New Config', 'wicket-acc'); ?>
            </a>
        </div>
        <div class="cfg-filters" role="group" aria-label="<?php esc_attr_e('Filter configurations by status', 'wicket-acc'); ?>">
            <?php
            $filterLabels = [
                /* translators: %d: config count. */
                'default' => sprintf(__('Default (%d)', 'wicket-acc'), $counts['live'] + $counts['draft']),
                /* translators: %d: config count. */
                'live' => sprintf(__('Live (%d)', 'wicket-acc'), $counts['live']),
                /* translators: %d: config count. */
                'archived' => sprintf(__('Archived (%d)', 'wicket-acc'), $counts['archived']),
                /* translators: %d: config count. */
                'all' => sprintf(__('All (%d)', 'wicket-acc'), $counts['all']),
            ];

        foreach ($filterLabels as $key => $label) :
            $url = $key === 'default' ? $baseUrl : add_query_arg('status', $key, $baseUrl);
            ?>
                <a class="button <?php echo $filter === $key ? 'button-primary' : ''; ?>" href="<?php echo esc_url($url); ?>">
                    <?php echo esc_html($label); ?>
                </a>
            <?php endforeach; ?>
        </div>
        <table class="widefat striped" style="margin-top:12px;">
            <thead>
                <tr>
                    <th><?php esc_html_e('Configurations', 'wicket-acc'); ?></th>
                    <th><?php esc_html_e('Roster Type', 'wicket-acc'); ?></th>
                    <th><?php esc_html_e('In Use', 'wicket-acc'); ?></th>
                    <th><?php esc_html_e('Status', 'wicket-acc'); ?></th>
                    <th><?php esc_html_e('Actions', 'wicket-acc'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if ($configs === []) : ?>
                    <tr><td colspan="5"><?php esc_html_e('No configurations yet.', 'wicket-acc'); ?></td></tr>
                <?php endif; ?>
                <?php foreach ($configs as $config) : ?>
                    <?php $this->renderListRow($config, $baseUrl); ?>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    /**
     * Form view (new or edit).
     */
    public function renderForm(int $configId): void
    {
        $service = $this->service();
        $config = $configId > 0 ? $service->get($configId) : null;

        if ($configId > 0 && $config === null) {
            echo '<p>' . esc_html__('Config not found.', 'wicket-acc') . '</p>';

            return;
        }

        $isNew = $config === null;
        $rosterType = $isNew
            ? ConfigService::TYPE_CASCADING
            : (string) $config['roster_type'];
        $settings = SettingsSchema::withDefaults($config['settings'] ?? null, $rosterType);
        $developer = SettingsSchema::withDefaults($config['developer_settings'] ?? null, $rosterType, true);
        $baseUrl = admin_url('admin.php?page=' . AdminMenu::MENU_SLUG);

        $this->renderNotice();
        ?>
        <p>
            <a href="<?php echo esc_url($baseUrl); ?>">&larr; <?php esc_html_e('Back to configurations', 'wicket-acc'); ?></a>
        </p>
        <h2>
            <?php
            echo $isNew
                ? esc_html__('Add New Configuration', 'wicket-acc')
                /* translators: %s: configuration name. */
                : esc_html(sprintf(__('Edit Configuration: %s', 'wicket-acc'), (string) $config['name']));
        ?>
        </h2>
        <?php if (!$isNew) : ?>
            <p>
                <?php
            echo esc_html(sprintf(
                /* translators: %s: config status. */
                __('Status: %s', 'wicket-acc'),
                $this->statusLabel((string) $config['status']),
            ));
            ?>
            </p>
        <?php endif; ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="wicket-roster-config-form">
            <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION_SAVE); ?>" />
            <input type="hidden" name="config_id" value="<?php echo esc_attr((string) ($config['id'] ?? 0)); ?>" />
            <?php wp_nonce_field(self::NONCE_SAVE); ?>

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="wicket-roster-name"><?php esc_html_e('Name of Configuration', 'wicket-acc'); ?></label></th>
                    <td>
                        <input type="text" class="regular-text" id="wicket-roster-name" name="name" required
                            value="<?php echo esc_attr((string) ($config['name'] ?? '')); ?>" />
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="wicket-roster-type"><?php esc_html_e('Roster Type', 'wicket-acc'); ?></label></th>
                    <td>
                        <select id="wicket-roster-type" name="roster_type">
                            <?php foreach ($this->typeLabels() as $type => $label) : ?>
                                <?php
                            if ($type === ConfigService::TYPE_RELATIONSHIP && $isNew) {
                                continue;
                            }
                                ?>
                                <option value="<?php echo esc_attr($type); ?>" <?php selected($rosterType, $type); ?>>
                                    <?php echo esc_html($label); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
            </table>

            <h2 class="nav-tab-wrapper" id="wicket-roster-config-tabs">
                <button type="button" class="nav-tab nav-tab-active" data-roster-tab="default">
                    <?php esc_html_e('Default Settings', 'wicket-acc'); ?>
                </button>
                <button type="button" class="nav-tab" data-roster-tab="developer">
                    <?php esc_html_e('Developer Settings', 'wicket-acc'); ?>
                    <span class="dev-tab-dot" data-dev-dot <?php echo empty($developer['custom_code']) ? 'hidden' : ''; ?> title="<?php esc_attr_e('This configuration has developer customizations', 'wicket-acc'); ?>">&#9679;</span>
                </button>
            </h2>

            <div data-roster-panel="default">
                <?php $this->renderSection(SettingsSchema::GROUP_DEFAULT, $rosterType, $settings); ?>
                <?php $this->renderSection(SettingsSchema::GROUP_ACCESS, $rosterType, $settings); ?>
                <?php $this->renderSection(SettingsSchema::GROUP_FRONT, $rosterType, $settings); ?>
            </div>

            <div data-roster-panel="developer" hidden>
                <?php $this->renderSection(SettingsSchema::GROUP_DEVELOPER, $rosterType, $developer, true); ?>
            </div>

            <p class="submit">
                <?php if ($isNew || ($config['status'] ?? '') === ConfigService::STATUS_DRAFT) : ?>
                    <button type="submit" class="button button-primary" name="intent" value="publish">
                        <?php esc_html_e('Publish', 'wicket-acc'); ?>
                    </button>
                    <button type="submit" class="button" name="intent" value="save">
                        <?php esc_html_e('Save as Draft', 'wicket-acc'); ?>
                    </button>
                <?php else : ?>
                    <button type="submit" class="button button-primary" name="intent" value="save">
                        <?php esc_html_e('Save changes', 'wicket-acc'); ?>
                    </button>
                <?php endif; ?>
                <a class="button" href="<?php echo esc_url($baseUrl); ?>"><?php esc_html_e('Cancel', 'wicket-acc'); ?></a>
            </p>
        </form>
        <script>
        (function () {
            var tabs = document.querySelectorAll('[data-roster-tab]');
            var panels = document.querySelectorAll('[data-roster-panel]');
            tabs.forEach(function (tab) {
                tab.addEventListener('click', function () {
                    tabs.forEach(function (t) { t.classList.toggle('nav-tab-active', t === tab); });
                    panels.forEach(function (p) { p.hidden = p.getAttribute('data-roster-panel') !== tab.getAttribute('data-roster-tab'); });
                });
            });
            var typeSelect = document.getElementById('wicket-roster-type');
            function syncType() {
                if (!typeSelect) { return; }
                var type = typeSelect.value;
                var isGroups = type === 'groups';
                document.querySelectorAll('[data-roster-types]').forEach(function (row) {
                    var allowed = row.getAttribute('data-roster-types').split(',');
                    row.hidden = allowed.indexOf(type) === -1;
                });
                document.querySelectorAll('[data-access-title-groups]').forEach(function (el) {
                    el.hidden = !isGroups;
                });
                document.querySelectorAll('[data-access-title-default]').forEach(function (el) {
                    el.hidden = isGroups;
                });
            }
            if (typeSelect) { typeSelect.addEventListener('change', syncType); syncType(); }
            var devToggle = document.getElementById('wicket-roster-developer-custom_code');
            function syncDot() {
                var dot = document.querySelector('[data-dev-dot]');
                if (dot && devToggle) { dot.hidden = !devToggle.checked; }
            }
            if (devToggle) { devToggle.addEventListener('change', syncDot); syncDot(); }
        })();
        </script>
        <?php
    }

    /**
     * Save handler: create or update a config, then optionally publish.
     */
    public function handleSave(): void
    {
        $this->guardPost();

        check_admin_referer(self::NONCE_SAVE);

        $configId = isset($_POST['config_id']) ? absint(wp_unslash($_POST['config_id'])) : 0;
        $name = isset($_POST['name']) && is_string($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : '';
        $rosterType = isset($_POST['roster_type']) && is_string($_POST['roster_type'])
            ? sanitize_key(wp_unslash($_POST['roster_type']))
            : ConfigService::TYPE_CASCADING;
        $rawSettings = isset($_POST['settings']) && is_array($_POST['settings']) ? wp_unslash($_POST['settings']) : [];
        $rawDeveloper = isset($_POST['developer']) && is_array($_POST['developer']) ? wp_unslash($_POST['developer']) : [];
        $intent = isset($_POST['intent']) && is_string($_POST['intent']) ? sanitize_key(wp_unslash($_POST['intent'])) : 'save';

        $result = $this->processSave($configId, $name, $rosterType, $rawSettings, $rawDeveloper, $intent);

        if ($result instanceof WP_Error) {
            $data = $result->get_error_data();
            $data = is_array($data) ? $data : [];
            $warnings = isset($data['warnings']) && is_array($data['warnings']) ? $data['warnings'] : [];
            $targetId = isset($data['config_id']) ? (int) $data['config_id'] : $configId;
            $this->setNotice('error', $result->get_error_message(), $warnings);
            $this->redirectTo(['view' => 'form', 'config_id' => $targetId]);

            return;
        }

        $warnings = array_merge($result['warnings'], $result['notices']);

        if ($result['published']) {
            $this->setNotice('success', __('Configuration saved and published.', 'wicket-acc'), $warnings);
        } elseif ($warnings !== []) {
            $this->setNotice('warning', __('Configuration saved. Review the notes below.', 'wicket-acc'), $warnings);
        } else {
            $this->setNotice('success', __('Configuration saved.', 'wicket-acc'));
        }

        $this->redirectTo(['view' => 'form', 'config_id' => $result['config_id']]);
    }

    /**
     * Create or update a config and optionally publish it.
     *
     * @param array<string, mixed> $rawSettings
     * @param array<string, mixed> $rawDeveloper
     * @return array{config_id: int, published: bool, warnings: string[]}|WP_Error
     */
    public function processSave(
        int $configId,
        string $name,
        string $rosterType,
        array $rawSettings,
        array $rawDeveloper,
        string $intent = 'save',
    ): array|WP_Error {
        $service = $this->service();
        $existing = $configId > 0 ? $service->get($configId) : null;

        // Hidden schema keys are not rendered in the form; keep their stored
        // values instead of resetting them to defaults on save.
        if ($existing !== null && is_array($existing['settings'] ?? null)) {
            $storedSettings = $existing['settings'];

            foreach (SettingsSchema::fieldsFor(SettingsSchema::GROUP_DEFAULT, $rosterType)
                + SettingsSchema::fieldsFor(SettingsSchema::GROUP_ACCESS, $rosterType)
                + SettingsSchema::fieldsFor(SettingsSchema::GROUP_FRONT, $rosterType) as $key => $def) {
                if (!empty($def['hidden']) && !array_key_exists($key, $rawSettings) && array_key_exists($key, $storedSettings)) {
                    $rawSettings[$key] = $storedSettings[$key];
                }
            }
        }

        $settings = SettingsSchema::sanitizeSettings($rawSettings, $rosterType);
        $developer = SettingsSchema::sanitizeDeveloperSettings($rawDeveloper);

        if ($developer['config_key'] === '') {
            $developer['config_key'] = $this->generateConfigKey($rosterType, $name, $configId);
        } else {
            $developer['config_key'] = $this->uniqueConfigKey($developer['config_key'], $configId);
        }

        $warnings = $this->validator()->warnings($settings);
        $notices = $this->validator()->notices($settings);

        // A published config is live at once: never store values that fail
        // the MDP check without fixing them first.
        if ($existing !== null && $existing['status'] === ConfigService::STATUS_PUBLISHED && $warnings !== []) {
            return new WP_Error(
                'roster_config_mdp_validation_failed',
                __('This configuration is published. Fix the MDP mismatches below before saving.', 'wicket-acc'),
                ['warnings' => $warnings, 'config_id' => $configId],
            );
        }

        $payload = [
            'name' => $name,
            'roster_type' => $rosterType,
            'settings' => $settings,
            'developer_settings' => $developer,
        ];

        $result = $configId > 0
            ? $service->update($configId, $payload)
            : $service->create($payload);

        if ($result instanceof WP_Error) {
            return $result;
        }

        $savedId = (int) $result['id'];
        $published = false;

        if ($intent === 'publish' && $result['status'] === ConfigService::STATUS_DRAFT) {
            if ($warnings !== []) {
                return new WP_Error(
                    'roster_config_mdp_validation_failed',
                    __('Saved as a draft. Publish is blocked until the MDP mismatches below are fixed.', 'wicket-acc'),
                    ['warnings' => $warnings, 'config_id' => $savedId],
                );
            }

            $publishResult = $service->publish($savedId);

            if ($publishResult instanceof WP_Error) {
                return new WP_Error(
                    $publishResult->get_error_code(),
                    $publishResult->get_error_message(),
                    ['config_id' => $savedId],
                );
            }

            $published = true;
        }

        return [
            'config_id' => $savedId,
            'published' => $published,
            'warnings' => $warnings,
            'notices' => $notices,
        ];
    }

    /**
     * Transition / delete handler for the list and form action buttons.
     */
    public function handleTransition(): void
    {
        $this->guardPost();

        $configId = isset($_POST['config_id']) ? absint(wp_unslash($_POST['config_id'])) : 0;
        $action = isset($_POST['roster_action']) && is_string($_POST['roster_action'])
            ? sanitize_key(wp_unslash($_POST['roster_action']))
            : '';

        check_admin_referer(self::transitionNonceAction($configId, $action));

        $result = $this->processTransition($configId, $action);

        if ($result instanceof WP_Error) {
            $data = $result->get_error_data();
            $warnings = is_array($data) && isset($data['warnings']) && is_array($data['warnings']) ? $data['warnings'] : [];
            $this->setNotice('error', $result->get_error_message(), $warnings);
            $backToForm = in_array($action, ['publish', 'restore'], true) && $configId > 0;
            $this->redirectTo($backToForm ? ['view' => 'form', 'config_id' => $configId] : []);

            return;
        }

        $messages = [
            'publish' => __('Configuration published.', 'wicket-acc'),
            'unpublish' => __('Configuration moved to draft.', 'wicket-acc'),
            'archive' => __('Configuration archived.', 'wicket-acc'),
            'restore' => __('Configuration restored to published.', 'wicket-acc'),
            'delete' => __('Configuration deleted.', 'wicket-acc'),
        ];

        $this->setNotice('success', $messages[$action]);
        $this->redirectTo([]);
    }

    /**
     * Per-config, per-action nonce action so list rows never share one nonce.
     */
    public static function transitionNonceAction(int $configId, string $action): string
    {
        return self::NONCE_TRANSITION . '_' . $configId . '_' . $action;
    }

    /**
     * Run one named transition or delete on a config.
     */
    public function processTransition(int $configId, string $action): true|WP_Error
    {
        if ($configId <= 0 || !in_array($action, ['publish', 'unpublish', 'archive', 'restore', 'delete'], true)) {
            return new WP_Error('roster_config_invalid_action', __('Unknown configuration action.', 'wicket-acc'));
        }

        $service = $this->service();

        if (in_array($action, ['publish', 'restore'], true)) {
            $config = $service->get($configId);

            if ($config === null) {
                return new WP_Error('roster_config_not_found', __('Config not found.', 'wicket-acc'));
            }

            $warnings = $this->validator()->warnings($config['settings'] ?? []);

            if ($warnings !== []) {
                return new WP_Error(
                    'roster_config_mdp_validation_failed',
                    $action === 'restore'
                        ? __('Restore is blocked until the MDP mismatches below are fixed.', 'wicket-acc')
                        : __('Publish is blocked until the MDP mismatches below are fixed.', 'wicket-acc'),
                    ['warnings' => $warnings],
                );
            }
        }

        $result = $action === 'delete' ? $service->delete($configId) : $service->{$action}($configId);

        return $result instanceof WP_Error ? $result : true;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function renderListRow(array $config, string $baseUrl): void
    {
        $id = (int) $config['id'];
        $status = (string) $config['status'];
        $developer = is_array($config['developer_settings'] ?? null) ? $config['developer_settings'] : [];
        $marker = !empty($developer['custom_code']) && !empty($developer['list_tag_marker'])
            ? (string) $developer['list_tag_marker']
            : '';

        $reasons = (new UsageGuard())->reasons($id);
        $inUse = $reasons instanceof WP_Error
            ? __('unknown', 'wicket-acc')
            : sprintf(
                /* translators: 1: bindings count, 2: block count. */
                __('%1$d bindings, %2$d blocks', 'wicket-acc'),
                $reasons['bindings'],
                $reasons['blocks'],
            );

        $actions = [];
        $actions[] = sprintf(
            '<a class="button button-small" href="%s">%s</a>',
            esc_url(add_query_arg(['view' => 'form', 'config_id' => $id], $baseUrl)),
            esc_html__('Edit', 'wicket-acc'),
        );

        $transitionButtons = match ($status) {
            ConfigService::STATUS_DRAFT => [['publish', __('Publish', 'wicket-acc')]],
            ConfigService::STATUS_PUBLISHED => [
                ['unpublish', __('Unpublish', 'wicket-acc')],
                ['archive', __('Archive', 'wicket-acc')],
            ],
            ConfigService::STATUS_ARCHIVED => [['restore', __('Restore', 'wicket-acc')]],
            default => [],
        };
        $transitionButtons[] = ['delete', __('Delete', 'wicket-acc')];
        ?>
        <tr>
            <td>
                <strong><?php echo esc_html((string) $config['name']); ?></strong>
                <?php if ($marker !== '') : ?>
                    <span class="roster-list-tag" style="margin-left:6px;padding:1px 6px;border-radius:3px;background:#f0f0f1;"><?php echo esc_html($marker); ?></span>
                <?php endif; ?>
            </td>
            <td><?php echo esc_html($this->typeLabel((string) $config['roster_type'])); ?></td>
            <td><?php echo esc_html($inUse); ?></td>
            <td><?php echo esc_html($this->statusLabel($status)); ?></td>
            <td>
                <?php echo implode(' ', $actions); // phpcs:ignore WordPress.Security.EscapeOutput -- pre-escaped above.?>
                <?php foreach ($transitionButtons as [$action, $label]) : ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline;"
                        <?php if ($action === 'delete') : ?>
                            onsubmit="return confirm('<?php echo esc_js(__('Delete this configuration? This cannot be undone.', 'wicket-acc')); ?>');"
                        <?php endif; ?>>
                        <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION_TRANSITION); ?>" />
                        <input type="hidden" name="config_id" value="<?php echo esc_attr((string) $id); ?>" />
                        <input type="hidden" name="roster_action" value="<?php echo esc_attr($action); ?>" />
                        <input type="hidden" name="_wpnonce" value="<?php echo esc_attr(wp_create_nonce(self::transitionNonceAction($id, $action))); ?>" />
                        <button type="submit" class="button button-small <?php echo $action === 'delete' ? 'button-link-delete' : ''; ?>"><?php echo esc_html($label); ?></button>
                    </form>
                <?php endforeach; ?>
            </td>
        </tr>
        <?php
    }

    /**
     * Render one settings group as a table of fields.
     *
     * @param array<string, mixed> $values
     */
    private function renderSection(string $group, string $rosterType, array $values, bool $isDeveloper = false): void
    {
        $fields = SettingsSchema::fields()[$group] ?? [];
        $fieldName = $isDeveloper ? 'developer' : 'settings';

        $titles = [
            SettingsSchema::GROUP_DEFAULT => __('Default Settings', 'wicket-acc'),
            SettingsSchema::GROUP_ACCESS => __('Membership Manager Access and Controls', 'wicket-acc'),
            SettingsSchema::GROUP_FRONT => __('Front End Settings', 'wicket-acc'),
            SettingsSchema::GROUP_DEVELOPER => __('Developer Settings', 'wicket-acc'),
        ];

        $descriptions = [
            SettingsSchema::GROUP_DEFAULT => __('The membership tiers this roster works with, and the roles and relationships applied to everyone added to it.', 'wicket-acc'),
            SettingsSchema::GROUP_ACCESS => __('What Membership Managers are allowed to do from the front-end block.', 'wicket-acc'),
            SettingsSchema::GROUP_FRONT => __('What members and managers see on the front end of the roster.', 'wicket-acc'),
            SettingsSchema::GROUP_DEVELOPER => __('Customization for this configuration only. Custom code is opt-in through the master switch below.', 'wicket-acc'),
        ];

        ?>
        <div class="section-card" style="margin-top:16px;padding:12px 16px;border:1px solid #dcdcde;background:#fff;">
            <h3>
                <?php if ($group === SettingsSchema::GROUP_ACCESS) : ?>
                    <?php $isGroups = in_array($rosterType, SettingsSchema::GROUP_TYPES, true); ?>
                    <span data-access-title-default <?php echo $isGroups ? 'hidden' : ''; ?>><?php echo esc_html($titles[$group]); ?></span>
                    <span data-access-title-groups <?php echo $isGroups ? '' : 'hidden'; ?>><?php esc_html_e('Group Manager Access and Controls', 'wicket-acc'); ?></span>
                <?php else : ?>
                    <?php echo esc_html($titles[$group]); ?>
                <?php endif; ?>
            </h3>
            <p class="description"><?php echo esc_html($descriptions[$group]); ?></p>
            <table class="form-table" role="presentation">
                <?php foreach ($fields as $key => $def) : ?>
                    <?php if (!empty($def['hidden'])) {
                        continue;
                    } ?>
                    <?php
                    $types = $def['types'] ?? null;
                    $typesAttr = is_array($types) ? implode(',', $types) : '';
                    $hidden = is_array($types) && !in_array($rosterType, $types, true);
                    ?>
                    <tr <?php echo $typesAttr !== '' ? 'data-roster-types="' . esc_attr($typesAttr) . '"' : ''; ?><?php echo $hidden ? ' hidden' : ''; ?>>
                        <th scope="row">
                            <label for="wicket-roster-<?php echo esc_attr($fieldName . '-' . $key); ?>">
                                <?php echo esc_html((string) $def['label']); ?>
                            </label>
                        </th>
                        <td>
                            <?php $this->renderField($fieldName, $key, $def, $values[$key] ?? $def['default']); ?>
                            <?php if (!empty($def['help'])) : ?>
                                <p class="description"><?php echo esc_html((string) $def['help']); ?></p>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </table>
        </div>
        <?php
    }

    private function renderField(string $fieldName, string $key, array $def, mixed $value): void
    {
        $id = 'wicket-roster-' . $fieldName . '-' . $key;
        $name = $fieldName . '[' . $key . ']';

        switch ($def['type']) {
            case 'bool':
                printf(
                    '<input type="hidden" name="%s" value="0" /><label><input type="checkbox" id="%s" name="%s" value="1" %s /> %s</label>',
                    esc_attr($name),
                    esc_attr($id),
                    esc_attr($name),
                    checked((bool) $value, true, false),
                    esc_html__('Enabled', 'wicket-acc'),
                );
                break;

            case 'merge_rules':
                $value = is_array($value) ? $value : [];
                $ruleLabels = [
                    'imported' => __('Imported value', 'wicket-acc'),
                    'original' => __('Original value', 'wicket-acc'),
                ];
                $fieldLabels = [
                    'first_name' => __('First name', 'wicket-acc'),
                    'last_name' => __('Last name', 'wicket-acc'),
                    'email' => __('Email', 'wicket-acc'),
                    'phone' => __('Phone', 'wicket-acc'),
                    'title' => __('Title', 'wicket-acc'),
                ];
                echo '<fieldset>';
                foreach ($fieldLabels as $field => $label) {
                    $fieldId = $id . '-' . $field;
                    $current = (string) ($value[$field] ?? 'imported');
                    printf(
                        '<label for="%s" style="display:inline-block;min-width:110px;">%s</label><select id="%s" name="%s">',
                        esc_attr($fieldId),
                        esc_html($label),
                        esc_attr($fieldId),
                        esc_attr($name . '[' . $field . ']'),
                    );
                    foreach ($ruleLabels as $rule => $ruleLabel) {
                        printf(
                            '<option value="%s" %s>%s</option>',
                            esc_attr($rule),
                            selected($current, $rule, false),
                            esc_html($ruleLabel),
                        );
                    }
                    echo '</select><br />';
                }
                echo '</fieldset>';
                break;

            case 'int':
                printf(
                    '<input type="number" min="1" step="1" class="small-text" id="%s" name="%s" value="%s" />',
                    esc_attr($id),
                    esc_attr($name),
                    esc_attr((string) (int) $value),
                );
                break;

            case 'list':
                $text = is_array($value) ? implode(', ', array_map('strval', $value)) : (string) $value;
                printf(
                    '<input type="text" class="regular-text" id="%s" name="%s" value="%s" />',
                    esc_attr($id),
                    esc_attr($name),
                    esc_attr($text),
                );
                break;

            case 'textarea':
                printf(
                    '<textarea class="large-text" rows="4" id="%s" name="%s">%s</textarea>',
                    esc_attr($id),
                    esc_attr($name),
                    esc_textarea((string) $value),
                );
                break;

            default:
                printf(
                    '<input type="text" class="regular-text" id="%s" name="%s" value="%s" />',
                    esc_attr($id),
                    esc_attr($name),
                    esc_attr((string) $value),
                );
        }
    }

    /**
     * Build a unique config key from the roster type and name, e.g.
     * direct_acme_partners.
     */
    private function generateConfigKey(string $rosterType, string $name, int $selfId): string
    {
        $slug = strtolower((string) preg_replace('/[^a-z0-9]+/i', '_', $name));
        $slug = trim($slug, '_');
        $base = $rosterType . ($slug !== '' ? '_' . $slug : '');
        $key = $base;
        $n = 2;

        while ($this->configKeyTaken($key, $selfId)) {
            $key = $base . '_' . $n;
            $n++;
        }

        return $key;
    }

    private function uniqueConfigKey(string $key, int $selfId): string
    {
        if (!$this->configKeyTaken($key, $selfId)) {
            return $key;
        }

        $base = $key;
        $n = 2;

        while ($this->configKeyTaken($key, $selfId)) {
            $key = $base . '_' . $n;
            $n++;
        }

        return $key;
    }

    private function configKeyTaken(string $key, int $selfId): bool
    {
        foreach ($this->service()->all() as $config) {
            if ((int) $config['id'] === $selfId) {
                continue;
            }

            $developer = is_array($config['developer_settings'] ?? null) ? $config['developer_settings'] : [];

            if ((string) ($developer['config_key'] ?? '') === $key) {
                return true;
            }
        }

        return false;
    }

    private function guardPost(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die(esc_html__('This action requires POST.', 'wicket-acc'), '', ['response' => 405]);
        }

        if (!current_user_can(AdminMenu::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to manage roster configurations.', 'wicket-acc'), '', ['response' => 403]);
        }
    }

    /**
     * @param string[] $warnings
     */
    private function setNotice(string $type, string $message, array $warnings = []): void
    {
        set_transient(
            self::NOTICE_TRANSIENT_PREFIX . get_current_user_id(),
            ['type' => $type, 'message' => $message, 'warnings' => $warnings],
            5 * MINUTE_IN_SECONDS,
        );
    }

    private function renderNotice(): void
    {
        $key = self::NOTICE_TRANSIENT_PREFIX . get_current_user_id();
        $notice = get_transient($key);

        if (!is_array($notice)) {
            return;
        }

        delete_transient($key);

        $type = in_array($notice['type'] ?? '', ['success', 'warning', 'error'], true) ? (string) $notice['type'] : 'info';
        $warnings = is_array($notice['warnings'] ?? null) ? $notice['warnings'] : [];

        printf(
            '<div class="notice notice-%s"><p>%s</p>',
            esc_attr($type),
            esc_html((string) ($notice['message'] ?? '')),
        );

        if ($warnings !== []) {
            echo '<ul>';
            foreach ($warnings as $warning) {
                echo '<li>' . esc_html((string) $warning) . '</li>';
            }
            echo '</ul>';
        }

        echo '</div>';
    }

    /**
     * @param array<string, mixed> $args
     */
    private function redirectTo(array $args): void
    {
        wp_safe_redirect(add_query_arg(array_merge(['page' => AdminMenu::MENU_SLUG], $args), admin_url('admin.php')));
        exit;
    }

    /**
     * @return array<string, string>
     */
    private function typeLabels(): array
    {
        return [
            ConfigService::TYPE_CASCADING => __('Cascading', 'wicket-acc'),
            ConfigService::TYPE_DIRECT_ASSIGNMENT => __('Direct Assignment', 'wicket-acc'),
            ConfigService::TYPE_GROUPS => __('Groups', 'wicket-acc'),
            ConfigService::TYPE_MEMBERSHIP_CYCLE => __('Membership Cycle', 'wicket-acc'),
            ConfigService::TYPE_RELATIONSHIP => __('Relationship (legacy)', 'wicket-acc'),
        ];
    }

    private function typeLabel(string $type): string
    {
        return $this->typeLabels()[$type] ?? $type;
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            ConfigService::STATUS_DRAFT => __('Draft', 'wicket-acc'),
            ConfigService::STATUS_PUBLISHED => __('Published', 'wicket-acc'),
            ConfigService::STATUS_ARCHIVED => __('Archived', 'wicket-acc'),
            default => $status,
        };
    }

    private function currentFilter(): string
    {
        $filter = isset($_GET['status']) && is_string($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : 'default';

        return in_array($filter, self::FILTERS, true) ? $filter : 'default';
    }

    private function service(): ConfigService
    {
        return $this->service ??= new ConfigService();
    }

    private function validator(): ConfigValidator
    {
        return $this->validator ??= new ConfigValidator();
    }
}
