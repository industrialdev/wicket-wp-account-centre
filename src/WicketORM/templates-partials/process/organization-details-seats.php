<?php

declare(strict_types=1);

use starfederation\datastar\ServerSentEventGenerator;
use starfederation\datastar\enums\ElementPatchMode;
use WicketORM\Helpers\MemberListRefresh;
use WicketORM\Helpers\PermissionHelper;
use WicketORM\Services\MembershipService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Delayed seats refresh endpoint for the org summary card (WWID-3420).
 *
 * Served through the hypermedia template router
 * (?action=hypermedia&template=process/organization-details-seats).
 * The add/remove handlers arm a data-init__delay fetch to this URL instead
 * of sleeping inside their own SSE stream, so the action request closes
 * immediately and the seats line re-renders fresh once the MDP membership
 * counter has settled. The response removes the trigger span on every path
 * so a fired fetch never lingers.
 *
 * Query params:
 *   org_uuid (string) Organization UUID whose membership seats to re-render.
 */

$request_method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ('GET' !== strtoupper((string) $request_method)) {
    return;
}

$is_uuid = static function (string $value): bool {
    return (bool) preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $value);
};

$org_uuid = isset($_GET['org_uuid']) ? sanitize_text_field((string) wp_unslash($_GET['org_uuid'])) : '';

// Same gate the member-edit-data endpoint applies: org membership or member
// editing grants org summary visibility.
$authorized = $is_uuid($org_uuid)
    && is_user_logged_in()
    && (PermissionHelper::has_active_membership($org_uuid) || PermissionHelper::can_edit_members($org_uuid));

// Same stale-UUID protection as member-edit-data: resolve the membership from
// the org server-side so a tampered query string cannot read another org.
$membership_uuid = '';
if ($authorized) {
    $membership_service = new MembershipService();
    $membership_uuid = (string) $membership_service->getMembershipForOrganization($org_uuid);
    if ($membership_uuid === '') {
        $authorized = false;
    }
}

if (!$authorized) {
    \Wicket()->log()->warning('organization-details-seats: rejected', [
        'source'   => 'wicket-orgman',
        'reason'   => $is_uuid($org_uuid) ? 'not_authorized' : 'invalid_params',
        'org_uuid' => $org_uuid,
    ]);
}

status_header(200);
$generator = new ServerSentEventGenerator();
$generator->sendHeaders();

// Datastar discards responses on non-200 statuses, so every path answers 200;
// an unauthorized or membership-less org gets only the trigger cleanup.
if ($authorized) {
    foreach (MemberListRefresh::buildOrgDetailsSeatsPatch($org_uuid, $membership_uuid) as $patch) {
        $generator->patchElements((string) $patch['elements'], [
            'selector' => (string) $patch['selector'],
            'mode' => $patch['mode'] ?? ElementPatchMode::Outer,
        ]);
    }
}

$generator->patchElements('', [
    'selector' => '#' . MemberListRefresh::SEATS_REFRESH_TRIGGER_ID,
    'mode' => ElementPatchMode::Remove,
]);

return;
