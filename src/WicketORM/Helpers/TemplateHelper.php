<?php

/**
 * Template Helper for Org Management.
 */

namespace WicketORM\Helpers;

// Exit if accessed directly.
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Template Helper class extending the base Helper.
 */
class TemplateHelper extends Helper
{
    /**
     * Initialize WordPress hooks and filters.
     */
    public static function init(): void
    {
        add_action('template_redirect', [self::class, 'normalize_org_uuid_param'], 0);
        add_filter('query_vars', [self::class, 'add_hypermedia_query_vars']);
        add_action('parse_request', [self::class, 'maybe_handle_hypermedia_request']);
    }

    /**
     * Render the translated "dialog will close automatically" countdown sentence.
     *
     * The countdown value is driven client-side by a Datastar signal, so both the
     * singular and plural sentence are rendered and toggled on the signal value.
     *
     * @param string $signal Datastar signal expression holding the seconds remaining.
     * @return string Escaped HTML markup.
     */
    public static function auto_close_countdown_html(string $signal = '$autoCloseCountdown'): string
    {
        $count_markup = '<span class="wt_font-semibold" data-text="' . esc_attr($signal) . '"></span>';

        /* translators: %s: number of seconds remaining before the dialog closes. */
        $singular = _n('This dialog will close automatically in %s second.', 'This dialog will close automatically in %s seconds.', 1, 'wicket-acc');
        /* translators: %s: number of seconds remaining before the dialog closes. */
        $plural = _n('This dialog will close automatically in %s second.', 'This dialog will close automatically in %s seconds.', 2, 'wicket-acc');

        return '<span data-show="' . esc_attr($signal . ' === 1') . '">'
            . sprintf(esc_html($singular), $count_markup)
            . '</span><span data-show="' . esc_attr($signal . ' !== 1') . '">'
            . sprintf(esc_html($plural), $count_markup)
            . '</span>';
    }

    /**
     * Returns the URL for the Org Management template endpoint.
     *
     * This function returns the home URL with query parameters for hypermedia.
     *
     * @return string The URL for the Org Management template endpoint.
     */
    public static function template_url(): string
    {
        return home_url('?action=hypermedia&template=');
    }

    /**
     * Get a shared organization action label from orgman config.
     *
     * Labels for the org-profile and manage-members actions live under
     * presentation.organization_details.labels so the details action nav and
     * the organization list cards render identical wording (WWID-2259).
     *
     * Supported keys: 'org_profile', 'manage_members', 'contact_list'.
     *
     * @param string $key Label key.
     * @return string Label text; stack default when unset or blank.
     */
    public static function organization_action_label(string $key): string
    {
        $defaults = [
            'org_profile' => _x('Org. Profile', 'button label', 'wicket-acc'),
            'manage_members' => _x('Manage Members', 'button label', 'wicket-acc'),
            'contact_list' => _x('Manage Contact List', 'button label', 'wicket-acc'),
        ];
        $labels = \WicketORM\Services\ConfigService::getConfig()['presentation']['organization_details']['labels'] ?? [];
        $label = is_array($labels) ? trim((string) ($labels[$key] ?? '')) : '';

        return $label !== '' ? $label : (string) ($defaults[$key] ?? $key);
    }

    /**
     * Parse an MDP date and shift it into the MDP timezone for display.
     *
     * MDP stores dates as UTC instants (a Europe/Paris 2026-01-01 start is
     * 2025-12-31T23:00:00Z), so formatting the raw value shows the UTC day
     * and year. Bare dates without an offset are read as MDP-local days.
     *
     * @param string $value MDP date string.
     * @return \DateTimeImmutable|null Date in the MDP timezone, or null when empty/unparseable.
     */
    public static function mdp_datetime(string $value): ?\DateTimeImmutable
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        $timezone = self::mdp_timezone();

        try {
            return (new \DateTimeImmutable($value, $timezone))->setTimezone($timezone);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Format an MDP date string or Unix timestamp for display in the MDP timezone.
     *
     * @param string|int  $value  MDP date string or Unix timestamp.
     * @param string|null $format PHP date format; defaults to the site's Date Format setting (Settings > General).
     * @return string Localized date, or '' when empty/unparseable.
     */
    public static function format_mdp_date(string|int $value, ?string $format = null): string
    {
        if (is_int($value)) {
            $value = $value > 0 ? '@' . $value : '';
        }

        $date = self::mdp_datetime($value);
        if (!$date) {
            return '';
        }

        // Respect the site's Date Format setting; fall back to 'F j, Y' only if it is empty.
        $format ??= (string) get_option('date_format');
        if ($format === '') {
            $format = 'F j, Y';
        }

        return (string) wp_date($format, $date->getTimestamp(), $date->getTimezone());
    }

    /**
     * Resolve the MDP timezone once per setting value.
     *
     * @return \DateTimeZone
     */
    private static function mdp_timezone(): \DateTimeZone
    {
        static $resolved = [];

        $env_value = (string) ($_ENV['WICKET_MSHIP_MDP_TIMEZONE'] ?? '') . '|' . (string) getenv('WICKET_MSHIP_MDP_TIMEZONE');
        if (isset($resolved[$env_value])) {
            return $resolved[$env_value];
        }

        if (function_exists('wicket_time_get_mdp_timezone')) {
            return $resolved[$env_value] = wicket_time_get_mdp_timezone();
        }

        // Older base plugins lack the helper; match its env-then-UTC fallback.
        $setting = trim((string) ($_ENV['WICKET_MSHIP_MDP_TIMEZONE'] ?? getenv('WICKET_MSHIP_MDP_TIMEZONE')));
        try {
            return $resolved[$env_value] = new \DateTimeZone($setting !== '' ? $setting : 'UTC');
        } catch (\Throwable $e) {
            return $resolved[$env_value] = new \DateTimeZone('UTC');
        }
    }

    /**
     * Determine whether a membership cycle entry should be included in the organization list.
     *
     * @param array  $om_attrs  Membership attributes array (active, in_grace, starts_at, ends_at, etc.).
     * @param array  $om_data   Full raw API entry data array.
     * @param string $org_uuid  UUID of the organization being rendered.
     * @return bool True if entry should be included, false otherwise.
     */
    public static function should_include_membership_cycle_entry(array $om_attrs, array $om_data = [], string $org_uuid = ''): bool
    {
        $is_active = !empty($om_attrs['active']);
        $in_grace = !empty($om_attrs['in_grace']);
        $include = $is_active || $in_grace;

        return (bool) apply_filters(
            'wicket/acc/orgman/membership_cycle_include_entry',
            $include,
            $om_attrs,
            $om_data,
            $org_uuid
        );
    }

    /**
     * Detect if it's a template request for our org management system.
     *
     * @return bool
     */
    public static function is_orgman_template_request(): bool
    {
        return isset($_REQUEST['action']) && $_REQUEST['action'] === 'hypermedia' && isset($_REQUEST['template']);
    }

    /**
     * Normalize query: redirect org_id => org_uuid across all org-management routes.
     */
    public static function normalize_org_uuid_param(): void
    {
        if (is_admin() || (defined('DOING_AJAX') && DOING_AJAX)) {
            return;
        }

        // Only act if org_id present and org_uuid missing
        $org_uuid = isset($_GET['org_uuid']) ? self::sanitize_text($_GET['org_uuid']) : '';
        $org_id = isset($_GET['org_id']) ? self::sanitize_text($_GET['org_id']) : '';

        if (empty($org_uuid) && !empty($org_id)) {
            // Build redirect to current URL with org_uuid replacing org_id
            $current_url = home_url(add_query_arg([]));
            $params = $_GET;
            $params['org_uuid'] = $org_id;
            // Build URL then explicitly remove org_id
            $redirect_url = add_query_arg(array_map('sanitize_text_field', $params), $current_url);
            $redirect_url = remove_query_arg('org_id', $redirect_url);
            wp_redirect($redirect_url);
            exit;
        }
    }

    /**
     * Get a template partial from our org-management plugin directory.
     *
     * @param string $template Template name without extension (e.g., 'organization-list')
     * @param array $args Optional arguments to pass to the template
     * @return void
     */
    public static function wicket_orgman_get_template(string $template, array $args = []): void
    {
        // Security: Allow subdirectories but only alphanumeric, hyphen, underscore segments.
        $raw_template = trim($template);
        $template_parts = array_filter(explode('/', $raw_template), static function ($part) {
            return '' !== trim($part);
        });

        if (empty($template_parts)) {
            self::log_error('Empty template name provided');
            wp_die('Invalid template name.');
            exit;
        }

        $sanitized_parts = [];
        foreach ($template_parts as $part) {
            $part = trim($part);
            if (!preg_match('/^[a-zA-Z0-9_-]+$/', $part)) {
                self::log_error('Invalid template segment: ' . $part);
                wp_die('Invalid template name.');
                exit;
            }
            $sanitized_parts[] = $part;
        }

        $relative_path = implode('/', $sanitized_parts) . '.php';

        // Build the template path within our plugin directory
        $template_dir = dirname(__DIR__); // org-roster root (src/WicketORM)

        $template_map = [
            'member-details' => $template_dir . '/templates-partials/member-details.php',
            'group-members-list' => $template_dir . '/templates-partials/group-members-list-endpoint.php',
            'process/add-group-member' => $template_dir . '/templates-partials/process/add-group-member.php',
            'process/remove-group-member' => $template_dir . '/templates-partials/process/remove-group-member.php',
            'process/update-group' => $template_dir . '/templates-partials/process/update-group.php',
        ];

        $template_path = $template_map[$template] ?? ($template_dir . '/templates-partials/' . $relative_path);

        // Security: Ensure the template file exists within our plugin directory
        $real_template_path = realpath($template_path);
        $real_plugin_dir = realpath($template_dir);

        if (!$real_template_path || !$real_plugin_dir
             || strpos($real_template_path, $real_plugin_dir) !== 0) {
            \Wicket()->log()->error('Template security check failed or file missing', [
                'source' => 'wicket-orgman',
                'path' => $template_path,
                'real_path' => $real_template_path ?: 'false',
                'plugin_dir' => $real_plugin_dir,
            ]);
            wp_die(esc_html_x('Template not found.', 'message', 'wicket-acc'));
            exit;
        }

        if (file_exists($real_template_path)) {
            // Load services that templates might need
            if (!isset($args['organizations']) && $template === 'organization-list') {
                // Initialize the organization service
                $org_service = new \WicketORM\Services\OrganizationService();
                $user_uuid = wp_get_current_user()->user_login;
                $organizations = $org_service->getUserOrganizations($user_uuid);

                // Check for error responses
                if (isset($organizations['error'])) {
                    self::log_warning('Organization service returned error: ' . ($organizations['error'] ?? 'unknown'));
                    $args['error'] = $organizations;
                    $args['organizations'] = []; // Empty organizations array
                } else {
                    $args['organizations'] = $organizations;
                }
            }

            // Load Datastar PHP SDK for templates that need it
            self::load_datastar_sdk($template_dir);

            // Extract arguments to make them available in the template
            if (!empty($args)) {
                extract($args);
            }

            // Include the template file
            include $real_template_path;
        } else {
            self::log_error('Template file does not exist: ' . $real_template_path);
            wp_die(esc_html_x('Template not found.', 'message', 'wicket-acc'));
            exit;
        }
    }

    /**
     * Load Datastar PHP SDK files.
     *
     * @param string $template_dir Path to template directory
     */
    private static function load_datastar_sdk(string $template_dir): void
    {
        if (class_exists(\starfederation\datastar\ServerSentEventGenerator::class)) {
            return;
        }

        self::log_error('Datastar SDK not autoloaded; ensure Composer autoload is loaded before WicketORM templates render.');
    }

    /**
     * Add custom query variables for hypermedia requests.
     *
     * @param array $query_vars The existing query variables
     * @return array The modified query variables
     */
    public static function add_hypermedia_query_vars(array $query_vars): array
    {
        $query_vars[] = 'action';
        $query_vars[] = 'template';

        return $query_vars;
    }

    /**
     * Check if this is a hypermedia request and handle it.
     *
     * @param WP $wp The WordPress environment instance
     * @return WP
     */
    public static function maybe_handle_hypermedia_request($wp)
    {
        $action = $wp->query_vars['action'] ?? $_REQUEST['action'] ?? '';
        $template = $wp->query_vars['template'] ?? $_REQUEST['template'] ?? '';

        if ($action === 'hypermedia' && !empty($template)) {
            // Normalize org_id=>org_uuid for hypermedia endpoint too
            $org_uuid = isset($_GET['org_uuid']) ? self::sanitize_text($_GET['org_uuid']) : '';
            $org_id = isset($_GET['org_id']) ? self::sanitize_text($_GET['org_id']) : '';

            if (empty($org_uuid) && !empty($org_id)) {
                $base = home_url(add_query_arg([]));
                $params = $_GET;
                $params['org_uuid'] = $org_id;
                $redirect_url = add_query_arg(array_map('sanitize_text_field', $params), $base);
                $redirect_url = remove_query_arg('org_id', $redirect_url);
                wp_redirect($redirect_url);
                exit;
            }

            // Clean output buffer
            if (ob_get_level()) {
                ob_end_clean();
            }

            // No-cache is safe for both text/html and text/event-stream responses.
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Cache-Control: post-check=0, pre-check=0', false);
            header('Pragma: no-cache');

            // Content-Type is intentionally NOT set here. SSE templates (e.g. member-details)
            // call ServerSentEventGenerator::sendHeaders() themselves to set text/event-stream;
            // plain HTML templates fall back to PHP's default text/html. Setting text/html up
            // front breaks Datastar SSE parsing for streaming templates.
            self::wicket_orgman_get_template($template, []);

            // Exit to prevent any further WordPress processing
            exit;
        }

        return $wp;
    }
}

// Legacy functions for backward compatibility
if (!function_exists('WicketORM\\Helpers\\template_url')) {
    function template_url(): string
    {
        return TemplateHelper::template_url();
    }
}

if (!function_exists('WicketORM\\Helpers\\is_orgman_template_request')) {
    function is_orgman_template_request(): bool
    {
        return TemplateHelper::is_orgman_template_request();
    }
}

if (!function_exists('WicketORM\\Helpers\\orgman_normalize_org_uuid_param')) {
    function orgman_normalize_org_uuid_param(): void
    {
        TemplateHelper::normalize_org_uuid_param();
    }
}

if (!function_exists('WicketORM\\Helpers\\wicket_orgman_get_template')) {
    function wicket_orgman_get_template(string $template, array $args = []): void
    {
        TemplateHelper::wicket_orgman_get_template($template, $args);
    }
}

if (!function_exists('WicketORM\\Helpers\\add_hypermedia_query_vars')) {
    function add_hypermedia_query_vars(array $query_vars): array
    {
        return TemplateHelper::add_hypermedia_query_vars($query_vars);
    }
}

if (!function_exists('WicketORM\\Helpers\\maybe_handle_hypermedia_request')) {
    function maybe_handle_hypermedia_request($wp)
    {
        return TemplateHelper::maybe_handle_hypermedia_request($wp);
    }
}
