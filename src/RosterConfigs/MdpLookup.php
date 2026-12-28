<?php

declare(strict_types=1);

namespace WicketAcc\RosterConfigs;

// No direct access
defined('ABSPATH') || exit;

/**
 * Read-only MDP lookups for roster config validation (WWID-3033, M2 T1).
 *
 * Two lookups: security role slugs (GET /roles) and person-to-organization
 * relationship type slugs (via wicket_get_resource_types). Both are cached
 * in a transient for CACHE_TTL seconds. A failed lookup returns null so the
 * validator can tell "unknown value" apart from "could not check".
 *
 * @see atlas://plans/feature-roster-manager-block.md (M0 probe findings)
 */
final class MdpLookup
{
    public const TRANSIENT_ROLES = 'wicket_acc_roster_mdp_roles';
    public const TRANSIENT_REL_TYPES = 'wicket_acc_roster_mdp_rel_types';
    public const CACHE_TTL = 12 * HOUR_IN_SECONDS;

    public function __construct(
        private ?array $rolesOverride = null,
        private ?array $relTypesOverride = null,
    ) {}

    /**
     * MDP role slugs, or null when the lookup is unavailable.
     *
     * @return string[]|null
     */
    public function roles(bool $refresh = false): ?array
    {
        if ($this->rolesOverride !== null) {
            return $this->rolesOverride;
        }

        if ($refresh) {
            delete_transient(self::TRANSIENT_ROLES);
        }

        $cached = get_transient(self::TRANSIENT_ROLES);

        if (is_array($cached)) {
            return $cached;
        }

        $slugs = $this->fetchRoles();

        if ($slugs === null) {
            return null;
        }

        // Never cache an empty list: a transient MDP hiccup must not block
        // publish for the whole cache window.
        if ($slugs !== []) {
            set_transient(self::TRANSIENT_ROLES, $slugs, self::CACHE_TTL);
        }

        return $slugs;
    }

    /**
     * Person-to-organization relationship type slugs, or null when
     * unavailable.
     *
     * @return string[]|null
     */
    public function relationshipTypes(bool $refresh = false): ?array
    {
        if ($this->relTypesOverride !== null) {
            return $this->relTypesOverride;
        }

        if ($refresh) {
            delete_transient(self::TRANSIENT_REL_TYPES);
        }

        $cached = get_transient(self::TRANSIENT_REL_TYPES);

        if (is_array($cached)) {
            return $cached;
        }

        $slugs = $this->fetchRelationshipTypes();

        if ($slugs === null) {
            return null;
        }

        if ($slugs !== []) {
            set_transient(self::TRANSIENT_REL_TYPES, $slugs, self::CACHE_TTL);
        }

        return $slugs;
    }

    public static function flush(): void
    {
        delete_transient(self::TRANSIENT_ROLES);
        delete_transient(self::TRANSIENT_REL_TYPES);
    }

    /**
     * @return string[]|null
     */
    private const ROLES_PAGE_SIZE = 100;
    private const ROLES_MAX_PAGES = 50;

    /**
     * Read every page of GET /roles. Any page failure returns null so the
     * validator never treats a partial list as complete.
     *
     * @return string[]|null
     */
    private function fetchRoles(): ?array
    {
        try {
            if (!function_exists('WACC')) {
                return null;
            }

            $client = WACC()->Mdp()->initClient();

            if (!$client) {
                return null;
            }

            $all = [];
            $page = 1;

            do {
                $response = $client->get(
                    'roles?page%5Bnumber%5D=' . $page . '&page%5Bsize%5D=' . self::ROLES_PAGE_SIZE
                );

                if (!is_array($response)) {
                    return null;
                }

                $slugs = self::extractSlugs($response, ['name', 'slug']);

                if ($slugs === null) {
                    return null;
                }

                $all = array_merge($all, $slugs);
                $totalPages = (int) ($response['meta']['page']['total_pages'] ?? 0);
                $itemCount = is_array($response['data'] ?? null) ? count($response['data']) : 0;
                $page++;
            } while (
                $page <= self::ROLES_MAX_PAGES
                && ($totalPages > 0 ? $page <= $totalPages : $itemCount >= self::ROLES_PAGE_SIZE)
            );

            // Never cache a truncated list as complete: a partial list would
            // falsely block valid roles past the page cap.
            if ($totalPages > self::ROLES_MAX_PAGES || ($totalPages === 0 && $itemCount >= self::ROLES_PAGE_SIZE)) {
                return null;
            }

            return array_values(array_unique($all));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return string[]|null
     */
    private function fetchRelationshipTypes(): ?array
    {
        if (!function_exists('wicket_get_resource_types')) {
            return null;
        }

        try {
            $response = wicket_get_resource_types('relationships-person-to-organization');
        } catch (\Throwable) {
            return null;
        }

        if (!is_array($response)) {
            return null;
        }

        return self::extractSlugs($response, ['slug', 'name']);
    }

    /**
     * Pull a slug list out of a JSON:API-shaped response. Returns null when
     * the response carries no data array (a failure, not an empty list).
     *
     * @param array<int, string> $keys
     * @return string[]|null
     */
    private static function extractSlugs(array $response, array $keys): ?array
    {
        $items = $response['data'] ?? null;

        if (!is_array($items)) {
            return null;
        }

        $slugs = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $attributes = is_array($item['attributes'] ?? null) ? $item['attributes'] : [];

            foreach ($keys as $key) {
                $value = $attributes[$key] ?? $item[$key] ?? null;

                if (is_string($value) && trim($value) !== '') {
                    $slugs[] = trim($value);
                    break;
                }
            }
        }

        return array_values(array_unique($slugs));
    }
}
