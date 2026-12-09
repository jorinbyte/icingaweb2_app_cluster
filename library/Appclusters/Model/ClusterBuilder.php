<?php

namespace Icinga\Module\Appclusters\Model;

use Icinga\Module\Appclusters\Config\ModuleConfig;

/**
 * Pure domain builder that clusters hosts by every matching string in host.vars.appid,
 * computes host & service health rollups, detects multi-app hosts, and builds
 * cross-cluster relationship links.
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
     * Build the full cluster dataset, summary metrics, and cross-cluster links.
     *
     * @param array<string, array<string, mixed>> $hostsById
     * @param array<string, string[]> $appIdsByHostId
     * @param array<string, array<string, mixed>> $serviceSummaryByHostId
     * @return array<string, mixed>
     */
    public static function build(
        array $hostsById,
        array $appIdsByHostId,
        array $serviceSummaryByHostId,
        ModuleConfig $config,
        float $elapsedMs = 0.0,
        int $unclusteredHosts = 0,
        ?string $sortOverride = null
    ): array {
        $useHard = $config->useHardState();
        $includeServices = $config->includeServices();
        $caseSensitive = $config->isCaseSensitive();
        $sortBy = ModuleConfig::normalizeSort($sortOverride, $config->getDefaultSort());

        // Map canonical cluster key -> display label (first seen casing when case-insensitive)
        $clusterLabels = [];
        // Map canonical cluster key -> list of host IDs
        $clusterHostIds = [];
        // Normalized host entries keyed by host ID
        $normalizedHosts = [];
        // Map host ID -> list of canonical cluster keys
        $hostClusterKeys = [];

        foreach ($hostsById as $hostId => $rawHost) {
            $rawAppIds = $appIdsByHostId[$hostId] ?? [];
            if (empty($rawAppIds)) {
                continue;
            }

            $keysForHost = [];
            $seenForHost = [];
            foreach ($rawAppIds as $rawId) {
                $trimmed = trim((string) $rawId);
                if ($trimmed === '') {
                    continue;
                }

                $key = $caseSensitive ? $trimmed : strtolower($trimmed);
                if (isset($seenForHost[$key])) {
                    continue;
                }

                $seenForHost[$key] = true;
                if (! isset($clusterLabels[$key])) {
                    $clusterLabels[$key] = $trimmed;
                }

                $keysForHost[] = $key;
                $clusterHostIds[$key][] = $hostId;
            }

            if (empty($keysForHost)) {
                continue;
            }

            $hostClusterKeys[$hostId] = $keysForHost;
            $svcSummary = $serviceSummaryByHostId[$hostId] ?? self::emptyServiceSummary();
            $normalizedHosts[$hostId] = self::normalizeHost($rawHost, $svcSummary, $useHard, $includeServices);
        }

        // Attach canonical display labels for each host's appids
        foreach ($hostClusterKeys as $hostId => $keys) {
            $labels = [];
            foreach ($keys as $key) {
                $labels[] = $clusterLabels[$key];
            }
            sort($labels, SORT_NATURAL | SORT_FLAG_CASE);
            $normalizedHosts[$hostId]['appids'] = $labels;
            $normalizedHosts[$hostId]['is_multi_app'] = count($labels) > 1;
        }

        // Build cross-cluster overlap map from multi-app hosts
        // Pair key "keyA\0keyB" => ['source' => labelA, 'target' => labelB, 'host_ids' => [...]]
        $pairOverlaps = [];
        $multiAppHostIds = [];

        foreach ($hostClusterKeys as $hostId => $keys) {
            $count = count($keys);
            if ($count < 2) {
                continue;
            }

            $multiAppHostIds[$hostId] = true;
            $sortedKeys = $keys;
            sort($sortedKeys, SORT_STRING);

            for ($i = 0; $i < $count; $i++) {
                for ($j = $i + 1; $j < $count; $j++) {
                    $kA = $sortedKeys[$i];
                    $kB = $sortedKeys[$j];
                    $pairKey = $kA . "\0" . $kB;
                    if (! isset($pairOverlaps[$pairKey])) {
                        $pairOverlaps[$pairKey] = [
                            'key_a'    => $kA,
                            'key_b'    => $kB,
                            'host_ids' => [],
                        ];
                    }
                    $pairOverlaps[$pairKey]['host_ids'][] = $hostId;
                }
            }
        }

        // Build per-cluster related_clusters lookup
        $relatedByKey = [];
        $links = [];

        foreach ($pairOverlaps as $overlap) {
            $kA = $overlap['key_a'];
            $kB = $overlap['key_b'];
            $labelA = $clusterLabels[$kA];
            $labelB = $clusterLabels[$kB];

            $sharedHostNames = [];
            $worstStatus = self::STATUS_OK;
            foreach ($overlap['host_ids'] as $hid) {
                $h = $normalizedHosts[$hid];
                $sharedHostNames[] = $h['display_name'];
                $worstStatus = self::worseStatus($worstStatus, $h['effective_status']);
            }
            sort($sharedHostNames, SORT_NATURAL | SORT_FLAG_CASE);
            $sharedCount = count($sharedHostNames);

            $links[] = [
                'source'       => $labelA,
                'target'       => $labelB,
                'shared_count' => $sharedCount,
                'shared_hosts' => $sharedHostNames,
                'status'       => $worstStatus,
            ];

            $relatedByKey[$kA][] = [
                'id'           => $labelB,
                'shared_count' => $sharedCount,
                'shared_hosts' => $sharedHostNames,
                'status'       => $worstStatus,
            ];
            $relatedByKey[$kB][] = [
                'id'           => $labelA,
                'shared_count' => $sharedCount,
                'shared_hosts' => $sharedHostNames,
                'status'       => $worstStatus,
            ];
        }

        usort($links, static function (array $a, array $b): int {
            if ($a['shared_count'] !== $b['shared_count']) {
                return $b['shared_count'] <=> $a['shared_count'];
            }

            return strnatcasecmp($a['source'] . $a['target'], $b['source'] . $b['target']);
        });

        // Assemble each cluster
        $clusters = [];
        $totalMemberships = 0;
        $statusCounts = [
            self::STATUS_OK       => 0,
            self::STATUS_WARNING  => 0,
            self::STATUS_CRITICAL => 0,
            self::STATUS_PENDING  => 0,
        ];

        foreach ($clusterHostIds as $key => $hostIds) {
            $label = $clusterLabels[$key];
            $hostCounts = [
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

            $serviceCounts = [
                'total'              => 0,
                'ok'                 => 0,
                'warning'            => 0,
                'critical'           => 0,
                'unknown'            => 0,
                'pending'            => 0,
                'unhandled_problems' => 0,
            ];

            $members = [];
            foreach ($hostIds as $hid) {
                $h = $normalizedHosts[$hid];
                $totalMemberships++;
                $hostCounts['total']++;

                if ($h['host_state'] === 'up') {
                    $hostCounts['up']++;
                } elseif ($h['host_state'] === 'down') {
                    $hostCounts['down']++;
                } elseif ($h['host_state'] === 'unreachable') {
                    $hostCounts['unreachable']++;
                } else {
                    $hostCounts['pending']++;
                }

                if ($h['effective_status'] !== self::STATUS_OK && $h['effective_status'] !== self::STATUS_PENDING) {
                    $hostCounts['problems']++;
                    if (! $h['is_handled']) {
                        $hostCounts['unhandled_problems']++;
                    }
                }
                if ($h['is_acknowledged']) {
                    $hostCounts['acknowledged']++;
                }
                if ($h['in_downtime']) {
                    $hostCounts['in_downtime']++;
                }
                if ($h['is_overdue']) {
                    $hostCounts['overdue']++;
                }
                if ($h['is_multi_app']) {
                    $hostCounts['multi_app']++;
                }

                $svc = $h['services'];
                $serviceCounts['total'] += $svc['total'];
                $serviceCounts['ok'] += $svc['ok'];
                $serviceCounts['warning'] += $svc['warning'];
                $serviceCounts['critical'] += $svc['critical'];
                $serviceCounts['unknown'] += $svc['unknown'];
                $serviceCounts['pending'] += $svc['pending'];
                $serviceCounts['unhandled_problems'] += $svc['unhandled_problems'];

                $otherAppIds = [];
                foreach ($h['appids'] as $aid) {
                    if ($caseSensitive ? $aid !== $label : strtolower($aid) !== $key) {
                        $otherAppIds[] = $aid;
                    }
                }

                $member = $h;
                $member['other_appids'] = $otherAppIds;
                $members[] = $member;
            }

            // Sort members: worst status first, then unhandled problems, then multi-app, then name
            usort($members, static function (array $a, array $b): int {
                $ra = self::SEVERITY_RANK[$a['effective_status']] ?? 9;
                $rb = self::SEVERITY_RANK[$b['effective_status']] ?? 9;
                if ($ra !== $rb) {
                    return $ra <=> $rb;
                }
                if ($a['is_handled'] !== $b['is_handled']) {
                    return $a['is_handled'] <=> $b['is_handled'];
                }
                if ($a['is_multi_app'] !== $b['is_multi_app']) {
                    return $b['is_multi_app'] <=> $a['is_multi_app'];
                }

                return strnatcasecmp($a['display_name'], $b['display_name']);
            });

            $clusterStatus = self::computeClusterStatus($hostCounts, $serviceCounts, $includeServices);
            $statusCounts[$clusterStatus]++;

            $related = $relatedByKey[$key] ?? [];
            usort($related, static function (array $a, array $b): int {
                if ($a['shared_count'] !== $b['shared_count']) {
                    return $b['shared_count'] <=> $a['shared_count'];
                }

                return strnatcasecmp($a['id'], $b['id']);
            });

            $clusters[] = [
                'id'               => $label,
                'status'           => $clusterStatus,
                'severity_rank'    => self::SEVERITY_RANK[$clusterStatus] ?? 9,
                'host_counts'      => $hostCounts,
                'service_counts'   => $serviceCounts,
                'related_clusters' => $related,
                'related_count'    => count($related),
                'hosts'            => $members,
            ];
        }

        // Sort clusters according to configured/selected sort order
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

            // Default: severity (critical -> warning -> pending -> ok), then problem count, then host count, then name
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

        return [
            'summary' => [
                'total_clusters'    => count($clusters),
                'ok_clusters'       => $statusCounts[self::STATUS_OK],
                'warning_clusters'  => $statusCounts[self::STATUS_WARNING],
                'critical_clusters' => $statusCounts[self::STATUS_CRITICAL],
                'pending_clusters'  => $statusCounts[self::STATUS_PENDING],
                'clustered_hosts'   => count($normalizedHosts),
                'multi_app_hosts'   => count($multiAppHostIds),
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
     * @param array<string, mixed> $rawHost
     * @param array<string, mixed> $svcSummary
     * @return array<string, mixed>
     */
    private static function normalizeHost(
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
            if ($svcSummary['critical'] > 0 || $svcSummary['overdue'] > 0) {
                $effectiveStatus = self::worseStatus($effectiveStatus, self::STATUS_CRITICAL);
            } elseif ($svcSummary['warning'] > 0 || $svcSummary['unknown'] > 0) {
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
     * @param array<string, int> $hostCounts
     * @param array<string, int> $serviceCounts
     */
    private static function computeClusterStatus(
        array $hostCounts,
        array $serviceCounts,
        bool $includeServices
    ): string {
        if ($hostCounts['down'] > 0 || $hostCounts['overdue'] > 0) {
            return self::STATUS_CRITICAL;
        }
        if ($includeServices && $serviceCounts['critical'] > 0) {
            return self::STATUS_CRITICAL;
        }
        if ($hostCounts['unreachable'] > 0) {
            return self::STATUS_WARNING;
        }
        if ($includeServices && ($serviceCounts['warning'] > 0 || $serviceCounts['unknown'] > 0)) {
            return self::STATUS_WARNING;
        }
        if ($hostCounts['total'] > 0 && $hostCounts['pending'] === $hostCounts['total']) {
            return self::STATUS_PENDING;
        }

        return self::STATUS_OK;
    }

    private static function worseStatus(string $a, string $b): string
    {
        $ra = self::SEVERITY_RANK[$a] ?? 9;
        $rb = self::SEVERITY_RANK[$b] ?? 9;

        return $ra <= $rb ? $a : $b;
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
