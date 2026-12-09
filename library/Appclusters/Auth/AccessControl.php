<?php

namespace Icinga\Module\Appclusters\Auth;

use Icinga\Authentication\Auth;

/**
 * Native Icinga Web 2 role-based access control & App ID restriction evaluator.
 *
 * Integrates directly with Configuration -> Authentication -> Roles via:
 *   Permissions:
 *     - appclusters/view
 *     - appclusters/config (or core config/modules)
 *   Restrictions:
 *     - appclusters/filter/appids
 *
 * Security guarantees:
 *   1. Fail-closed by default: unauthenticated users or users without appclusters/view
 *      are denied all clusters.
 *   2. Per-role evaluation: a user is unrestricted only if explicitly unrestricted or if
 *      at least one role granting appclusters/view has no appclusters/filter/appids restriction.
 *   3. Stacks cleanly on top of Icinga DB's Auth::applyRestrictions() object filters.
 */
class AccessControl
{
    public const PERM_VIEW = 'appclusters/view';
    public const PERM_CONFIG = 'appclusters/config';
    public const RESTRICTION_APPIDS = 'appclusters/filter/appids';

    private const MAX_PATTERNS = 100;
    private const MAX_PATTERN_LENGTH = 160;

    /** @var Auth */
    private $auth;

    /** @var bool True only for explicitly unrestricted admins or granting roles with zero restrictions */
    private $isUnrestricted = false;

    /**
     * Per-role evaluated App ID pattern lists.
     *
     * @var array<int, string[]>
     */
    private $rolePatternLists = [];

    public function __construct(?Auth $auth = null)
    {
        $this->auth = $auth ?? Auth::getInstance();
        $this->resolveRoleScopes();
    }

    public static function current(): self
    {
        return new self(Auth::getInstance());
    }

    public function isUnrestricted(): bool
    {
        return $this->isUnrestricted;
    }

    public function canView(): bool
    {
        return $this->auth->isAuthenticated()
            && ($this->auth->hasPermission(self::PERM_VIEW) || $this->auth->hasPermission('*'));
    }

    public function canConfigure(): bool
    {
        return $this->auth->isAuthenticated()
            && (
                $this->auth->hasPermission(self::PERM_CONFIG)
                || $this->auth->hasPermission('config/modules')
                || $this->auth->hasPermission('*')
            );
    }

    public function isAppIdAllowed(string $appId): bool
    {
        if (! $this->canView() || $appId === '') {
            return false;
        }

        if ($this->isUnrestricted) {
            return true;
        }

        foreach ($this->rolePatternLists as $patterns) {
            if (self::matchesAnyPattern($appId, $patterns)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve per-role App ID restrictions using strict fail-closed logic.
     */
    private function resolveRoleScopes(): void
    {
        if (! $this->auth->isAuthenticated()) {
            $this->isUnrestricted = false;
            $this->rolePatternLists = [];

            return;
        }

        $user = $this->auth->getUser();
        if ($user === null) {
            $this->isUnrestricted = false;
            $this->rolePatternLists = [];

            return;
        }

        if ($user->isUnrestricted()) {
            $this->isUnrestricted = true;
            $this->rolePatternLists = [];

            return;
        }

        $roles = method_exists($user, 'getRoles') ? $user->getRoles() : [];
        if (! empty($roles)) {
            $patternLists = [];
            foreach ($roles as $role) {
                if (! $role->grants(self::PERM_VIEW) && ! $role->grants('*')) {
                    continue;
                }

                $raw = $role->getRestrictions(self::RESTRICTION_APPIDS);
                $patterns = self::parseSingleRestriction($raw);

                if ($patterns === null) {
                    // This granting role has no App ID restrictions
                    $this->isUnrestricted = true;
                    $this->rolePatternLists = [];

                    return;
                }

                $patternLists[] = $patterns;
            }

            // Fail-closed: if no role granted view access, rolePatternLists stays empty (denies all)
            $this->isUnrestricted = false;
            $this->rolePatternLists = $patternLists;

            return;
        }

        // Fallback when User::getRoles() is empty/unavailable in a custom auth backend
        $rawList = $this->auth->getRestrictions(self::RESTRICTION_APPIDS);
        if (empty($rawList)) {
            $this->isUnrestricted = $this->canView();
            $this->rolePatternLists = [];

            return;
        }

        $parsed = self::parsePatternList($rawList);
        $this->isUnrestricted = false;
        $this->rolePatternLists = ! empty($parsed) ? [$parsed] : [];
    }

    /**
     * @param mixed $raw
     * @return string[]|null Null when no restriction is configured on this role
     */
    private static function parseSingleRestriction($raw): ?array
    {
        if ($raw === null) {
            return null;
        }

        if (is_array($raw)) {
            $parsed = self::parsePatternList($raw);

            return empty($parsed) ? null : $parsed;
        }

        $str = trim((string) $raw);
        if ($str === '') {
            return null;
        }

        $parsed = self::parsePatternList([$str]);

        return empty($parsed) ? null : $parsed;
    }

    /**
     * @param array<int, mixed> $rawList
     * @return string[]
     */
    private static function parsePatternList(array $rawList): array
    {
        $patterns = [];
        foreach ($rawList as $raw) {
            foreach (preg_split('/[,;\r\n]+/', (string) $raw) ?: [] as $part) {
                $trimmed = substr(trim($part), 0, self::MAX_PATTERN_LENGTH);
                if ($trimmed !== '') {
                    $patterns[] = $trimmed;
                    if (count($patterns) >= self::MAX_PATTERNS) {
                        return array_values(array_unique($patterns));
                    }
                }
            }
        }

        return array_values(array_unique($patterns));
    }

    /**
     * Match an App ID case-insensitively against wildcard patterns (* supported).
     *
     * @param string[] $patterns
     */
    private static function matchesAnyPattern(string $value, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if ($pattern === '*') {
                return true;
            }

            $regex = '/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/i';
            if (preg_match($regex, $value) === 1) {
                return true;
            }
        }

        return false;
    }
}
