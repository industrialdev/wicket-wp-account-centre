<?php

declare(strict_types=1);

namespace WicketAcc\RosterManagement;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

// No direct access
defined('ABSPATH') || exit;

/**
 * REST routes for the Roster Management block (WWID-3033, plan M5 T1).
 *
 * Namespace wicket-acc/v1/roster-management. The signed settings token binds
 * the config id, the org UUID, the viewer person UUID, and the block
 * settings; every route re-verifies it with hash_equals before touching data.
 * Actor authorization happens in StateService through WicketORM
 * PermissionHelper. Responses carry Cache-Control: no-store.
 *
 * @see atlas://plans/feature-roster-manager-block.md
 */
final class RestController
{
    public const NAMESPACE_URI = 'wicket-acc/v1';

    public const STATE_ROUTE = '/roster-management/state';

    /**
     * Per-user request windows (max requests => window seconds).
     */
    private const RATE_STATE = [120 => 60];
    private const RATE_SEARCH = [60 => 60];
    private const RATE_MUTATE = [20 => 600];

    private const MEMBER_ROUTE = '/roster-management/members/(?P<uuid>[A-Za-z0-9-]+)';

    public function __construct(
        private ?StateService $service = null,
        private ?MutationService $mutations = null,
    ) {}

    public function registerRoutes(): void
    {
        register_rest_route(self::NAMESPACE_URI, self::STATE_ROUTE, [
            'methods' => WP_REST_Server::READABLE,
            'permission_callback' => [$this, 'canRead'],
            'callback' => [$this, 'handleState'],
            'args' => [
                'config_id' => ['type' => 'string', 'required' => true],
                'org_uuid' => ['type' => 'string', 'required' => true],
                'settings' => ['type' => 'string', 'required' => true],
                'settings_token' => ['type' => 'string', 'required' => true],
                'page' => ['type' => 'integer', 'default' => 1, 'sanitize_callback' => 'absint'],
                'q' => ['type' => 'string', 'default' => ''],
            ],
        ], true);

        register_rest_route(self::NAMESPACE_URI, '/roster-management/search', [
            'methods' => WP_REST_Server::READABLE,
            'permission_callback' => [$this, 'canRead'],
            'callback' => [$this, 'handleSearch'],
            'args' => [
                'config_id' => ['type' => 'string', 'required' => true],
                'org_uuid' => ['type' => 'string', 'required' => true],
                'settings' => ['type' => 'string', 'required' => true],
                'settings_token' => ['type' => 'string', 'required' => true],
                'q' => ['type' => 'string', 'required' => true],
            ],
        ], true);

        register_rest_route(self::NAMESPACE_URI, '/roster-management/members', [
            'methods' => WP_REST_Server::CREATABLE,
            'permission_callback' => [$this, 'canMutate'],
            'callback' => [$this, 'handleAddMember'],
            'args' => [
                'config_id' => ['type' => 'string', 'required' => true],
                'org_uuid' => ['type' => 'string', 'required' => true],
                'settings' => ['type' => 'string', 'required' => true],
                'settings_token' => ['type' => 'string', 'required' => true],
                'person_uuid' => ['type' => 'string', 'default' => ''],
                'first_name' => ['type' => 'string', 'default' => ''],
                'last_name' => ['type' => 'string', 'default' => ''],
                'email' => ['type' => 'string', 'default' => ''],
                'relationship_type' => ['type' => 'string', 'default' => ''],
                'start_date' => ['type' => 'string', 'default' => ''],
                'end_date' => ['type' => 'string', 'default' => ''],
                'roles' => [
                    'type' => 'array',
                    'default' => [],
                    'items' => ['type' => 'string'],
                ],
            ],
        ], true);

        register_rest_route(self::NAMESPACE_URI, self::MEMBER_ROUTE, [
            [
                'methods' => 'PATCH',
                'permission_callback' => [$this, 'canMutate'],
                'callback' => [$this, 'handleEditMember'],
                'args' => [
                    'uuid' => ['type' => 'string', 'required' => true],
                    'config_id' => ['type' => 'string', 'required' => true],
                    'org_uuid' => ['type' => 'string', 'required' => true],
                    'settings' => ['type' => 'string', 'required' => true],
                    'settings_token' => ['type' => 'string', 'required' => true],
                    'person_uuid' => ['type' => 'string', 'default' => ''],
                    'relationship_type' => ['type' => 'string', 'default' => ''],
                    'start_date' => ['type' => 'string', 'default' => ''],
                    'end_date' => ['type' => 'string', 'default' => ''],
                    'roles' => [
                        'type' => 'array',
                        'default' => [],
                        'items' => ['type' => 'string'],
                    ],
                ],
            ],
            [
                'methods' => WP_REST_Server::DELETABLE,
                'permission_callback' => [$this, 'canMutate'],
                'callback' => [$this, 'handleRemoveMember'],
                'args' => [
                    'uuid' => ['type' => 'string', 'required' => true],
                    'config_id' => ['type' => 'string', 'required' => true],
                    'org_uuid' => ['type' => 'string', 'required' => true],
                    'settings' => ['type' => 'string', 'required' => true],
                    'settings_token' => ['type' => 'string', 'required' => true],
                    'person_uuid' => ['type' => 'string', 'default' => ''],
                    'relationship_type' => ['type' => 'string', 'default' => ''],
                    'start_date' => ['type' => 'string', 'default' => ''],
                    'end_date' => ['type' => 'string', 'default' => ''],
                    'roles' => [
                        'type' => 'array',
                        'default' => [],
                        'items' => ['type' => 'string'],
                    ],
                ],
            ],
        ], true);
    }

    /**
     * Fail closed: a logged-in member with a person UUID is required.
     */
    public function canRead(): bool
    {
        if (Access::blockedSession()) {
            return false;
        }

        return is_user_logged_in() && $this->viewerUuid() !== '';
    }

    /**
     * Write permission: read rules plus a closed door while a user-switch
     * session is active (same guard as the Manage Employer routes).
     */
    public function canMutate(): bool
    {
        return $this->canRead() && !Access::userSwitching();
    }

    public function handleSearch(WP_REST_Request $request): WP_REST_Response
    {
        $guard = $this->verified($request);

        if ($guard instanceof WP_Error) {
            return $this->error($guard);
        }

        $limited = $this->rateLimit('search', self::RATE_SEARCH);

        if ($limited instanceof WP_Error) {
            return $this->error($limited);
        }

        $result = $this->mutationService()->search([
            'viewer_uuid' => $guard['viewer'],
            'config_id' => $guard['config_id'],
            'org_uuid' => $guard['org_uuid'],
            'q' => (string) $request->get_param('q'),
        ]);

        return $result instanceof WP_Error ? $this->error($result) : $this->ok($result);
    }

    public function handleAddMember(WP_REST_Request $request): WP_REST_Response
    {
        $guard = $this->verified($request);

        if ($guard instanceof WP_Error) {
            return $this->error($guard);
        }

        $limited = $this->rateLimit('mutate', self::RATE_MUTATE);

        if ($limited instanceof WP_Error) {
            return $this->error($limited);
        }

        $result = $this->mutationService()->addMember([
            'viewer_uuid' => $guard['viewer'],
            'config_id' => $guard['config_id'],
            'org_uuid' => $guard['org_uuid'],
            'person_uuid' => (string) $request->get_param('person_uuid'),
            'first_name' => (string) $request->get_param('first_name'),
            'last_name' => (string) $request->get_param('last_name'),
            'email' => (string) $request->get_param('email'),
            'roles' => $request->get_param('roles'),
            'relationship_type' => (string) $request->get_param('relationship_type'),
            'start_date' => (string) $request->get_param('start_date'),
            'end_date' => (string) $request->get_param('end_date'),
        ]);

        return $result instanceof WP_Error ? $this->error($result) : $this->ok($result);
    }

    public function handleEditMember(WP_REST_Request $request): WP_REST_Response
    {
        $guard = $this->verified($request);

        if ($guard instanceof WP_Error) {
            return $this->error($guard);
        }

        $limited = $this->rateLimit('mutate', self::RATE_MUTATE);

        if ($limited instanceof WP_Error) {
            return $this->error($limited);
        }

        $payload = [
            'viewer_uuid' => $guard['viewer'],
            'config_id' => $guard['config_id'],
            'org_uuid' => $guard['org_uuid'],
            'person_uuid' => (string) $request->get_param('uuid'),
        ];

        if ($request->has_param('roles')) {
            $payload['roles'] = $request->get_param('roles');
        }

        if ($request->has_param('relationship_type')) {
            $payload['relationship_type'] = (string) $request->get_param('relationship_type');
        }

        $result = $this->mutationService()->editMember($payload);

        return $result instanceof WP_Error ? $this->error($result) : $this->ok($result);
    }

    public function handleRemoveMember(WP_REST_Request $request): WP_REST_Response
    {
        $guard = $this->verified($request);

        if ($guard instanceof WP_Error) {
            return $this->error($guard);
        }

        $limited = $this->rateLimit('mutate', self::RATE_MUTATE);

        if ($limited instanceof WP_Error) {
            return $this->error($limited);
        }

        $result = $this->mutationService()->removeMember([
            'viewer_uuid' => $guard['viewer'],
            'config_id' => $guard['config_id'],
            'org_uuid' => $guard['org_uuid'],
            'person_uuid' => (string) $request->get_param('uuid'),
        ]);

        return $result instanceof WP_Error ? $this->error($result) : $this->ok($result);
    }

    /**
     * Decode and verify the signed settings payload shared by every route.
     *
     * @return array{viewer: string, config_id: int, org_uuid: string, settings: array<string, mixed>}|WP_Error
     */
    private function verified(WP_REST_Request $request): array|WP_Error
    {
        $configIdRaw = trim((string) $request->get_param('config_id'));
        $orgUuid = strtolower(trim((string) $request->get_param('org_uuid')));
        $settingsRaw = (string) $request->get_param('settings');
        $token = (string) $request->get_param('settings_token');

        if ($configIdRaw === '' || !ctype_digit($configIdRaw)) {
            return new WP_Error('roster_config_invalid', __('A valid roster configuration is required.', 'wicket-acc'), ['status' => 400]);
        }

        $decoded = json_decode($settingsRaw, true);

        if (!is_array($decoded)) {
            return new WP_Error('roster_settings_invalid', __('The settings payload is malformed.', 'wicket-acc'), ['status' => 400]);
        }

        $resolved = Settings::resolve($decoded);
        $viewer = $this->viewerUuid();

        if (!Settings::verify($token, $resolved, $configIdRaw, $orgUuid, $viewer)) {
            return new WP_Error('roster_settings_unsigned', __('The settings token failed verification.', 'wicket-acc'), ['status' => 403]);
        }

        return [
            'viewer' => $viewer,
            'config_id' => (int) $configIdRaw,
            'org_uuid' => $orgUuid,
            'settings' => $resolved,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function ok(array $data): WP_REST_Response
    {
        $response = new WP_REST_Response($data, 200);
        $response->header('Cache-Control', 'no-store');

        return $response;
    }

    private function mutationService(): MutationService
    {
        return $this->mutations ??= new MutationService();
    }

    public function handleState(WP_REST_Request $request): WP_REST_Response
    {
        $guard = $this->verified($request);

        if ($guard instanceof WP_Error) {
            return $this->error($guard);
        }

        $limited = $this->rateLimit('state', self::RATE_STATE);

        if ($limited instanceof WP_Error) {
            return $this->error($limited);
        }

        $service = $this->service ?? new StateService();
        $state = $service->state([
            'viewer_uuid' => $guard['viewer'],
            'config_id' => $guard['config_id'],
            'org_uuid' => $guard['org_uuid'],
            'page' => max(1, (int) $request->get_param('page')),
            'per_page' => (int) $guard['settings']['results_per_page'],
            'search' => (string) $request->get_param('q'),
        ]);

        if ($state instanceof WP_Error) {
            return $this->error($state);
        }

        $response = new WP_REST_Response($state, 200);
        $response->header('Cache-Control', 'no-store');

        return $response;
    }

    private function viewerUuid(): string
    {
        return Access::viewerUuid();
    }

    private function rateLimit(string $action, array $policy): true|WP_Error
    {
        $userId = get_current_user_id();

        foreach ($policy as $max => $window) {
            $key = sprintf('wicket_acc_rm_rl_%s_%d_%d', $action, $userId, $window);
            $stored = get_transient($key);
            $now = time();

            if (is_array($stored) && ($stored['window_end'] ?? 0) > $now) {
                $count = (int) ($stored['count'] ?? 0);
                $windowEnd = (int) $stored['window_end'];
            } else {
                $count = 0;
                $windowEnd = $now + $window;
            }

            if ($count >= $max) {
                return new WP_Error('roster_rate_limited', __('Too many requests. Wait a moment and try again.', 'wicket-acc'), ['status' => 429]);
            }

            set_transient($key, ['count' => $count + 1, 'window_end' => $windowEnd], max(1, $windowEnd - $now));
        }

        return true;
    }

    private function error(WP_Error $error): WP_REST_Response
    {
        $data = $error->get_error_data();
        $status = is_array($data) && is_int($data['status'] ?? null) ? $data['status'] : 500;

        $response = new WP_REST_Response([
            'code' => $error->get_error_code(),
            'message' => $error->get_error_message(),
        ], $status);
        $response->header('Cache-Control', 'no-store');

        return $response;
    }
}
