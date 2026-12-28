<?php

declare(strict_types=1);

namespace WicketAcc\RosterConfigs;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

// No direct access
defined('ABSPATH') || exit;

/**
 * REST CRUD and status transitions for roster configs (WWID-3033).
 *
 * Namespace wicket-acc/v1, base /roster-configs. manage_options is the only
 * gate; the service owns validation and the in-use guard.
 *
 * @see atlas://plans/feature-roster-manager-block.md
 */
final class RestController
{
    public const NAMESPACE_URI = 'wicket-acc/v1';

    public const ROUTE_BASE = '/roster-configs';

    private const FILTERS = ['default', 'live', 'archived', 'all'];

    private const ACTIONS = ['publish', 'unpublish', 'archive', 'restore'];

    public function __construct(
        private ?ConfigService $service = null,
        private ?ConfigValidator $validator = null,
    ) {
        add_action('rest_api_init', [$this, 'registerRoutes']);
    }

    public function registerRoutes(): void
    {
        register_rest_route(self::NAMESPACE_URI, self::ROUTE_BASE, [
            [
                'methods' => WP_REST_Server::READABLE,
                'permission_callback' => [$this, 'canManage'],
                'callback' => [$this, 'handleList'],
                'args' => [
                    'filter' => ['type' => 'string', 'default' => 'default', 'enum' => self::FILTERS],
                    'roster_type' => ['type' => 'string'],
                ],
            ],
            [
                'methods' => WP_REST_Server::CREATABLE,
                'permission_callback' => [$this, 'canManage'],
                'callback' => [$this, 'handleCreate'],
                'args' => [
                    'name' => ['type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_text_field'],
                    'roster_type' => ['type' => 'string'],
                ],
            ],
        ]);

        register_rest_route(self::NAMESPACE_URI, self::ROUTE_BASE . '/(?P<id>\d+)', [
            [
                'methods' => WP_REST_Server::READABLE,
                'permission_callback' => [$this, 'canManage'],
                'callback' => [$this, 'handleGet'],
                'args' => ['id' => ['type' => 'integer', 'required' => true, 'sanitize_callback' => 'absint']],
            ],
            [
                'methods' => 'PATCH',
                'permission_callback' => [$this, 'canManage'],
                'callback' => [$this, 'handleUpdate'],
                'args' => [
                    'id' => ['type' => 'integer', 'required' => true, 'sanitize_callback' => 'absint'],
                    'name' => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
                    'roster_type' => ['type' => 'string'],
                ],
            ],
            [
                'methods' => WP_REST_Server::DELETABLE,
                'permission_callback' => [$this, 'canManage'],
                'callback' => [$this, 'handleDelete'],
                'args' => ['id' => ['type' => 'integer', 'required' => true, 'sanitize_callback' => 'absint']],
            ],
        ]);

        foreach (self::ACTIONS as $action) {
            register_rest_route(self::NAMESPACE_URI, self::ROUTE_BASE . '/(?P<id>\d+)/' . $action, [
                'methods' => WP_REST_Server::CREATABLE,
                'permission_callback' => [$this, 'canManage'],
                'callback' => fn (WP_REST_Request $request): WP_REST_Response|WP_Error => $this->handleTransition($request, $action),
                'args' => ['id' => ['type' => 'integer', 'required' => true, 'sanitize_callback' => 'absint']],
            ]);
        }
    }

    public function canManage(): bool
    {
        return current_user_can('manage_options');
    }

    public function handleList(WP_REST_Request $request): WP_REST_Response
    {
        $filter = (string) $request->get_param('filter');
        $args = ['statuses' => $this->statusesFor($filter)];
        $rosterType = $request->get_param('roster_type');
        $rosterType = is_string($rosterType) && $rosterType !== '' ? $rosterType : null;

        if ($rosterType !== null) {
            $args['roster_type'] = $rosterType;
        }

        $service = $this->service();

        return new WP_REST_Response([
            'items' => $service->all($args),
            'counts' => $service->counts($rosterType),
        ], 200);
    }

    public function handleCreate(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $data = [
            'name' => $request->get_param('name'),
            'roster_type' => $request->get_param('roster_type'),
        ];

        foreach (['settings', 'developer_settings'] as $field) {
            if ($request->has_param($field)) {
                $data[$field] = $request->get_param($field);
            }
        }

        $result = $this->service()->create($data);

        return $result instanceof WP_Error ? $this->error($result) : new WP_REST_Response($result, 201);
    }

    public function handleGet(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $config = $this->service()->get((int) $request->get_param('id'));

        if ($config === null) {
            return $this->error($this->notFound());
        }

        return new WP_REST_Response($config, 200);
    }

    public function handleUpdate(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $data = [];
        $id = (int) $request->get_param('id');

        foreach (['name', 'roster_type', 'settings', 'developer_settings'] as $field) {
            if ($request->has_param($field)) {
                $data[$field] = $request->get_param($field);
            }
        }

        // A published config is live at once: block settings that fail the
        // MDP check the same way the Configurations screen does.
        $existing = $this->service()->get($id);

        if ($existing !== null && $existing['status'] === ConfigService::STATUS_PUBLISHED) {
            $settings = array_key_exists('settings', $data) && is_array($data['settings'])
                ? $data['settings']
                : (is_array($existing['settings'] ?? null) ? $existing['settings'] : []);
            $warnings = $this->validator()->warnings($settings);

            if ($warnings !== []) {
                return $this->error(new WP_Error(
                    'roster_config_mdp_validation_failed',
                    __('This configuration is published. Fix the MDP mismatches before saving.', 'wicket-acc'),
                    ['warnings' => $warnings],
                ));
            }
        }

        $result = $this->service()->update($id, $data);

        return $result instanceof WP_Error ? $this->error($result) : new WP_REST_Response($result, 200);
    }

    public function handleDelete(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $result = $this->service()->delete((int) $request->get_param('id'));

        if ($result instanceof WP_Error) {
            return $this->error($result);
        }

        return new WP_REST_Response(['deleted' => true], 200);
    }

    public function handleTransition(WP_REST_Request $request, string $action): WP_REST_Response|WP_Error
    {
        $id = (int) $request->get_param('id');

        if (in_array($action, ['publish', 'restore'], true)) {
            $config = $this->service()->get($id);

            if ($config !== null) {
                $warnings = $this->validator()->warnings(is_array($config['settings'] ?? null) ? $config['settings'] : []);

                if ($warnings !== []) {
                    return $this->error(new WP_Error(
                        'roster_config_mdp_validation_failed',
                        __('Blocked until the MDP mismatches are fixed.', 'wicket-acc'),
                        ['warnings' => $warnings],
                    ));
                }
            }
        }

        $result = $this->service()->{$action}($id);

        return $result instanceof WP_Error ? $this->error($result) : new WP_REST_Response($result, 200);
    }

    private function service(): ConfigService
    {
        return $this->service ??= new ConfigService();
    }

    private function validator(): ConfigValidator
    {
        return $this->validator ??= new ConfigValidator();
    }

    /**
     * @return string[] Empty means no status restriction.
     */
    private function statusesFor(string $filter): array
    {
        return match ($filter) {
            'live' => [ConfigService::STATUS_PUBLISHED],
            'archived' => [ConfigService::STATUS_ARCHIVED],
            'all' => [],
            default => [ConfigService::STATUS_DRAFT, ConfigService::STATUS_PUBLISHED],
        };
    }

    private function notFound(): WP_Error
    {
        return new WP_Error('roster_config_not_found', __('Config not found.', 'wicket-acc'));
    }

    /**
     * Attach an HTTP status to a service error so the REST server reports it.
     */
    private function error(WP_Error $error): WP_Error
    {
        $status = match ($error->get_error_code()) {
            'roster_config_not_found' => 404,
            'roster_config_in_use',
            'roster_config_invalid_transition',
            'roster_config_mdp_validation_failed' => 409,
            'roster_config_name_required',
            'roster_config_name_too_long',
            'roster_config_name_invalid',
            'roster_config_invalid_type',
            'roster_config_invalid_json_field' => 400,
            default => 500,
        };

        $data = $error->get_error_data();
        $data = is_array($data) ? $data : [];
        $data['status'] = $status;

        return new WP_Error($error->get_error_code(), $error->get_error_message(), $data);
    }
}
