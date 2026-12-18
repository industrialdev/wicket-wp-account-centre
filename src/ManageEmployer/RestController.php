<?php

declare(strict_types=1);

namespace WicketAcc\ManageEmployer;

// No direct access
defined('ABSPATH') || exit;

use WP_Error;

/**
 * REST routes for the manage-employer block.
 *
 * Namespace wicket-acc/v1/manage-employer. This layer is the only
 * authorization boundary: the shared MDP client authorizes as the settings
 * service person, so every route re-proves identity (logged-in member with a
 * person uuid, no guest-payment session, no active user switch on mutations)
 * and re-verifies the embedded signed settings before touching MDP.
 *
 * Permission callbacks fail closed. Capabilities are never consulted: WP
 * roles sync from MDP only at login and lag reality.
 *
 * @see atlas://plans/feature-acc-manage-employer-block.md
 */
final class RestController
{
    public const NAMESPACE_URI = 'wicket-acc/v1/manage-employer';

    private const SEARCH_MIN_CHARS = 3;
    private const SEARCH_PAGE_CAP = 50;
    private const SEARCH_PAGE_SIZE = 10;

    /**
     * Per-user request windows (count => window seconds).
     */
    private const RATE_SEARCH = [60 => 60];
    private const RATE_MUTATE = [10 => 600];
    private const RATE_CREATE_ORG = [5 => 3600];
    private const RATE_STATE = [120 => 60];

    /**
     * Max active employer connections before create/add is refused.
     */
    private const MAX_ACTIVE_CONNECTIONS = 100;

    public function __construct(private ?Service $service = null) {}

    /**
     * Register all routes. Hooked on rest_api_init.
     */
    public function registerRoutes(): void
    {
        register_rest_route(self::NAMESPACE_URI, '/state', [
            'methods' => 'GET',
            'permission_callback' => fn (): bool => $this->canRead(),
            'callback' => [$this, 'handleState'],
            'args' => [
                'page' => ['type' => 'integer', 'default' => 1, 'sanitize_callback' => 'absint'],
                'tab' => ['type' => 'string', 'default' => 'current', 'enum' => ['current', 'past']],
                'settings' => ['type' => 'string', 'required' => true],
                'settings_token' => ['type' => 'string', 'required' => true],
            ],
        ]);

        register_rest_route(self::NAMESPACE_URI, '/search', [
            'methods' => 'GET',
            'permission_callback' => fn (): bool => $this->canRead(),
            'callback' => [$this, 'handleSearch'],
            'args' => [
                'q' => ['type' => 'string', 'required' => true],
                'page' => ['type' => 'integer', 'default' => 1, 'sanitize_callback' => 'absint'],
                'type' => ['type' => 'string'],
                'settings' => ['type' => 'string', 'required' => true],
                'settings_token' => ['type' => 'string', 'required' => true],
            ],
        ]);

        register_rest_route(self::NAMESPACE_URI, '/relationships', [
            'methods' => 'POST',
            'permission_callback' => fn (): bool => $this->canMutate(),
            'callback' => [$this, 'handleAddRelationship'],
            'args' => [
                'org_uuid' => ['type' => 'string', 'required' => true],
                'settings' => ['type' => 'string', 'required' => true],
                'settings_token' => ['type' => 'string', 'required' => true],
            ],
        ]);

        register_rest_route(self::NAMESPACE_URI, '/relationships/(?P<uuid>[A-Za-z0-9-]+)', [
            'methods' => 'PATCH',
            'permission_callback' => fn (): bool => $this->canMutate(),
            'callback' => [$this, 'handleEndRelationship'],
            'args' => [
                'uuid' => ['type' => 'string', 'required' => true],
                'org_uuid' => ['type' => 'string', 'required' => true],
                'end_date' => ['type' => 'string'],
                'settings' => ['type' => 'string', 'required' => true],
                'settings_token' => ['type' => 'string', 'required' => true],
            ],
        ]);

        register_rest_route(self::NAMESPACE_URI, '/organizations', [
            'methods' => 'POST',
            'permission_callback' => fn (): bool => $this->canMutate(),
            'callback' => [$this, 'handleCreateOrganization'],
            'args' => [
                'name' => ['type' => 'string', 'required' => true],
                'org_type' => ['type' => 'string'],
                'settings' => ['type' => 'string', 'required' => true],
                'settings_token' => ['type' => 'string', 'required' => true],
            ],
        ]);

        register_rest_route(self::NAMESPACE_URI, '/primary', [
            'methods' => 'PATCH',
            'permission_callback' => fn (): bool => $this->canMutate(),
            'callback' => [$this, 'handleSetPrimary'],
            'args' => [
                'org_uuid' => ['type' => 'string', 'required' => true],
                'settings' => ['type' => 'string', 'required' => true],
                'settings_token' => ['type' => 'string', 'required' => true],
            ],
        ]);
    }

    /**
     * GET state: connections, org details, primary uuid. Never cached.
     */
    public function handleState(\WP_REST_Request $request): \WP_REST_Response
    {
        $guard = $this->settings($request);

        if (is_wp_error($guard)) {
            return $this->error($guard);
        }

        // One state read amplifies to several MDP calls, so it is limited too,
        // just far above what the block's own retry backoff can spend.
        $limited = $this->rateLimit('state', self::RATE_STATE);

        if (is_wp_error($limited)) {
            return $this->error($limited);
        }

        $state = $this->service()->getState(
            $this->personUuid(),
            (string) $request->get_param('tab'),
            max(1, absint($request->get_param('page'))),
            $guard
        );

        if (is_wp_error($state)) {
            return $this->error($state);
        }

        return $this->response($state, 200, true);
    }

    /**
     * GET search: debounced org search, hard page cap, per-user rate limit.
     */
    public function handleSearch(\WP_REST_Request $request): \WP_REST_Response
    {
        $guard = $this->settings($request);

        if (is_wp_error($guard)) {
            return $this->error($guard);
        }

        $term = sanitize_text_field((string) $request->get_param('q'));

        if (mb_strlen($term) < self::SEARCH_MIN_CHARS) {
            return $this->error(new WP_Error(
                'me_search_term_short',
                sprintf(
                    /* translators: %d: minimum number of characters. */
                    __('The search term needs at least %d characters.', 'wicket-acc'),
                    self::SEARCH_MIN_CHARS
                ),
                ['status' => 400]
            ));
        }

        $limited = $this->rateLimit('search', self::RATE_SEARCH);

        if (is_wp_error($limited)) {
            return $this->error($limited);
        }

        $page = min(self::SEARCH_PAGE_CAP, max(1, absint($request->get_param('page'))));

        $typeParam = $request->get_param('type');
        $clientTypes = is_string($typeParam)
            ? array_filter(array_map('sanitize_key', explode(',', $typeParam)))
            : array_filter(array_map('sanitize_key', (array) $typeParam));

        $results = $this->service()->searchOrganizations($term, $page, $guard['org_types'], $clientTypes, $guard['display_membership_status_filter']);

        if (is_wp_error($results)) {
            return $this->error($results);
        }

        return $this->response($results, 200, true);
    }

    /**
     * POST relationships: add an employer card.
     */
    public function handleAddRelationship(\WP_REST_Request $request): \WP_REST_Response
    {
        $guard = $this->settings($request);

        if (is_wp_error($guard)) {
            return $this->error($guard);
        }

        // Story 3.5 keys read-only on the relationship filter; the membership filter
        // only narrows rows and never locks the block.
        if ($guard['relationship_status_filter'] === Settings::MODE_INACTIVE) {
            return $this->error(new WP_Error('me_read_only', __('This block is in read-only mode.', 'wicket-acc'), ['status' => 403]));
        }

        $personUuid = $this->personUuid();
        $orgUuid = sanitize_text_field((string) $request->get_param('org_uuid'));

        if (!wp_is_uuid($orgUuid)) {
            return $this->error(new WP_Error('me_org_invalid', __('That organization id is malformed.', 'wicket-acc'), ['status' => 400]));
        }

        // The limiter burns the member's mutation budget, so it runs only after
        // the free local checks, not before them.
        $limited = $this->rateLimit('mutate', self::RATE_MUTATE);

        if (is_wp_error($limited)) {
            return $this->error($limited);
        }

        $capError = $this->connectionCapError($personUuid);

        if (is_wp_error($capError)) {
            return $this->error($capError);
        }

        $allowed = $this->verifyOrgAllowed($orgUuid, $guard);

        if (is_wp_error($allowed)) {
            return $this->error($allowed);
        }

        $result = $this->service()->addEmployer($personUuid, $orgUuid, $guard['relationship_types_on_create']);

        if (is_wp_error($result)) {
            return $this->error($result);
        }

        return $this->response($result, $result['errors'] === [] ? 200 : 207);
    }

    /**
     * PATCH relationships/{uuid}: end the employer card. The uuid must sit in
     * the person's own connection list; the end date is computed server-side.
     */
    public function handleEndRelationship(\WP_REST_Request $request): \WP_REST_Response
    {
        $guard = $this->settings($request);

        if (is_wp_error($guard)) {
            return $this->error($guard);
        }

        if (!empty($guard['hide_end_button'])) {
            return $this->error(new WP_Error('me_end_disabled', __('Ending is disabled for this block.', 'wicket-acc'), ['status' => 403]));
        }

        if ($guard['relationship_status_filter'] === Settings::MODE_INACTIVE) {
            return $this->error(new WP_Error('me_read_only', __('This block is in read-only mode.', 'wicket-acc'), ['status' => 403]));
        }

        $personUuid = $this->personUuid();
        $orgUuid = sanitize_text_field((string) $request->get_param('org_uuid'));
        $connectionUuid = sanitize_text_field((string) $request->get_param('uuid'));

        if (!wp_is_uuid($connectionUuid) || !wp_is_uuid($orgUuid)) {
            return $this->error(new WP_Error('me_connection_invalid', __('That connection id is malformed.', 'wicket-acc'), ['status' => 400]));
        }

        // Story 3.3: the confirm dialog carries an end date. The value is
        // never trusted as a timestamp; the server validates it against the
        // MDP-timezone today and the relationship's own start, then computes
        // the exact ends_at (now for today, end of MDP day otherwise).
        $endDate = sanitize_text_field((string) $request->get_param('end_date'));
        $endsAt = null;

        if ($endDate !== '') {
            $date = \DateTime::createFromFormat('Y-m-d', $endDate);
            $dateValid = $date instanceof \DateTime && $date->format('Y-m-d') === $endDate;

            if (!$dateValid) {
                return $this->error(new WP_Error('me_end_date_invalid', __('The end date must be a valid date in YYYY-MM-DD format.', 'wicket-acc'), ['status' => 400]));
            }

            $todayYmd = (new \DateTime('now', wicket_time_get_mdp_timezone()))->format('Y-m-d');
            $endDateYmd = $date->format('Y-m-d');

            if ($endDateYmd > $todayYmd) {
                return $this->error(new WP_Error('me_end_date_future', __('The end date cannot be later than today.', 'wicket-acc'), ['status' => 400]));
            }
        }

        // The limiter burns the member's mutation budget, so it runs only after
        // the free local checks, not before them.
        $limited = $this->rateLimit('mutate', self::RATE_MUTATE);

        if (is_wp_error($limited)) {
            return $this->error($limited);
        }

        $connections = $this->service()->activeEmployerConnections($personUuid);

        if (is_wp_error($connections)) {
            return $this->error($connections);
        }

        if (!$this->service()->ownsActiveConnection($connections, $personUuid, $connectionUuid, $orgUuid)) {
            return $this->error(new WP_Error(
                'me_connection_not_owned',
                __('That connection does not belong to your account.', 'wicket-acc'),
                ['status' => 403]
            ));
        }

        if ($endDate !== '') {
            $mdpTz = wicket_time_get_mdp_timezone();
            $endDateYmd = $date->format('Y-m-d');
            $startDateYmd = '';
            $startsAt = $this->service()->latestActiveStartForOrg($connections, $orgUuid);

            if ($startsAt !== '') {
                $startDateYmd = (new \DateTime($startsAt))->setTimezone($mdpTz)->format('Y-m-d');
            }

            if ($startDateYmd !== '' && $endDateYmd < $startDateYmd) {
                return $this->error(new WP_Error('me_end_date_before_start', __('The end date cannot be earlier than the relationship start.', 'wicket-acc'), ['status' => 400]));
            }

            $endsAt = $endDateYmd === $todayYmd
                ? wicket_time_get_current_iso8601_utc()
                : wicket_time_get_mdp_day_end_iso8601_utc($endDateYmd);
        }

        $result = $this->service()->endEmployer($personUuid, $orgUuid, $endsAt);

        if (is_wp_error($result)) {
            return $this->error($result);
        }

        if ($result['ended'] === [] && $result['errors'] === []) {
            // Ownership precheck saw an active card, so an empty end is a
            // lost race (another tab ended it first).
            return $this->error(new WP_Error('me_connection_not_active', __('That employer is no longer active.', 'wicket-acc'), ['status' => 409]));
        }

        return $this->response($result, $result['errors'] === [] ? 200 : 207);
    }

    /**
     * POST organizations: create an org, then connect the person to it.
     */
    public function handleCreateOrganization(\WP_REST_Request $request): \WP_REST_Response
    {
        $guard = $this->settings($request);

        if (is_wp_error($guard)) {
            return $this->error($guard);
        }

        if (!empty($guard['disable_create'])) {
            return $this->error(new WP_Error('me_create_disabled', __('Creating organizations is disabled.', 'wicket-acc'), ['status' => 403]));
        }

        if ($guard['relationship_status_filter'] === Settings::MODE_INACTIVE) {
            return $this->error(new WP_Error('me_read_only', __('This block is in read-only mode.', 'wicket-acc'), ['status' => 403]));
        }

        $limited = $this->rateLimit('create_org', self::RATE_CREATE_ORG);

        if (is_wp_error($limited)) {
            return $this->error($limited);
        }

        $personUuid = $this->personUuid();
        $name = sanitize_text_field((string) $request->get_param('name'));

        if (mb_strlen($name) > 200) {
            $name = mb_substr($name, 0, 200);
        }

        $capError = $this->connectionCapError($personUuid);

        if (is_wp_error($capError)) {
            return $this->error($capError);
        }

        $created = $this->service()->createOrganization($name, sanitize_key((string) $request->get_param('org_type')), $guard['create_org_types'] ?: $guard['org_types']);

        if (is_wp_error($created)) {
            return $this->error($created);
        }

        $connected = $this->service()->addEmployer($personUuid, $created['uuid'], $guard['relationship_types_on_create']);

        if (is_wp_error($connected)) {
            return $this->error($connected);
        }

        return $this->response([
            'org_uuid' => $created['uuid'],
            'duplicate' => $created['duplicate'],
            'connection' => $connected,
        ], $connected['errors'] === [] ? 201 : 207);
    }

    /**
     * PATCH primary: point the person's primary_organization_id at one org.
     */
    public function handleSetPrimary(\WP_REST_Request $request): \WP_REST_Response
    {
        $guard = $this->settings($request);

        if (is_wp_error($guard)) {
            return $this->error($guard);
        }

        if (empty($guard['enable_primary'])) {
            return $this->error(new WP_Error('me_primary_disabled', __('Primary organization is disabled for this block.', 'wicket-acc'), ['status' => 403]));
        }

        if ($guard['relationship_status_filter'] === Settings::MODE_INACTIVE) {
            return $this->error(new WP_Error('me_read_only', __('This block is in read-only mode.', 'wicket-acc'), ['status' => 403]));
        }

        $personUuid = $this->personUuid();
        $orgUuid = sanitize_text_field((string) $request->get_param('org_uuid'));

        if (!wp_is_uuid($orgUuid)) {
            return $this->error(new WP_Error('me_org_invalid', __('That organization id is malformed.', 'wicket-acc'), ['status' => 400]));
        }

        $limited = $this->rateLimit('mutate', self::RATE_MUTATE);

        if (is_wp_error($limited)) {
            return $this->error($limited);
        }

        $connections = $this->service()->activeEmployerConnections($personUuid);

        if (is_wp_error($connections)) {
            return $this->error($connections);
        }

        if (!$this->service()->listHasOrg($connections, $orgUuid)) {
            return $this->error(new WP_Error(
                'me_org_not_connected',
                __('The primary organization must be one of your own employers.', 'wicket-acc'),
                ['status' => 403]
            ));
        }

        $result = $this->service()->setPrimary($personUuid, $orgUuid);

        if (is_wp_error($result)) {
            return $this->error($result);
        }

        return $this->response(['ok' => true]);
    }

    /**
     * Read permission: logged-in member with a person uuid and no guest-payment
     * session.
     */
    private function canRead(): bool
    {
        return $this->isAuthenticatedMember();
    }

    /**
     * Write permission: read rules plus a closed door while a user switch is
     * active. Service-JWT writes are unaudited in MDP, so admin-style sessions
     * never mutate member relationships through this block.
     */
    private function canMutate(): bool
    {
        if (!$this->isAuthenticatedMember()) {
            return false;
        }

        if (class_exists('user_switching') && method_exists('user_switching', 'get_old_user')) {
            if (\user_switching::get_old_user()) {
                return false;
            }
        }

        return true;
    }

    private function isAuthenticatedMember(): bool
    {
        if (!is_user_logged_in()) {
            return false;
        }

        if ($this->personUuid() === '') {
            return false;
        }

        // A guest-payment session is logged in as the payer's target member,
        // so it must never pass for the member. The core class supports
        // argless instantiation precisely for checks like this one.
        if (class_exists(\Wicket\GuestPayment\WicketGuestPaymentCore::class)) {
            if ((new \Wicket\GuestPayment\WicketGuestPaymentCore())->is_guest_payment_session()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Verify the embedded settings payload: decode, resolve, HMAC-check.
     *
     * @return array<string, mixed>|WP_Error The resolved settings.
     */
    private function settings(\WP_REST_Request $request): array|WP_Error
    {
        $raw = (string) $request->get_param('settings');
        $token = (string) $request->get_param('settings_token');

        $decoded = json_decode($raw, true);

        if (!is_array($decoded)) {
            return new WP_Error('me_settings_invalid', __('The settings payload is malformed.', 'wicket-acc'), ['status' => 400]);
        }

        $resolved = Settings::resolve($decoded);

        if (!Settings::verify($token, $resolved)) {
            return new WP_Error('me_settings_unsigned', __('The settings token failed verification.', 'wicket-acc'), ['status' => 400]);
        }

        return $resolved;
    }

    /**
     * The candidate org must exist and its type must sit in the settings
     * allow-list when one is configured. This is what "allow-checked set"
     * means server-side: the search UI narrowing is never trusted.
     *
     * @param array<string, mixed> $settings
     * @return true|WP_Error
     */
    private function verifyOrgAllowed(string $orgUuid, array $settings): bool|WP_Error
    {
        if ($orgUuid === '') {
            return new WP_Error('me_org_required', __('An organization uuid is required.', 'wicket-acc'), ['status' => 400]);
        }

        $type = $this->service()->fetchOrgType($orgUuid);

        if (is_wp_error($type)) {
            return $type;
        }

        // Fail closed: a typeless org cannot prove it belongs to a configured
        // allow-list, so it only passes when no list narrows the block. A
        // missing org 404s in the client and surfaces as a lookup error above.
        $allowed = array_values(array_filter(array_map('strval', (array) $settings['org_types'])));

        if ($allowed !== [] && !in_array($type, $allowed, true)) {
            return new WP_Error('me_org_not_allowed', __('That organization is not on the allowed list.', 'wicket-acc'), ['status' => 403]);
        }

        return true;
    }

    /**
     * The plan caps how many employer cards one member may hold. Checked
     * before add and create; the create path also connects the creator.
     *
     * @return true|WP_Error
     */
    private function connectionCapError(string $personUuid): bool|WP_Error
    {
        $activeUuids = $this->service()->activeEmployerOrgUuids($personUuid);

        if (is_wp_error($activeUuids)) {
            return $activeUuids;
        }

        if (count($activeUuids) >= self::MAX_ACTIVE_CONNECTIONS) {
            return new WP_Error('me_connection_cap', __('The maximum number of employers is already reached.', 'wicket-acc'), ['status' => 403]);
        }

        return true;
    }

    /**
     * Fixed-window per-user counter. The window end is stored inside the
     * value so a failed check can never extend its own window.
     *
     * @param array<int, int> $policy count => window seconds
     * @return true|WP_Error
     */
    private function rateLimit(string $action, array $policy): bool|WP_Error
    {
        $userId = get_current_user_id();

        foreach ($policy as $max => $window) {
            $key = sprintf('wicket_acc_me_rl_%s_%d_%d', $action, $userId, $window);
            $stored = get_transient($key);
            $now = time();

            if (is_array($stored) && ($stored['window_end'] ?? 0) > $now) {
                $count = (int) ($stored['count'] ?? 0);
            } else {
                $count = 0;
                set_transient($key, ['count' => 0, 'window_end' => $now + $window], $window);
            }

            if ($count >= $max) {
                return new WP_Error(
                    'me_rate_limited',
                    __('Too many requests. Wait a moment and try again.', 'wicket-acc'),
                    ['status' => 429]
                );
            }

            set_transient($key, ['count' => $count + 1, 'window_end' => $now + $window], $window);
        }

        return true;
    }

    private function personUuid(): string
    {
        return (string) wicket_current_person_uuid();
    }

    private function service(): Service
    {
        if ($this->service === null) {
            // initClient() pays an authorize call plus a health-check GET per
            // client; handlers on one request must share one Service instance.
            $this->service = new Service();
        }

        return $this->service;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function response(array $data, int $status = 200, bool $noStore = false): \WP_REST_Response
    {
        $response = new \WP_REST_Response($data, $status);

        if ($noStore) {
            $response->header('Cache-Control', 'no-store');
        }

        return $response;
    }

    /**
     * Status codes for error codes the Service raises without an explicit
     * status arg: unreachable MDP is a gateway problem, the rest are
     * configuration-shaped, not server crashes.
     */
    private const DEFAULT_STATUS = [
        'me_client_unavailable' => 503,
        'me_no_relationship_types' => 422,
        'me_primary_not_applied' => 422,
    ];

    private function error(WP_Error $error): \WP_REST_Response
    {
        $data = $error->get_error_data();
        $status = is_array($data) ? ($data['status'] ?? null) : null;
        $status = is_int($status) && $status >= 400
            ? $status
            : (self::DEFAULT_STATUS[$error->get_error_code()] ?? 500);

        $response = new \WP_REST_Response([
            'code' => $error->get_error_code(),
            'message' => $error->get_error_message(),
        ], $status);

        return $response;
    }
}
