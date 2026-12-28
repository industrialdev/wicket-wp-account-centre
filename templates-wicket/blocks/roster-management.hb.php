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

// Groups configs have no front-end block support yet: state and mutations
// refuse them, so render nothing instead of a shell that always errors.
if ((string) ($rm_config['roster_type'] ?? '') === WicketAcc\RosterConfigs\ConfigService::TYPE_GROUPS) {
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

// Viewer and org selector: the viewer's managed organizations, each option
// carrying its own signed payload (config id + org UUID + viewer UUID +
// settings). A token for one org never verifies for another.
$rm_viewer = WicketAcc\RosterManagement\Access::blockedSession()
    ? ''
    : WicketAcc\RosterManagement\Access::viewerUuid();
$rm_org_options = [];
$rm_org_lookup_failed = false;

if ($rm_viewer !== '' && class_exists('WicketORM\Services\OrganizationService') && function_exists('wicket_api_client')) {
    try {
        $rm_orgs = (new WicketORM\Services\OrganizationService())->getUserOrganizations($rm_viewer);
    } catch (Throwable) {
        $rm_orgs = [];
        $rm_org_lookup_failed = true;
    }

    // getUserOrganizations() returns an ['error' => ...] array on API failure
    // instead of throwing; treat it as a lookup failure, not "no orgs".
    if (is_array($rm_orgs) && isset($rm_orgs['error'])) {
        $rm_orgs = [];
        $rm_org_lookup_failed = true;
    }

    foreach ((is_array($rm_orgs) ? $rm_orgs : []) as $rm_org) {
        $rm_org_id = strtolower((string) ($rm_org['id'] ?? ''));

        if ($rm_org_id === '' || !wp_is_uuid($rm_org_id)) {
            continue;
        }

        if (!WicketORM\Helpers\PermissionHelper::can_edit_members($rm_org_id)) {
            continue;
        }

        try {
            $rm_membership_uuid = (string) ((new WicketORM\Services\OrganizationService())->getMembershipUuid($rm_org_id) ?? '');
        } catch (Throwable) {
            $rm_membership_uuid = '';
        }

        if ($rm_membership_uuid === '') {
            continue;
        }

        $rm_org_options[] = [
            'org_uuid' => $rm_org_id,
            'membership_uuid' => $rm_membership_uuid,
            'name' => (string) ($rm_org['org_name'] ?? $rm_org_id),
            'token' => WicketAcc\RosterManagement\Settings::sign(
                $rm_settings,
                (string) $rm_config_id,
                $rm_org_id,
                $rm_viewer
            ),
        ];
    }
}

// Site filter: lets a site (and tests) supply the org options list. Each
// option needs org_uuid, name, and a token signed for this viewer/config.
// Blocked payment sessions never receive options or tokens.
if (!WicketAcc\RosterManagement\Access::blockedSession()) {
    $rm_org_options = apply_filters(
        'wicket/roster-management/org-options',
        $rm_org_options,
        $rm_viewer,
        (string) $rm_config_id,
        $rm_settings
    );
}

$rm_button_class = 'wicket-acc-roster__button wicket-acc-roster__button--' . sanitize_html_class($rm_settings['button_style']);
$rm_empty_url = esc_url($rm_settings['empty_state_link_url']);
$rm_empty_link = $rm_settings['empty_state_link_text'] !== '' && $rm_empty_url !== '';
$rm_max_url = esc_url($rm_settings['max_assignment_link_url']);
$rm_max_link = $rm_settings['max_assignment_link_text'] !== '' && $rm_max_url !== '';
$rm_css = $rm_custom ? WicketAcc\RosterConfigs\SettingsSchema::sanitizeCustomCss((string) ($rm_dev['custom_css'] ?? '')) : '';
$rm_search_id = wp_unique_id('wicket-roster-search-');

// Every UI string renders server-side in one config attribute; the script
// only paints.
$rm_strings = [
    'search_label' => __('Search members', 'wicket-acc'),
    'search_placeholder' => __('Search members', 'wicket-acc'),
    'search_button' => __('Search', 'wicket-acc'),
    'loading' => __('Loading roster…', 'wicket-acc'),
    'load_error' => __('The roster could not be loaded. Try again.', 'wicket-acc'),
    'empty' => $rm_settings['empty_state_message'],
    'max_assignment' => $rm_settings['max_assignment_message'] !== ''
        ? $rm_settings['max_assignment_message']
        : __('This roster has reached its seat limit.', 'wicket-acc'),
    'previous' => __('Previous', 'wicket-acc'),
    'next' => __('Next', 'wicket-acc'),
    /* translators: 1: current page, 2: total pages. */
    'page_status' => __('Page %1$d of %2$d', 'wicket-acc'),
    'show_details' => __('Show details', 'wicket-acc'),
    'hide_details' => __('Hide details', 'wicket-acc'),
    'no_orgs' => __('No organizations are available for you to manage.', 'wicket-acc'),
    'orgs_error' => __('The organization list could not be loaded right now.', 'wicket-acc'),
    'no_results' => __('No members match your search.', 'wicket-acc'),
    'add_member' => __('Add Member', 'wicket-acc'),
    'edit_member' => __('Edit', 'wicket-acc'),
    'remove_member' => __('Remove', 'wicket-acc'),
    'save' => __('Save', 'wicket-acc'),
    'cancel' => __('Cancel', 'wicket-acc'),
    'close' => __('Close', 'wicket-acc'),
    'search_members' => __('Find a member', 'wicket-acc'),
    'search_members_placeholder' => __('Search by name or email', 'wicket-acc'),
    'search_no_results' => __('No matching people found.', 'wicket-acc'),
    'first_name' => __('First name', 'wicket-acc'),
    'last_name' => __('Last name', 'wicket-acc'),
    'email' => __('Email', 'wicket-acc'),
    'roles' => __('Security Roles', 'wicket-acc'),
    'relationship_type' => __('Relationship Type', 'wicket-acc'),
    'start_date' => __('Start date', 'wicket-acc'),
    'end_date' => __('End date', 'wicket-acc'),
    'remove_confirm_title' => __('Remove member?', 'wicket-acc'),
    'remove_confirm_body' => __('This removes the member from the roster and ends their membership.', 'wicket-acc'),
    'confirm_remove' => __('Remove member', 'wicket-acc'),
    'saving' => __('Saving…', 'wicket-acc'),
    /* translators: %s: member name. */
    'added' => __('%s was added to the roster.', 'wicket-acc'),
    /* translators: %s: member name. */
    'removed' => __('%s was removed from the roster.', 'wicket-acc'),
    /* translators: %s: comma-separated notification names. */
    'notifications_sent' => __('Notifications queued: %s', 'wicket-acc'),
    'action_error' => __('The action could not be completed. Try again.', 'wicket-acc'),
    /* translators: %d: number of members. */
    'updated' => __('Roster updated. %d members shown.', 'wicket-acc'),
    'fields' => [
        'name' => __('Name', 'wicket-acc'),
        'email' => __('Email', 'wicket-acc'),
        'phone' => __('Phone', 'wicket-acc'),
        'roles' => __('Security Roles', 'wicket-acc'),
        'relationship_type' => __('Relationship Type', 'wicket-acc'),
        'start_date' => __('Start Date', 'wicket-acc'),
        'end_date' => __('End Date', 'wicket-acc'),
        'employer' => __('Employer', 'wicket-acc'),
        'tier' => __('Membership Tier', 'wicket-acc'),
        'membership_end_date' => __('Membership End Date', 'wicket-acc'),
    ],
];
$rm_allowed_roles = [];

foreach (['base_member_role', 'base_security_roles', 'additional_security_roles'] as $rm_role_key) {
    foreach (explode(',', (string) ($rm_cfg[$rm_role_key] ?? '')) as $rm_role_item) {
        $rm_role_item = trim($rm_role_item);
        if ($rm_role_item !== '') {
            $rm_allowed_roles[] = $rm_role_item;
        }
    }
}

foreach ((array) ($rm_cfg['security_roles'] ?? []) as $rm_role_item) {
    $rm_role_item = trim((string) $rm_role_item);
    if ($rm_role_item !== '') {
        $rm_allowed_roles[] = $rm_role_item;
    }
}

$rm_normalize_role = static fn (string $role): string => strtolower(str_replace([' ', '-'], '_', trim($role)));
$rm_allowed_roles = array_values(array_unique(array_filter(array_map($rm_normalize_role, $rm_allowed_roles))));

$rm_allowed_relationships = [];

foreach (['relationship_type', 'additional_relationship_types'] as $rm_rel_key) {
    foreach (explode(',', (string) ($rm_cfg[$rm_rel_key] ?? '')) as $rm_rel_item) {
        $rm_rel_item = trim($rm_rel_item);
        if ($rm_rel_item !== '') {
            $rm_allowed_relationships[] = $rm_rel_item;
        }
    }
}

$rm_allowed_relationships = array_values(array_unique($rm_allowed_relationships));

$rm_block_id = wp_unique_id('wicket-roster-');

// Mutations fail closed during a user-switch session; hide the controls then.
$rm_mutations_blocked = WicketAcc\RosterManagement\Access::userSwitching();
$rm_toggle = static function (string $key) use ($rm_cfg, $rm_mutations_blocked): bool {
    if ($rm_mutations_blocked) {
        return false;
    }

    return !array_key_exists($key, $rm_cfg) || !empty($rm_cfg[$key]);
};

$rm_can_add = $rm_toggle('allow_add_member');
$rm_can_remove = $rm_toggle('allow_remove');
$rm_can_assign_roles = $rm_toggle('assign_roles') && $rm_allowed_roles !== [];
$rm_can_relationships = $rm_toggle('add_relationships') && $rm_allowed_relationships !== [];
$rm_can_edit = $rm_can_assign_roles || $rm_can_relationships;

$rm_config_json = [
    'config_id' => (string) $rm_config_id,
    'block_id' => $rm_block_id,
    'settings' => $rm_settings,
    'labels' => $rm_labels,
    'strings' => $rm_strings,
    'config' => [
        'allow_add_member' => $rm_can_add,
        'allow_remove' => $rm_can_remove,
        'assign_roles' => $rm_can_assign_roles,
        'add_relationships' => $rm_can_relationships,
        'can_edit' => $rm_can_edit,
        'roles' => $rm_allowed_roles,
        'relationship_types' => $rm_allowed_relationships,
    ],
];
?>
<div class="<?php echo esc_attr(implode(' ', $rm_classes)); ?>"
    data-config-id="<?php echo esc_attr((string) $rm_config_id); ?>"
    data-roster-type="<?php echo esc_attr((string) $rm_config['roster_type']); ?>"
    data-group-id="<?php echo esc_attr((string) $rm_settings['group_id']); ?>"
    data-results-per-page="<?php echo esc_attr((string) $rm_settings['results_per_page']); ?>"
    data-card-default-state="<?php echo esc_attr($rm_settings['card_default_state']); ?>"
    data-card-fields="<?php echo esc_attr(implode(',', $rm_settings['card_fields'])); ?>"
    data-labels="<?php echo esc_attr((string) wp_json_encode($rm_labels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)); ?>"
    data-roster-config="<?php echo esc_attr((string) wp_json_encode($rm_config_json, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)); ?>">
    <?php if ($rm_css !== '') : ?>
        <style><?php echo wp_strip_all_tags($rm_css); // phpcs:ignore WordPress.Security.EscapeOutput -- sanitized at output.?></style>
    <?php endif; ?>

    <h2 class="wicket-acc-roster__title"><?php echo esc_html($rm_title); ?></h2>

    <p class="wicket-acc-roster__live" role="status" aria-atomic="true"></p>

    <?php if ($rm_org_options === []) : ?>
        <p class="wicket-acc-roster__message wicket-acc-roster__no-orgs">
            <?php echo esc_html($rm_org_lookup_failed ? $rm_strings['orgs_error'] : $rm_strings['no_orgs']); ?>
        </p>
    <?php else : ?>
        <?php $rm_org_select_id = wp_unique_id('wicket-roster-org-'); ?>
        <div class="wicket-acc-roster__org">
            <label class="screen-reader-text" for="<?php echo esc_attr($rm_org_select_id); ?>">
                <?php esc_html_e('Organization', 'wicket-acc'); ?>
            </label>
            <select class="wicket-acc-roster__org-select" id="<?php echo esc_attr($rm_org_select_id); ?>">
                <?php foreach ($rm_org_options as $rm_opt) : ?>
                    <option value="<?php echo esc_attr($rm_opt['org_uuid']); ?>"
                        data-token="<?php echo esc_attr($rm_opt['token']); ?>">
                        <?php echo esc_html($rm_opt['name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
    <?php endif; ?>

    <?php if ($rm_org_options !== [] && $rm_settings['display_search']) : ?>
        <form class="wicket-acc-roster__search" role="search" method="get">
            <label class="wicket-acc-roster__search-label" for="<?php echo esc_attr($rm_search_id); ?>">
                <?php esc_html_e('Search members', 'wicket-acc'); ?>
            </label>
            <div class="wicket-acc-roster__search-row">
                <div class="wicket-acc-roster__search-wrap">
                    <svg class="wicket-acc-roster__search-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="11" cy="11" r="7" />
                        <path d="m20 20-3.5-3.5" />
                    </svg>
                    <input type="search" class="wicket-acc-roster__search-input"
                        id="<?php echo esc_attr($rm_search_id); ?>"
                        name="wicket_roster_search"
                        minlength="2"
                        placeholder="<?php echo esc_attr__('Search by name or email', 'wicket-acc'); ?>" />
                </div>
                <button type="submit" class="<?php echo esc_attr($rm_button_class); ?>">
                    <?php echo esc_html__('Search', 'wicket-acc'); ?>
                </button>
            </div>
        </form>
    <?php endif; ?>

    <?php if ($rm_org_options !== []) : ?>
        <div class="wicket-acc-roster__count-row">
            <p class="wicket-acc-roster__count" data-roster-count></p>
            <?php if ($rm_can_add) : ?>
                <div class="wicket-acc-roster__actions">
                    <button type="button" class="wicket-acc-roster__button wicket-acc-roster__add-btn" data-roster-add>
                        <?php echo esc_html($rm_strings['add_member']); ?>
                    </button>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($rm_org_options !== []) : ?>
        <p class="wicket-acc-roster__message wicket-acc-roster__error" data-roster-error hidden></p>
        <p class="wicket-acc-roster__message wicket-acc-roster__confirmation" data-roster-confirmation role="status" hidden></p>

        <?php if (!$rm_settings['empty_state_hide']) : ?>
            <p class="wicket-acc-roster__message wicket-acc-roster__empty" hidden>
                <span data-roster-message-text><?php echo esc_html($rm_settings['empty_state_message']); ?></span>
                <?php if ($rm_empty_link) : ?>
                    <a class="<?php echo esc_attr($rm_button_class); ?>" href="<?php echo esc_url($rm_empty_url); ?>">
                        <?php echo esc_html($rm_settings['empty_state_link_text']); ?>
                    </a>
                <?php endif; ?>
            </p>
        <?php endif; ?>

        <?php if (!$rm_settings['max_assignment_hide']) : ?>
            <p class="wicket-acc-roster__message wicket-acc-roster__max" hidden>
                <span data-roster-message-text><?php echo esc_html($rm_settings['max_assignment_message'] !== '' ? $rm_settings['max_assignment_message'] : $rm_strings['max_assignment']); ?></span>
                <?php if ($rm_max_link) : ?>
                    <a class="<?php echo esc_attr($rm_button_class); ?>" href="<?php echo esc_url($rm_max_url); ?>">
                        <?php echo esc_html($rm_settings['max_assignment_link_text']); ?>
                    </a>
                <?php endif; ?>
            </p>
        <?php endif; ?>

        <ul class="wicket-acc-roster__list" data-roster-list></ul>

        <nav class="wicket-acc-roster__pagination" data-roster-pagination aria-label="<?php esc_attr_e('Roster pagination', 'wicket-acc'); ?>" hidden>
            <button type="button" class="wicket-acc-roster__button wicket-acc-roster__page-prev" data-roster-prev disabled>
                <?php echo esc_html($rm_strings['previous']); ?>
            </button>
            <span class="wicket-acc-roster__page-status" data-roster-page-status></span>
            <button type="button" class="wicket-acc-roster__button wicket-acc-roster__page-next" data-roster-next disabled>
                <?php echo esc_html($rm_strings['next']); ?>
            </button>
        </nav>

        <?php
        $rm_render_modal = static function (array $args): void {
            if (function_exists('get_component')) {
                get_component('modal', $args);

                return;
            }

            printf(
                '<dialog id="%s" class="%s"><h2>%s</h2>%s<div class="wicket-acc-roster__modal-footer">%s</div></dialog>',
                esc_attr((string) ($args['id'] ?? '')),
                esc_attr(implode(' ', (array) ($args['classes'] ?? []))),
                esc_html((string) ($args['title'] ?? '')),
                (string) ($args['body'] ?? ''),
                (string) ($args['footer'] ?? ''),
            );
        };
        ?>

        <?php if ($rm_can_add) : ?>
            <?php
            ob_start();
            ?>
            <div class="wicket-acc-roster__modal-body" data-roster-add-body>
                <label for="<?php echo esc_attr($rm_block_id); ?>-search"><?php echo esc_html($rm_strings['search_members']); ?></label>
                <input type="search" id="<?php echo esc_attr($rm_block_id); ?>-search" class="wicket-acc-roster__modal-search"
                    minlength="2" placeholder="<?php echo esc_attr($rm_strings['search_members_placeholder']); ?>" />
                <ul class="wicket-acc-roster__search-results" data-roster-search-results></ul>
                <p class="wicket-acc-roster__modal-error" data-roster-modal-error hidden></p>
                <div class="wicket-acc-roster__modal-fields">
                    <label for="<?php echo esc_attr($rm_block_id); ?>-first"><?php echo esc_html($rm_strings['first_name']); ?></label>
                    <input type="text" id="<?php echo esc_attr($rm_block_id); ?>-first" name="first_name" required />
                    <label for="<?php echo esc_attr($rm_block_id); ?>-last"><?php echo esc_html($rm_strings['last_name']); ?></label>
                    <input type="text" id="<?php echo esc_attr($rm_block_id); ?>-last" name="last_name" required />
                    <label for="<?php echo esc_attr($rm_block_id); ?>-email"><?php echo esc_html($rm_strings['email']); ?></label>
                    <input type="email" id="<?php echo esc_attr($rm_block_id); ?>-email" name="email" required />
                    <?php if ($rm_can_assign_roles) : ?>
                        <fieldset class="wicket-acc-roster__role-checks">
                            <legend><?php echo esc_html($rm_labels['roles']); ?></legend>
                            <?php foreach ($rm_allowed_roles as $rm_role) : ?>
                                <label><input type="checkbox" name="roles[]" value="<?php echo esc_attr($rm_role); ?>" /> <?php echo esc_html($rm_role); ?></label>
                            <?php endforeach; ?>
                        </fieldset>
                    <?php endif; ?>
                    <?php if ($rm_can_relationships) : ?>
                        <label for="<?php echo esc_attr($rm_block_id); ?>-rel"><?php echo esc_html($rm_labels['relationship_type']); ?></label>
                        <select id="<?php echo esc_attr($rm_block_id); ?>-rel" name="relationship_type">
                            <option value="">—</option>
                            <?php foreach ($rm_allowed_relationships as $rm_rel) : ?>
                                <option value="<?php echo esc_attr($rm_rel); ?>"><?php echo esc_html($rm_rel); ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php endif; ?>
                </div>
            </div>
            <?php
            $rm_add_body = (string) ob_get_clean();
            $rm_add_footer = '<button type="button" class="wicket-acc-roster__button wicket-acc-roster__modal-cancel" data-roster-modal-cancel>'
                . esc_html($rm_strings['cancel']) . '</button>'
                . '<button type="button" class="wicket-acc-roster__button wicket-acc-roster__button--primary wicket-acc-roster__modal-submit" data-roster-add-submit>'
                . esc_html($rm_strings['save']) . '</button>';
            $rm_render_modal([
                'id' => $rm_block_id . '-add',
                'title' => $rm_strings['add_member'],
                'body' => $rm_add_body,
                'footer' => $rm_add_footer,
                'width' => 'md',
                'close_label' => $rm_strings['close'],
                'classes' => ['wicket-acc-roster__dialog', 'wicket-acc-roster__dialog--add'],
                'atts' => ['aria-modal' => 'true'],
            ]);
            ?>
        <?php endif; ?>

        <?php if ($rm_can_edit) : ?>
            <?php
            ob_start();
            ?>
            <div class="wicket-acc-roster__modal-body" data-roster-edit-body>
                <p class="wicket-acc-roster__modal-member" data-roster-edit-member></p>
                <p class="wicket-acc-roster__modal-error" data-roster-modal-error hidden></p>
                <?php if ($rm_can_assign_roles) : ?>
                    <fieldset class="wicket-acc-roster__role-checks">
                        <legend><?php echo esc_html($rm_labels['roles']); ?></legend>
                        <?php foreach ($rm_allowed_roles as $rm_role) : ?>
                            <label><input type="checkbox" name="roles[]" value="<?php echo esc_attr($rm_role); ?>" /> <?php echo esc_html($rm_role); ?></label>
                        <?php endforeach; ?>
                    </fieldset>
                <?php endif; ?>
                <?php if ($rm_can_relationships) : ?>
                    <label for="<?php echo esc_attr($rm_block_id); ?>-edit-rel"><?php echo esc_html($rm_labels['relationship_type']); ?></label>
                    <select id="<?php echo esc_attr($rm_block_id); ?>-edit-rel" name="relationship_type">
                        <option value="">—</option>
                        <?php foreach ($rm_allowed_relationships as $rm_rel) : ?>
                            <option value="<?php echo esc_attr($rm_rel); ?>"><?php echo esc_html($rm_rel); ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
            </div>
            <?php
            $rm_edit_body = (string) ob_get_clean();
            $rm_edit_footer = '<button type="button" class="wicket-acc-roster__button wicket-acc-roster__modal-cancel" data-roster-modal-cancel>'
                . esc_html($rm_strings['cancel']) . '</button>'
                . '<button type="button" class="wicket-acc-roster__button wicket-acc-roster__button--primary wicket-acc-roster__modal-submit" data-roster-edit-submit>'
                . esc_html($rm_strings['save']) . '</button>';
            $rm_render_modal([
                'id' => $rm_block_id . '-edit',
                'title' => $rm_strings['edit_member'],
                'body' => $rm_edit_body,
                'footer' => $rm_edit_footer,
                'width' => 'md',
                'close_label' => $rm_strings['close'],
                'classes' => ['wicket-acc-roster__dialog', 'wicket-acc-roster__dialog--edit'],
                'atts' => ['aria-modal' => 'true'],
            ]);
            ?>
        <?php endif; ?>

        <?php if ($rm_can_remove) : ?>
            <?php
            ob_start();
            ?>
            <div class="wicket-acc-roster__modal-body" data-roster-remove-body>
                <p><?php echo esc_html($rm_strings['remove_confirm_body']); ?></p>
                <p class="wicket-acc-roster__modal-member" data-roster-remove-member></p>
                <p class="wicket-acc-roster__modal-error" data-roster-modal-error hidden></p>
            </div>
            <?php
            $rm_remove_body = (string) ob_get_clean();
            $rm_remove_footer = '<button type="button" class="wicket-acc-roster__button wicket-acc-roster__modal-cancel" data-roster-modal-cancel>'
                . esc_html($rm_strings['cancel']) . '</button>'
                . '<button type="button" class="wicket-acc-roster__button wicket-acc-roster__button--primary wicket-acc-roster__modal-submit" data-roster-remove-submit>'
                . esc_html($rm_strings['confirm_remove']) . '</button>';
            $rm_render_modal([
                'id' => $rm_block_id . '-remove',
                'title' => $rm_strings['remove_confirm_title'],
                'body' => $rm_remove_body,
                'footer' => $rm_remove_footer,
                'width' => 'md',
                'close_label' => $rm_strings['close'],
                'classes' => ['wicket-acc-roster__dialog', 'wicket-acc-roster__dialog--remove'],
                'atts' => ['aria-modal' => 'true'],
            ]);
            ?>
        <?php endif; ?>
    <?php endif; ?>
</div>
