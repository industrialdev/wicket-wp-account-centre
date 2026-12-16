<?php

namespace WicketORM\Helpers;

use starfederation\datastar\enums\ElementPatchMode;
use WicketORM\Services\CacheService;

if (!defined('ABSPATH') && !defined('WICKET_DOING_TESTS')) {
    exit;
}

/**
 * Shared helper for building Datastar element patches that refresh org member lists.
 */
class MemberListRefresh
{
    /**
     * Build a members-list replacement patch for an organization list container.
     *
     * @param string $orgUuid Organization UUID.
     * @param string $membershipUuid Organization membership UUID.
     * @param string $orgDomSuffix DOM suffix used by the list container id.
     * @param int    $page Page number to render.
     * @param string $query Search query for members list.
     * @return array<int, array{elements:string, selector:string, mode:ElementPatchMode}>
     */
    public static function buildOrgMembersListPatches(
        string $orgUuid,
        string $membershipUuid,
        string $orgDomSuffix,
        int $page = 1,
        string $query = ''
    ): array {
        if ($orgUuid === '') {
            return [];
        }

        $safe_dom_suffix = sanitize_html_class($orgDomSuffix !== '' ? $orgDomSuffix : ($orgUuid ?: 'default'));
        $members_list_target = 'members-list-container-' . $safe_dom_suffix;
        $original_get = $_GET;

        try {
            $_GET['org_uuid'] = $orgUuid;
            $_GET['page'] = (string) max(1, $page);
            $_GET['query'] = $query;

            if ($membershipUuid !== '') {
                $_GET['membership_uuid'] = $membershipUuid;
            } else {
                unset($_GET['membership_uuid']);
            }

            // Seed expected locals before including the partial.
            $membership_uuid = $membershipUuid;
            $members = null;
            $pagination = null;

            ob_start();
            include dirname(__DIR__) . '/templates-partials/members-list.php';
            $members_list_html = (string) ob_get_clean();
        } finally {
            $_GET = $original_get;
        }

        if ($members_list_html === '') {
            return [];
        }

        return [[
            'elements' => $members_list_html,
            'selector' => '#' . $members_list_target,
            'mode' => ElementPatchMode::Outer,
        ]];
    }

    /**
     * Build a Datastar patch that refreshes the org summary card seats line.
     *
     * Busts the membership-data cache entry before rendering so the read is
     * fresh even when a list patch repopulated it moments earlier; the MDP
     * membership counter itself settles a beat after a seat write, so pair
     * this with emitDelayedSeatsPatch() in add/remove flows.
     *
     * @param string $orgUuid        Organization UUID.
     * @param string $membershipUuid Organization membership UUID.
     * @return array<int, array{elements:string, selector:string, mode:ElementPatchMode}>
     */
    public static function buildOrgDetailsSeatsPatch(
        string $orgUuid,
        string $membershipUuid
    ): array {
        if ($orgUuid === '') {
            return [];
        }

        $cache = new CacheService();
        $cache->delete('orgman_membership_data_' . md5($membershipUuid));
        delete_transient('orgman_membership_data_' . md5($membershipUuid));

        $original_get = $_GET;

        try {
            $_GET['org_uuid'] = $orgUuid;

            if ($membershipUuid !== '') {
                $_GET['membership_uuid'] = $membershipUuid;
            } else {
                unset($_GET['membership_uuid']);
            }

            ob_start();
            include dirname(__DIR__) . '/templates-partials/organization-details-seats.php';
            $seats_html = trim((string) ob_get_clean());
        } finally {
            $_GET = $original_get;
        }

        if ($seats_html === '') {
            return [];
        }

        return [[
            'elements' => $seats_html,
            'selector' => '#organization-details-seats',
            'mode' => ElementPatchMode::Outer,
        ]];
    }

    /**
     * Emit the seats patch after a short delay through an open SSE stream.
     *
     * The MDP membership counter trails the seat write by a couple of
     * seconds, so an immediate patch would carry the pre-action count.
     * Signals and the member list patch first; the seats line follows.
     *
     * @param \starfederation\datastar\ServerSentEventGenerator $generator      Open SSE generator from the calling handler.
     * @param string                                                $orgUuid        Organization UUID.
     * @param string                                                $membershipUuid Organization membership UUID.
     * @return void
     */
    public static function emitDelayedSeatsPatch(
        $generator,
        string $orgUuid,
        string $membershipUuid
    ): void {
        if ($orgUuid === '') {
            return;
        }

        sleep(4);

        foreach (self::buildOrgDetailsSeatsPatch($orgUuid, $membershipUuid) as $patch) {
            $generator->patchElements((string) $patch['elements'], [
                'selector' => (string) $patch['selector'],
                'mode' => $patch['mode'] ?? ElementPatchMode::Outer,
            ]);
        }
    }
}
