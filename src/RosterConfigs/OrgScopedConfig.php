<?php

declare(strict_types=1);

namespace WicketAcc\RosterConfigs;

use WicketORM\Services\Strategies\RosterManagementStrategy;

// No direct access
defined('ABSPATH') || exit;

/**
 * Instance-scoped config and strategy pair for one org or group (WWID-3033,
 * plan M4 T1).
 *
 * Built by ConfigService::forOrg($uuid) and held only by the caller. It never
 * writes WicketORM\Services\ConfigService::$staticConfig, so nothing else on
 * the request sees it and the global OrgMan boot path stays byte-identical.
 * The wicket/roster-config/resolve filter runs only while this object is
 * built, never on the global read path.
 *
 * @see atlas://plans/feature-roster-manager-block.md
 */
final class OrgScopedConfig
{
    /**
     * @param array<string, mixed> $config       Scoped WicketORM-shaped config array.
     * @param array<string, mixed> $rosterConfig Roster config row (id, name, roster_type, status, settings, developer_settings).
     */
    public function __construct(
        private string $uuid,
        private string $kind,
        private array $config,
        private RosterManagementStrategy $strategy,
        private array $rosterConfig,
    ) {
    }

    /**
     * The org or group UUID this scope was built for (lowercase).
     */
    public function uuid(): string
    {
        return $this->uuid;
    }

    /**
     * 'org' or 'group'.
     */
    public function kind(): string
    {
        return $this->kind;
    }

    /**
     * Roster config id that drives this scope.
     */
    public function configId(): int
    {
        return (int) ($this->rosterConfig['id'] ?? 0);
    }

    /**
     * Roster config type (cascading, direct_assignment, groups, membership_cycle, relationship).
     */
    public function rosterType(): string
    {
        return (string) ($this->rosterConfig['roster_type'] ?? '');
    }

    /**
     * The full scoped config array (with the resolve filter applied).
     *
     * @return array<string, mixed>
     */
    public function config(): array
    {
        return $this->config;
    }

    /**
     * The strategy built for this scope's roster type.
     */
    public function strategy(): RosterManagementStrategy
    {
        return $this->strategy;
    }

    /**
     * The roster config row that drives this scope.
     *
     * @return array<string, mixed>
     */
    public function rosterConfig(): array
    {
        return $this->rosterConfig;
    }
}
