<?php

namespace Icinga\Module\Appclusters\Model;

use Icinga\Module\Appclusters\Config\ModuleConfig;

/**
 * Pure domain helpers for App Clusters: status rollups, sorting, lightweight summary dataset
 * assembly (zero per-host arrays), and on-demand host normalization for drilldown views.
 */
class ClusterBuilder
{
    public const STATUS_CRITICAL = 'critical';
    public const STATUS_WARNING = 'warning';
    public const STATUS_PENDING = 'pending';
    public const STATUS_OK = 'ok';

    /** @var array<string, int> */
    private const SEVERITY_RANK = [
        self::STATUS_CRITICAL => 0,
        self::STATUS_WARNING  => 1,
        self::STATUS_PENDING  => 2,
        self::STATUS_OK       => 3,
    ];

    /**
     * Build a lightweight summary-only dataset (no per-host arrays, no shared-host name lists).
     *
     * @param array<int, string> $cidToLabel
     * @param array<int, array<string, int>> $clusterHostCounts
     * @param array<int, array<string, int>> $clusterServiceCounts
     * @param array<string, array{a: int, b: int, count: int, status: string}> $pairOverlaps
     * @param array<int, bool> $matchedByHostCids
     * @return array<string, mixed>
     */
    public static function buildSummaryDataset(
        array $cidToLabel,
        array $clusterHostCounts,
        array $clusterServiceCounts,
        array $pairOverlaps,
        int $clusteredHosts,
        int $multiAppHosts,
        int $totalMemberships,
        ModuleConfig $config,
        float $elapsedMs = 0.0,
        int $unclusteredHosts = 0,
        ?string $sortOverride = null,
        array $matchedByHostCids = []
    ): array {
        $includeServices = $config->includeServices();
        $useHard = $config->useHardState();
        $caseSensitive = $config->isCaseSensitive();
        $sortBy = ModuleConfig::normalizeSort($sortOverride, $config->getDefaultSort());

        $links = [];
        $relatedByCid = [];

        foreach ($pairOverlaps as $overlap) {
            $cidA = $overlap['a'];
            $cidB = $overlap['b'];
            if (! isset($cidToLabel[$cidA], $cidToLabel[$cidB])) {
                continue;
            }

            $labelA = $cidToLabel[$cidA];
            $labelB = $cidToLabel[$cidB];
            $sharedCount = $overlap['count'];
            $worstStatus = $overlap['status'];

            $links[] = [
                'source'       => $labelA,
                'target'       => $labelB,
                'shared_count' => $sharedCount,
                'status'       => $worstStatus,
            ];

            $relatedByCid[$cidA][] = [
                'id'           => $labelB,
                'shared_count' => $sharedCount,
                'status'       => $worstStatus,
            ];
            $relatedByCid[$cidB][] = [
                'id'           => $labelA,
                'shared_count' => $sharedCount,
                'status'       => $worstStatus,
            ];
        }

        self::sortLinks($links);

        $clusters = [];
        $statusCounts = [
            self::STATUS_OK       => 0,
            self::STATUS_WARNING  => 0,
            self::STATUS_CRITICAL => 0,
            self::STATUS_PENDING  => 0,
        ];

        foreach ($clusterHostCounts as $cid => $hostCounts) {
            if (($hostCounts['total'] ?? 0) <= 0 || ! isset($cidToLabel[$cid])) {
                continue;
            }

            $label = $cidToLabel[$cid];
            $serviceCounts = $clusterServiceCounts[$cid] ?? self::emptyServiceCounts();
            $clusterStatus = self::computeClusterStatus($hostCounts, $serviceCounts, $includeServices);
            $statusCounts[$clusterStatus]++;

            $related = $relatedByCid[$cid] ?? [];
            usort($related, static function (array $a, array $b): int {
                if ($a['shared_count'] !== $b['shared_count']) {
                    return $b['shared_count'] <=> $a['shared_count'];
                }

                return strnatcasecmp($a['id'], $b['id']);
            });

            $entry = [
                'id'               => $label,
                'status'           => $clusterStatus,
                'severity_rank'    => self::severityRank($clusterStatus),
                'host_counts'      => $hostCounts,
                'service_counts'   => $serviceCounts,
                'related_clusters' => $related,
                'related_count'    => count($related),
            ];

            if (! empty($matchedByHostCids[$cid])) {
                $entry['matched_host'] = true;
            }

            $clusters[] = $entry;
        }

        self::sortClusters($clusters, $sortBy);

        return [
            'summary' => [
                'total_clusters'    => count($clusters),
                'ok_clusters'       => $statusCounts[self::STATUS_OK],
                'warning_clusters'  => $statusCounts[self::STATUS_WARNING],
                'critical_clusters' => $statusCounts[self::STATUS_CRITICAL],
                'pending_clusters'  => $statusCounts[self::STATUS_PENDING],
                'clustered_hosts'   => $clusteredHosts,
                'multi_app_hosts'   => $multiAppHosts,
                'total_memberships' => $totalMemberships,
                'shared_links'      => count($links),
                'unclustered_hosts' => max(0, $unclusteredHosts),
            ],
            'clusters' => $clusters,
            'links'    => $links,
            'meta'     => [
                'appid_var'        => $config->getAppIdVar(),
                'include_services' => $includeServices,
                'use_hard_state'   => $useHard,
                'case_sensitive'   => $caseSensitive,
                'sort'             => $sortBy,
                'elapsed_ms'       => $elapsedMs,
                'generated_at'     => time(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function emptySummaryDataset(
        ModuleConfig $config,
        float $elapsedMs = 0.0,
        int $unclusteredHosts = 0,
        ?string $sortOverride = null
    ): array {
        return self::buildSummaryDataset(
            [],
            [],
            [],
            [],
            0,
            0,
            0,
            $config,
            $elapsedMs,
            $unclusteredHosts,
            $sortOverride
        );
    }

    /**
     * Normalize a single host record for drilldown views (Cluster Detail / Map Inspector).
     *
     * @param array<string, mixed> $rawHost
     * @param array<string, mixed> $svcSummary
     * @return array<string, mixed>
     */
    public static function normalizeHost(
        array $rawHost,
        array $svcSummary,
        bool $useHard,
        bool $includeServices
    ): array {
        $stateNum = $useHard ? (int) ($rawHost['hard_state'] ?? 99) : (int) ($rawHost['soft_state'] ?? 99);
        $isOverdue = ! empty($rawHost['is_overdue']);

        // Icinga DB host states: 0 = UP, 1 = DOWN, 2 = UNREACHABLE, 99 = PENDING
        if ($stateNum === 0) {
            $hostState = 'up';
            $stateLabel = 'UP';
            $hostStatus = $isOverdue ? self::STATUS_CRITICAL : self::STATUS_OK;
        } elseif ($stateNum === 1) {
            $hostState = 'down';
            $stateLabel = 'DOWN';
            $hostStatus = self::STATUS_CRITICAL;
        } elseif ($stateNum === 2) {
            $hostState = 'unreachable';
            $stateLabel = 'UNREACHABLE';
            $hostStatus = self::STATUS_WARNING;
        } else {
            $hostState = 'pending';
            $stateLabel = 'PENDING';
            $hostStatus = self::STATUS_PENDING;
        }

        $effectiveStatus = $hostStatus;
        if ($includeServices) {
            if (($svcSummary['critical'] ?? 0) > 0 || ($svcSummary['overdue'] ?? 0) > 0) {
                $effectiveStatus = self::worseStatus($effectiveStatus, self::STATUS_CRITICAL);
            } elseif (($svcSummary['warning'] ?? 0) > 0 || ($svcSummary['unknown'] ?? 0) > 0) {
                $effectiveStatus = self::worseStatus($effectiveStatus, self::STATUS_WARNING);
            }
        }

        return [
            'id'                => (string) $rawHost['id'],
            'name'              => (string) $rawHost['name'],
            'display_name'      => (string) ($rawHost['display_name'] ?: $rawHost['name']),
            'address'           => (string) ($rawHost['address'] ?? ''),
            'host_state'        => $hostState,
            'state_label'       => $stateLabel,
            'effective_status'  => $effectiveStatus,
            'is_problem'        => ! empty($rawHost['is_problem']) || $effectiveStatus === self::STATUS_CRITICAL || $effectiveStatus === self::STATUS_WARNING,
            'is_handled'        => ! empty($rawHost['is_handled']),
            'is_acknowledged'   => ! empty($rawHost['is_acknowledged']),
            'in_downtime'       => ! empty($rawHost['in_downtime']),
            'is_overdue'        => $isOverdue,
            'output'            => (string) ($rawHost['output'] ?? ''),
            'last_state_change' => $rawHost['last_state_change'] ?? null,
            'appids'            => [],
            'other_appids'      => [],
            'is_multi_app'      => false,
            'services'          => $svcSummary,
        ];
    }

    /**
     * Sort member hosts: worst status first, then unhandled problems, then multi-app, then name.
     *
     * @param array<int, array<string, mixed>> $hosts
     */
    public static function sortHosts(array &$hosts): void
    {
        usort($hosts, static function (array $a, array $b): int {
            $ra = self::severityRank((string) ($a['effective_status'] ?? self::STATUS_PENDING));
            $rb = self::severityRank((string) ($b['effective_status'] ?? self::STATUS_PENDING));
            if ($ra !== $rb) {
                return $ra <=> $rb;
            }
            if (($a['is_handled'] ?? false) !== ($b['is_handled'] ?? false)) {
                return ($a['is_handled'] ?? false) <=> ($b['is_handled'] ?? false);
            }
            if (($a['is_multi_app'] ?? false) !== ($b['is_multi_app'] ?? false)) {
                return ($b['is_multi_app'] ?? false) <=> ($a['is_multi_app'] ?? false);
            }

            return strnatcasecmp((string) ($a['display_name'] ?? ''), (string) ($b['display_name'] ?? ''));
        });
    }

    /**
     * @param array<int, array<string, mixed>> $clusters
     */
    public static function sortClusters(array &$clusters, string $sortBy): void
    {
        usort($clusters, static function (array $a, array $b) use ($sortBy): int {
            if ($sortBy === ModuleConfig::SORT_NAME) {
                return strnatcasecmp($a['id'], $b['id']);
            }
            if ($sortBy === ModuleConfig::SORT_HOSTS) {
                if ($a['host_counts']['total'] !== $b['host_counts']['total']) {
                    return $b['host_counts']['total'] <=> $a['host_counts']['total'];
                }

                return strnatcasecmp($a['id'], $b['id']);
            }
            if ($sortBy === ModuleConfig::SORT_SHARED) {
                if ($a['host_counts']['multi_app'] !== $b['host_counts']['multi_app']) {
                    return $b['host_counts']['multi_app'] <=> $a['host_counts']['multi_app'];
                }
                if ($a['related_count'] !== $b['related_count']) {
                    return $b['related_count'] <=> $a['related_count'];
                }

                return strnatcasecmp($a['id'], $b['id']);
            }

            if ($a['severity_rank'] !== $b['severity_rank']) {
                return $a['severity_rank'] <=> $b['severity_rank'];
            }
            if ($a['host_counts']['problems'] !== $b['host_counts']['problems']) {
                return $b['host_counts']['problems'] <=> $a['host_counts']['problems'];
            }
            if ($a['host_counts']['total'] !== $b['host_counts']['total']) {
                return $b['host_counts']['total'] <=> $a['host_counts']['total'];
            }

            return strnatcasecmp($a['id'], $b['id']);
        });
    }

    /**
     * @param array<int, array<string, mixed>> $links
     */
    public static function sortLinks(array &$links): void
    {
        usort($links, static function (array $a, array $b): int {
            if ($a['shared_count'] !== $b['shared_count']) {
                return $b['shared_count'] <=> $a['shared_count'];
            }

            return strnatcasecmp($a['source'] . $a['target'], $b['source'] . $b['target']);
        });
    }

    /**
     * @param array<string, int> $hostCounts
     * @param array<string, int> $serviceCounts
     */
    public static function computeClusterStatus(
        array $hostCounts,
        array $serviceCounts,
        bool $includeServices
    ): string {
        if (($hostCounts['down'] ?? 0) > 0 || ($hostCounts['overdue'] ?? 0) > 0) {
            return self::STATUS_CRITICAL;
        }
        if ($includeServices && (($serviceCounts['critical'] ?? 0) > 0 || ($serviceCounts['overdue'] ?? 0) > 0)) {
            return self::STATUS_CRITICAL;
        }
        if (($hostCounts['unreachable'] ?? 0) > 0) {
            return self::STATUS_WARNING;
        }
        if ($includeServices && (($serviceCounts['warning'] ?? 0) > 0 || ($serviceCounts['unknown'] ?? 0) > 0)) {
            return self::STATUS_WARNING;
        }
        if (($hostCounts['total'] ?? 0) > 0 && ($hostCounts['pending'] ?? 0) === $hostCounts['total']) {
            return self::STATUS_PENDING;
        }

        return self::STATUS_OK;
    }

    public static function worseStatus(string $a, string $b): string
    {
        return self::severityRank($a) <= self::severityRank($b) ? $a : $b;
    }

    public static function severityRank(string $status): int
    {
        return self::SEVERITY_RANK[$status] ?? 9;
    }

    /**
     * @return array<string, int>
     */
    public static function emptyHostCounts(): array
    {
        return [
            'total'              => 0,
            'up'                 => 0,
            'down'               => 0,
            'unreachable'        => 0,
            'pending'            => 0,
            'problems'           => 0,
            'unhandled_problems' => 0,
            'acknowledged'       => 0,
            'in_downtime'        => 0,
            'overdue'            => 0,
            'multi_app'          => 0,
        ];
    }

    /**
     * @return array<string, int>
     */
    public static function emptyServiceCounts(): array
    {
        return [
            'total'              => 0,
            'ok'                 => 0,
            'warning'            => 0,
            'critical'           => 0,
            'unknown'            => 0,
            'pending'            => 0,
            'overdue'            => 0,
            'unhandled_problems' => 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function emptyServiceSummary(): array
    {
        return [
            'total'              => 0,
            'ok'                 => 0,
            'warning'            => 0,
            'critical'           => 0,
            'unknown'            => 0,
            'pending'            => 0,
            'unhandled_problems' => 0,
            'overdue'            => 0,
            'problem_services'   => [],
        ];
    }
}
