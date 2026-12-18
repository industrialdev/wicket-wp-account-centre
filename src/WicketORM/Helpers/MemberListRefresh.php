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
     * membership counter itself settles a beat after a seat write, so add/remove
     * flows fetch this through process/organization-details-seats on a client
     * delay instead of re-rendering inline.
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
     * Trigger span id armed by the add/remove handlers to fetch the delayed
     * seats refresh; the fetch endpoint removes it on every response path.
     */
    public const SEATS_REFRESH_TRIGGER_ID = 'orgman-seats-refresh';

    /**
     * Build a patch that arms the delayed seats refresh fetch.
     *
     * The MDP membership counter settles a beat after a seat write, and the
     * action handler must not hold its worker asleep waiting for it, so the
     * handler arms this client-side delayed fetch to
     * process/organization-details-seats instead.
     *
     * @param string $orgUuid Organization UUID.
     * @return array<int, array{elements:string, selector:string, mode:ElementPatchMode}>
     */
    public static function buildSeatsRefreshTriggerPatch(string $orgUuid): array
    {
        if ($orgUuid === '') {
            return [];
        }

        $url = template_url() . 'process/organization-details-seats'
            . '&org_uuid=' . rawurlencode($orgUuid);

        return [[
            'elements' => sprintf(
                '<span id="%1$s" data-init__delay.4000ms="@get(\'%2$s\')"></span>',
                esc_attr(self::SEATS_REFRESH_TRIGGER_ID),
                esc_js($url)
            ),
            'selector' => '#organization-details-seats',
            'mode' => ElementPatchMode::After,
        ]];
    }
}
