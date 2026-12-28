<?php

/**
 * HyperBlocks template: ACC Roster Management (wicket-acc/roster-management).
 *
 * Server-rendered shell plus the messaging and label wording driven by the
 * selected roster configuration. The hb_sample branch is the editor preview:
 * it MUST return before any config or member data access, so the editor never
 * shows real roster data. The same guard applies to the editor canvas REST
 * request.
 *
 * Variables extracted from block attributes (see WicketAcc\RosterManagement\Settings::schema()):
 *
 * @var string $config_id
 * @var string $group_id
 * @var int    $results_per_page
 * @var bool   $display_search
 * @var string $card_default_state
 * @var array  $card_fields
 * @var string $empty_state_message
 * @var bool   $empty_state_hide
 * @var string $empty_state_link_text
 * @var string $empty_state_link_url
 * @var string $max_assignment_message
 * @var bool   $max_assignment_hide
 * @var string $max_assignment_link_text
 * @var string $max_assignment_link_url
 * @var string $button_style
 * @var bool   $hb_sample
 */

$is_editor_preview = !empty($hb_sample)
    || (defined('REST_REQUEST') && REST_REQUEST && (($_GET['context'] ?? '') === 'edit'));

if ($is_editor_preview) {
    WicketAcc\RosterManagement\Frontend::boot();
    ?>
    <div class="wicket-acc-roster-management wicket-acc-roster__preview">
        <h2 class="wicket-acc-roster__title"><?php echo esc_html__('Roster Management (preview)', 'wicket-acc'); ?></h2>
        <p class="wicket-acc-roster__message"><?php echo esc_html__('Sample preview. Member data shows on the published page.', 'wicket-acc'); ?></p>
        <ul class="wicket-acc-roster__list">
            <li class="wicket-acc-roster__card"><strong><?php echo esc_html__('Sample Member', 'wicket-acc'); ?></strong></li>
        </ul>
    </div>
    <?php
    return;
}

$rm_settings = WicketAcc\RosterManagement\Settings::resolve(
    WicketAcc\RosterManagement\Settings::pick(get_defined_vars())
);

$rm_config_id = (int) $rm_settings['config_id'];

if ($rm_config_id <= 0) {
    return;
}

$rm_config = (new WicketAcc\RosterConfigs\ConfigService())->get($rm_config_id);

// Draft configs render nowhere; archived and unpublished refuse selection.
if (!is_array($rm_config) || ($rm_config['status'] ?? '') !== WicketAcc\RosterConfigs\ConfigService::STATUS_PUBLISHED) {
    return;
}

$rm_dev = is_array($rm_config['developer_settings'] ?? null) ? $rm_config['developer_settings'] : [];
$rm_cfg = is_array($rm_config['settings'] ?? null) ? $rm_config['settings'] : [];
$rm_custom = !empty($rm_dev['custom_code']);

$rm_key = (string) ($rm_dev['config_key'] ?? '');
$rm_key = $rm_key !== '' ? $rm_key : (string) $rm_config['roster_type'];
$rm_classes = ['wicket-acc-roster-management', 'wicket-roster--' . sanitize_html_class($rm_key)];

if ($rm_custom && !empty($rm_dev['css_class'])) {
    foreach (preg_split('/\s+/', (string) $rm_dev['css_class']) ?: [] as $class) {
        $class = sanitize_html_class($class);
        if ($class !== '') {
            $rm_classes[] = $class;
        }
    }
}

$rm_title = (string) $rm_config['name'];

// Wording comes from the config: label overrides first, defaults otherwise.
$rm_labels = [
    'roles' => trim((string) ($rm_cfg['label_roles'] ?? '')) !== ''
        ? (string) $rm_cfg['label_roles']
        : __('Security Roles', 'wicket-acc'),
    'relationship_type' => trim((string) ($rm_cfg['label_relationship_type'] ?? '')) !== ''
        ? (string) $rm_cfg['label_relationship_type']
        : __('Relationship Type', 'wicket-acc'),
    'group_roles' => trim((string) ($rm_cfg['label_group_roles'] ?? '')) !== ''
        ? (string) $rm_cfg['label_group_roles']
        : __('Group Roles', 'wicket-acc'),
];

WicketAcc\RosterManagement\Frontend::boot();

$rm_button_class = 'wicket-acc-roster__button wicket-acc-roster__button--' . sanitize_html_class($rm_settings['button_style']);
$rm_empty_url = esc_url($rm_settings['empty_state_link_url']);
$rm_empty_link = $rm_settings['empty_state_link_text'] !== '' && $rm_empty_url !== '';
$rm_max_url = esc_url($rm_settings['max_assignment_link_url']);
$rm_max_link = $rm_settings['max_assignment_link_text'] !== '' && $rm_max_url !== '';
$rm_css = $rm_custom ? WicketAcc\RosterConfigs\SettingsSchema::sanitizeCustomCss((string) ($rm_dev['custom_css'] ?? '')) : '';
$rm_search_id = wp_unique_id('wicket-roster-search-');
?>
<div class="<?php echo esc_attr(implode(' ', $rm_classes)); ?>"
    data-config-id="<?php echo esc_attr((string) $rm_config_id); ?>"
    data-roster-type="<?php echo esc_attr((string) $rm_config['roster_type']); ?>"
    data-group-id="<?php echo esc_attr((string) $rm_settings['group_id']); ?>"
    data-results-per-page="<?php echo esc_attr((string) $rm_settings['results_per_page']); ?>"
    data-card-default-state="<?php echo esc_attr($rm_settings['card_default_state']); ?>"
    data-card-fields="<?php echo esc_attr(implode(',', $rm_settings['card_fields'])); ?>"
    data-labels="<?php echo esc_attr((string) wp_json_encode($rm_labels)); ?>">
    <?php if ($rm_css !== '') : ?>
        <style><?php echo wp_strip_all_tags($rm_css); // phpcs:ignore WordPress.Security.EscapeOutput -- sanitized at output. ?></style>
    <?php endif; ?>

    <h2 class="wicket-acc-roster__title"><?php echo esc_html($rm_title); ?></h2>

    <p class="wicket-acc-roster__live" aria-live="polite"></p>

    <?php if ($rm_settings['display_search']) : ?>
        <form class="wicket-acc-roster__search" role="search" method="get">
            <label class="screen-reader-text" for="<?php echo esc_attr($rm_search_id); ?>">
                <?php esc_html_e('Search members', 'wicket-acc'); ?>
            </label>
            <input type="search" class="wicket-acc-roster__search-input"
                id="<?php echo esc_attr($rm_search_id); ?>"
                name="wicket_roster_search"
                placeholder="<?php echo esc_attr__('Search members', 'wicket-acc'); ?>" />
            <button type="submit" class="<?php echo esc_attr($rm_button_class); ?>">
                <?php echo esc_html__('Search', 'wicket-acc'); ?>
            </button>
        </form>
    <?php endif; ?>

    <?php if (!$rm_settings['empty_state_hide']) : ?>
        <p class="wicket-acc-roster__message wicket-acc-roster__empty" hidden>
            <?php echo esc_html($rm_settings['empty_state_message']); ?>
            <?php if ($rm_empty_link) : ?>
                <a class="<?php echo esc_attr($rm_button_class); ?>" href="<?php echo esc_url($rm_empty_url); ?>">
                    <?php echo esc_html($rm_settings['empty_state_link_text']); ?>
                </a>
            <?php endif; ?>
        </p>
    <?php endif; ?>

    <?php if ($rm_settings['max_assignment_message'] !== '' && !$rm_settings['max_assignment_hide']) : ?>
        <p class="wicket-acc-roster__message wicket-acc-roster__max" hidden>
            <?php echo esc_html($rm_settings['max_assignment_message']); ?>
            <?php if ($rm_max_link) : ?>
                <a class="<?php echo esc_attr($rm_button_class); ?>" href="<?php echo esc_url($rm_max_url); ?>">
                    <?php echo esc_html($rm_settings['max_assignment_link_text']); ?>
                </a>
            <?php endif; ?>
        </p>
    <?php endif; ?>

    <ul class="wicket-acc-roster__list" data-roster-list></ul>
</div>
