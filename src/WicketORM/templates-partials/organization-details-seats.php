<?php

/**
 * Organization Summary Seats Partial Template.
 *
 * Standalone patchable rendering of the org summary card "Seats: X / Y" line.
 * organization-details.php includes it at page load; member add/remove flows
 * re-render it via MemberListRefresh::buildOrgDetailsSeatsPatch() so the seat
 * count updates without a page refresh (WWID-3420).
 */

namespace WicketORM\Templates;

// Exit if accessed directly.
if (!defined('ABSPATH')) {
    exit;
}

$seats_membership_service = new \WicketORM\Services\MembershipService();
$seats_membership_uuid = isset($_GET['membership_uuid']) ? sanitize_text_field((string) wp_unslash($_GET['membership_uuid'])) : '';
if ($seats_membership_uuid === '' && isset($_GET['org_uuid']) && $_GET['org_uuid'] !== '') {
    $seats_membership_uuid = $seats_membership_service->getMembershipForOrganization(sanitize_text_field($_GET['org_uuid']));
}
$seats_membership_data = $seats_membership_uuid !== '' ? $seats_membership_service->getOrgMembershipData($seats_membership_uuid) : null;

// Seats (if available)
$seats_active = $seats_membership_data['data']['attributes']['active_assignments_count'] ?? null;
$seats_max = $seats_membership_service->getEffectiveMaxAssignments($seats_membership_data);
$seats_label = '';
if ($seats_active !== null || $seats_max !== null) {
    $seats_max_label = $seats_max !== null ? $seats_max : esc_html__('Unlimited', 'wicket-acc');
    $seats_label = sprintf('%s %s / %s', esc_html__('Seats:', 'wicket-acc'), (string) $seats_active, (string) $seats_max_label);
}
?>
<?php if ($seats_label): ?>
    <p id="organization-details-seats" class="org-details__summary-item wt_leading-normal wt_text-content mb-1"><?php echo esc_html($seats_label); ?></p>
<?php endif; ?>
