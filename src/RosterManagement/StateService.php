<?php

declare(strict_types=1);

namespace WicketAcc\RosterManagement;

use WicketAcc\RosterConfigs\ConfigService as RosterConfigService;
use WicketAcc\RosterConfigs\OrgScopedConfig;
use WicketORM\Helpers\PermissionHelper;
use WicketORM\Services\ConfigService as OrmConfigService;
use WicketORM\Services\MembershipRosterReader;
use WicketORM\Services\MembershipService;
use WicketORM\Services\OrganizationService;
use WP_Error;

// No direct access
defined('ABSPATH') || exit;

/**
 * Member list state for the Roster Management block (WWID-3033, plan M5).
 *
 * Reads the org roster through the org-scoped path (forOrg with the block's
 * published config id) and the WicketORM MembershipRosterReader backed by an
 * instance-only config service. Actor proof runs first: the viewer must be
 * able to edit members of the org through WicketORM PermissionHelper. The
 * membership UUID is resolved server-side from the authorized org and the
 * membership is verified to belong to that org (no cross-org reads).
 *
 * @see atlas://plans/feature-roster-manager-block.md
 */
final class StateService
{
    private const MAX_PER_PAGE = 100;

    /**
     * @param MembershipRosterReader|null $reader             Injected reader (tests).
     * @param callable|null               $canManage          Actor proof (tests); defaults to PermissionHelper::can_edit_members.
     * @param callable|null               $resolveMembership  org UUID => membership UUID (tests).
     * @param callable|null               $membershipData     membership UUID => MDP membership payload (tests).
     */
    public function __construct(
        private ?MembershipRosterReader $reader = null,
        private $canManage = null,
        private $resolveMembership = null,
        private $membershipData = null,
    ) {}

    /**
     * @param array{viewer_uuid: string, config_id: int, org_uuid: string, page: int, per_page: int, search: string} $input
     * @return array<string, mixed>|WP_Error
     */
    public function state(array $input): array|WP_Error
    {
        $orgUuid = strtolower(trim($input['org_uuid']));

        if (!wp_is_uuid($orgUuid)) {
            return new WP_Error('roster_invalid_uuid', __('A valid organization is required.', 'wicket-acc'), ['status' => 400]);
        }

        // Actor proof: the viewer manages this org (WicketORM PermissionHelper).
        $allowed = $this->canManage !== null
            ? (bool) ($this->canManage)($orgUuid)
            : PermissionHelper::can_edit_members($orgUuid);

        if (!$allowed) {
            return new WP_Error('roster_forbidden', __('You do not manage this organization roster.', 'wicket-acc'), ['status' => 403]);
        }

        $configId = (int) $input['config_id'];
        $configs = new RosterConfigService();
        $scoped = $configs->forOrg($orgUuid, $configId);

        if ($scoped instanceof WP_Error) {
            $data = $scoped->get_error_data();
            $data = is_array($data) ? $data : [];
            $data['status'] = $scoped->get_error_code() === 'roster_config_unusable' ? 409 : 500;

            return new WP_Error($scoped->get_error_code(), $scoped->get_error_message(), $data);
        }

        if (!$scoped instanceof OrgScopedConfig) {
            return new WP_Error('roster_config_unusable', __('The selected roster configuration is not usable.', 'wicket-acc'), ['status' => 409]);
        }

        // Groups rosters are not part of the block scope yet.
        if ($scoped->rosterType() === RosterConfigService::TYPE_GROUPS) {
            return new WP_Error('roster_groups_not_supported', __('Groups rosters are not supported by this block yet.', 'wicket-acc'), ['status' => 409]);
        }

        // Membership UUID is resolved server-side from the authorized org.
        $membershipUuid = $this->membershipForOrg($orgUuid);

        if ($membershipUuid === '' || !wp_is_uuid($membershipUuid)) {
            return new WP_Error('roster_membership_unavailable', __('This organization has no roster membership.', 'wicket-acc'), ['status' => 404]);
        }

        $membershipData = $this->membershipData($membershipUuid);
        $membershipOrg = strtolower((string) ($membershipData['data']['relationships']['organization']['data']['id'] ?? ''));

        if ($membershipOrg !== $orgUuid) {
            return new WP_Error('roster_forbidden', __('That membership does not belong to this organization.', 'wicket-acc'), ['status' => 403]);
        }

        $page = max(1, (int) $input['page']);
        $perPage = (int) $input['per_page'];
        $perPage = $perPage > 0 ? min($perPage, self::MAX_PER_PAGE) : 10;
        $search = trim((string) $input['search']);

        if (mb_strlen($search) < 2) {
            $search = '';
        }

        $reader = $this->reader ?? new MembershipRosterReader(new OrmConfigService($scoped->config()));
        $result = $this->readMembers($reader, $membershipUuid, $orgUuid, $page, $perPage, $search);

        if ($result instanceof WP_Error) {
            return $result;
        }

        // Clamp an out-of-range page to the last page (bounded re-read).
        $pagination = $result['pagination'] ?? [];
        $totalPages = max(1, (int) ($pagination['totalPages'] ?? 1));

        if ($page > $totalPages) {
            $page = $totalPages;
            $result = $this->readMembers($reader, $membershipUuid, $orgUuid, $page, $perPage, $search);

            if ($result instanceof WP_Error) {
                return $result;
            }
        }

        $members = [];

        foreach (($result['members'] ?? []) as $member) {
            if (!is_array($member)) {
                continue;
            }

            $members[] = $this->mapMember($member, $membershipData);
        }

        $pagination = $result['pagination'] ?? [];
        $total = (int) ($pagination['totalItems'] ?? count($members));
        $totalPages = max(1, (int) ($pagination['totalPages'] ?? 1));

        $membershipService = new MembershipService();
        $max = $membershipService->getEffectiveMaxAssignments($membershipData);

        $assignedCount = $membershipData['data']['attributes']['active_assignments_count'] ?? null;
        $assigned = is_numeric($assignedCount) ? (int) $assignedCount : ($search === '' ? $total : null);

        $rosterEmpty = $assigned !== null ? $assigned === 0 : ($search === '' && $total === 0);

        $settings = $scoped->rosterConfig()['settings'] ?? [];
        $settings = is_array($settings) ? $settings : [];

        return [
            'config_id' => $configId,
            'org_uuid' => $orgUuid,
            'membership_uuid' => $membershipUuid,
            'members' => $members,
            'query' => $search,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $totalPages,
            ],
            'seat_counts' => [
                'assigned' => $assigned,
                'max' => $max,
            ],
            'states' => [
                'empty' => $rosterEmpty,
                'no_results' => $search !== '' && $total === 0,
                'max_assignment' => $max !== null && $assigned !== null && $assigned >= $max,
            ],
            'labels' => [
                'roles' => trim((string) ($settings['label_roles'] ?? '')) !== ''
                    ? (string) $settings['label_roles']
                    : __('Security Roles', 'wicket-acc'),
                'relationship_type' => trim((string) ($settings['label_relationship_type'] ?? '')) !== ''
                    ? (string) $settings['label_relationship_type']
                    : __('Relationship Type', 'wicket-acc'),
                'group_roles' => trim((string) ($settings['label_group_roles'] ?? '')) !== ''
                    ? (string) $settings['label_group_roles']
                    : __('Group Roles', 'wicket-acc'),
            ],
            'can_edit' => true,
        ];
    }

    /**
     * Read one page from the reader. A null MDP response is an error, never
     * an empty roster.
     *
     * @return array<string, mixed>|WP_Error
     */
    private function readMembers(
        MembershipRosterReader $reader,
        string $membershipUuid,
        string $orgUuid,
        int $page,
        int $perPage,
        string $search,
    ): array|WP_Error {
        try {
            $result = $reader->getMembers($membershipUuid, $orgUuid, [
                'page' => $page,
                'size' => $perPage,
                'query' => $search,
            ]);

            $total = (int) ($result['pagination']['totalItems'] ?? 0);

            if ($total === 0 && ($result['members'] ?? []) === []) {
                // Distinguish an empty result from an MDP failure, with or
                // without a search term.
                if ($reader->getMembershipMembers($membershipUuid, ['page' => 1, 'size' => 1]) === null) {
                    return new WP_Error('roster_state_failed', __('The roster could not be read right now.', 'wicket-acc'), ['status' => 502]);
                }
            }

            return $result;
        } catch (\Throwable) {
            return new WP_Error('roster_state_failed', __('The roster could not be read right now.', 'wicket-acc'), ['status' => 502]);
        }
    }

    private function membershipForOrg(string $orgUuid): string
    {
        if ($this->resolveMembership !== null) {
            return strtolower(trim((string) ($this->resolveMembership)($orgUuid)));
        }

        try {
            return strtolower(trim((string) ((new OrganizationService())->getMembershipUuid($orgUuid) ?? '')));
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function membershipData(string $membershipUuid): ?array
    {
        if ($this->membershipData !== null) {
            $data = ($this->membershipData)($membershipUuid);

            return is_array($data) ? $data : null;
        }

        return (new MembershipService())->getOrgMembershipData($membershipUuid);
    }

    /**
     * @param array<string, mixed>      $member
     * @param array<string, mixed>|null $membershipData
     * @return array<string, mixed>
     */
    private function mapMember(array $member, ?array $membershipData): array
    {
        $roles = !empty($member['current_roles']) && is_array($member['current_roles'])
            ? $member['current_roles']
            : (is_array($member['roles'] ?? null) ? $member['roles'] : []);

        $relationshipTypes = [];

        if (is_string($member['relationship_names'] ?? null) && $member['relationship_names'] !== '') {
            $relationshipTypes = array_map('trim', explode(',', $member['relationship_names']));
        } elseif (is_array($member['relationship_names_list'] ?? null)) {
            $relationshipTypes = $member['relationship_names_list'];
        }

        $tier = '';
        $endDate = '';

        if (is_array($membershipData)) {
            $service = new MembershipService();
            $tier = (string) $service->getMembershipTierName($membershipData);
            $endDate = (string) ($membershipData['data']['attributes']['ends_at'] ?? '');
        }

        return [
            'person_uuid' => (string) ($member['person_uuid'] ?? ''),
            'full_name' => (string) ($member['full_name'] ?? ''),
            'first_name' => (string) ($member['first_name'] ?? ''),
            'last_name' => (string) ($member['last_name'] ?? ''),
            'email' => (string) ($member['email'] ?? ''),
            'title' => (string) ($member['title'] ?? ''),
            'phone' => (string) ($member['phone'] ?? ''),
            'employer' => (string) ($member['employer'] ?? ''),
            'start_date' => (string) ($member['start_date'] ?? ''),
            'end_date' => (string) ($member['end_date'] ?? ''),
            'tier' => $tier,
            'membership_end_date' => $endDate,
            'roles' => array_values(array_map('strval', $roles)),
            'relationship_types' => array_values(array_filter(array_map('strval', $relationshipTypes), static fn (string $v): bool => $v !== '')),
            'relationship_slugs' => is_array($member['relationship_slugs'] ?? null)
                ? array_values(array_map('strval', $member['relationship_slugs']))
                : [],
            'is_owner' => (bool) ($member['is_owner'] ?? false),
            'person_membership_id' => $member['person_membership_id'] ?? null,
        ];
    }
}
