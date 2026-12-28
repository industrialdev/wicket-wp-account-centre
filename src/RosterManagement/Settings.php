<?php

declare(strict_types=1);

namespace WicketAcc\RosterManagement;

// No direct access
defined('ABSPATH') || exit;

/**
 * Canonical field schema and typed settings for the wicket-acc/roster-management
 * block (WWID-3033, plan M4 T2).
 *
 * Single source of truth: the block definition builds its HyperFields controls
 * from schema(), the render template resolves attributes through resolve(), and
 * the Warden contract test pins the registered schema to this list.
 *
 * @see atlas://plans/feature-roster-manager-block.md
 */
final class Settings
{
    public const TAB_GENERAL = 'general';
    public const TAB_LISTING = 'listing';
    public const TAB_CARDS = 'cards';
    public const TAB_MESSAGING = 'messaging';

    public const CARD_COLLAPSED = 'collapsed';
    public const CARD_EXPANDED = 'expanded';

    /**
     * Card fields the checklist can show. The renderer follows the config type.
     */
    public const CARD_FIELDS = [
        'name' => 'Name',
        'email' => 'Email',
        'phone' => 'Phone',
        'roles' => 'Security Roles',
        'relationship_type' => 'Relationship Type',
        'start_date' => 'Start Date',
        'end_date' => 'End Date',
        'employer' => 'Employer',
        'tier' => 'Membership Tier',
        'membership_end_date' => 'Membership End Date',
    ];

    /**
     * @return array<string, array{label: string, type: string, tab: string, section: string, default: mixed, options?: array<int|string, string>, dynamic_options?: bool}>
     */
    public static function schema(): array
    {
        $cardOptions = [];

        foreach (self::CARD_FIELDS as $key => $label) {
            $cardOptions[$key] = $label;
        }

        return [
            'config_id' => [
                'label' => __('Roster Configuration', 'wicket-acc'),
                'type' => 'select',
                'tab' => self::TAB_GENERAL,
                'section' => 'configuration',
                'default' => '',
                'dynamic_options' => true,
            ],
            'group_id' => [
                'label' => __('Group (Groups configurations)', 'wicket-acc'),
                'type' => 'select',
                'tab' => self::TAB_GENERAL,
                'section' => 'configuration',
                'default' => '',
                'dynamic_options' => true,
            ],
            'results_per_page' => [
                'label' => __('Results per Page', 'wicket-acc'),
                'type' => 'number',
                'tab' => self::TAB_LISTING,
                'section' => 'listing',
                'default' => 10,
            ],
            'display_search' => [
                'label' => __('Display Search', 'wicket-acc'),
                'type' => 'checkbox',
                'tab' => self::TAB_LISTING,
                'section' => 'listing',
                'default' => true,
            ],
            'card_default_state' => [
                'label' => __('Card Default State', 'wicket-acc'),
                'type' => 'select',
                'tab' => self::TAB_CARDS,
                'section' => 'cards',
                'default' => self::CARD_COLLAPSED,
                'options' => [
                    self::CARD_COLLAPSED => __('Collapsed', 'wicket-acc'),
                    self::CARD_EXPANDED => __('Expanded', 'wicket-acc'),
                ],
            ],
            'card_fields' => [
                'label' => __('Card Fields', 'wicket-acc'),
                'type' => 'multiselect',
                'tab' => self::TAB_CARDS,
                'section' => 'cards',
                'default' => array_keys(self::CARD_FIELDS),
                'options' => $cardOptions,
            ],
            'empty_state_message' => [
                'label' => __('Empty State Message', 'wicket-acc'),
                'type' => 'text',
                'tab' => self::TAB_MESSAGING,
                'section' => 'empty_state',
                'default' => 'No members found.',
            ],
            'empty_state_hide' => [
                'label' => __('Hide Empty State Message', 'wicket-acc'),
                'type' => 'checkbox',
                'tab' => self::TAB_MESSAGING,
                'section' => 'empty_state',
                'default' => false,
            ],
            'empty_state_link_text' => [
                'label' => __('Empty State Link Text', 'wicket-acc'),
                'type' => 'text',
                'tab' => self::TAB_MESSAGING,
                'section' => 'empty_state',
                'default' => '',
            ],
            'empty_state_link_url' => [
                'label' => __('Empty State Link URL', 'wicket-acc'),
                'type' => 'text',
                'tab' => self::TAB_MESSAGING,
                'section' => 'empty_state',
                'default' => '',
            ],
            'max_assignment_message' => [
                'label' => __('Max Assignment Message', 'wicket-acc'),
                'type' => 'text',
                'tab' => self::TAB_MESSAGING,
                'section' => 'max_assignment',
                'default' => '',
            ],
            'max_assignment_hide' => [
                'label' => __('Hide Max Assignment Message', 'wicket-acc'),
                'type' => 'checkbox',
                'tab' => self::TAB_MESSAGING,
                'section' => 'max_assignment',
                'default' => false,
            ],
            'max_assignment_link_text' => [
                'label' => __('Max Assignment Link Text', 'wicket-acc'),
                'type' => 'text',
                'tab' => self::TAB_MESSAGING,
                'section' => 'max_assignment',
                'default' => '',
            ],
            'max_assignment_link_url' => [
                'label' => __('Max Assignment Link URL', 'wicket-acc'),
                'type' => 'text',
                'tab' => self::TAB_MESSAGING,
                'section' => 'max_assignment',
                'default' => '',
            ],
            'button_style' => [
                'label' => __('Button Style', 'wicket-acc'),
                'type' => 'select',
                'tab' => self::TAB_MESSAGING,
                'section' => 'messaging',
                'default' => 'primary',
                'options' => [
                    'primary' => __('Primary', 'wicket-acc'),
                    'secondary' => __('Secondary', 'wicket-acc'),
                    'link' => __('Link', 'wicket-acc'),
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return array_map(static fn (array $meta): mixed => $meta['default'], self::schema());
    }

    /**
     * Project template scope onto the settings keys.
     *
     * @param array<string, mixed> $vars
     * @return array<string, mixed>
     */
    public static function pick(array $vars): array
    {
        return array_intersect_key($vars, self::schema());
    }

    /**
     * Resolve raw block attributes into typed settings.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public static function resolve(array $raw): array
    {
        $resolved = [];

        foreach (self::schema() as $name => $meta) {
            $value = array_key_exists($name, $raw) ? $raw[$name] : null;

            $resolved[$name] = match ($meta['type']) {
                'number' => self::resolveNumber($value, (int) $meta['default']),
                'checkbox' => self::resolveCheckbox($value, (bool) $meta['default']),
                'select' => self::resolveSelect($value, $meta, $name),
                'multiselect' => self::resolveMultiselect($value, is_array($meta['default'] ?? null) ? $meta['default'] : null, $meta),
                default => self::resolveText($value, (string) $meta['default']),
            };
        }

        return $resolved;
    }

    private const MAX_RESULTS_PER_PAGE = 100;

    private const HMAC_CONTEXT = 'wicket-acc/roster-management/settings';

    private const TOKEN_VERSION = 'rm1';

    /**
     * HMAC-sign the resolved settings bound to the config id, org UUID, and
     * viewer person UUID. The token never verifies for another config, org,
     * or viewer.
     *
     * @param array<string, mixed> $resolved
     */
    public static function sign(array $resolved, string $configId, string $orgUuid, string $viewerUuid): string
    {
        $orgUuid = strtolower(trim($orgUuid));
        $viewerUuid = strtolower(trim($viewerUuid));

        $payload = self::TOKEN_VERSION . "\0" . $configId . "\0" . $orgUuid . "\0" . $viewerUuid . "\0"
            . self::canonicalPayload($resolved);

        return self::TOKEN_VERSION . '.' . hash_hmac('sha256', self::HMAC_CONTEXT . "\0" . $payload, wp_salt('auth'));
    }

    /**
     * Verify an embedded settings token against the resolved settings and the
     * bound config id, org UUID, and viewer person UUID.
     *
     * @param array<string, mixed> $resolved
     */
    public static function verify(string $token, array $resolved, string $configId, string $orgUuid, string $viewerUuid): bool
    {
        if ($token === '') {
            return false;
        }

        $orgUuid = strtolower(trim($orgUuid));
        $viewerUuid = strtolower(trim($viewerUuid));

        return hash_equals(self::sign($resolved, $configId, $orgUuid, $viewerUuid), $token);
    }

    private static function canonicalPayload(array $resolved): string
    {
        $copy = $resolved;
        self::sortRecursive($copy);

        $encoded = wp_json_encode($copy);

        return $encoded === false ? '' : (string) $encoded;
    }

    private static function sortRecursive(array &$array): void
    {
        ksort($array);

        foreach ($array as &$value) {
            if (is_array($value)) {
                self::sortRecursive($value);
            }
        }
        unset($value);

        if (array_is_list($array) && !in_array(false, array_map('is_scalar', $array), true)) {
            sort($array);
        }
    }

    private static function resolveNumber(mixed $value, int $default): int
    {
        if (!is_numeric($value)) {
            return $default;
        }

        $number = (int) $value;

        if ($number <= 0) {
            return $default;
        }

        return min($number, self::MAX_RESULTS_PER_PAGE);
    }

    private static function resolveCheckbox(mixed $value, bool $default): bool
    {
        if ($value === null) {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @param array<string, mixed> $meta
     */
    private static function resolveSelect(mixed $value, array $meta, string $name): string
    {
        $options = is_array($meta['options'] ?? null) ? array_map('strval', array_keys($meta['options'])) : [];

        if ($options === []) {
            $value = is_scalar($value) ? trim((string) $value) : '';

            // Dynamic ids are validated so a junk value never becomes a
            // coerced id later (config_id is digits, group_id is a UUID).
            if ($name === 'config_id') {
                return $value !== '' && ctype_digit($value) ? $value : (string) $meta['default'];
            }

            if ($name === 'group_id') {
                return $value !== '' && function_exists('wp_is_uuid') && wp_is_uuid($value)
                    ? $value
                    : (string) $meta['default'];
            }

            return $value !== '' ? $value : (string) $meta['default'];
        }

        $value = is_scalar($value) ? (string) $value : '';

        return in_array($value, $options, true) ? $value : (string) $meta['default'];
    }

    /**
     * @param array<string, mixed>|null $default
     * @param array<string, mixed>      $meta
     * @return string[]
     */
    private static function resolveMultiselect(mixed $value, ?array $default, array $meta): array
    {
        if ($value === null) {
            return $default ?? [];
        }

        if (!is_array($value)) {
            return [];
        }

        $allowed = is_array($meta['options'] ?? null) ? array_map('strval', array_keys($meta['options'])) : [];
        $out = [];

        foreach ($value as $item) {
            if (is_scalar($item)) {
                $item = (string) $item;
                if (in_array($item, $allowed, true)) {
                    $out[] = $item;
                }
            }
        }

        return array_values(array_unique($out));
    }

    private static function resolveText(mixed $value, string $default): string
    {
        if (!is_scalar($value)) {
            return $default;
        }

        $text = trim((string) $value);

        return $text === '' ? $default : $text;
    }
}
