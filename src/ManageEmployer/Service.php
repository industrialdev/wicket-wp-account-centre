<?php

declare(strict_types=1);

namespace WicketAcc\ManageEmployer;

use Wicket\Client;
use WicketORM\Services\ConnectionService;
use WP_Error;

// No direct access
defined('ABSPATH') || exit;

/**
 * MDP transport for the manage-employer block.
 *
 * Non-memoized fetches only: the member sees their own state as the API sees
 * it, never a cached copy from another code path. Never call
 * wicket_get_person_connections() here — it memoizes per request and this
 * block must observe mutations it just performed.
 *
 * The REST layer is the only authorization boundary: the shared client
 * (WACC()->Mdp()->initClient()) authorizes as the settings service person, so
 * MDP policies cannot protect members from each other. Every uuid arriving in
 * a request body must be proven to belong to the person before use.
 *
 * @see atlas://plans/feature-acc-manage-employer-block.md
 */
final class Service
{
    /**
     * Relationship types this block may never create or end.
     *
     * A member dropping their own company_admin connection would surrender
     * roster privileges without any admin path back. Extend only via the
     * filter below, never by editing callers.
     */
    private const PROTECTED_TYPES = ['company_admin'];

    /**
     * Duplicate-probe page walk. 500 is the verified MDP page-size cap; the
     * cap bound stops a pathological name-match set from walking unbounded.
     */
    private const DUPLICATE_PAGE_SIZE = 500;
    private const DUPLICATE_PAGE_CAP = 5;

    /**
     * initClient pays an authorize + health-check round trip per call, so the
     * resolved client is memoized per request. Only successful inits are
     * cached; a failed one stays un-memoized and can retry on the next call.
     */
    private ?Client $resolvedClient = null;

    public function __construct(
        private readonly ?Client $client = null,
        private readonly ?ConnectionService $connections = null
    ) {}

    /**
     * Current and past person-to-organization connections, the primary uuid,
     * and the organization details the block settings ask for.
     *
     * @param array{org_types: array, display_org_type: bool, display_org_address: bool, display_membership_status: bool, relationship_status_filter: string, orgs_per_page: int} $settings
     * @return array{connections: array, orgs: array<string, array>, primary_uuid: ?string, meta: array}|WP_Error
     */
    public function getState(string $personUuid, string $tab, int $page, array $settings): array|WP_Error
    {
        $client = $this->client();

        if (!$client) {
            return new WP_Error('me_client_unavailable', __('The MDP client is unavailable.', 'wicket-acc'));
        }

        // The membership filter post-checks every candidate org's status, which
        // needs the full row set; only unfiltered configs can page server-side.
        if ((string) ($settings['display_membership_status_filter'] ?? Settings::MODE_ALL) === Settings::MODE_ALL) {
            return $this->getStateFast($personUuid, $tab, $page, $settings);
        }

        // Tab counts, membership post-filtering, and honest page math all need
        // the full row set, and per-person connection counts stay small, so the
        // read pulls every MDP page once instead of trusting MDP-side meta.
        $all = $this->allConnections($personUuid);

        if (is_wp_error($all)) {
            return $all;
        }

        $rows = $this->filterByRelationshipStatus($all, $settings['relationship_status_filter']);

        $membershipFilter = (string) ($settings['display_membership_status_filter'] ?? Settings::MODE_ALL);
        $membershipOrgs = [];

        if ($membershipFilter !== Settings::MODE_ALL) {
            $candidateUuids = [];

            foreach ($rows as $row) {
                $uuid = $this->connectionOrgUuid($row);

                if ($uuid !== '') {
                    $candidateUuids[$uuid] = true;
                }
            }

            $membershipOrgs = $this->fetchOrgs(array_keys($candidateUuids), $settings);

            $wantActive = $membershipFilter === Settings::MODE_ACTIVE;
            $kept = [];

            foreach ($rows as $row) {
                $status = (string) ($membershipOrgs[$this->connectionOrgUuid($row)]['membership_status'] ?? '');

                if (($status === 'Active') === $wantActive) {
                    $kept[] = $row;
                }
            }

            $rows = $kept;
        }

        $current = [];
        $past = [];

        foreach ($rows as $row) {
            if ($this->connectionIsActive($row)) {
                $current[] = $row;
            } else {
                $past[] = $row;
            }
        }

        $candidate = $tab === 'past' ? $past : $current;

        if ($tab !== 'past') {
            $primary = $this->fetchPrimaryUuid($personUuid);

            if (is_wp_error($primary)) {
                return $primary;
            }

            usort($candidate, function (array $a, array $b) use ($primary): int {
                $aPrimary = $this->connectionOrgUuid($a) === $primary;
                $bPrimary = $this->connectionOrgUuid($b) === $primary;

                return (int) $bPrimary <=> (int) $aPrimary;
            });
        } else {
            $primary = '';

            usort($candidate, static function (array $a, array $b): int {
                return strtotime((string) ($b['attributes']['ends_at'] ?? '')) <=> strtotime((string) ($a['attributes']['ends_at'] ?? ''));
            });
        }

        $perPage = max(1, (int) $settings['orgs_per_page']);
        $total = count($candidate);
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($totalPages, max(1, $page));
        $visible = array_slice($candidate, ($page - 1) * $perPage, $perPage);

        $visibleUuids = [];
        foreach ($visible as $row) {
            $uuid = $this->connectionOrgUuid($row);

            if ($uuid !== '') {
                $visibleUuids[$uuid] = true;
            }
        }

        // This path only runs when the membership filter narrows; its post-
        // filter already fetched every org's status.
        $orgs = array_intersect_key($membershipOrgs, $visibleUuids);

        return [
            'connections' => $visible,
            'orgs' => $orgs,
            'primary_uuid' => $primary,
            'tabs' => ['current' => count($current), 'past' => count($past)],
            'meta' => [
                'total' => $total,
                'total_pages' => $totalPages,
                'per_page' => $perPage,
                'current_page' => $page,
            ],
        ];
    }

    /**
     * Server-paged state read for members with many connections: tab counts
     * come from single-row requests and only the visible page is fetched.
     *
     * The server sorts -created_at (current) / -ends_at (past), so the primary
     * card is NOT pinned to page 1 here; the Primary badge still renders
     * wherever the card sits. The full-walk path keeps the pin.
     *
     * @param array{org_types: array, display_org_type: bool, display_org_address: bool, display_membership_status: bool, relationship_status_filter: string, orgs_per_page: int} $settings
     * @return array{connections: array, orgs: array<string, array>, primary_uuid: ?string, meta: array}|WP_Error
     */
    private function getStateFast(string $personUuid, string $tab, int $page, array $settings): array|WP_Error
    {
        $client = $this->client();

        if (!$client) {
            return new WP_Error('me_client_unavailable', __('The MDP client is unavailable.', 'wicket-acc'));
        }

        $mode = (string) ($settings['relationship_status_filter'] ?? Settings::MODE_ALL);
        $perPage = max(1, (int) $settings['orgs_per_page']);

        // Inactive mode pins the block to the past view; the current tab cannot
        // hold rows and must not spend any MDP call proving it. Active mode is
        // the mirror: the past tab cannot hold rows.
        if (($mode === Settings::MODE_INACTIVE && $tab !== 'past')
            || ($mode === Settings::MODE_ACTIVE && $tab === 'past')) {
            return $this->statePayload([], ['current' => 0, 'past' => 0], $perPage, 0, 1, '', []);
        }

        $now = wicket_time_get_current_iso8601_utc();
        $filters = $this->tabFilters($mode, $tab, $now);

        $countCurrent = 0;
        $countPast = 0;

        if ($mode === Settings::MODE_ALL) {
            $countCurrent = $this->countConnections($personUuid, $this->tabFilters(Settings::MODE_ALL, 'current', $now));

            if (is_wp_error($countCurrent)) {
                return $countCurrent;
            }

            $countPast = $this->countConnections($personUuid, $this->tabFilters(Settings::MODE_ALL, 'past', $now));

            if (is_wp_error($countPast)) {
                return $countPast;
            }
        } else {
            $count = $this->countConnections($personUuid, $filters);

            if (is_wp_error($count)) {
                return $count;
            }

            if ($mode === Settings::MODE_ACTIVE) {
                $countCurrent = $count;
            } else {
                $countPast = $count;
            }
        }

        $total = $tab === 'past' ? $countPast : $countCurrent;
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($totalPages, max(1, $page));

        $result = $this->fetchConnectionsPage(
            $personUuid,
            $page,
            $perPage,
            $filters,
            $tab === 'past' ? '-ends_at,-created_at,id' : '-created_at,id'
        );

        if (is_wp_error($result)) {
            return $result;
        }

        $rows = $result['data'];

        $primary = '';

        if ($tab !== 'past') {
            $primary = $this->fetchPrimaryUuid($personUuid);

            if (is_wp_error($primary)) {
                return $primary;
            }
        }

        $uuids = [];

        foreach ($rows as $row) {
            $uuid = $this->connectionOrgUuid($row);

            if ($uuid !== '') {
                $uuids[$uuid] = true;
            }
        }

        return $this->statePayload($rows, ['current' => $countCurrent, 'past' => $countPast], $perPage, $total, $page, $primary, $this->fetchOrgs(array_keys($uuids), $settings));
    }

    /**
     * Uniform state payload shape shared by both fetch strategies.
     *
     * @param array<int, array> $rows
     * @param array{current: int, past: int} $tabs
     * @param array<string, array> $orgs
     * @return array{connections: array, orgs: array<string, array>, primary_uuid: string, tabs: array, meta: array}
     */
    private function statePayload(array $rows, array $tabs, int $perPage, int $total, int $page, string $primary, array $orgs): array
    {
        return [
            'connections' => $rows,
            'orgs' => $orgs,
            'primary_uuid' => $primary,
            'tabs' => $tabs,
            'meta' => [
                'total' => $total,
                'total_pages' => max(1, (int) ceil($total / $perPage)),
                'per_page' => $perPage,
                'current_page' => $page,
            ],
        ];
    }

    /**
     * Ransack filters matching the block's own active/past split. MDP offers
     * an active_at ransack scope (inclusive tsrange, nulls included) but no
     * inactive scope, so ended rows need the null + lte predicates.
     *
     * @return array<string, mixed>
     */
    private function tabFilters(string $mode, string $tab, string $now): array
    {
        if ($mode === Settings::MODE_ACTIVE || ($mode === Settings::MODE_ALL && $tab !== 'past')) {
            return ['active_at' => $now];
        }

        return ['ends_at_not_null' => 1, 'ends_at_lteq' => $now];
    }

    /**
     * Tab total from a single-row request: MDP page meta carries the full count.
     *
     * @param array<string, mixed> $filters
     * @return int|WP_Error
     */
    private function countConnections(string $personUuid, array $filters): int|WP_Error
    {
        $result = $this->fetchConnectionsPage($personUuid, 1, 1, $filters, '-created_at');

        if (is_wp_error($result)) {
            return $result;
        }

        return $this->pageMeta($result['meta'])['total'];
    }

    public function activeEmployerConnections(string $personUuid): array|WP_Error
    {
        $all = $this->allConnections($personUuid);

        if (is_wp_error($all)) {
            return $all;
        }

        $connections = [];

        foreach ($this->filterByRelationshipStatus($all, Settings::MODE_ACTIVE) as $row) {
            if ($this->connectionIsPersonSide($row, $personUuid)) {
                $connections[] = $row;
            }
        }

        return $connections;
    }

    /**
     * Every employer connection across all MDP pages (page size 100, hard
     * 100-page cap). Per-person connection counts stay small; callers filter.
     *
     * @return array<int, array>|WP_Error
     */
    private function allConnections(string $personUuid): array|WP_Error
    {
        $all = [];
        $page = 1;

        do {
            $result = $this->fetchConnections($personUuid, $page, 100);

            if (is_wp_error($result)) {
                return $result;
            }

            foreach ($result['data'] as $row) {
                $all[] = $row;
            }

            $totalPages = $this->pageMeta(is_array($result['meta'] ?? null) ? $result['meta'] : [])['total_pages'];
            $hasMore = $result['data'] !== [] && ($totalPages > 0 ? $page < $totalPages : count($result['data']) === 100);
            $page++;

            if ($hasMore && $page > 100) {
                return new WP_Error('me_connections_failed', __('Your connections exceed the supported loading limit.', 'wicket-acc'), ['status' => 502]);
            }
        } while ($hasMore);

        return $all;
    }

    /**
     * Flat pagination meta from an MDP response. MDP nests page details under
     * meta.page; the flat keys predate that shape and stay as a fallback.
     *
     * @return array{total: int, total_pages: int, per_page: int, current_page: int}
     */
    private function pageMeta(array $rawMeta): array
    {
        $page = is_array($rawMeta['page'] ?? null) ? $rawMeta['page'] : [];

        return [
            'total' => (int) ($page['total_items'] ?? $rawMeta['total'] ?? 0),
            'total_pages' => (int) ($page['total_pages'] ?? $rawMeta['total_pages'] ?? 0),
            'per_page' => (int) ($page['size'] ?? $rawMeta['per_page'] ?? 0),
            'current_page' => (int) ($page['number'] ?? $rawMeta['current_page'] ?? 0),
        ];
    }

    /**
     * Ransack org-index search. Type filters go to the org index only — the
     * Searchkick search endpoint silently returns zero rows for them (M0).
     *
     * @param array<int, string> $allowedTypes Settings org types; blank list means all.
     * @param array<int, string> $clientTypes  Client filter, intersected with the allowed list.
     * @return array{results: array, meta: array}|WP_Error
     */
    public function searchOrganizations(string $term, int $page, array $allowedTypes, array $clientTypes = [], string $membershipFilter = Settings::MODE_ALL): array|WP_Error
    {
        $client = $this->client();

        if (!$client) {
            return new WP_Error('me_client_unavailable', __('The MDP client is unavailable.', 'wicket-acc'));
        }

        $types = $this->intersectTypes($allowedTypes, $clientTypes);

        // A client filter disjoint from the allowed list matches nothing; it
        // must never widen the query back to all types.
        if ($allowedTypes !== [] && $types === []) {
            return ['results' => [], 'meta' => []];
        }

        $query = [
            'filter' => ['legal_name_en_cont' => $term],
            'fields' => ['organizations' => 'legal_name_en,type,membership_status'],
            'include' => 'addresses',
            'page' => ['number' => $page, 'size' => 10],
        ];

        if ($types !== []) {
            $query['filter']['type_in'] = $types;
        }

        try {
            $response = $client->get('organizations', ['query' => $this->orgSearchQueryString($query)]);
        } catch (\Throwable $e) {
            error_log('[wicket-acc manage-employer] search failed: ' . $e->getMessage());

            return new WP_Error('me_search_failed', __('The organization search is temporarily unavailable.', 'wicket-acc'), ['status' => 502]);
        }

        $results = [];

        foreach (($response['data'] ?? []) as $row) {
            $uuid = (string) ($row['id'] ?? '');

            $results[] = [
                'uuid' => $uuid,
                'legal_name' => (string) ($row['attributes']['legal_name_en'] ?? ''),
                'type' => (string) ($row['attributes']['type'] ?? ''),
                'membership_status' => (string) ($row['attributes']['membership_status'] ?? ''),
                'addresses' => $this->addressesForUuid(is_array($response) ? $response : [], $uuid),
            ];
        }

        // Same 'Active' exact compare as the list post-filter; empty or unknown
        // counts as not active.
        if ($membershipFilter !== Settings::MODE_ALL) {
            $wantActive = $membershipFilter === Settings::MODE_ACTIVE;
            $kept = [];

            foreach ($results as $row) {
                if ((($row['membership_status'] ?? '') === 'Active') === $wantActive) {
                    $kept[] = $row;
                }
            }

            $results = $kept;
        }

        return [
            'results' => $results,
            'meta' => $this->pageMeta(is_array($response['meta'] ?? null) ? $response['meta'] : []),
        ];
    }

    /**
     * Org search queries go out as a pre-built string. Guzzle serializes
     * numeric arrays as filter[type_in][0]=x, which Rack parses as a hash, so
     * ransack's in-predicate silently matches nothing (the M0 "unknown filter
     * returns zero rows" trap in a new shape). Rails only reads the bare []
     * form as a list, and Guzzle cannot emit it. Brackets stay literal;
     * values are RFC 3986 encoded.
     *
     * @param array<string, mixed> $query
     */
    private function orgSearchQueryString(array $query): string
    {
        $parts = [];

        $flatten = static function (string $prefix, mixed $value) use (&$flatten, &$parts): void {
            if (is_array($value)) {
                foreach ($value as $key => $item) {
                    $suffix = is_int($key) ? '[]' : '[' . $key . ']';
                    $flatten($prefix . $suffix, $item);
                }

                return;
            }

            $parts[] = $prefix . '=' . rawurlencode((string) $value);
        };

        foreach ($query as $key => $value) {
            $flatten($key, $value);
        }

        return implode('&', $parts);
    }

    /**
     * Address records from a JSONAPI `included` payload, matched to one org.
     *
     * @return array<int, array>
     */
    private function addressesForUuid(array $response, string $orgUuid): array
    {
        $addresses = [];

        foreach (($response['included'] ?? []) as $row) {
            if (!is_array($row) || ($row['type'] ?? '') !== 'addresses') {
                continue;
            }

            $ownerUuid = (string) ($row['relationships']['organization']['data']['id'] ?? '');

            if ($ownerUuid !== $orgUuid) {
                continue;
            }

            $addresses[] = is_array($row['attributes'] ?? null) ? $row['attributes'] : [];
        }

        return $addresses;
    }

    /**
     * Org uuids behind every active employer connection.
     * Drives the connection cap on add and create.
     *
     * @return array<int, string>|WP_Error
     */
    public function activeEmployerOrgUuids(string $personUuid): array|WP_Error
    {
        $connections = $this->activeEmployerConnections($personUuid);

        if (is_wp_error($connections)) {
            return $connections;
        }

        $uuids = [];

        foreach ($connections as $row) {
            $uuid = $this->connectionOrgUuid($row);

            if ($uuid !== '') {
                $uuids[$uuid] = true;
            }
        }

        return array_keys($uuids);
    }

    /**
     * Add an employer card: create one connection per selected relationship type.
     *
     * Card equals organization, so an existing active connection to the same
     * org is an idempotent no-op. Creates run sequentially with per-type
     * failure reporting because MDP has no uniqueness on person+org+type and
     * would happily return 201 for every duplicate.
     *
     * @param array<int, string> $relationshipTypes Settings-provided types; never request data.
     * @return array{created: array<int, string>, skipped_existing: bool, errors: array<int, string>}|WP_Error
     */
    public function addEmployer(string $personUuid, string $orgUuid, array $relationshipTypes): array|WP_Error
    {
        $connectionService = $this->connectionService();

        if (!$connectionService) {
            return new WP_Error('me_client_unavailable', __('The MDP client is unavailable.', 'wicket-acc'));
        }

        $relationshipTypes = $this->creatableTypes($relationshipTypes);

        if ($relationshipTypes === []) {
            return new WP_Error('me_no_relationship_types', __('No creatable relationship types are configured for this block.', 'wicket-acc'));
        }

        $lockKey = md5($personUuid . '|' . $orgUuid);

        $lockValue = $this->acquireMutationLock($lockKey);

        if ($lockValue === null) {
            return new WP_Error('me_busy', __('An update to this employer is already in progress. Try again in a moment.', 'wicket-acc'), ['status' => 429]);
        }

        try {
            $active = $connectionService->getActivePersonOrganizationConnections($personUuid, $orgUuid);

            if (is_wp_error($active)) {
                return $active;
            }

            if ($active !== []) {
                return ['created' => [], 'skipped_existing' => true, 'errors' => []];
            }

            $created = [];
            $errors = [];

            foreach ($relationshipTypes as $type) {
                $payload = $connectionService->buildConnectionPayload($personUuid, $orgUuid, 'person_to_organization', $type);

                if (is_wp_error($payload)) {
                    $errors[] = $payload->get_error_message();

                    continue;
                }

                $result = $connectionService->createConnection($payload);

                if (is_wp_error($result)) {
                    $errors[] = $result->get_error_message();

                    continue;
                }

                $created[] = $type;
            }

            return [
                'created' => $created,
                'skipped_existing' => false,
                'errors' => $errors,
            ];
        } finally {
            $this->releaseMutationLock($lockKey, $lockValue);
        }
    }

    /**
     * End every active connection between the person and one organization.
     *
     * Delegates to the WicketORM service so protected types survive and the
     * end dates follow the shared UTC/MDP-timezone rules.
     *
     * @return array{ended: array<int, string>, errors: array<string, string>}|WP_Error
     */
    public function endEmployer(string $personUuid, string $orgUuid, ?string $endsAtIso = null): array|WP_Error
    {
        $connectionService = $this->connectionService();

        if (!$connectionService) {
            return new WP_Error('me_client_unavailable', __('The MDP client is unavailable.', 'wicket-acc'));
        }

        return $connectionService->endAllActivePersonOrganizationConnections($personUuid, $orgUuid, self::PROTECTED_TYPES, $endsAtIso);
    }

    /**
     * Create an organization after a server-side duplicate check, then the
     * caller connects the person with the settings relationship types.
     *
     * The type never comes from the client alone: a single configured type is
     * applied server-side, and with several the client value must sit inside
     * the configured list.
     *
     * @param array<int, string> $allowedTypes Settings org types (create_org_types falling back to org_types).
     * @return array{uuid: string, duplicate: bool}|WP_Error
     */
    public function createOrganization(string $name, string $clientType, array $allowedTypes): array|WP_Error
    {
        $client = $this->client();

        if (!$client) {
            return new WP_Error('me_client_unavailable', __('The MDP client is unavailable.', 'wicket-acc'));
        }

        $name = trim($name);

        if ($name === '') {
            return new WP_Error('me_org_name_required', __('An organization name is required.', 'wicket-acc'), ['status' => 400]);
        }

        $allowed = $this->typeList($allowedTypes);

        if ($allowed === []) {
            return new WP_Error('me_org_type_unavailable', __('No organization types are configured for this block.', 'wicket-acc'), ['status' => 400]);
        }

        if (count($allowed) === 1) {
            $type = $allowed[0];
        } else {
            $candidate = sanitize_key($clientType);

            if ($candidate === '' || !in_array($candidate, array_map('strtolower', $allowed), true)) {
                return new WP_Error('me_org_type_invalid', __('Pick one of the configured organization types.', 'wicket-acc'), ['status' => 400]);
            }

            $type = $candidate;
        }

        $lockKey = 'org-' . md5(strtolower($name) . '|' . $type);

        $lockValue = $this->acquireMutationLock($lockKey);

        if ($lockValue === null) {
            return new WP_Error('me_busy', __('An organization with this name is already being created.', 'wicket-acc'), ['status' => 429]);
        }

        try {
            $duplicate = $this->findDuplicateOrganization($name, $type);

            if (is_wp_error($duplicate)) {
                return $duplicate;
            }

            if ($duplicate !== '') {
                return ['uuid' => $duplicate, 'duplicate' => true];
            }

            try {
                $response = $client->post('organizations', [
                    'json' => [
                        'data' => [
                            'type' => 'organizations',
                            'attributes' => [
                                'legal_name' => $name,
                                'legal_name_en' => $name,
                                'type' => $type,
                            ],
                        ],
                    ],
                ]);
            } catch (\Throwable $e) {
                error_log('[wicket-acc manage-employer] org create failed: ' . $e->getMessage());

                return new WP_Error('me_org_create_failed', __('The organization could not be created.', 'wicket-acc'), ['status' => 502]);
            }

            $uuid = (string) ($response['data']['id'] ?? '');

            if ($uuid === '') {
                return new WP_Error('me_org_create_failed', __('The MDP response carried no organization uuid.', 'wicket-acc'), ['status' => 502]);
            }

            return ['uuid' => $uuid, 'duplicate' => false];
        } finally {
            $this->releaseMutationLock($lockKey, $lockValue);
        }
    }

    /**
     * Point the person's primary_organization_id at one org, then verify by
     * re-read. A flag-off tenant answers 200 while changing nothing, so the
     * re-read is the only honest success signal.
     *
     * @return true|WP_Error
     */
    public function setPrimary(string $personUuid, string $orgUuid): bool|WP_Error
    {
        $client = $this->client();

        if (!$client) {
            return new WP_Error('me_client_unavailable', __('The MDP client is unavailable.', 'wicket-acc'));
        }

        try {
            $client->patch('people/' . rawurlencode($personUuid), [
                'json' => [
                    'data' => [
                        'type' => 'people',
                        'id' => $personUuid,
                        'attributes' => ['primary_organization_id' => $orgUuid],
                    ],
                ],
            ]);
        } catch (\Throwable $e) {
            error_log('[wicket-acc manage-employer] primary write failed: ' . $e->getMessage());

            return new WP_Error('me_primary_write_failed', __('The primary organization could not be saved.', 'wicket-acc'), ['status' => 502]);
        }

        // Bounded re-read: the fallback worker runs async, but the PATCH echoes
        // synchronously on flag-on tenants. Three tries cover a slow echo.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            if ($attempt > 0) {
                sleep(1);
            }

            $primary = $this->fetchPrimaryUuid($personUuid);

            if (is_wp_error($primary)) {
                return $primary;
            }

            if ($primary === $orgUuid) {
                return true;
            }
        }

        return new WP_Error(
            'me_primary_not_applied',
            __('The MDP accepted the request but the primary organization did not change. The tenant flag is likely off.', 'wicket-acc')
        );
    }

    /**
     * True when the uuid appears in the person's own connection list as the
     * org side of an ACTIVE person_to_organization connection.
     *
     * @param array<int, array> $connections
     */
    public function ownsActiveConnection(array $connections, string $personUuid, string $connectionUuid, string $orgUuid): bool
    {
        foreach ($connections as $row) {
            if (($row['id'] ?? '') !== $connectionUuid) {
                continue;
            }

            // Absent attribute is fine: the index query already filtered by
            // connection type. Present-but-different means a foreign row.
            $connectionType = (string) ($row['attributes']['connection_type'] ?? '');

            if ($connectionType !== '' && $connectionType !== 'person_to_organization') {
                continue;
            }

            if ($this->connectionOrgUuid($row) !== $orgUuid) {
                continue;
            }

            return $this->connectionIsActive($row) && $this->connectionIsPersonSide($row, $personUuid);
        }

        return false;
    }

    /**
     * True when an ACTIVE connection row in the list points at the org.
     *
     * @param array<int, array> $connections
     */
    public function listHasOrg(array $connections, string $orgUuid): bool
    {
        foreach ($connections as $row) {
            if ($this->connectionOrgUuid($row) === $orgUuid && $this->connectionIsActive($row)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Latest starts_at among the person's active connections to one org.
     * Ending ends every active connection of the org at once, so the end date
     * must clear the newest start or the newest connection gets ends_at <
     * starts_at and MDP rejects the write.
     *
     * @param array<int, array> $connections
     */
    public function latestActiveStartForOrg(array $connections, string $orgUuid): string
    {
        $latest = '';

        foreach ($connections as $row) {
            if ($this->connectionOrgUuid($row) !== $orgUuid || !$this->connectionIsActive($row)) {
                continue;
            }

            $startsAt = (string) ($row['attributes']['starts_at'] ?? '');

            if ($startsAt === '') {
                continue;
            }

            if ($latest === '' || strtotime($startsAt) > strtotime($latest)) {
                $latest = $startsAt;
            }
        }

        return $latest;
    }

    private function connectionIsActive(array $row): bool
    {
        $endsAt = (string) ($row['attributes']['ends_at'] ?? '');

        return $endsAt === '' || strtotime($endsAt) > time();
    }

    /**
     * One organization's type, for allow-list checks on candidate adds.
     */
    public function fetchOrgType(string $orgUuid): string|WP_Error
    {
        $client = $this->client();

        if (!$client) {
            return new WP_Error('me_client_unavailable', __('The MDP client is unavailable.', 'wicket-acc'));
        }

        try {
            $response = $client->get('organizations/' . rawurlencode($orgUuid), [
                'query' => ['fields' => ['organizations' => 'type']],
            ]);
        } catch (\Throwable $e) {
            error_log('[wicket-acc manage-employer] org lookup failed: ' . $e->getMessage());

            return new WP_Error('me_org_lookup_failed', __('That organization could not be verified.', 'wicket-acc'), ['status' => 502]);
        }

        $data = $response['data'] ?? null;

        if (!is_array($data) || ($data['id'] ?? '') === '') {
            // A lookup without an id is a missing org, not a typeless one;
            // returning '' here would read as "exists, typeless".
            return new WP_Error('me_org_not_found', __('That organization does not exist.', 'wicket-acc'), ['status' => 404]);
        }

        return (string) ($data['attributes']['type'] ?? '');
    }

    /**
     * Relationship types the block may create: the settings selection minus
     * protected types, compared with hyphen and underscore treated as one so
     * a hyphenated tenant slug cannot slip past the company_admin guard.
     *
     * @param array<int, string> $types
     * @return array<int, string>
     */
    public function creatableTypes(array $types): array
    {
        $protected = array_map(
            static fn (string $type): string => str_replace(['-', ' '], '_', strtolower($type)),
            self::PROTECTED_TYPES
        );

        return array_values(array_filter(
            $this->slugList($types),
            static fn (string $type): bool => !in_array(str_replace('-', '_', $type), $protected, true)
        ));
    }

    /**
     * Client type filter intersected with the allowed list. An empty allowed
     * list means all types; an empty client filter means the whole allowed
     * list — never everything. A disjoint intersection returns empty and the
     * search route answers no results.
     *
     * @param array<int, string> $allowedTypes
     * @param array<int, string> $clientTypes
     * @return array<int, string>
     */
    public function intersectTypes(array $allowedTypes, array $clientTypes): array
    {
        $allowed = $this->typeList($allowedTypes);

        if ($allowed === []) {
            return $this->slugList($clientTypes);
        }

        if ($clientTypes === []) {
            return $allowed;
        }

        return array_values(array_intersect($allowed, $this->typeList($clientTypes)));
    }

    /**
     * One page of the person's own connections, person-to-organization only.
     *
     * @param array<string, mixed> $extraFilters Ransack filter keys merged over the connection-type filter.
     * @return array{data: array, meta: array}|WP_Error
     */
    private function fetchConnectionsPage(string $personUuid, int $page, int $perPage, array $extraFilters = [], string $sort = '-created_at'): array|WP_Error
    {
        $client = $this->client();

        if (!$client) {
            return new WP_Error('me_client_unavailable', __('The MDP client is unavailable.', 'wicket-acc'));
        }

        try {
            $response = $client->get('people/' . rawurlencode($personUuid) . '/connections', [
                'query' => [
                    'filter' => array_merge(['connection_type_eq' => 'person_to_organization'], $extraFilters),
                    'sort' => $sort,
                    'page' => ['number' => $page, 'size' => $perPage],
                ],
            ]);
        } catch (\Throwable $e) {
            error_log('[wicket-acc manage-employer] connections fetch failed: ' . $e->getMessage());

            return new WP_Error('me_connections_failed', __('Your connections could not be loaded.', 'wicket-acc'), ['status' => 502]);
        }

        if (!isset($response['data']) || !is_array($response['data'])) {
            return new WP_Error('me_connections_failed', __('The MDP response carried no connection list.', 'wicket-acc'));
        }

        return [
            'data' => $response['data'],
            'meta' => is_array($response['meta'] ?? null) ? $response['meta'] : [],
        ];
    }

    /**
     * One page of the person's own connections, person-to-organization only.
     *
     * @return array{data: array, meta: array}|WP_Error
     */
    private function fetchConnections(string $personUuid, int $page, int $perPage): array|WP_Error
    {
        return $this->fetchConnectionsPage($personUuid, $page, $perPage);
    }

    /**
     * Organization details for the state payload, scoped to what the block
     * settings display. One fetch per uuid: `filter[id_in]` is not an M0-verified
     * index filter, and unknown filters silently return zero rows there.
     * A failed org fetch degrades that row to "Unknown employer" instead of
     * failing the whole state read; fetchOrg logs the failure.
     *
     * @param array<int, string> $uuids
     * @param array{display_org_type: bool, display_org_address: bool} $settings
     * @return array<string, array>
     */
    private function fetchOrgs(array $uuids, array $settings): array
    {
        $orgs = [];

        foreach ($uuids as $uuid) {
            $org = $this->fetchOrg($uuid, $settings);

            if (is_wp_error($org) || $org === null) {
                continue;
            }

            $orgs[$uuid] = $org;
        }

        return $orgs;
    }

    /**
     * @return array{uuid: string, legal_name: string, type?: string, addresses?: array}|null|WP_Error null when the org no longer exists.
     */
    private function fetchOrg(string $uuid, array $settings): array|WP_Error|null
    {
        $client = $this->client();

        if (!$client) {
            return new WP_Error('me_client_unavailable', __('The MDP client is unavailable.', 'wicket-acc'));
        }

        $fields = ['legal_name_en', 'membership_status'];

        if (!empty($settings['display_org_type'])) {
            $fields[] = 'type';
        }

        $query = ['fields' => ['organizations' => implode(',', $fields)]];

        if (!empty($settings['display_org_address'])) {
            $query['include'] = 'addresses';
        }

        try {
            $response = $client->get('organizations/' . rawurlencode($uuid), ['query' => $query]);
        } catch (\Throwable $e) {
            error_log('[wicket-acc manage-employer] org fetch failed: ' . $e->getMessage());

            return new WP_Error('me_orgs_failed', __('Organization details could not be loaded.', 'wicket-acc'), ['status' => 502]);
        }

        $attributes = $response['data']['attributes'] ?? null;

        if (!is_array($attributes)) {
            return null;
        }

        $org = [
            'uuid' => (string) ($response['data']['id'] ?? $uuid),
            'legal_name' => (string) ($attributes['legal_name_en'] ?? ''),
            'membership_status' => (string) ($attributes['membership_status'] ?? ''),
        ];

        if (!empty($settings['display_org_type'])) {
            $org['type'] = (string) ($attributes['type'] ?? '');
        }

        if (!empty($settings['display_org_address'])) {
            $org['addresses'] = $this->includedAddressesFor(is_array($response) ? $response : [], $uuid);
        }

        return $org;
    }

    /**
     * Address records under a JSONAPI `included` payload, matched to one org.
     *
     * @return array<int, array>
     */
    private function includedAddressesFor(array $response, string $orgUuid): array
    {
        $addresses = [];

        foreach (($response['included'] ?? []) as $row) {
            if (($row['type'] ?? '') !== 'addresses') {
                continue;
            }

            $ownerUuid = (string) ($row['relationships']['organization']['data']['id'] ?? '');

            if ($ownerUuid !== $orgUuid) {
                continue;
            }

            $addresses[] = $row['attributes'] ?? [];
        }

        return $addresses;
    }

    /**
     * @return string|WP_Error The primary organization uuid, empty string when unset.
     */
    private function fetchPrimaryUuid(string $personUuid): string|WP_Error
    {
        $client = $this->client();

        if (!$client) {
            return new WP_Error('me_client_unavailable', __('The MDP client is unavailable.', 'wicket-acc'));
        }

        try {
            $response = $client->get('people/' . rawurlencode($personUuid), [
                'query' => ['include' => 'primary_organization'],
            ]);
        } catch (\Throwable $e) {
            error_log('[wicket-acc manage-employer] primary read failed: ' . $e->getMessage());

            return new WP_Error('me_primary_read_failed', __('The primary organization could not be read.', 'wicket-acc'), ['status' => 502]);
        }

        return (string) ($response['data']['relationships']['primary_organization']['data']['id'] ?? '');
    }

    /**
     * Duplicate probe on the org index: substring fetch, exact compare. The
     * ransack eq predicate is case-sensitive and unverified, so the honest
     * check is contains + PHP-side exact match; the walk pages through every
     * hit because an exact match may sit past the first page.
     */
    private function findDuplicateOrganization(string $name, string $type): string|WP_Error
    {
        $client = $this->client();

        if (!$client) {
            return new WP_Error('me_client_unavailable', __('The MDP client is unavailable.', 'wicket-acc'));
        }

        $needle = $this->lowerLabel(trim($name));
        $page = 1;

        do {
            try {
                $response = $client->get('organizations', [
                    'query' => [
                        'filter' => [
                            'legal_name_en_cont' => $name,
                            'type_eq' => $type,
                        ],
                        'fields' => ['organizations' => 'legal_name_en,type'],
                        'page' => ['number' => $page, 'size' => self::DUPLICATE_PAGE_SIZE],
                    ],
                ]);
            } catch (\Throwable $e) {
                error_log('[wicket-acc manage-employer] duplicate check failed: ' . $e->getMessage());

                return new WP_Error('me_org_duplicate_check_failed', __('The duplicate check could not run.', 'wicket-acc'), ['status' => 502]);
            }

            foreach (($response['data'] ?? []) as $row) {
                $existing = $this->lowerLabel(trim((string) ($row['attributes']['legal_name_en'] ?? '')));

                if ($existing !== '' && $existing === $needle) {
                    return (string) ($row['id'] ?? '');
                }
            }

            $totalPages = $this->pageMeta(is_array($response['meta'] ?? null) ? $response['meta'] : [])['total_pages'];
            $hasMore = ($response['data'] ?? []) !== [] && ($totalPages > 0 ? $page < $totalPages : count($response['data']) === self::DUPLICATE_PAGE_SIZE);
            $page++;

            // Fail closed: creating past an unfinished check could mint a
            // duplicate org, which no retry can clean up.
            if ($hasMore && $page > self::DUPLICATE_PAGE_CAP) {
                error_log('[wicket-acc manage-employer] duplicate check exhausted after ' . self::DUPLICATE_PAGE_CAP . ' pages of ' . self::DUPLICATE_PAGE_SIZE);

                return new WP_Error('me_org_duplicate_check_exhausted', __('The duplicate check could not finish; try a more specific name.', 'wicket-acc'), ['status' => 503]);
            }
        } while ($hasMore);

        return '';
    }

    /**
     * @param array<int, array> $rows
     * @return array<int, array>
     */
    private function filterByRelationshipStatus(array $rows, string $status): array
    {
        if ($status === Settings::MODE_ALL) {
            return $rows;
        }

        $wantActive = $status === Settings::MODE_ACTIVE;

        return array_values(array_filter($rows, static function (array $row) use ($wantActive): bool {
            $endsAt = (string) ($row['attributes']['ends_at'] ?? '');
            $active = $endsAt === '' || strtotime($endsAt) > time();

            return $active === $wantActive;
        }));
    }

    /**
     * The org side of a connection record, across the two relationship shapes
     * the MDP serializes (`to` on writes, `organization` on indexes).
     */
    private function connectionOrgUuid(array $row): string
    {
        $relationships = $row['relationships'] ?? [];

        foreach (['to', 'organization'] as $key) {
            $candidate = (string) ($relationships[$key]['data']['id'] ?? '');

            if ($candidate !== '') {
                return $candidate;
            }
        }

        return '';
    }

    private function connectionIsPersonSide(array $row, string $personUuid): bool
    {
        $relationships = $row['relationships'] ?? [];
        $from = (string) ($relationships['from']['data']['id'] ?? $relationships['person']['data']['id'] ?? '');

        return $from === $personUuid;
    }

    /**
     * @param array<int, string> $types
     * @return array<int, string>
     */
    private function slugList(array $types): array
    {
        return array_values(array_unique(array_filter(array_map(
            static fn ($type): string => sanitize_key((string) $type),
            $types
        ))));
    }

    /**
     * Settings-supplied type values, case-preserving: MDP type filters must
     * match the stored values exactly, and slugList's lowercase would silently
     * empty the result for mixed-case slugs.
     *
     * @param array<int, string> $types
     * @return array<int, string>
     */
    private function typeList(array $types): array
    {
        return array_values(array_unique(array_filter(array_map(
            static fn ($type): string => trim((string) $type),
            $types
        ))));
    }

    private function lowerLabel(string $value): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }

    /**
     * Atomic per-person/org (or per-name) mutation lock. add_option fails
     * when the row exists, which no transient or cache primitive guarantees
     * across the object-cache configurations this stack runs. Option rows
     * come back as strings on a cache-cold request, so freshness must be
     * checked with numeric parsing, never is_int(). Values are
     * "timestamp:token" pairs: the token makes the guarded takeover and the
     * guarded release compare-and-set, so two racing requests cannot both
     * win a stale lock or delete a successor's lock.
     *
     * @return string|null The stored lock value on success, null when busy.
     */
    private function acquireMutationLock(string $key): ?string
    {
        $option = 'wicket_acc_me_lock_' . $key;
        $token = wp_generate_password(24, false);
        $next = time() . ':' . $token;
        $existing = get_option($option);

        if ($existing === false) {
            return add_option($option, $next, '', false) ? $next : null;
        }

        $existingValue = is_scalar($existing) ? (string) $existing : '';
        $lockTime = (string) (explode(':', $existingValue, 2)[0] ?? '');

        if (ctype_digit($lockTime) && (time() - (int) $lockTime) < 30) {
            return null;
        }

        return $this->compareAndSetLock($option, $existingValue, $next) ? $next : null;
    }

    private function releaseMutationLock(string $key, string $lockValue): void
    {
        global $wpdb;

        // Deleting only our exact value cannot clobber a lock that was taken
        // over by a newer request while this one was still running.
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
            'wicket_acc_me_lock_' . $key,
            $lockValue
        ));

        wp_cache_delete('wicket_acc_me_lock_' . $key, 'options');
        wp_cache_delete('alloptions', 'options');
    }

    /**
     * Single-statement guarded write so only one racing request converts a
     * stale lock into its own; a plain get-then-update lets both win.
     */
    private function compareAndSetLock(string $option, string $expected, string $next): bool
    {
        global $wpdb;

        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
            $next,
            $option,
            $expected
        ));

        if (!$updated) {
            return false;
        }

        wp_cache_delete($option, 'options');
        wp_cache_delete('alloptions', 'options');

        return true;
    }

    private function client(): ?Client
    {
        if ($this->client instanceof Client) {
            return $this->client;
        }

        if ($this->resolvedClient instanceof Client) {
            return $this->resolvedClient;
        }

        $client = \WACC()->Mdp()->initClient();

        if ($client instanceof Client) {
            $this->resolvedClient = $client;
        }

        return $client instanceof Client ? $client : null;
    }

    private function connectionService(): ?ConnectionService
    {
        if ($this->connections instanceof ConnectionService) {
            return $this->connections;
        }

        if (!class_exists(ConnectionService::class)) {
            return null;
        }

        return new ConnectionService();
    }
}
