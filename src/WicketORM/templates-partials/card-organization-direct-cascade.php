<div class="wt_w-full wt_rounded-card-accent wt_p-4 wt_mb-4 wt_hover_shadow-sm wt_transition-shadow wt_bg-card wt_border wt_border-color"
    role="listitem">
    <?php
    $can_open_org = $can_edit_org || $is_membership_manager;
    $title_url = WicketORM\Helpers\Helper::getMyAccountPageUrl('organization-management', '/my-account/organization-management/') . '?org_uuid=' . urlencode($org_id);
    // Shared action labels so card links match the details action nav (WWID-2259).
    $org_profile_label = WicketORM\Helpers\TemplateHelper::organization_action_label('org_profile');
    $manage_members_label = WicketORM\Helpers\TemplateHelper::organization_action_label('manage_members');
    $contact_list_label = WicketORM\Helpers\TemplateHelper::organization_action_label('contact_list');
    ?>
    <h2 class="wp-block-heading has-heading-sm-font-size wt_text-2xl wt_mb-3">
        <?php if ($can_open_org): ?>
            <a href="<?php echo esc_url($title_url); ?>"
                class="wt_text-content wt_hover_text-primary-600 wt_focus_outline-hidden wt_focus_ring-2 wt_focus_ring-primary-500 wt_focus_ring-offset-2 wt_decoration-none">
                <?php echo esc_html($org_name); ?>
            </a>
        <?php else: ?>
            <span class="wt_text-content"><?php echo esc_html($org_name); ?></span>
        <?php endif; ?>
    </h2>
    <div class="wt_flex wt_flex-col">
        <?php foreach ($membership_entries as $entry_index => $membership_entry): ?>
            <?php
            $entry_membership_uuid = (string) ($membership_entry['membership_uuid'] ?? '');
            $entry_membership_name = (string) ($membership_entry['membership_name'] ?? '');
            $entry_is_active = (bool) ($membership_entry['is_active'] ?? false);

            $show_membership_details = (bool) ($org_list_config['show_membership_details'] ?? false);
            if ($show_membership_details && $entry_membership_name !== '') {
                $entry_starts_at = (string) ($membership_entry['starts_at'] ?? '');
                $entry_ends_at = (string) ($membership_entry['ends_at'] ?? '');

                $duration_str = '';
                if ($entry_starts_at !== '' && $entry_ends_at !== '') {
                    $start_dt = WicketORM\Helpers\TemplateHelper::mdp_datetime($entry_starts_at);
                    $end_dt = WicketORM\Helpers\TemplateHelper::mdp_datetime($entry_ends_at);
                    if ($start_dt && $end_dt) {
                        // Ends are stored as 23:59:59 local; treat them as exclusive so whole months count fully.
                        $diff = date_diff($start_dt, $end_dt->modify('+1 second'));
                        $years = $diff->y;
                        $total_days = $diff->days;
                        if ($total_days !== false) {
                            if ($total_days >= 330 && $total_days <= 390) {
                                $years = 1;
                            } elseif ($total_days >= 700 && $total_days <= 760) {
                                $years = 2;
                            } elseif ($total_days >= 1060 && $total_days <= 1120) {
                                $years = 3;
                            } elseif ($total_days >= 1430 && $total_days <= 1490) {
                                $years = 4;
                            } elseif ($total_days >= 1790 && $total_days <= 1850) {
                                $years = 5;
                            }
                        }
                        if ($years > 0) {
                            /* translators: %d: number of years. */
                            $duration_str = sprintf(_nx('%d Year', '%d Years', $years, 'duration', 'wicket-acc'), $years);
                        } else {
                            $months = $diff->m;
                            if ($months > 0) {
                                /* translators: %d: number of months. */
                                $duration_str = sprintf(_nx('%d Month', '%d Months', $months, 'duration', 'wicket-acc'), $months);
                            }
                        }
                    }
                }

                $start_year_str = WicketORM\Helpers\TemplateHelper::format_mdp_date($entry_starts_at, 'Y');

                $extra_details = '';
                if ($duration_str !== '' && $start_year_str !== '') {
                    /* translators: 1: membership duration (e.g. "2 Years"), 2: start year. */
                    $extra_details = ' - ' . sprintf(_x('%1$s (Start %2$s)', 'label', 'wicket-acc'), $duration_str, $start_year_str);
                } elseif ($duration_str !== '') {
                    $extra_details = sprintf(' - %s', $duration_str);
                } elseif ($start_year_str !== '') {
                    /* translators: %s: start year. */
                    $extra_details = ' ' . sprintf(_x('(Start %s)', 'label', 'wicket-acc'), $start_year_str);
                }

                $entry_membership_name .= $extra_details;
            }
            ?>
            <div class="wt_flex wt_flex-col wt_gap-2<?php echo $entry_index > 0 ? ' wt_pt-4 wt_mt-1 wt_border-t wt_border-color' : ''; ?>">
                <div class="wt_flex wt_items-center wt_text-content">
                    <?php if ($entry_membership_name !== ''): ?>
                        <span class="wt_text-base">
                            <?php
                            printf(
                                /* translators: %s: Membership tier name. */
                                esc_html_x('Membership Tier: %s', 'label', 'wicket-acc'),
                                esc_html($entry_membership_name)
                            );
                        ?>
                        </span>
                    <?php elseif ($entry_membership_uuid !== ''): ?>
                        <span class="wt_text-base"><?php echo esc_html_x('Active Membership', 'status', 'wicket-acc'); ?></span>
                    <?php else: ?>
                        <span class="wt_text-base"><?php echo esc_html_x('No membership found', 'status', 'wicket-acc'); ?></span>
                    <?php endif; ?>
                </div>

                <?php if ($entry_is_active): ?>
                    <div class="wt_flex wt_items-center wt_gap-2">
                        <span class="wt_inline-block wt_w-2 wt_h-2 wt_rounded-full wt_bg-green-500" aria-hidden="true"></span><span class="wt_text-base wt_leading-none wt_text-content"><?php echo esc_html_x('Active Member', 'status', 'wicket-acc'); ?></span>
                    </div>
                <?php elseif ($entry_membership_uuid !== ''): ?>
                    <div class="wt_flex wt_items-center wt_gap-2">
                        <span class="wt_inline-block wt_w-2 wt_h-2 wt_rounded-full wt_bg-gray-400" aria-hidden="true"></span><span class="wt_text-base wt_leading-none wt_text-content"><?php echo esc_html_x('Inactive Membership', 'status', 'wicket-acc'); ?></span>
                    </div>
                <?php endif; ?>

                <?php
                $card_org_list_config = WicketORM\Services\ConfigService::getConfig()['presentation']['organization_list'] ?? [];
            $card_show_my_role = (bool) ($card_org_list_config['show_my_role'] ?? true);
            ?>
                <?php if ($card_show_my_role) : ?>
                <div class="wt_text-base wt_font-bold wt_text-content">
                    <span><?php echo esc_html_x('My Role(s):', 'label', 'wicket-acc'); ?></span>
                    <?php if (!empty($formatted_roles)): ?>
                        <?php echo esc_html(implode(', ', $formatted_roles)); ?>
                    <?php else: ?>
                        <?php echo esc_html_x('No roles assigned', 'value placeholder', 'wicket-acc'); ?>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php if (!empty($group_details)): ?>
                    <div class="wt_text-base wt_text-content">
                        <span class="wt_font-semibold"><?php echo esc_html_x('Group(s):', 'label', 'wicket-acc'); ?></span>
                        <?php
                    $group_labels = [];
                    foreach ($group_details as $group_detail) {
                        $label = $group_detail['name'] ?? '';
                        $type = $group_detail['type'] ?? '';
                        $tags = $group_detail['tags'] ?? null;
                        if ($label !== '' && $type !== '') {
                            $label .= ' (' . ucwords(str_replace('_', ' ', $type)) . ')';
                        }
                        if (is_array($tags) && !empty($tags)) {
                            $label .= ' [' . implode(', ', $tags) . ']';
                        }
                        if ($label !== '') {
                            $group_labels[] = $label;
                        }
                    }
                    ?>
                        <?php echo esc_html(implode(', ', $group_labels)); ?>
                    </div>
                <?php endif; ?>

                <div class="wt_flex wt_items-stretch wt_gap-4 wt_mt-1">
                    <?php if ($can_edit_org): ?>
                        <?php
                    $profile_url_base = WicketORM\Helpers\Helper::getMyAccountPageUrl('organization-profile', '/my-account/organization-profile/');
                        $profile_params = ['org_uuid' => $org_id];
                        if ($roster_mode === 'membership_cycle' && $entry_membership_uuid !== '') {
                            $profile_params['membership_uuid'] = $entry_membership_uuid;
                        }
                        if ($roster_mode === 'groups' && $primary_group_uuid !== '') {
                            $profile_params['group_uuid'] = $primary_group_uuid;
                        }
                        ?>
                        <a href="<?php echo esc_url(add_query_arg($profile_params, $profile_url_base)); ?>"
                            class="wt_inline-flex wt_items-center wt_text-primary-600 wt_hover_text-primary-700 underline underline-offset-4">
                            <?php echo esc_html($org_profile_label); ?>
                        </a>
                    <?php endif; ?>

                    <?php if ($has_any_roles): ?>
                        <span class="wt_px-2 wt_h-4 wt_bg-border-white" aria-hidden="true"></span>
                    <?php endif; ?>

                    <?php if ($is_membership_manager): ?>
                        <?php
                        $members_url_base = WicketORM\Helpers\Helper::getMyAccountPageUrl('organization-members', '/my-account/organization-members/');
                        $members_params = ['org_uuid' => $org_id];
                        if ($roster_mode === 'membership_cycle' && $entry_membership_uuid !== '') {
                            $members_params['membership_uuid'] = $entry_membership_uuid;
                        }
                        if ($primary_group_uuid !== '') {
                            $members_params['group_uuid'] = $primary_group_uuid;
                        }
                        ?>
                        <a href="<?php echo esc_url(add_query_arg($members_params, $members_url_base)); ?>"
                            class="wt_inline-flex wt_items-center wt_text-primary-600 wt_hover_text-primary-700 underline underline-offset-4">
                            <?php echo esc_html($manage_members_label); ?>
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>

        <?php
        // Contacts roster is org-scoped: render it once per card at the
        // organization level, never inside the per-membership loop (WWID-2385).
        $contacts_config = WicketORM\Services\ConfigService::getConfig()['contacts'] ?? [];
    if (!empty($contacts_config['enabled']) && WicketORM\Helpers\PermissionHelper::can_manage_contacts($org_id)):
        $contacts_url_base = WicketORM\Helpers\Helper::getMyAccountPageUrl('organization-contacts', '/my-account/organization-contacts/');
        $contacts_url = add_query_arg('org_uuid', $org_id, $contacts_url_base);
        ?>
        <div class="wt_flex wt_items-center wt_gap-2 wt_pt-4 wt_mt-1 wt_border-t wt_border-color">
            <a href="<?php echo esc_url($contacts_url); ?>"
                class="wt_inline-flex wt_items-center wt_text-primary-600 wt_hover_text-primary-700 underline underline-offset-4">
                <?php echo esc_html($contact_list_label); ?>
            </a>
        </div>
        <?php endif; ?>
    </div>
</div>
