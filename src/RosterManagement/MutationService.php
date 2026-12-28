<?php

declare(strict_types=1);

namespace WicketAcc\RosterManagement;

use WicketAcc\RosterConfigs\ConfigService as RosterConfigService;
use WicketAcc\RosterConfigs\OrgScopedConfig;
use WicketORM\Helpers\PermissionHelper;
use WicketORM\Services\CacheService;
use WicketORM\Services\ConfigService as OrmConfigService;
use WicketORM\Services\MembershipRosterReader;
use WicketORM\Services\MembershipRosterWriter;
use WicketORM\Services\MembershipService;
use WicketORM\Services\OrganizationService;
use WP_Error;

// No direct access
defined('ABSPATH') || exit;

/**
 * Front-end roster mutations for the Roster Management block (WWID-3033,
 * plan M6 T1/T2).
 *
 * Search feeds the Add Member flow. Add, Edit, and Remove prove the actor
 * manages the org through WicketORM PermissionHelper, validate every
 * selection against the signed config's allow-list and the actor's own role
 * rank, honor the config toggles server-side, and run through the org-scoped
 * strategy pair. Every mutation re-reads the org's own roster and rejects
 * UUIDs outside it. A bounded single-member re-read returns the updated card.
 *
 * @see atlas://plans/feature-roster-manager-block.md
 */
final class MutationService
{
    /**
     * Role rank ladder: owner > manager > editor > member. Unknown roles sit
     * at the bottom so an actor can never assign above their own rank.
     */
    private const ROLE_RANK = [
        'member' => 1,
        'org_editor' => 2,
        'membership_manager' => 3,
        'membership_owner' => 4,
    ];

    /**
     * @param MembershipRosterReader|null $reader            Injected reader (tests).
     * @param callable|null               $canManage         (org UUID, capability) => bool; defaults to PermissionHelper.
     * @param callable|null               $resolveMembership org UUID => membership UUID.
     * @param callable|null               $membershipData    membership UUID => payload.
     * @param callable|null               $search            term => raw results.
     * @param callable|null               $strategyFactory   OrgScopedConfig => strategy (tests).
     * @param MembershipRosterWriter|null $writer            Injected writer for edits (tests).
     */
    public function __construct(
        private ?MembershipRosterReader $reader = null,
        private $canManage = null,
        private $resolveMembership = null,
        private $membershipData = null,
        private $search = null,
        private $strategyFactory = null,
        private ?MembershipRosterWriter $writer = null,
        private $actorRoles = null,
        private $ownerLookup = null,
    ) {}

    /**
     * Find-a-member search for the Add Member modal.
     *
     * @param array{viewer_uuid: string, config_id: int, org_uuid: string, q: string} $input
     * @return array<string, mixed>|WP_Error
     */
    public function search(array $input): array|WP_Error
    {
        $context = $this->prepare($input, 'can_add_members');

        if ($context instanceof WP_Error) {
            return $context;
        }

        [$scoped] = $context;
        $settings = is_array($scoped->rosterConfig()['settings'] ?? null) ? $scoped->rosterConfig()['settings'] : [];

        if (array_key_exists('allow_add_member', $settings) && empty($settings['allow_add_member'])) {
            return new WP_Error('roster_toggle_disabled', __('Adding members is disabled for this roster.', 'wicket-acc'), ['status' => 403]);
        }

        $term = trim((string) $input['q']);

        if (mb_strlen($term) < 2) {
            return new WP_Error('roster_search_term_short', __('The search term needs at least 2 characters.', 'wicket-acc'), ['status' => 400]);
        }

        $search = $this->search ?? static function (string $q): array {
            if (!function_exists('wicket_search_person')) {
                return [];
            }

            $results = wicket_search_person($q);

            // wicket_search_person returns false when the API client fails.
            if ($results === false) {
                throw new \RuntimeException('search unavailable');
            }

            return is_array($results) ? $results : [];
        };

        try {
            $raw = $search($term);
        } catch (\Throwable) {
            return new WP_Error('roster_search_failed', __('Search is unavailable right now.', 'wicket-acc'), ['status' => 502]);
        }

        $results = [];

        foreach ((is_array($raw) ? $raw : []) as $item) {
            if (!is_array($item)) {
                continue;
            }

            $uuid = (string) ($item['id'] ?? $item['person_uuid'] ?? '');

            if ($uuid === '' || !wp_is_uuid($uuid)) {
                continue;
            }

            $results[] = [
                'person_uuid' => strtolower($uuid),
                'full_name' => (string) ($item['full_name'] ?? ''),
                'email' => (string) ($item['primary_email_address'] ?? $item['email'] ?? ''),
            ];

            if (count($results) >= 20) {
                break;
            }
        }

        return ['results' => $results, 'query' => $term];
    }

    /**
     * Add a member to the org roster through the org-scoped strategy.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function addMember(array $input): array|WP_Error
    {
        $context = $this->prepare($input, 'can_add_members');

        if ($context instanceof WP_Error) {
            return $context;
        }

        [$scoped, $membershipUuid, $membershipData] = $context;
        $settings = is_array($scoped->rosterConfig()['settings'] ?? null) ? $scoped->rosterConfig()['settings'] : [];

        if (empty($settings['allow_add_member']) && array_key_exists('allow_add_member', $settings)) {
            return new WP_Error('roster_toggle_disabled', __('Adding members is disabled for this roster.', 'wicket-acc'), ['status' => 403]);
        }

        $first = sanitize_text_field((string) ($input['first_name'] ?? ''));
        $last = sanitize_text_field((string) ($input['last_name'] ?? ''));
        $email = sanitize_email((string) ($input['email'] ?? ''));
        $personUuid = strtolower(trim((string) ($input['person_uuid'] ?? '')));

        if ($email === '' || !is_email($email)) {
            return new WP_Error('roster_member_email_invalid', __('Enter a valid email address.', 'wicket-acc'), ['status' => 400]);
        }

        if ($first === '' || $last === '') {
            return new WP_Error('roster_member_name_required', __('First name and last name are required.', 'wicket-acc'), ['status' => 400]);
        }

        $roles = $this->validateRoles($input['roles'] ?? [], $settings, $scoped->config(), $scoped->uuid());

        if ($roles instanceof WP_Error) {
            return $roles;
        }

        if ($roles !== [] && array_key_exists('assign_roles', $settings) && empty($settings['assign_roles'])) {
            return new WP_Error('roster_toggle_disabled', __('Assigning security roles is disabled for this roster.', 'wicket-acc'), ['status' => 403]);
        }

        $relationshipType = $this->matchRelationshipType((string) ($input['relationship_type'] ?? ''), $settings);

        if ($relationshipType instanceof WP_Error) {
            return $relationshipType;
        }

        if ($relationshipType !== '') {

            if (array_key_exists('add_relationships', $settings) && empty($settings['add_relationships'])) {
                return new WP_Error('roster_toggle_disabled', __('Adding relationships is disabled for this roster.', 'wicket-acc'), ['status' => 403]);
            }
        }

        $startDate = $this->validateDate((string) ($input['start_date'] ?? ''), 'roster_member_start_date_invalid');
        $endDate = $this->validateDate((string) ($input['end_date'] ?? ''), 'roster_member_end_date_invalid');

        if ($startDate instanceof WP_Error) {
            return $startDate;
        }

        if ($endDate instanceof WP_Error) {
            return $endDate;
        }

        // Story: an empty start date means today; an empty end date means none.
        if ($startDate === '') {
            $startDate = gmdate('Y-m-d');
        }

        if ($endDate !== '' && $endDate <= $startDate) {
            return new WP_Error('roster_member_date_order', __('The end date must be after the start date.', 'wicket-acc'), ['status' => 400]);
        }

        $strategy = $this->strategyFor($scoped);

        try {
            $result = $strategy->addMember($scoped->uuid(), [
                'first_name' => $first,
                'last_name' => $last,
                'email' => $email,
                'person_uuid' => $personUuid !== '' && wp_is_uuid($personUuid) ? $personUuid : '',
                'start_date' => $startDate,
                'end_date' => $endDate,
            ], [
                'membership_uuid' => $membershipUuid,
                'roles' => $roles,
                'relationship_type' => $relationshipType,
                'start_date' => $startDate,
                'end_date' => $endDate,
            ]);
        } catch (\Throwable) {
            return new WP_Error('roster_mutation_failed', __('The member could not be added right now.', 'wicket-acc'), ['status' => 502]);
        }

        if ($result instanceof WP_Error) {
            return $this->wrapError($result);
        }

        $personUuid = $this->extractPersonUuid($result, $personUuid);
        $this->invalidateCache($membershipUuid, $scoped->uuid(), $personUuid);
        $matched = $this->notifyMemberAction($scoped, $personUuid, 'member_added', $membershipUuid);

        return $this->boundedReread($scoped, $membershipUuid, $personUuid, [
            'added' => true,
            'notifications' => $matched,
        ]);
    }

    /**
     * Edit a member's roles and relationship type.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function editMember(array $input): array|WP_Error
    {
        $context = $this->prepare($input, 'can_edit_members');

        if ($context instanceof WP_Error) {
            return $context;
        }

        [$scoped, $membershipUuid, $membershipData] = $context;
        $settings = is_array($scoped->rosterConfig()['settings'] ?? null) ? $scoped->rosterConfig()['settings'] : [];
        $personUuid = strtolower(trim((string) ($input['person_uuid'] ?? '')));

        if ($personUuid === '' || !wp_is_uuid($personUuid)) {
            return new WP_Error('roster_member_invalid', __('A valid member is required.', 'wicket-acc'), ['status' => 400]);
        }

        // Privileged client: re-read the org's own roster and reject outside UUIDs.
        $member = $this->findRosterMember($scoped, $membershipUuid, $personUuid);

        if ($member instanceof WP_Error) {
            return $member;
        }

        $targetRankError = $this->targetRankError($member, $scoped->config(), $scoped->uuid());

        if ($targetRankError instanceof WP_Error) {
            return $targetRankError;
        }

        $hasRoles = array_key_exists('roles', $input) && is_array($input['roles']);
        $hasRelationship = array_key_exists('relationship_type', $input) && is_string($input['relationship_type']);

        if (!$hasRoles && !$hasRelationship) {
            return new WP_Error('roster_edit_empty', __('Nothing to update.', 'wicket-acc'), ['status' => 400]);
        }

        $roles = [];

        if ($hasRoles) {
            if (array_key_exists('assign_roles', $settings) && empty($settings['assign_roles'])) {
                return new WP_Error('roster_toggle_disabled', __('Assigning security roles is disabled for this roster.', 'wicket-acc'), ['status' => 403]);
            }

            $roles = $this->validateRoles($input['roles'], $settings, $scoped->config(), $scoped->uuid());

            if ($roles instanceof WP_Error) {
                return $roles;
            }
        }

        $relationshipType = '';
        $currentSlugs = is_array($member['relationship_slugs'] ?? null)
            ? array_values(array_filter(array_map('strval', $member['relationship_slugs'])))
            : [];

        if ($hasRelationship) {
            if (array_key_exists('add_relationships', $settings) && empty($settings['add_relationships'])) {
                return new WP_Error('roster_toggle_disabled', __('Editing relationships is disabled for this roster.', 'wicket-acc'), ['status' => 403]);
            }

            $matchedType = $this->matchRelationshipType((string) $input['relationship_type'], $settings);

            if ($matchedType instanceof WP_Error) {
                return $matchedType;
            }

            $relationshipType = $matchedType;

            // A selection equal to an active type is a no-op: a role-only save
            // that echoes the preselected type must not touch relationships.
            if ($relationshipType !== '' && in_array($relationshipType, $currentSlugs, true)) {
                $relationshipType = '';
            }

            if ($relationshipType !== '') {
                $protected = $this->stringList($settings['protected_relationship_types'] ?? []);
                $protected = array_map([$this, 'normalizeRole'], $protected);
                $normalizedCurrent = array_map([$this, 'normalizeRole'], $currentSlugs);

                if (
                    in_array($this->normalizeRole($relationshipType), $protected, true)
                    || array_intersect($normalizedCurrent, $protected) !== []
                ) {
                    return new WP_Error('roster_relationship_protected', __('A protected relationship type cannot be changed from the front end.', 'wicket-acc'), ['status' => 403]);
                }
            }
        }

        if ($hasRoles === false && $hasRelationship && $relationshipType === '') {
            return new WP_Error('roster_edit_empty', __('Nothing to update.', 'wicket-acc'), ['status' => 400]);
        }

        $scopedConfig = $scoped->config();
        $writer = $this->writer ?? new MembershipRosterWriter(
            new OrmConfigService($scopedConfig),
            $this->reader ?? new MembershipRosterReader(new OrmConfigService($scopedConfig)),
            $scopedConfig,
        );

        // Only diff roles the config allows and the actor may assign; roles
        // outside that set stay untouched in MDP.
        $manageableRoles = $this->actorAssignableRoles($settings, $scopedConfig, $scoped->uuid());

        try {
            if ($hasRoles) {
                $result = $writer->updateMemberRoles($personUuid, $scoped->uuid(), $membershipUuid, $roles, $manageableRoles);

                if ($result instanceof WP_Error) {
                    return $this->wrapError($result);
                }
            }

            if ($hasRelationship && $relationshipType !== '') {
                // Parallel relationship model (main #82): swap the manageable
                // non-default, non-protected types for the selected one, never
                // touching the default or protected connections.
                $allowed = $this->allowedRelationshipTypes($settings);
                $default = trim((string) ($settings['relationship_type'] ?? ''));
                $protected = $this->stringList($settings['protected_relationship_types'] ?? []);
                $removable = array_values(array_diff($allowed, [$default], $protected));
                $normalizedRemovable = array_map([$this, 'normalizeRole'], $removable);
                // Only slugs the writer can manage may ride into the desired
                // list: updateMemberRelationships rejects unknown types, so
                // pre-existing tenant relationships outside the allow-list
                // stay untouched and are not passed.
                $normalizedAllowed = array_map([$this, 'normalizeRole'], $allowed);
                $kept = array_values(array_filter(
                    $currentSlugs,
                    static function (string $slug) use ($normalizedRemovable, $normalizedAllowed): bool {
                        $normalized = strtolower(str_replace([' ', '-'], '_', $slug));

                        return in_array($normalized, $normalizedAllowed, true)
                            && !in_array($normalized, $normalizedRemovable, true);
                    }
                ));
                $desired = array_values(array_unique(array_merge($kept, [$relationshipType])));

                $result = $writer->updateMemberRelationships($personUuid, $scoped->uuid(), $currentSlugs, $desired);

                if ($result instanceof WP_Error) {
                    return $this->wrapError($result);
                }

                if (is_array($result) && !empty($result['errors'])) {
                    return new WP_Error('roster_mutation_failed', __('The member could not be updated right now.', 'wicket-acc'), ['status' => 502]);
                }
            }
        } catch (\Throwable) {
            return new WP_Error('roster_mutation_failed', __('The member could not be updated right now.', 'wicket-acc'), ['status' => 502]);
        } finally {
            // Invalidate after every attempted write so a partial failure never
            // leaves a stale roster cache.
            $this->invalidateCache($membershipUuid, $scoped->uuid(), $personUuid);
        }

        return $this->boundedReread($scoped, $membershipUuid, $personUuid, ['updated' => true]);
    }

    /**
     * Remove a member from the org roster through the org-scoped strategy.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function removeMember(array $input): array|WP_Error
    {
        $context = $this->prepare($input, 'can_remove_members');

        if ($context instanceof WP_Error) {
            return $context;
        }

        [$scoped, $membershipUuid, $membershipData] = $context;
        $settings = is_array($scoped->rosterConfig()['settings'] ?? null) ? $scoped->rosterConfig()['settings'] : [];
        $personUuid = strtolower(trim((string) ($input['person_uuid'] ?? '')));

        if ($personUuid === '' || !wp_is_uuid($personUuid)) {
            return new WP_Error('roster_member_invalid', __('A valid member is required.', 'wicket-acc'), ['status' => 400]);
        }

        if (array_key_exists('allow_remove', $settings) && empty($settings['allow_remove'])) {
            return new WP_Error('roster_toggle_disabled', __('Removing members is disabled for this roster.', 'wicket-acc'), ['status' => 403]);
        }

        $member = $this->findRosterMember($scoped, $membershipUuid, $personUuid);

        if ($member instanceof WP_Error) {
            return $member;
        }

        $targetRankError = $this->targetRankError($member, $scoped->config(), $scoped->uuid());

        if ($targetRankError instanceof WP_Error) {
            return $targetRankError;
        }

        // Owner removal keeps going through the WicketORM guard. The shared
        // guard returns null when the owner lookup fails, so the front-end
        // path re-checks here and fails closed.
        try {
            $owner = $this->ownerLookup !== null
                ? ($this->ownerLookup)($scoped->uuid())
                : (new OrganizationService())->getOrganizationOwner($scoped->uuid());
        } catch (\Throwable) {
            return new WP_Error('roster_mutation_failed', __('The member could not be removed right now.', 'wicket-acc'), ['status' => 502]);
        }

        if (is_wp_error($owner)) {
            // An org with no owner has nobody to protect; any other lookup
            // failure fails closed.
            if ($owner->get_error_code() !== 'no_owner') {
                return new WP_Error('roster_mutation_failed', __('The member could not be removed right now.', 'wicket-acc'), ['status' => 502]);
            }
        } else {
            $ownerUuid = strtolower(trim((string) PermissionHelper::extractOwnerUuid($owner)));

            if ($ownerUuid !== '' && $ownerUuid === strtolower($personUuid)) {
                $roles = array_map([$this, 'normalizeRole'], $this->actorRolesFor($scoped->uuid()));

                if (in_array('membership_owner', array_map([$this, 'normalizeRole'], $this->stringList($member['current_roles'] ?? $member['roles'] ?? [])), true)) {
                    return new WP_Error('owner_removal_forbidden', __('The organization owner (Primary Member) cannot be removed.', 'wicket-acc'), ['status' => 403]);
                }
            }
        }

        $strategy = $this->strategyFor($scoped);

        try {
            $result = $strategy->removeMember($scoped->uuid(), $personUuid, [
                'membership_uuid' => $membershipUuid,
                'person_membership_id' => $member['person_membership_id'] ?? null,
                'protected_relationship_types' => $this->stringList($settings['protected_relationship_types'] ?? []),
            ]);
        } catch (\Throwable) {
            return new WP_Error('roster_mutation_failed', __('The member could not be removed right now.', 'wicket-acc'), ['status' => 502]);
        } finally {
            $this->invalidateCache($membershipUuid, $scoped->uuid(), $personUuid);
        }

        if ($result instanceof WP_Error) {
            return $this->wrapError($result);
        }

        $matched = $this->notifyMemberAction($scoped, $personUuid, 'member_removed', $membershipUuid);

        return [
            'removed' => true,
            'person_uuid' => $personUuid,
            'membership_uuid' => $membershipUuid,
            'notifications' => $matched,
        ];
    }

    /**
     * Shared preparation: org UUID check, actor proof, scoped config,
     * server-side membership resolution, and membership ownership.
     *
     * @param array<string, mixed> $input
     * @return array{0: OrgScopedConfig, 1: string, 2: array<string, mixed>|null}|WP_Error
     */
    private function prepare(array $input, string $permission): array|WP_Error
    {
        $orgUuid = strtolower(trim((string) ($input['org_uuid'] ?? '')));

        if (!wp_is_uuid($orgUuid)) {
            return new WP_Error('roster_invalid_uuid', __('A valid organization is required.', 'wicket-acc'), ['status' => 400]);
        }

        $allowed = $this->canManage !== null
            ? (bool) ($this->canManage)($orgUuid, $permission)
            : (bool) PermissionHelper::{$permission}($orgUuid);

        if (!$allowed) {
            return new WP_Error('roster_forbidden', __('You do not manage this organization roster.', 'wicket-acc'), ['status' => 403]);
        }

        $scoped = (new RosterConfigService())->forOrg($orgUuid, (int) ($input['config_id'] ?? 0));

        if ($scoped instanceof WP_Error) {
            $data = $scoped->get_error_data();
            $data = is_array($data) ? $data : [];
            $data['status'] = $scoped->get_error_code() === 'roster_config_unusable' ? 409 : 500;

            return new WP_Error($scoped->get_error_code(), $scoped->get_error_message(), $data);
        }

        if (!$scoped instanceof OrgScopedConfig) {
            return new WP_Error('roster_config_unusable', __('The selected roster configuration is not usable.', 'wicket-acc'), ['status' => 409]);
        }

        if ($scoped->rosterType() === RosterConfigService::TYPE_GROUPS) {
            return new WP_Error('roster_groups_not_supported', __('Groups rosters are not supported by this block yet.', 'wicket-acc'), ['status' => 409]);
        }

        $membershipUuid = $this->membershipForOrg($orgUuid);

        if ($membershipUuid === '' || !wp_is_uuid($membershipUuid)) {
            return new WP_Error('roster_membership_unavailable', __('This organization has no roster membership.', 'wicket-acc'), ['status' => 404]);
        }

        $membershipData = $this->membershipData($membershipUuid);
        $membershipOrg = strtolower((string) ($membershipData['data']['relationships']['organization']['data']['id'] ?? ''));

        if ($membershipOrg !== $orgUuid) {
            return new WP_Error('roster_forbidden', __('That membership does not belong to this organization.', 'wicket-acc'), ['status' => 403]);
        }

        return [$scoped, $membershipUuid, $membershipData];
    }

    /**
     * Normalize a role slug for comparison: lowercase, spaces and hyphens to
     * underscores (MDP role names like "Membership Manager").
     */
    private function normalizeRole(string $role): string
    {
        return strtolower(str_replace([' ', '-'], '_', trim($role)));
    }

    /**
     * Validate a role selection against the config allow-list and the actor's
     * own role rank. Unmapped roles are allowed only when the actor holds the
     * exact role (fail closed).
     *
     * @param mixed                $raw
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $scopedConfig
     * @return string[]|WP_Error
     */
    private function validateRoles(mixed $raw, array $settings, array $scopedConfig, string $orgUuid): array|WP_Error
    {
        $roles = $this->stringList($raw);
        $allowed = $this->allowedRoles($settings);

        foreach ($roles as $role) {
            if (!in_array($this->normalizeRole($role), array_map([$this, 'normalizeRole'], $allowed), true)) {
                return new WP_Error('roster_role_not_allowed', __('A chosen security role is not allowed for this roster.', 'wicket-acc'), ['status' => 400]);
            }
        }

        $actorRank = $this->actorRank($orgUuid, $scopedConfig);
        $actorRoles = array_map([$this, 'normalizeRole'], $this->actorRolesFor($orgUuid));

        foreach ($roles as $role) {
            $normalized = $this->normalizeRole($role);
            $rank = $this->roleRank($role, $scopedConfig);

            if ($rank === null) {
                // Unmapped role: only an actor who holds it may assign it.
                if (!in_array($normalized, $actorRoles, true)) {
                    return new WP_Error('roster_role_above_rank', __('You cannot assign a role above your own role rank.', 'wicket-acc'), ['status' => 403]);
                }

                continue;
            }

            if ($rank > $actorRank) {
                return new WP_Error('roster_role_above_rank', __('You cannot assign a role above your own role rank.', 'wicket-acc'), ['status' => 403]);
            }
        }

        // Return normalized slugs so the writer compares apples with apples
        // (a configured display name like "Membership Manager" becomes its
        // MDP slug before the diff).
        return array_values(array_unique(array_filter(array_map([$this, 'normalizeRole'], $roles))));
    }

    /**
     * @param array<string, mixed> $settings
     * @return string[]
     */
    private function allowedRoles(array $settings): array
    {
        return array_values(array_unique(array_merge(
            $this->stringList($settings['base_member_role'] ?? ''),
            $this->stringList($settings['security_roles'] ?? []),
            $this->stringList($settings['base_security_roles'] ?? ''),
            $this->stringList($settings['additional_security_roles'] ?? ''),
        )));
    }

    /**
     * Roles the actor may assign (config allow-list filtered by actor rank).
     * Used as the manageable set for role diffs so other roles stay untouched.
     *
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $scopedConfig
     * @return string[]
     */
    private function actorAssignableRoles(array $settings, array $scopedConfig, string $orgUuid): array
    {
        $actorRank = $this->actorRank($orgUuid, $scopedConfig);
        $actorRoles = array_map([$this, 'normalizeRole'], $this->actorRolesFor($orgUuid));
        $out = [];

        foreach ($this->allowedRoles($settings) as $role) {
            $rank = $this->roleRank($role, $scopedConfig);

            if ($rank === null) {
                if (in_array($this->normalizeRole($role), $actorRoles, true)) {
                    $out[] = $role;
                }

                continue;
            }

            if ($rank <= $actorRank) {
                $out[] = $role;
            }
        }

        return $out;
    }

    /**
     * Reject editing or removing a member whose current rank is above the
     * actor's rank (or holds an unmapped role the actor does not hold).
     *
     * @param array<string, mixed> $member
     * @param array<string, mixed> $scopedConfig
     */
    private function targetRankError(array $member, array $scopedConfig, string $orgUuid): ?WP_Error
    {
        $targetRoles = is_array($member['current_roles'] ?? null) && $member['current_roles'] !== []
            ? $member['current_roles']
            : (is_array($member['roles'] ?? null) ? $member['roles'] : []);

        $actorRank = $this->actorRank($orgUuid, $scopedConfig);
        $actorRoles = array_map([$this, 'normalizeRole'], $this->actorRolesFor($orgUuid));

        foreach ($targetRoles as $role) {
            $rank = $this->roleRank((string) $role, $scopedConfig);

            if ($rank === null) {
                // Unmapped roles (custom tenant roles) carry no rank and must
                // not block edits or removals of an otherwise lower member.
                continue;
            }

            if ($rank > $actorRank) {
                return new WP_Error('roster_target_above_rank', __('You cannot change a member with a role above your own role rank.', 'wicket-acc'), ['status' => 403]);
            }
        }

        return null;
    }

    private function actorRank(string $orgUuid, array $scopedConfig): int
    {
        $rank = 0;

        foreach ($this->actorRolesFor($orgUuid) as $role) {
            $roleRank = $this->roleRank((string) $role, $scopedConfig);

            if ($roleRank !== null) {
                $rank = max($rank, $roleRank);
            }
        }

        return $rank;
    }

    /**
     * @return string[]
     */
    private function actorRolesFor(string $orgUuid): array
    {
        if ($this->actorRoles !== null) {
            $roles = ($this->actorRoles)($orgUuid);

            return is_array($roles) ? array_map('strval', $roles) : [];
        }

        try {
            $roles = PermissionHelper::get_user_org_roles($orgUuid);

            return is_array($roles) ? array_map('strval', $roles) : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Rank of a role slug, or null when the role is not on the ladder and not
     * a config access role (callers fail closed for null).
     *
     * @param array<string, mixed> $scopedConfig
     */
    private function roleRank(string $role, array $scopedConfig): ?int
    {
        $role = $this->normalizeRole($role);
        $access = is_array($scopedConfig['access']['roles'] ?? null) ? $scopedConfig['access']['roles'] : [];

        if ($role !== '' && $role === $this->normalizeRole((string) ($access['owner'] ?? ''))) {
            return self::ROLE_RANK['membership_owner'];
        }

        if ($role !== '' && $role === $this->normalizeRole((string) ($access['manager'] ?? ''))) {
            return self::ROLE_RANK['membership_manager'];
        }

        if ($role !== '' && $role === $this->normalizeRole((string) ($access['editor'] ?? ''))) {
            return self::ROLE_RANK['org_editor'];
        }

        return self::ROLE_RANK[$role] ?? null;
    }

    /**
     * Match a submitted relationship type against the config allow-list,
     * ignoring case, spaces, and hyphen/underscore differences. Returns the
     * canonical configured slug, '' when empty, or WP_Error when not allowed.
     *
     * @param array<string, mixed> $settings
     */
    private function matchRelationshipType(string $submitted, array $settings): string|WP_Error
    {
        $submitted = trim($submitted);

        if ($submitted === '') {
            return '';
        }

        $normalize = static fn (string $value): string => strtolower(str_replace([' ', '-'], '_', trim($value)));
        $needle = $normalize($submitted);

        foreach ($this->allowedRelationshipTypes($settings) as $allowed) {
            if ($normalize($allowed) === $needle) {
                return $allowed;
            }
        }

        return new WP_Error('roster_relationship_not_allowed', __('That relationship type is not allowed for this roster.', 'wicket-acc'), ['status' => 400]);
    }

    /**
     * @param array<string, mixed> $settings
     * @return string[]
     */
    private function allowedRelationshipTypes(array $settings): array
    {
        return array_values(array_unique(array_merge(
            $this->stringList($settings['relationship_type'] ?? ''),
            $this->stringList($settings['additional_relationship_types'] ?? ''),
        )));
    }

    /**
     * @return string|WP_Error Empty string means "not supplied".
     */
    private function validateDate(string $value, string $errorCode): string|WP_Error
    {
        $value = trim($value);

        if ($value === '') {
            return '';
        }

        $date = \DateTimeImmutable::createFromFormat('Y-m-d', $value);

        if (!$date || $date->format('Y-m-d') !== $value) {
            return new WP_Error($errorCode, __('Enter a valid date in YYYY-MM-DD format.', 'wicket-acc'), ['status' => 400]);
        }

        return $value;
    }

    /**
     * Re-read one member from the org roster (bounded single-member read).
     *
     * @param array<string, mixed>|null $membershipData
     * @param array<string, mixed>      $extra
     * @return array<string, mixed>|WP_Error
     */
    private function boundedReread(OrgScopedConfig $scoped, string $membershipUuid, string $personUuid, array $extra): array|WP_Error
    {
        $reader = $this->reader ?? new MembershipRosterReader(new OrmConfigService($scoped->config()));
        $member = null;

        if ($personUuid !== '' && wp_is_uuid($personUuid)) {
            try {
                $member = $reader->getMemberByPersonUuid($personUuid, $membershipUuid, $scoped->uuid());
            } catch (\Throwable) {
                $member = null;
            }
        }

        return array_merge($extra, [
            'person_uuid' => $personUuid,
            'membership_uuid' => $membershipUuid,
            'member' => is_array($member) ? [
                'person_uuid' => (string) ($member['person_uuid'] ?? $personUuid),
                'full_name' => (string) ($member['full_name'] ?? ''),
                'email' => (string) ($member['email'] ?? ''),
                'roles' => array_values(array_map('strval', (array) ($member['current_roles'] ?? $member['roles'] ?? []))),
                'relationship_types' => is_string($member['relationship_names'] ?? null)
                    ? array_values(array_filter(array_map('trim', explode(',', $member['relationship_names']))))
                    : [],
                'relationship_slugs' => is_array($member['relationship_slugs'] ?? null)
                    ? array_values(array_map('strval', $member['relationship_slugs']))
                    : [],
            ] : null,
        ]);
    }

    /**
     * Fire wicket/roster/notify for one member action and return the emails
     * it queued (for the response confirmation).
     *
     * @return array<int, array{id: int, name: string}>
     */
    private function notifyMemberAction(OrgScopedConfig $scoped, string $personUuid, string $action, string $membershipUuid = ''): array
    {
        if ($personUuid === '') {
            return [];
        }

        $payload = [
            'org_uuid' => $scoped->uuid(),
            'person_uuid' => $personUuid,
            'action' => $action,
            'config_id' => $scoped->configId(),
        ];

        if ($membershipUuid !== '') {
            $payload['membership_uuid'] = $membershipUuid;
        }

        // A listener failure must never fail a mutation after the MDP write.
        try {
            \WicketAcc\RosterConfigs\NotificationDispatcher::resetLastMatched();
            do_action('wicket/roster/notify', $payload);

            return \WicketAcc\RosterConfigs\NotificationDispatcher::lastMatched();
        } catch (\Throwable $e) {
            if (function_exists('Wicket') && class_exists('\\WicketWP\\Log')) {
                \Wicket()->log()->warning('roster notify listener failed: ' . $e->getMessage(), ['source' => 'wicket-acc']);
            }

            return [];
        }
    }

    private function invalidateCache(string $membershipUuid, string $orgUuid, string $personUuid): void
    {
        try {
            (new CacheService())->invalidateMemberCache($membershipUuid, $orgUuid, $personUuid);
        } catch (\Throwable) {
            // Cache invalidation must never fail a completed mutation.
        }
    }

    /**
     * @param array<string, mixed>|null $membershipData
     * @return array<string, mixed>|WP_Error
     */
    private function findRosterMember(OrgScopedConfig $scoped, string $membershipUuid, string $personUuid): array|WP_Error
    {
        $reader = $this->reader ?? new MembershipRosterReader(new OrmConfigService($scoped->config()));

        try {
            $member = $reader->getMemberByPersonUuid($personUuid, $membershipUuid, $scoped->uuid());
        } catch (\Throwable) {
            return new WP_Error('roster_state_failed', __('The roster could not be read right now.', 'wicket-acc'), ['status' => 502]);
        }

        if (!is_array($member)) {
            return new WP_Error('roster_member_not_found', __('That member is not in this organization roster.', 'wicket-acc'), ['status' => 404]);
        }

        return $member;
    }

    private function strategyFor(OrgScopedConfig $scoped): object
    {
        if ($this->strategyFactory !== null) {
            return ($this->strategyFactory)($scoped);
        }

        return $scoped->strategy();
    }

    /**
     * @param mixed $result
     */
    private function extractPersonUuid(mixed $result, string $fallback): string
    {
        if (is_array($result)) {
            foreach (['person_uuid', 'person_id', 'uuid'] as $key) {
                if (!empty($result[$key]) && is_string($result[$key]) && wp_is_uuid($result[$key])) {
                    return strtolower($result[$key]);
                }
            }

            foreach (['person', 'data'] as $nested) {
                if (is_array($result[$nested] ?? null)) {
                    $found = $this->extractPersonUuid($result[$nested], '');
                    if ($found !== '') {
                        return $found;
                    }
                }
            }
        }

        return $fallback;
    }

    private function wrapError(WP_Error $error): WP_Error
    {
        $data = $error->get_error_data();
        $data = is_array($data) ? $data : [];

        if (!isset($data['status'])) {
            $data['status'] = 422;
        }

        $status = (int) $data['status'];
        $code = (string) $error->get_error_code();

        // Strategy and writer errors can carry exception text or API detail.
        // Expose only our own roster_* validation errors; log the rest and
        // answer with a generic message.
        if ($status >= 500 || strpos($code, 'roster_') !== 0) {
            if (function_exists('Wicket') && class_exists('\\WicketWP\\Log')) {
                \Wicket()->log()->warning('roster mutation error: ' . $error->get_error_message(), [
                    'source' => 'wicket-acc',
                    'code' => $code,
                ]);
            }

            return new WP_Error(
                $status >= 500 ? 'roster_mutation_failed' : $code,
                __('The action could not be completed. Try again.', 'wicket-acc'),
                ['status' => $status],
            );
        }

        return new WP_Error($code, $error->get_error_message(), $data);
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
     * @return string[]
     */
    private function stringList(mixed $value): array
    {
        if (is_array($value)) {
            $items = $value;
        } elseif (is_string($value)) {
            $items = explode(',', $value);
        } else {
            return [];
        }

        $out = [];

        foreach ($items as $item) {
            if (is_scalar($item)) {
                $item = trim((string) $item);
                if ($item !== '') {
                    $out[] = $item;
                }
            }
        }

        return array_values(array_unique($out));
    }
}
