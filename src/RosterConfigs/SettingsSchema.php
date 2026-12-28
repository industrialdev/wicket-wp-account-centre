<?php

declare(strict_types=1);

namespace WicketAcc\RosterConfigs;

// No direct access
defined('ABSPATH') || exit;

/**
 * Settings schema for roster configurations (WWID-3033, plan M2 T1).
 *
 * One source of truth for the config form fields, their defaults, their
 * sanitization, and the values that need an MDP existence check. Settings
 * live in the config's `settings` JSON; Developer Settings live in
 * `developer_settings`.
 *
 * Field keys keep the AORM snake_case names the M1 T4 key map migrated, so a
 * migrated config opens in the form with every value in place.
 *
 * @see atlas://plans/feature-roster-manager-block.md
 */
final class SettingsSchema
{
    public const GROUP_DEFAULT = 'default';
    public const GROUP_ACCESS = 'access';
    public const GROUP_FRONT = 'front';
    public const GROUP_DEVELOPER = 'developer';

    /** Roster types that show the Group vocabulary. */
    public const GROUP_TYPES = [ConfigService::TYPE_GROUPS];

    /**
     * Field definitions per group. Each field:
     *   type: text | textarea | int | bool | list | select
     *   label: translated at render time via label()
     *   help: translated at render time via help()
     *   default: mixed
     *   types: optional roster-type restriction (omitted = all types)
     *   options: for select
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    public static function fields(): array
    {
        return [
            self::GROUP_DEFAULT => [
                'base_member_role' => [
                    'type' => 'text',
                    'label' => __('Base member role', 'wicket-acc'),
                    'help' => __('MDP role slug applied to every synced roster member, for example member.', 'wicket-acc'),
                    'default' => '',
                ],
                'relationship_type' => [
                    'type' => 'text',
                    'label' => __('Default Relationship Type assigned to members', 'wicket-acc'),
                    'help' => __('MDP person-to-organization relationship type slug. Required on Cascading — this relationship assigns the membership.', 'wicket-acc'),
                    'default' => '',
                ],
                'protected_relationship_types' => [
                    'type' => 'list',
                    'label' => __('Protected relationship types', 'wicket-acc'),
                    'help' => __('Comma-separated relationship type slugs that front-end removal never ends.', 'wicket-acc'),
                    'default' => [],
                ],
                'security_roles' => [
                    'type' => 'list',
                    'label' => __('Security roles', 'wicket-acc'),
                    'help' => __('Comma-separated MDP role slugs assigned to roster members.', 'wicket-acc'),
                    'default' => [],
                ],
                'base_security_roles' => [
                    'type' => 'text',
                    'label' => __('Base security role', 'wicket-acc'),
                    'help' => __('Leave blank unless a different base role is needed; the member role is usually assigned by the membership or relationship.', 'wicket-acc'),
                    'default' => '',
                ],
                'membership_tiers' => [
                    'hidden' => true,
                    'type' => 'list',
                    'label' => __('Organization membership tiers', 'wicket-acc'),
                    'help' => __('Comma-separated membership tier names this roster works with.', 'wicket-acc'),
                    'default' => [],
                    'types' => [ConfigService::TYPE_CASCADING, ConfigService::TYPE_DIRECT_ASSIGNMENT],
                ],
                'add_default_rel' => [
                    'hidden' => true,
                    'type' => 'bool',
                    'label' => __('Add default Relationship', 'wicket-acc'),
                    'help' => __('Create the default person-to-organization relationship when adding a member.', 'wicket-acc'),
                    'default' => true,
                    'types' => [ConfigService::TYPE_CASCADING, ConfigService::TYPE_DIRECT_ASSIGNMENT, ConfigService::TYPE_MEMBERSHIP_CYCLE, ConfigService::TYPE_RELATIONSHIP],
                ],
                'group_type' => [
                    'type' => 'text',
                    'label' => __('Group type', 'wicket-acc'),
                    'help' => __('Determines which groups can be selected to be displayed in a roster block.', 'wicket-acc'),
                    'default' => '',
                    'types' => self::GROUP_TYPES,
                ],
                'group_roles_assigned' => [
                    'type' => 'text',
                    'label' => __('Group Role to be assigned to new Group Members', 'wicket-acc'),
                    'help' => __('If multiple, separate entries with a comma.', 'wicket-acc'),
                    'default' => '',
                    'types' => self::GROUP_TYPES,
                ],
                'employer_relationship_types' => [
                    'hidden' => true,
                    'type' => 'text',
                    'label' => __('Person to Org Relationships to be considered for Employer', 'wicket-acc'),
                    'help' => __('Comma-separated relationship types shown as the Employer on the front-end card.', 'wicket-acc'),
                    'default' => '',
                    'types' => self::GROUP_TYPES,
                ],
                'email_address_type' => [
                    'type' => 'text',
                    'label' => __('Default email address type', 'wicket-acc'),
                    'help' => __('For example work, home, or personal.', 'wicket-acc'),
                    'default' => 'work',
                ],
                'phone_number_type' => [
                    'type' => 'text',
                    'label' => __('Default phone number type', 'wicket-acc'),
                    'help' => __('For example work, home, or mobile.', 'wicket-acc'),
                    'default' => 'work',
                ],
                'phone_match_type' => [
                    'hidden' => true,
                    'type' => 'text',
                    'label' => __('Phone match type', 'wicket-acc'),
                    'help' => __('Phone type used when matching imported people; blank means Any type.', 'wicket-acc'),
                    'default' => '',
                ],
                'sync_batch_size' => [
                    'hidden' => true,
                    'type' => 'int',
                    'label' => __('Sync batch size', 'wicket-acc'),
                    'help' => __('Positive integer; default 50.', 'wicket-acc'),
                    'default' => 50,
                ],
                'cleanup_ttl_days' => [
                    'hidden' => true,
                    'type' => 'int',
                    'label' => __('Cleanup retention (days)', 'wicket-acc'),
                    'help' => __('Days before completed staged records are purged. Default 30.', 'wicket-acc'),
                    'default' => 30,
                ],
                'merge_rules' => [
                    'type' => 'merge_rules',
                    'label' => __('Sync merge rules', 'wicket-acc'),
                    'help' => __('Per field: imported writes the CSV value; original keeps the MDP value.', 'wicket-acc'),
                    'default' => [
                        'first_name' => 'imported',
                        'last_name' => 'imported',
                        'email' => 'imported',
                        'phone' => 'imported',
                        'title' => 'imported',
                    ],
                ],
            ],
            self::GROUP_ACCESS => [
                'allow_add_member' => [
                    'type' => 'bool',
                    'label' => __('Give Membership Managers the ability to Add Members', 'wicket-acc'),
                    'help' => __('Lets managers add members from the front-end block.', 'wicket-acc'),
                    'default' => true,
                ],
                'add_relationships' => [
                    'type' => 'bool',
                    'label' => __('Give Membership Managers the ability to add Relationships', 'wicket-acc'),
                    'help' => __('Lets managers pick a relationship type when adding a member.', 'wicket-acc'),
                    'default' => true,
                    'types' => [ConfigService::TYPE_CASCADING, ConfigService::TYPE_DIRECT_ASSIGNMENT, ConfigService::TYPE_MEMBERSHIP_CYCLE, ConfigService::TYPE_RELATIONSHIP],
                ],
                'additional_relationship_types' => [
                    'type' => 'text',
                    'label' => __('Additional relationship types managers may assign', 'wicket-acc'),
                    'help' => __('Comma-separated relationship type slugs.', 'wicket-acc'),
                    'default' => '',
                    'types' => [ConfigService::TYPE_CASCADING, ConfigService::TYPE_DIRECT_ASSIGNMENT, ConfigService::TYPE_MEMBERSHIP_CYCLE, ConfigService::TYPE_RELATIONSHIP],
                ],
                'assign_roles' => [
                    'type' => 'bool',
                    'label' => __('Allow Membership Manager to assign Security Roles', 'wicket-acc'),
                    'help' => __('Lets managers choose security roles from the allow-list.', 'wicket-acc'),
                    'default' => true,
                    'types' => [ConfigService::TYPE_CASCADING, ConfigService::TYPE_DIRECT_ASSIGNMENT, ConfigService::TYPE_MEMBERSHIP_CYCLE, ConfigService::TYPE_RELATIONSHIP],
                ],
                'additional_security_roles' => [
                    'type' => 'text',
                    'label' => __('Additional security roles managers may assign', 'wicket-acc'),
                    'help' => __('Comma-separated MDP role slugs.', 'wicket-acc'),
                    'default' => '',
                    'types' => [ConfigService::TYPE_CASCADING, ConfigService::TYPE_DIRECT_ASSIGNMENT, ConfigService::TYPE_MEMBERSHIP_CYCLE, ConfigService::TYPE_RELATIONSHIP],
                ],
                'allow_remove' => [
                    'type' => 'bool',
                    'label' => __('Allow the ability to remove members', 'wicket-acc'),
                    'help' => __('Remove runs behind a confirmation modal.', 'wicket-acc'),
                    'default' => true,
                ],
                'end_relationships' => [
                    'hidden' => true,
                    'type' => 'bool',
                    'label' => __('End relationships on removal', 'wicket-acc'),
                    'help' => __('Ends the person-to-organization relationship when a member is removed.', 'wicket-acc'),
                    'default' => true,
                    'types' => [ConfigService::TYPE_CASCADING, ConfigService::TYPE_DIRECT_ASSIGNMENT, ConfigService::TYPE_MEMBERSHIP_CYCLE, ConfigService::TYPE_RELATIONSHIP],
                ],
                'end_relationship_types' => [
                    'hidden' => true,
                    'type' => 'text',
                    'label' => __('Relationship types to end on removal', 'wicket-acc'),
                    'help' => __('Comma-separated relationship type slugs; blank means all.', 'wicket-acc'),
                    'default' => '',
                    'types' => [ConfigService::TYPE_CASCADING, ConfigService::TYPE_DIRECT_ASSIGNMENT, ConfigService::TYPE_MEMBERSHIP_CYCLE, ConfigService::TYPE_RELATIONSHIP],
                ],
                'end_roles' => [
                    'hidden' => true,
                    'type' => 'bool',
                    'label' => __('End roles on removal', 'wicket-acc'),
                    'help' => __('Removes the assigned security roles when a member is removed.', 'wicket-acc'),
                    'default' => true,
                    'types' => [ConfigService::TYPE_CASCADING, ConfigService::TYPE_DIRECT_ASSIGNMENT, ConfigService::TYPE_MEMBERSHIP_CYCLE, ConfigService::TYPE_RELATIONSHIP],
                ],
                'end_role_types' => [
                    'hidden' => true,
                    'type' => 'text',
                    'label' => __('Role types to end on removal', 'wicket-acc'),
                    'help' => __('Comma-separated role slugs; blank means all.', 'wicket-acc'),
                    'default' => '',
                    'types' => [ConfigService::TYPE_CASCADING, ConfigService::TYPE_DIRECT_ASSIGNMENT, ConfigService::TYPE_MEMBERSHIP_CYCLE, ConfigService::TYPE_RELATIONSHIP],
                ],
                'allow_add_dates' => [
                    'hidden' => true,
                    'type' => 'bool',
                    'label' => __('Allow Group Manager to enter a start and end date when adding a member', 'wicket-acc'),
                    'help' => __('Empty start date uses the day the member is added; empty end date has no end.', 'wicket-acc'),
                    'default' => true,
                    'types' => self::GROUP_TYPES,
                ],
                'assign_group_roles' => [
                    'type' => 'bool',
                    'label' => __('Allow Group Manager to assign group roles', 'wicket-acc'),
                    'help' => __('Lets managers pick the group roles assigned to a member.', 'wicket-acc'),
                    'default' => false,
                    'types' => self::GROUP_TYPES,
                ],
                'allow_edit_dates' => [
                    'type' => 'bool',
                    'label' => __('Allow Group Manager to assign or edit the start and end date of a user\'s group role', 'wicket-acc'),
                    'help' => __('Per-role dates stay separate from org role dates.', 'wicket-acc'),
                    'default' => true,
                    'types' => self::GROUP_TYPES,
                ],
            ],
            self::GROUP_FRONT => [
                'relationship_types_listing' => [
                    'hidden' => true,
                    'type' => 'text',
                    'label' => __('Relationship Type(s) shown on the roster card', 'wicket-acc'),
                    'help' => __('Comma-separated relationship type slugs shown on the card.', 'wicket-acc'),
                    'default' => '',
                    'types' => [ConfigService::TYPE_CASCADING, ConfigService::TYPE_DIRECT_ASSIGNMENT, ConfigService::TYPE_MEMBERSHIP_CYCLE, ConfigService::TYPE_RELATIONSHIP],
                ],
                'label_roles' => [
                    'type' => 'text',
                    'label' => __('Security Roles label', 'wicket-acc'),
                    'help' => __('Replaces "Security Roles" in the Add a Member form and the Edit Member window. Leave blank to use the default.', 'wicket-acc'),
                    'default' => '',
                    'types' => [ConfigService::TYPE_CASCADING, ConfigService::TYPE_DIRECT_ASSIGNMENT, ConfigService::TYPE_MEMBERSHIP_CYCLE, ConfigService::TYPE_RELATIONSHIP],
                ],
                'label_relationship_type' => [
                    'type' => 'text',
                    'label' => __('Relationship Type label', 'wicket-acc'),
                    'help' => __('Replaces "Relationship Type" in the Add a Member form and the Edit Member window. Leave blank to use the default.', 'wicket-acc'),
                    'default' => '',
                    'types' => [ConfigService::TYPE_CASCADING, ConfigService::TYPE_DIRECT_ASSIGNMENT, ConfigService::TYPE_MEMBERSHIP_CYCLE, ConfigService::TYPE_RELATIONSHIP],
                ],
                'label_group_roles' => [
                    'type' => 'text',
                    'label' => __('Group Roles label', 'wicket-acc'),
                    'help' => __('Replaces "Group Roles" in the Add Group Member form and the Edit Group Member window. Leave blank to use the default.', 'wicket-acc'),
                    'default' => '',
                    'types' => self::GROUP_TYPES,
                ],
            ],
            self::GROUP_DEVELOPER => [
                'custom_code' => [
                    'type' => 'bool',
                    'label' => __('Enable custom code', 'wicket-acc'),
                    'help' => __('Master gate: while off, the developer values are kept but nothing runs.', 'wicket-acc'),
                    'default' => false,
                ],
                'config_key' => [
                    'type' => 'text',
                    'label' => __('Configuration key', 'wicket-acc'),
                    'help' => __('Machine name used in hook names, template paths, and the CSS class. Generated from the roster type and name when blank.', 'wicket-acc'),
                    'default' => '',
                ],
                'css_class' => [
                    'type' => 'text',
                    'label' => __('Additional CSS class(es)', 'wicket-acc'),
                    'help' => __('Added next to wicket-roster--{key}. Separate classes with a space.', 'wicket-acc'),
                    'default' => '',
                ],
                'custom_css' => [
                    'type' => 'textarea',
                    'label' => __('Custom CSS', 'wicket-acc'),
                    'help' => __('Scoped to this configuration only. Applied only while custom code is enabled.', 'wicket-acc'),
                    'default' => '',
                ],
                'dev_notes' => [
                    'type' => 'textarea',
                    'label' => __('Developer notes', 'wicket-acc'),
                    'help' => __('Notes for developers maintaining this configuration.', 'wicket-acc'),
                    'default' => '',
                ],
                'list_tag_marker' => [
                    'type' => 'text',
                    'label' => __('List tag marker', 'wicket-acc'),
                    'help' => __('Short marker shown next to the config name in the list while custom code is enabled.', 'wicket-acc'),
                    'default' => '',
                ],
                'template_override' => [
                    'type' => 'bool',
                    'label' => __('Allow theme template overrides', 'wicket-acc'),
                    'help' => __('Resolves only inside the active theme or child theme.', 'wicket-acc'),
                    'default' => false,
                ],
                'delegate_add' => [
                    'type' => 'bool',
                    'label' => __('Delegate the add action to a theme hook', 'wicket-acc'),
                    'help' => __('Resolves only from a registered-callback list.', 'wicket-acc'),
                    'default' => false,
                ],
                'delegate_remove' => [
                    'type' => 'bool',
                    'label' => __('Delegate the remove action to a theme hook', 'wicket-acc'),
                    'help' => __('Resolves only from a registered-callback list.', 'wicket-acc'),
                    'default' => false,
                ],
                'delegate_edit' => [
                    'type' => 'bool',
                    'label' => __('Delegate the edit action to a theme hook', 'wicket-acc'),
                    'help' => __('Resolves only from a registered-callback list.', 'wicket-acc'),
                    'default' => false,
                ],
                'debug' => [
                    'type' => 'bool',
                    'label' => __('Debug flags', 'wicket-acc'),
                    'help' => __('Emits roster debug information for this configuration.', 'wicket-acc'),
                    'default' => false,
                ],
            ],
        ];
    }

    /**
     * Default settings for a roster type (non-developer groups).
     *
     * @return array<string, mixed>
     */
    public static function defaults(string $rosterType): array
    {
        return self::defaultsForGroup(self::GROUP_DEFAULT, $rosterType)
            + self::defaultsForGroup(self::GROUP_ACCESS, $rosterType)
            + self::defaultsForGroup(self::GROUP_FRONT, $rosterType);
    }

    /**
     * @return array<string, mixed>
     */
    public static function developerDefaults(): array
    {
        return self::defaultsForGroup(self::GROUP_DEVELOPER, ConfigService::TYPE_CASCADING);
    }

    /**
     * Fields visible for a roster type in a group.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function fieldsFor(string $group, string $rosterType): array
    {
        $fields = self::fields()[$group] ?? [];

        return array_filter(
            $fields,
            static fn (array $def): bool => !isset($def['types']) || in_array($rosterType, $def['types'], true),
        );
    }

    /**
     * Fields the config screen renders for a group and roster type (hidden
     * fields stay stored and sanitized, but have no consumer yet).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function fieldsVisible(string $group, string $rosterType): array
    {
        return array_filter(
            self::fieldsFor($group, $rosterType),
            static fn (array $def): bool => empty($def['hidden']),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function defaultsForGroup(string $group, string $rosterType): array
    {
        $out = [];

        foreach (self::fieldsFor($group, $rosterType) as $key => $def) {
            $out[$key] = $def['default'];
        }

        return $out;
    }

    /**
     * Sanitize raw submitted settings for a roster type. Unknown keys are
     * dropped; missing keys fall back to the type defaults.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public static function sanitizeSettings(array $raw, string $rosterType): array
    {
        $out = [];

        foreach ([self::GROUP_DEFAULT, self::GROUP_ACCESS, self::GROUP_FRONT] as $group) {
            foreach (self::fieldsFor($group, $rosterType) as $key => $def) {
                $out[$key] = self::sanitizeField($def, $raw[$key] ?? null);
            }
        }

        return $out;
    }

    /**
     * Sanitize only the keys present in a submitted settings array, without
     * adding schema defaults. REST and direct writes coerce values (for
     * example the string "false" for a toggle) while keeping the stored shape
     * the caller sent.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public static function sanitizeSubmitted(array $raw): array
    {
        $defs = [];

        foreach (self::fields() as $group) {
            foreach ($group as $key => $def) {
                $defs[$key] = $def;
            }
        }

        $out = [];

        foreach ($raw as $key => $value) {
            $out[$key] = isset($defs[$key]) ? self::sanitizeField($defs[$key], $value) : $value;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public static function sanitizeDeveloperSubmitted(array $raw): array
    {
        $defs = self::fields()[self::GROUP_DEVELOPER] ?? [];
        $out = [];

        foreach ($raw as $key => $value) {
            if (!isset($defs[$key])) {
                continue;
            }

            $special = self::sanitizeDeveloperValue((string) $key, $value);
            $out[$key] = $special !== null ? $special : self::sanitizeField($defs[$key], $value);
        }

        return $out;
    }

    public static function sanitizeDeveloperSettings(array $raw): array
    {
        $out = [];

        foreach (self::fieldsFor(self::GROUP_DEVELOPER, ConfigService::TYPE_CASCADING) as $key => $def) {
            $special = self::sanitizeDeveloperValue($key, $raw[$key] ?? null);
            $out[$key] = $special !== null ? $special : self::sanitizeField($def, $raw[$key] ?? null);
        }

        return $out;
    }

    /**
     * Merge stored settings over defaults so an old or partial config opens
     * with every field present.
     *
     * @param array<string, mixed>|null $stored
     * @return array<string, mixed>
     */
    public static function withDefaults(?array $stored, string $rosterType, bool $developer = false): array
    {
        $defaults = $developer ? self::developerDefaults() : self::defaults($rosterType);
        $stored ??= [];
        $out = [];

        foreach ($defaults as $key => $default) {
            $value = array_key_exists($key, $stored) ? $stored[$key] : $default;
            $out[$key] = $value;
        }

        return $out;
    }

    /**
     * Roles named anywhere in the settings, for the MDP check.
     *
     * @param array<string, mixed> $settings
     * @return string[]
     */
    public static function namedRoles(array $settings): array
    {
        $names = [];

        foreach (['base_member_role', 'base_security_roles', 'additional_security_roles', 'end_role_types'] as $key) {
            $names = array_merge($names, self::splitList($settings[$key] ?? ''));
        }

        foreach (['security_roles'] as $key) {
            $value = $settings[$key] ?? [];
            $names = array_merge($names, is_array($value) ? $value : self::splitList($value));
        }

        return self::uniqueStrings($names);
    }

    /**
     * Relationship types named anywhere in the settings, for the MDP check.
     *
     * @param array<string, mixed> $settings
     * @return string[]
     */
    public static function namedRelationshipTypes(array $settings): array
    {
        $names = [];

        foreach ([
            'relationship_type',
            'additional_relationship_types',
            'relationship_types_listing',
            'end_relationship_types',
            'employer_relationship_types',
        ] as $key) {
            $names = array_merge($names, self::splitList($settings[$key] ?? ''));
        }

        $protected = $settings['protected_relationship_types'] ?? [];
        $names = array_merge($names, is_array($protected) ? $protected : self::splitList($protected));

        return self::uniqueStrings($names);
    }

    /**
     * @return string[]
     */
    private static function splitList(mixed $value): array
    {
        if (is_array($value)) {
            $value = implode(',', array_map(static fn ($v): string => is_scalar($v) ? (string) $v : '', $value));
        }

        if (!is_string($value) || trim($value) === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $v): bool => $v !== ''));
    }

    /**
     * @param array<int, mixed> $names
     * @return string[]
     */
    private static function uniqueStrings(array $names): array
    {
        $out = [];

        foreach ($names as $name) {
            if (is_scalar($name)) {
                $name = trim((string) $name);
                if ($name !== '') {
                    $out[] = $name;
                }
            }
        }

        return array_values(array_unique($out));
    }

    private static function sanitizeField(array $def, mixed $value): mixed
    {
        return match ($def['type']) {
            'bool' => $value === null ? (bool) $def['default'] : filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'int' => self::sanitizeInt($value, (int) $def['default']),
            'list' => self::sanitizeList($value),
            'merge_rules' => self::sanitizeMergeRules($value, (array) $def['default']),
            'textarea' => sanitize_textarea_field(is_scalar($value) ? (string) $value : ''),
            default => sanitize_text_field(is_scalar($value) ? (string) $value : ''),
        };
    }

    /**
     * @return string[]
     */
    private static function sanitizeList(mixed $value): array
    {
        $out = [];

        foreach (self::splitList($value) as $item) {
            $item = sanitize_text_field($item);
            if ($item !== '') {
                $out[] = $item;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @param array<string, string> $default
     * @return array<string, string>
     */
    private static function sanitizeMergeRules(mixed $value, array $default): array
    {
        $value = is_array($value) ? $value : [];
        $out = [];

        foreach (array_keys($default) as $field) {
            $rule = $value[$field] ?? null;
            $out[$field] = is_string($rule) && in_array($rule, ['imported', 'original'], true)
                ? $rule
                : ($default[$field] ?? 'imported');
        }

        return $out;
    }

    /**
     * Developer Settings get dedicated sanitizers: the config key becomes a
     * machine name, CSS classes become valid class tokens, and custom CSS
     * drops the injection vectors the plan forbids.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private static function sanitizeDeveloperValue(string $key, mixed $value): mixed
    {
        if ($key === 'config_key') {
            $value = strtolower(is_scalar($value) ? (string) $value : '');
            $value = (string) preg_replace('/[^a-z0-9_]+/', '_', $value);

            return trim($value, '_');
        }

        if ($key === 'css_class') {
            $tokens = preg_split('/\s+/', trim(is_scalar($value) ? (string) $value : '')) ?: [];
            $tokens = array_filter(array_map('sanitize_html_class', $tokens), static fn (string $t): bool => $t !== '');

            return implode(' ', $tokens);
        }

        if ($key === 'custom_css') {
            return self::sanitizeCustomCss(is_scalar($value) ? (string) $value : '');
        }

        return null;
    }

    /**
     * Strip the injection vectors the plan forbids from custom CSS. Runs to a
     * fixed point so nested strings cannot reconstruct a forbidden token.
     */
    public static function sanitizeCustomCss(string $css): string
    {
        $previous = null;

        while ($previous !== $css) {
            $previous = $css;
            $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);
            $css = (string) preg_replace('#</style#i', '', $css);
            $css = (string) preg_replace('/@import/i', '', $css);
            $css = (string) preg_replace('/expression\s*\(/i', '', $css);
            $css = (string) preg_replace('/url\s*\(/i', '', $css);
            $css = str_replace(['<', '>', '\\'], '', $css);
        }

        return sanitize_textarea_field($css);
    }

    private static function sanitizeInt(mixed $value, int $default): int
    {
        if (!is_numeric($value)) {
            return $default;
        }

        $int = (int) $value;

        return $int > 0 ? $int : $default;
    }
}
