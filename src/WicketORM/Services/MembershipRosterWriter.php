<?php

declare(strict_types=1);

namespace WicketORM\Services;

use WicketORM\Helpers\RelationshipHelper;
use WicketORM\Services\Strategies\RosterManagementStrategy;

/**
 * Membership roster write core.
 *
 * Owns membership mutation orchestration: role updates, relationship type
 * updates, and relationship description updates.
 *
 * This is an internal module. Callers should continue to use MemberService
 * as the compatibility surface during migration.
 */
class MembershipRosterWriter
{
    /**
     * @var ConfigService
     */
    private ConfigService $configService;

    /**
     * @var array
     */
    protected array $config;

    /**
     * @var MembershipRosterReader
     */
    private MembershipRosterReader $reader;

    /**
     * @var ConnectionService|null
     */
    protected ?ConnectionService $connectionService = null;

    /**
     * @var RosterManagementStrategy[]
     */
    public array $strategies = [];

    /**
     * Constructor.
     *
     * @param ConfigService          $configService
     * @param MembershipRosterReader $reader
     */
    public function __construct(ConfigService $configService, MembershipRosterReader $reader, array &$config)
    {
        $this->configService = $configService;
        $this->config = &$config;
        $this->reader = $reader;
        $this->initStrategies();
    }

    /**
     * Initialize the available strategies.
     */
    private function initStrategies(): void
    {
        $this->strategies['cascade'] = new Strategies\CascadeStrategy($this->configService);
        $this->strategies['direct'] = new Strategies\DirectAssignmentStrategy($this->configService);
        $this->strategies['groups'] = new Strategies\GroupsStrategy($this->configService);
        $this->strategies['membership_cycle'] = new Strategies\MembershipCycleStrategy($this->configService);
    }

    /**
     * Get the current roster management strategy.
     *
     * @return RosterManagementStrategy
     */
    private function getStrategy(): RosterManagementStrategy
    {
        $mode = $this->configService->getRosterMode();

        return $this->strategies[$mode] ?? $this->strategies['cascade'];
    }

    /**
     * Lazily instantiate ConnectionService.
     */
    private function connectionService(): ConnectionService
    {
        if (!isset($this->connectionService)) {
            $this->connectionService = new ConnectionService();
        }

        return $this->connectionService;
    }

    /**
     * Update member roles with active-membership guard and diff-based add/remove.
     *
     * @param string $personUuid     Person UUID.
     * @param string $orgUuid        Organization UUID.
     * @param string $membershipUuid Membership UUID.
     * @param array  $roles          Desired role list.
     * @return array|\WP_Error
     */
    public function updateMemberRoles($personUuid, $orgUuid, $membershipUuid, $roles, ?array $manageableRolesOverride = null)
    {
        if (!function_exists('wicket_api_client')) {
            return new \WP_Error('api_unavailable', 'Wicket API client is not available.');
        }

        if (empty($personUuid) || empty($orgUuid) || empty($membershipUuid)) {
            return new \WP_Error('invalid_params', 'Person UUID, organization UUID, and membership UUID are required.');
        }

        try {
            $client = wicket_api_client();
            $logger = \Wicket()->log();
            $log_context = ['source' => 'wicket-orgman', 'action' => 'update_member_roles'];

            // Get current person memberships (paginate to avoid selecting stale/inactive records on partial pages)
            $memberships_endpoint = '/organization_memberships/' . rawurlencode($membershipUuid) . '/person_memberships';
            $page = 1;
            $totalPages = 1;
            $person_memberships = [];

            do {
                $response = $client->get($memberships_endpoint . '?' . http_build_query([
                    'page[number]' => $page,
                    'page[size]' => 100,
                    'include' => 'person',
                ]));

                $rows = is_array($response['data'] ?? null) ? $response['data'] : [];
                foreach ($rows as $membership) {
                    $currentPersonId = $membership['relationships']['person']['data']['id'] ?? null;
                    if ($currentPersonId === $personUuid) {
                        $person_memberships[] = $membership;
                    }
                }

                $pageMeta = $response['meta']['page'] ?? [];
                $totalPages = max(1, (int) ($pageMeta['total_pages'] ?? 1));
                $page++;
            } while ($page <= $totalPages);

            if (empty($person_memberships)) {
                return new \WP_Error('membership_not_found', 'Person membership not found in this organization.');
            }

            if ($logger) {
                $logger->debug('update_member_roles candidate person_memberships', $log_context + [
                    'org_uuid' => $orgUuid,
                    'membership_uuid' => $membershipUuid,
                    'person_uuid' => $personUuid,
                    'candidate_count' => count($person_memberships),
                    'candidates' => array_map(static function (array $membership): array {
                        return [
                            'id' => (string) ($membership['id'] ?? ''),
                            'active' => $membership['attributes']['active'] ?? null,
                            'in_grace' => $membership['attributes']['in_grace'] ?? null,
                            'starts_at' => $membership['attributes']['starts_at'] ?? null,
                            'ends_at' => $membership['attributes']['ends_at'] ?? null,
                        ];
                    }, $person_memberships),
                ]);
            }

            // Prefer active/in_grace record when duplicates exist.
            usort($person_memberships, static function (array $a, array $b): int {
                $aActive = !empty($a['attributes']['active']) || !empty($a['attributes']['in_grace']);
                $bActive = !empty($b['attributes']['active']) || !empty($b['attributes']['in_grace']);
                if ($aActive !== $bActive) {
                    return $aActive ? -1 : 1;
                }

                $aEndsAt = strtotime((string) ($a['attributes']['ends_at'] ?? '')) ?: PHP_INT_MAX;
                $bEndsAt = strtotime((string) ($b['attributes']['ends_at'] ?? '')) ?: PHP_INT_MAX;
                if ($aEndsAt === $bEndsAt) {
                    return 0;
                }

                return ($aEndsAt > $bEndsAt) ? -1 : 1;
            });

            $person_membership = $person_memberships[0];

            if (!$person_membership) {
                return new \WP_Error('membership_not_found', 'Person membership not found in this organization.');
            }

            $require_active_membership = (bool) ($this->config['member_management']['edit']['require_active_membership_for_role_updates'] ?? false);
            if ($require_active_membership) {
                $has_active_row = false;
                foreach ($person_memberships as $membership) {
                    if (!empty($membership['attributes']['active']) || !empty($membership['attributes']['in_grace'])) {
                        $has_active_row = true;
                        break;
                    }
                }

                $is_active_membership = $has_active_row;
                if (!$is_active_membership) {
                    try {
                        // Fallback: ask API for "active now" rows to avoid stale/incomplete attributes on list endpoints.
                        $query_response = $client->post('/person_memberships/query', [
                            'json' => [
                                'filter' => [
                                    'organization_membership_uuid_in' => [$membershipUuid],
                                    'person_uuid_in' => [$personUuid],
                                    'active_at' => 'now',
                                ],
                                'page' => [
                                    'number' => 1,
                                    'size' => 1,
                                ],
                            ],
                        ]);

                        $query_rows = is_array($query_response['data'] ?? null) ? $query_response['data'] : [];
                        $is_active_membership = !empty($query_rows);
                    } catch (\Throwable $active_lookup_exception) {
                        if ($logger) {
                            $logger->warning('update_member_roles active_at fallback query failed', $log_context + [
                                'org_uuid' => $orgUuid,
                                'membership_uuid' => $membershipUuid,
                                'person_uuid' => $personUuid,
                                'error' => $active_lookup_exception->getMessage(),
                            ]);
                        }
                    }
                }

                if ($logger) {
                    $logger->debug('update_member_roles active-membership guard result', $log_context + [
                        'org_uuid' => $orgUuid,
                        'membership_uuid' => $membershipUuid,
                        'person_uuid' => $personUuid,
                        'has_active_row' => $has_active_row,
                        'is_active_membership' => $is_active_membership,
                    ]);
                }

                if (!$is_active_membership) {
                    return new \WP_Error(
                        'inactive_member_role_update_forbidden',
                        'Cannot update roles for an inactive member.'
                    );
                }
            }

            // Prepare the update payload with roles
            $attributes = $person_membership['attributes'] ?? [];
            $attributes['roles'] = $roles;

            $update_payload = [
                'data' => [
                    'type' => $person_membership['type'],
                    'id' => $person_membership['id'],
                    'attributes' => $attributes,
                ],
            ];

            // Update roles using the correct API approach
            // Based on legacy wicket_assign_role and wicket_remove_role functions

            // Define which roles we can manage (organization-specific roles only).
            // Respect edit-permissions modal allow/deny config so hidden roles are not removed.
            // null means "no scoped override": keep the legacy default set.
            // An explicit empty array means the actor may assign nothing.
            $manageable_roles = $manageableRolesOverride !== null
                ? array_map('strval', $manageableRolesOverride)
                : ['membership_manager', 'org_editor'];
            $permissions_modal_config = is_array($this->config['member_management']['permissions_modal'] ?? null)
                ? $this->config['member_management']['permissions_modal']
                : [];
            $modal_allowlist = is_array($permissions_modal_config['allowlist'] ?? null)
                ? $permissions_modal_config['allowlist']
                : [];
            if ($modal_allowlist === [] && is_array($permissions_modal_config['allowed_roles'] ?? null)) {
                $modal_allowlist = $permissions_modal_config['allowed_roles'];
            }
            $modal_denylist = is_array($permissions_modal_config['denylist'] ?? null)
                ? $permissions_modal_config['denylist']
                : [];
            if ($modal_denylist === [] && is_array($permissions_modal_config['excluded_roles'] ?? null)) {
                $modal_denylist = $permissions_modal_config['excluded_roles'];
            }

            $normalizeRoleList = function (array $role_list): array {
                $normalized_roles = [];
                foreach ($role_list as $role_name) {
                    $role_slug = $this->reader->normalizeRoleSlug((string) $role_name);
                    if ($role_slug === '') {
                        continue;
                    }
                    $normalized_roles[] = $role_slug;
                }

                return array_values(array_unique($normalized_roles));
            };

            $normalized_modal_allowlist = $normalizeRoleList($modal_allowlist);
            $normalized_modal_denylist = $normalizeRoleList($modal_denylist);
            $manageable_roles = $normalizeRoleList($manageable_roles);

            if (!empty($normalized_modal_allowlist)) {
                $manageable_roles = array_values(array_intersect($manageable_roles, $normalized_modal_allowlist));
            }

            if (!empty($normalized_modal_denylist)) {
                $manageable_roles = array_values(array_diff($manageable_roles, $normalized_modal_denylist));
            }

            // Normalize the requested roles so a configured display name
            // ("Membership Manager") matches its MDP slug. Unknown roles are
            // dropped before any diff: the writer never removes a role the
            // actor cannot manage.
            $normalized_requested_roles = $normalizeRoleList($roles);

            // Only consider manageable roles for add/remove operations. Compare against org-scoped
            // role assignments to avoid false positives from roles held in other organizations.
            $desired_manageable_roles = array_values(array_intersect($normalized_requested_roles, $manageable_roles));
            $current_manageable_roles = array_values(array_intersect(
                $this->reader->getPersonCurrentRolesByOrgId($personUuid, $orgUuid),
                $manageable_roles
            ));

            // Determine which manageable roles to add and which to remove
            $roles_to_add = array_diff($desired_manageable_roles, $current_manageable_roles);
            $roles_to_remove = array_diff($current_manageable_roles, $desired_manageable_roles);

            if ($logger) {
                $logger->debug('update_member_roles role diff', $log_context + [
                    'org_uuid' => $orgUuid,
                    'membership_uuid' => $membershipUuid,
                    'person_uuid' => $personUuid,
                    'requested_roles' => array_values($roles),
                    'manageable_roles' => $manageable_roles,
                    'current_manageable_roles' => array_values($current_manageable_roles),
                    'desired_manageable_roles' => array_values($desired_manageable_roles),
                    'roles_to_add' => array_values($roles_to_add),
                    'roles_to_remove' => array_values($roles_to_remove),
                ]);
            }

            // Remove roles that are no longer needed
            foreach ($roles_to_remove as $role_name) {
                if ($logger) {
                    $logger->debug('update_member_roles removing role', $log_context + [
                        'org_uuid' => $orgUuid,
                        'membership_uuid' => $membershipUuid,
                        'person_uuid' => $personUuid,
                        'role' => $role_name,
                    ]);
                }

                $remove_role_result = function_exists('wicket_remove_role')
                    ? wicket_remove_role($personUuid, $role_name, $orgUuid)
                    : false;

                if (!$remove_role_result) {
                    if ($logger) {
                        $logger->error('update_member_roles failed removing role', $log_context + [
                            'org_uuid' => $orgUuid,
                            'membership_uuid' => $membershipUuid,
                            'person_uuid' => $personUuid,
                            'role' => $role_name,
                        ]);
                    }

                    return new \WP_Error(
                        'role_remove_failed',
                        sprintf("Failed to remove role '%s'.", $role_name)
                    );
                }

                $org_roles_after_remove = $this->reader->getPersonCurrentRolesByOrgId($personUuid, $orgUuid);
                $role_still_present = in_array($role_name, $org_roles_after_remove, true);
                if ($role_still_present) {
                    if ($logger) {
                        $logger->error('update_member_roles remove reported success but role remains', $log_context + [
                            'org_uuid' => $orgUuid,
                            'membership_uuid' => $membershipUuid,
                            'person_uuid' => $personUuid,
                            'role' => $role_name,
                            'org_roles_after_remove' => array_values($org_roles_after_remove),
                        ]);
                    }

                    return new \WP_Error(
                        'role_remove_verify_failed',
                        sprintf("Failed to verify removal of role '%s'.", $role_name)
                    );
                }
            }

            // Add new roles
            foreach ($roles_to_add as $role_name) {
                if ($logger) {
                    $logger->debug('update_member_roles adding role', $log_context + [
                        'org_uuid' => $orgUuid,
                        'membership_uuid' => $membershipUuid,
                        'person_uuid' => $personUuid,
                        'role' => $role_name,
                    ]);
                }

                if (!function_exists('wicket_assign_role') || !wicket_assign_role($personUuid, $role_name, $orgUuid)) {
                    if ($logger) {
                        $logger->error('update_member_roles failed adding role', $log_context + [
                            'org_uuid' => $orgUuid,
                            'membership_uuid' => $membershipUuid,
                            'person_uuid' => $personUuid,
                            'role' => $role_name,
                        ]);
                    }

                    return new \WP_Error(
                        'role_add_failed',
                        sprintf("Failed to add role '%s'.", $role_name)
                    );
                }
            }

            // Get person data for response
            $person_data = $this->reader->getPersonById($personUuid);

            return [
                'success' => true,
                'first_name' => $person_data['data']['attributes']['first_name'] ?? '',
                'last_name' => $person_data['data']['attributes']['last_name'] ?? '',
                'roles' => $roles,
            ];
        } catch (\Exception $e) {
            if (isset($logger) && $logger) {
                $logger->error('update_member_roles exception', $log_context + [
                    'org_uuid' => $orgUuid,
                    'membership_uuid' => $membershipUuid,
                    'person_uuid' => $personUuid,
                    'requested_roles' => is_array($roles) ? array_values($roles) : [],
                    'error' => $e->getMessage(),
                ]);
            }

            return new \WP_Error('update_exception', 'Failed to update member roles: ' . $e->getMessage());
        }
    }

    /**
     * Update member relationship type and optionally sync roles.
     *
     * @param string $personUuid       The person UUID
     * @param string $orgUuid          The organization UUID
     * @param string $relationshipType The new relationship type
     * @return array|\WP_Error Updated member data or WP_Error on failure
     */
    public function updateMemberRelationship($personUuid, $orgUuid, $relationshipType)
    {
        if (!function_exists('wicket_api_client')) {
            return new \WP_Error('api_unavailable', 'Wicket API client is not available.');
        }

        if (empty($personUuid) || empty($orgUuid) || empty($relationshipType)) {
            return new \WP_Error('invalid_params', 'Person UUID, organization UUID, and relationship type are required.');
        }

        try {
            // Update the connection type
            $connection_result = $this->connectionService()->updateConnectionType($personUuid, $orgUuid, $relationshipType);

            if (is_wp_error($connection_result)) {
                return $connection_result;
            }

            // Check if we should automatically update roles based on relationship type
            $config = $this->configService->getFullConfig();
            $relationship_based_permissions = $config['access']['permissions']['relationship_grants']['enabled'] ?? false;

            if ($relationship_based_permissions) {
                // Get the role mapping for this relationship type
                $relationship_roles_map = $config['access']['permissions']['relationship_grants']['roles_by_type'] ?? [];
                $new_roles = $relationship_roles_map[$relationshipType] ?? [];

                // Get all possible relationship-type-based roles
                $all_relationship_roles = [];
                foreach ($relationship_roles_map as $roles) {
                    $all_relationship_roles = array_merge($all_relationship_roles, $roles);
                }
                $all_relationship_roles = array_unique($all_relationship_roles);

                // Get current roles
                $current_roles = $this->reader->getPersonCurrentRolesByOrgId($personUuid, $orgUuid);

                // Determine which relationship-based roles to remove
                $roles_to_remove = array_intersect($current_roles, $all_relationship_roles);

                // Determine which relationship-based roles to add
                $roles_to_add = array_diff($new_roles, $current_roles);

                // Remove old relationship-based roles
                if (!empty($roles_to_remove)) {
                    foreach ($roles_to_remove as $role) {
                        if (function_exists('wicket_remove_role')) {
                            wicket_remove_role($personUuid, $role, $orgUuid);
                        }
                    }
                }

                // Add new relationship-based roles
                if (!empty($roles_to_add)) {
                    foreach ($roles_to_add as $role) {
                        if (function_exists('wicket_assign_role')) {
                            wicket_assign_role($personUuid, $role, $orgUuid);
                        }
                    }
                }
            }

            // Get person data for response
            $person_data = $this->reader->getPersonById($personUuid);

            return [
                'success' => true,
                'first_name' => $person_data['data']['attributes']['first_name'] ?? '',
                'last_name' => $person_data['data']['attributes']['last_name'] ?? '',
                'relationship_type' => $relationshipType,
            ];
        } catch (\Exception $e) {
            return new \WP_Error('update_exception', 'Failed to update member relationship: ' . $e->getMessage());
        }
    }

    /**
     * Update member relationship description.
     *
     * @param string $personUuid  The person UUID
     * @param string $orgUuid     The organization UUID
     * @param string $description The relationship description
     * @return true|\WP_Error True on success, WP_Error on failure
     */
    public function updateMemberDescription($personUuid, $orgUuid, $description)
    {
        if (!function_exists('wicket_api_client')) {
            return new \WP_Error('api_unavailable', 'Wicket API client is not available.');
        }

        if (empty($personUuid) || empty($orgUuid)) {
            return new \WP_Error('invalid_params', 'Person UUID and organization UUID are required.');
        }

        try {
            $description = is_string($description) ? sanitize_textarea_field($description) : '';

            return $this->connectionService()->updateConnectionDescription($personUuid, $orgUuid, $description);
        } catch (\Exception $e) {
            return new \WP_Error('update_exception', 'Failed to update member description: ' . $e->getMessage());
        }
    }

    /**
     * Assign and remove additional person-to-org relationship types in parallel mode
     * (member_management.forms.add_member.relationship_management === 'additional').
     *
     * Deltas are computed from the posted baseline against the desired set, then
     * re-verified against the member's live active connections, so a stale modal
     * cannot end a type that was added after it loaded. The configured default
     * types and any protected relationship types are never ended. Creates run
     * before ends so a mid-save failure leaves extra relationships, not missing ones.
     *
     * @param string   $personUuid   The person UUID.
     * @param string   $orgUuid      The organization UUID.
     * @param string[] $baselineTypes Slugs the modal loaded as active (advisory).
     * @param string[] $desiredTypes  Slugs the manager wants active after the save.
     * @return array{created: string[], ended: string[], skipped: array<string,string>, errors: array<string,string>}|\WP_Error
     */
    public function updateMemberRelationships($personUuid, $orgUuid, array $baselineTypes, array $desiredTypes)
    {
        if (!function_exists('wicket_api_client')) {
            return new \WP_Error('api_unavailable', 'Wicket API client is not available.');
        }

        if (empty($personUuid) || empty($orgUuid)) {
            return new \WP_Error('invalid_params', 'Person UUID and organization UUID are required.');
        }

        $config = $this->configService->getFullConfig();

        if (($config['access']['permissions']['relationship_grants']['enabled'] ?? false)) {
            return new \WP_Error('grants_unsupported', 'Additional relationship management is not available while relationship grants are enabled.');
        }

        $add_member_config = $config['member_management']['forms']['add_member'] ?? [];
        if (($add_member_config['relationship_management'] ?? '') !== 'additional') {
            return new \WP_Error('mode_disabled', 'Additional relationship management is not enabled for this organization.');
        }

        $custom_types = $config['relationships']['labels']['custom'] ?? [];
        if (!is_array($custom_types) || $custom_types === []) {
            // Fail closed: with no manageable set configured there is nothing this mode may touch.
            return new \WP_Error('no_manageable_types', 'No manageable relationship types are configured.');
        }

        $manageable = [];
        foreach (array_keys($custom_types) as $slug) {
            $manageable[RelationshipHelper::normalize_relationship_type((string) $slug)] = (string) $slug;
        }

        $default_types = [];
        foreach (['defaults', 'addition'] as $cfg_key) {
            $raw = (string) ($config['relationships'][$cfg_key]['type'] ?? '');
            if ($raw !== '') {
                $default_types[] = RelationshipHelper::normalize_relationship_type($raw);
            }
        }
        $protected = [];
        foreach ((array) ($config['relationships']['protected_relationship_types'] ?? []) as $raw) {
            $protected[] = RelationshipHelper::normalize_relationship_type((string) $raw);
        }
        $never_end = array_unique(array_filter(array_merge($default_types, $protected)));

        $sanitize_list = static function (array $types): array {
            return array_values(array_unique(array_filter(array_map(
                static fn ($type) => RelationshipHelper::normalize_relationship_type(sanitize_key((string) $type)),
                $types
            ), static fn ($slug) => $slug !== '')));
        };

        $baseline = array_intersect($sanitize_list($baselineTypes), array_keys($manageable));
        $desired = $sanitize_list($desiredTypes);
        $unknown = array_diff($desired, array_keys($manageable));
        if (!empty($unknown)) {
            return new \WP_Error('invalid_relationship_type', 'Unknown relationship type: ' . implode(', ', $unknown));
        }

        $connections = $this->connectionService()->getActivePersonOrganizationConnections($personUuid, $orgUuid);
        if (is_wp_error($connections)) {
            return $connections;
        }

        $existing = [];
        foreach ($connections as $connection) {
            $raw = (string) ($connection['attributes']['type'] ?? '');
            $normalized = RelationshipHelper::normalize_relationship_type($raw);
            if ($normalized !== '') {
                $existing[$normalized][] = $connection;
            }
        }

        $to_add = array_values(array_diff($desired, $baseline));
        $to_remove = array_values(array_diff(array_intersect($baseline, array_keys($manageable)), $desired, $never_end));

        $result = ['created' => [], 'ended' => [], 'skipped' => [], 'errors' => []];

        foreach ($to_add as $slug) {
            if (!empty($existing[$slug])) {
                $result['skipped'][$slug] = 'already_active';
                continue;
            }

            $payload = $this->connectionService()->buildConnectionPayload($personUuid, $orgUuid, 'person_to_organization', $manageable[$slug], null);
            if (is_wp_error($payload)) {
                $result['errors'][$slug] = $payload->get_error_message();
                continue;
            }

            $created = $this->connectionService()->createConnection($payload);
            if (is_wp_error($created)) {
                $result['errors'][$slug] = $created->get_error_message();
                continue;
            }

            $result['created'][] = $slug;
        }

        foreach ($to_remove as $slug) {
            if (empty($existing[$slug])) {
                $result['skipped'][$slug] = 'already_absent';
                continue;
            }

            $ended = $this->connectionService()->endActivePersonOrganizationConnections($personUuid, $orgUuid, [], null, [$slug]);
            if (is_wp_error($ended)) {
                $result['errors'][$slug] = $ended->get_error_message();
                continue;
            }

            if ((int) ($ended['count'] ?? 0) === 0) {
                $result['errors'][$slug] = sprintf('No active %s connection was ended.', $slug);
                continue;
            }

            $result['ended'][] = $slug;
        }

        return $result;
    }

    /**
     * Add a member to an organization.
     *
     * Centralizes common validation, delegates mode-specific work to the
     * active strategy, and invalidates membership read caches on success.
     *
     * @param string $org_id      The organization ID.
     * @param array  $member_data Data for the new member.
     * @param array  $context     Additional context for the operation.
     * @return array|\WP_Error
     */
    public function addMember($org_id, $member_data, $context = [])
    {
        if (!function_exists('wicket_api_client')) {
            return new \WP_Error('api_unavailable', 'Wicket API client is not available.');
        }

        $result = $this->getStrategy()->addMember($org_id, $member_data, $context);

        // Invalidate read caches on success so the roster reflects the change immediately.
        if (!is_wp_error($result) && is_array($result)) {
            $membership_uuid = $context['membership_uuid'] ?? '';
            if ($membership_uuid !== '') {
                $this->reader->clearMembersCache($membership_uuid);
            }
        }

        return $result;
    }

    /**
     * Remove a member from an organization.
     *
     * Centralizes common validation, delegates mode-specific work to the
     * active strategy, and invalidates membership read caches on success.
     *
     * @param string $org_id      The organization ID.
     * @param string $person_uuid The UUID of the person to remove.
     * @param array  $context     Additional context for the operation.
     * @return array|\WP_Error
     */
    public function removeMember($org_id, $person_uuid, $context = [])
    {
        $logger = \Wicket()->log();
        $log_context = [
            'source' => 'wicket-orgman',
            'action' => 'remove_member',
            'roster_mode' => (string) $this->configService->getRosterMode(),
            'org_id' => $org_id,
            'person_uuid' => $person_uuid,
            'membership_uuid' => $context['membership_uuid'] ?? null,
            'person_membership_id' => $context['person_membership_id'] ?? null,
            'has_connection_id' => !empty($context['connection_id']),
        ];

        if (!function_exists('wicket_api_client')) {
            $logger->error('[OrgMan] removeMember aborted: wicket_api_client unavailable', $log_context);

            return new \WP_Error('api_unavailable', 'Wicket API client is not available.');
        }

        $logger->info('[OrgMan] removeMember start', $log_context);

        $result = $this->getStrategy()->removeMember($org_id, $person_uuid, $context);

        // Invalidate read caches on success so the roster reflects the change immediately.
        $cache_invalidated = false;
        if (is_wp_error($result)) {
            $logger->error('[OrgMan] removeMember failed', array_merge($log_context, [
                'error_code' => $result->get_error_code(),
                'error_message' => $result->get_error_message(),
            ]));

            // A membership end failure can leave some rows already ended; the
            // cached roster must not keep serving them (WWID-2816).
            if ($result->get_error_code() === 'membership_end_failed') {
                $membership_uuid = (string) ($context['membership_uuid'] ?? '');
                if ($membership_uuid !== '') {
                    $this->reader->clearMembersCache($membership_uuid);
                }
            }
        } elseif (is_array($result)) {
            // Prefer the strategy-resolved membership UUID: the strategy may resolve
            // one even when the caller sent none, and the cache must key off the
            // membership that was actually mutated.
            $membership_uuid = (string) ($result['membership_uuid'] ?? ($context['membership_uuid'] ?? ''));
            if ($membership_uuid !== '') {
                $this->reader->clearMembersCache($membership_uuid);
                $cache_invalidated = true;
            }
            $logger->info('[OrgMan] removeMember success', array_merge($log_context, [
                'cache_invalidated' => $cache_invalidated,
                'resolved_membership_uuid' => $membership_uuid,
            ]));
        }

        return $result;
    }
}
