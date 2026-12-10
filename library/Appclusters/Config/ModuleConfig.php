<?php

namespace Icinga\Module\Appclusters\Config;

use Icinga\Application\Config;

/**
 * Strongly-typed configuration reader for the App Clusters module.
 *
 * Reads settings from /etc/icingaweb2/modules/appclusters/config.ini
 * and enforces strict sanitization, length limits, and safe defaults.
 */
class ModuleConfig
{
    public const SORT_SEVERITY = 'severity';
    public const SORT_NAME = 'name';
    public const SORT_HOSTS = 'hosts';
    public const SORT_SHARED = 'shared';

    public const DEFAULT_APPID_VAR = 'appid';
    public const DEFAULT_REFRESH_INTERVAL = 30;
    public const DEFAULT_CLUSTERS_PER_PAGE = 60;
    public const DEFAULT_HOSTS_PER_PAGE = 50;

    public const MAX_VAR_NAME_LENGTH = 128;

    /** @var string */
    private $appIdVar;

    /** @var bool */
    private $caseSensitive;

    /** @var bool */
    private $useHardState;

    /** @var bool */
    private $includeServices;

    /** @var int */
    private $refreshInterval;

    /** @var string */
    private $defaultSort;

    /** @var int */
    private $clustersPerPage;

    /** @var int */
    private $hostsPerPage;

    public function __construct(
        string $appIdVar = self::DEFAULT_APPID_VAR,
        bool $caseSensitive = true,
        bool $useHardState = false,
        bool $includeServices = true,
        int $refreshInterval = self::DEFAULT_REFRESH_INTERVAL,
        string $defaultSort = self::SORT_SEVERITY,
        int $clustersPerPage = self::DEFAULT_CLUSTERS_PER_PAGE,
        int $hostsPerPage = self::DEFAULT_HOSTS_PER_PAGE
    ) {
        $this->appIdVar = self::normalizeVarName($appIdVar, self::DEFAULT_APPID_VAR);
        $this->caseSensitive = $caseSensitive;
        $this->useHardState = $useHardState;
        $this->includeServices = $includeServices;
        $this->refreshInterval = $refreshInterval <= 0 ? 0 : max(5, min(3600, $refreshInterval));
        $this->defaultSort = self::normalizeSort($defaultSort);
        $this->clustersPerPage = max(12, min(500, $clustersPerPage));
        $this->hostsPerPage = max(10, min(250, $hostsPerPage));
    }

    public static function load(): self
    {
        $cfg = Config::module('appclusters');

        $appIdVar = (string) $cfg->get('variables', 'appid_var', self::DEFAULT_APPID_VAR);
        $caseSensitive = self::toBool($cfg->get('variables', 'case_sensitive', '1'), true);
        $useHardState = self::toBool($cfg->get('health', 'use_hard_state', '0'), false);
        $includeServices = self::toBool($cfg->get('health', 'include_services', '1'), true);
        $refreshInterval = (int) $cfg->get('display', 'refresh_interval', (string) self::DEFAULT_REFRESH_INTERVAL);
        $defaultSort = (string) $cfg->get('display', 'default_sort', self::SORT_SEVERITY);
        $clustersPerPage = (int) $cfg->get('display', 'clusters_per_page', (string) self::DEFAULT_CLUSTERS_PER_PAGE);
        $hostsPerPage = (int) $cfg->get('display', 'hosts_per_page', (string) self::DEFAULT_HOSTS_PER_PAGE);

        return new self(
            $appIdVar,
            $caseSensitive,
            $useHardState,
            $includeServices,
            $refreshInterval,
            $defaultSort,
            $clustersPerPage,
            $hostsPerPage
        );
    }

    public function getAppIdVar(): string
    {
        return $this->appIdVar;
    }

    public function isCaseSensitive(): bool
    {
        return $this->caseSensitive;
    }

    public function useHardState(): bool
    {
        return $this->useHardState;
    }

    public function includeServices(): bool
    {
        return $this->includeServices;
    }

    public function getRefreshInterval(): int
    {
        return $this->refreshInterval;
    }

    public function getDefaultSort(): string
    {
        return $this->defaultSort;
    }

    public function getClustersPerPage(): int
    {
        return $this->clustersPerPage;
    }

    public function getHostsPerPage(): int
    {
        return $this->hostsPerPage;
    }

    public static function normalizeSort(?string $sort, string $fallback = self::SORT_SEVERITY): string
    {
        $allowed = [
            self::SORT_SEVERITY,
            self::SORT_NAME,
            self::SORT_HOSTS,
            self::SORT_SHARED,
        ];

        $value = strtolower(self::stripControlChars((string) $sort));
        if (in_array($value, $allowed, true)) {
            return $value;
        }

        return in_array($fallback, $allowed, true) ? $fallback : self::SORT_SEVERITY;
    }

    /**
     * Normalize Icinga 2 custom variable names (strips $...$, host.vars., vars. prefixes).
     */
    public static function normalizeVarName(string $raw, string $fallback = self::DEFAULT_APPID_VAR): string
    {
        $name = self::stripControlChars($raw);
        $name = trim($name, '$');

        if (stripos($name, 'host.vars.') === 0) {
            $name = substr($name, 10);
        } elseif (stripos($name, 'vars.') === 0) {
            $name = substr($name, 5);
        }

        $name = substr(trim($name), 0, self::MAX_VAR_NAME_LENGTH);

        if ($name === '' || ! preg_match('/^[A-Za-z0-9_.-]+$/', $name)) {
            return $fallback;
        }

        return $name;
    }

    public static function stripControlChars(string $value): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value));
    }

    /**
     * @param mixed $value
     */
    private static function toBool($value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value === null || $value === '') {
            return $default;
        }

        $lower = strtolower(self::stripControlChars((string) $value));
        if (in_array($lower, ['1', 'true', 'yes', 'y', 'on'], true)) {
            return true;
        }

        if (in_array($lower, ['0', 'false', 'no', 'n', 'off'], true)) {
            return false;
        }

        return $default;
    }
}
