<?php

namespace Icinga\Module\Appclusters\Backend;

use Icinga\Application\Logger;
use Icinga\Module\Appclusters\Auth\AccessControl;
use Icinga\Module\Appclusters\Config\ModuleConfig;
use Icinga\Module\Appclusters\Model\ClusterBuilder;
use Icinga\Module\Icingadb\Common\Auth;
use Icinga\Module\Icingadb\Common\Database;
use Icinga\Module\Icingadb\Model\Host;
use Icinga\Module\Icingadb\Model\Service;
use Icinga\Module\Icingadb\Redis\VolatileStateResults;
use ipl\Orm\ResultSet;
use ipl\Sql\Expression;
use ipl\Sql\Select;
use ipl\Stdlib\Filter;
use PDO;

/**
 * Memory-efficient Icinga DB & icinga-php-library (IPL) repository for App Clusters.
 *
 * Design principles:
 *   1. Summary views (Overview, Map, /appclusters/data) NEVER retain per-host arrays or hydrate
 *      ORM Host/Service objects. They stream PDO::FETCH_NUM rows and aggregate services in SQL
 *      (`GROUP BY host_id`) while applying Icinga DB's native `Auth::applyRestrictions()`.
 *   2. Drilldown views (Cluster Detail, Map Inspector) scope every query strictly to the target
 *      cluster's (or shared link's) member host IDs, paginate results, and load live check outputs
 *      and problem services ONLY for the hosts on the active page.
 */
class ClusterRepository
{
    use Auth;
    use Database;

    private const SQL_ID_CHUNK_SIZE = 500;
    private const MAX_PROBLEM_SERVICES_PER_HOST = 10;
    private const MAX_SHARED_HOST_PREVIEW = 5;

    // Compact integer bitmask for per-host state during summary aggregation
    private const HOST_STATE_UP = 0;
    private const HOST_STATE_DOWN = 1;
    private const HOST_STATE_UNREACHABLE = 2;
    private const HOST_STATE_PENDING = 3;

    private const FLAG_HANDLED = 0x08;
    private const FLAG_MULTI_APP = 0x40;

    // Effective status encoded in bits 7..8 (strictly ordered so max() = worse status)
    private const EFF_SHIFT = 7;
    private const EFF_MASK = 0x03;
    private const EFF_OK = 0;
    private const EFF_PENDING = 1;
    private const EFF_WARNING = 2;
    private const EFF_CRITICAL = 3;

    /**
     * Fetch lightweight cluster & link summaries (zero per-host arrays in memory or output).
     *
     * @return array<string, mixed>
     */
    public function fetchClusterSummaries(
        ModuleConfig $config,
        ?AccessControl $access = null,
        ?string $sortOverride = null,
        string $hostSearch = ''
    ): array {
        $startedAt = microtime(true);
        $access = $access ?? AccessControl::current();

        if (! $access->canView()) {
            return ClusterBuilder::emptySummaryDataset($config, $this->elapsedMs($startedAt), 0, $sortOverride);
        }

        // Query 1: Stream host_customvar + customvar_flat, interning App IDs to compact integers
        [$cidToLabel, $hostToCids] = $this->fetchHostAppIdIndex(
            $config->getAppIdVar(),
            $config->isCaseSensitive(),
            $access
        );

        $countUnclustered = $access->isUnrestricted();
        if (empty($hostToCids) && ! $countUnclustered) {
            return ClusterBuilder::emptySummaryDataset($config, $this->elapsedMs($startedAt), 0, $sortOverride);
        }

        // Optional lightweight host-name search (only runs when user enters a search term)
        $matchedByHostCids = [];
        $hostSearch = trim($hostSearch);
        if ($hostSearch !== '' && ! empty($hostToCids)) {
            $matchedByHostCids = $this->findClusterIdsMatchingHostSearch($hostSearch, $hostToCids);
        }

        // Query 2: Stream permitted host states (6 scalar columns only — no names/outputs/ORM objects)
        [
            $hostFlags,
            $clusterHostCounts,
            $clusteredHostCount,
            $multiAppHostCount,
            $totalMemberships,
            $unclusteredCount,
        ] = $this->streamPermittedHostStates($hostToCids, $config, $countUnclustered);

        if ($clusteredHostCount === 0) {
            return ClusterBuilder::emptySummaryDataset(
                $config,
                $this->elapsedMs($startedAt),
                $unclusteredCount,
                $sortOverride
            );
        }

        // Query 3: Aggregate service counts in SQL (GROUP BY host_id) — never hydrates individual services
        $clusterServiceCounts = [];
        if ($config->includeServices()) {
            $clusterServiceCounts = $this->aggregateServicesIntoClusters(
                $hostFlags,
                $hostToCids,
                $config
            );
        }

        // Finalize problem counts & cross-cluster links from compact integer bitmasks
        $pairOverlaps = [];
        foreach ($hostFlags as $idBin => $flags) {
            $cids = $hostToCids[$idBin] ?? null;
            if ($cids === null) {
                continue;
            }

            $effCode = ($flags >> self::EFF_SHIFT) & self::EFF_MASK;
            $isHandled = ($flags & self::FLAG_HANDLED) !== 0;

            if ($effCode === self::EFF_WARNING || $effCode === self::EFF_CRITICAL) {
                foreach ($cids as $cid) {
                    $clusterHostCounts[$cid]['problems']++;
                    if (! $isHandled) {
                        $clusterHostCounts[$cid]['unhandled_problems']++;
                    }
                }
            }

            $cidCount = count($cids);
            if ($cidCount >= 2) {
                sort($cids, SORT_NUMERIC);
                $effStatus = self::effCodeToStatus($effCode);
                for ($i = 0; $i < $cidCount; $i++) {
                    for ($j = $i + 1; $j < $cidCount; $j++) {
                        $cA = $cids[$i];
                        $cB = $cids[$j];
                        $pairKey = $cA . ':' . $cB;
                        if (! isset($pairOverlaps[$pairKey])) {
                            $pairOverlaps[$pairKey] = [
                                'a'      => $cA,
                                'b'      => $cB,
                                'count'  => 1,
                                'status' => $effStatus,
                            ];
                        } else {
                            $pairOverlaps[$pairKey]['count']++;
                            $pairOverlaps[$pairKey]['status'] = ClusterBuilder::worseStatus(
                                $pairOverlaps[$pairKey]['status'],
                                $effStatus
                            );
                        }
                    }
                }
            }
        }

        // Release intermediate maps before assembling final response
        $hostFlags = [];
        $hostToCids = [];

        return ClusterBuilder::buildSummaryDataset(
            $cidToLabel,
            $clusterHostCounts,
            $clusterServiceCounts,
            $pairOverlaps,
            $clusteredHostCount,
            $multiAppHostCount,
            $totalMemberships,
            $config,
            $this->elapsedMs($startedAt),
            $unclusteredCount,
            $sortOverride,
            $matchedByHostCids
        );
    }

    /**
     * Drill down into a single App ID cluster with SQL-scoped queries and pagination.
     *
     * @param array<string, mixed> $options Keys: problems_only (bool), search (string), page (int), limit (int)
     * @return array<string, mixed>|null
     */
    public function fetchSingleCluster(
        ModuleConfig $config,
        string $clusterId,
        ?AccessControl $access = null,
        array $options = []
    ): ?array {
        $startedAt = microtime(true);
        $access = $access ?? AccessControl::current();

        $clusterId = trim($clusterId);
        if ($clusterId === '' || ! $access->isAppIdAllowed($clusterId)) {
            return null;
        }

        $caseSensitive = $config->isCaseSensitive();
        $includeServices = $config->includeServices();
        $useHard = $config->useHardState();

        $problemsOnly = ! empty($options['problems_only']);
        $search = trim((string) ($options['search'] ?? ''));
        $limit = max(1, min(250, (int) ($options['limit'] ?? $config->getHostsPerPage())));
        $page = max(1, (int) ($options['page'] ?? 1));

        // Query 1: SQL-filtered lookup of host_ids belonging to ONLY this cluster
        [$memberHostBins, $resolvedLabel] = $this->fetchHostIdsForCluster(
            $config->getAppIdVar(),
            $clusterId,
            $caseSensitive
        );
        if (empty($memberHostBins)) {
            return null;
        }

        $targetLabel = $resolvedLabel !== '' ? $resolvedLabel : $clusterId;
        $targetKey = $caseSensitive ? $targetLabel : strtolower($targetLabel);

        // Query 2: Fetch sibling App IDs strictly for these member host_ids
        $appIdsByHostBin = $this->fetchAppIdsForHostIds(
            $config->getAppIdVar(),
            $memberHostBins,
            $caseSensitive,
            $access
        );

        // Query 3: Fetch permitted hosts strictly for these member host_ids
        $fetchOutputInline = count($memberHostBins) <= $limit;
        $rawHostsByBin = $this->fetchScopedHosts($memberHostBins, $fetchOutputInline);
        if (empty($rawHostsByBin)) {
            return null;
        }

        $permittedHostBins = array_keys($rawHostsByBin);

        // Query 4: SQL-aggregated service counts strictly for these permitted member host_ids
        $serviceCountsByBin = $includeServices
            ? $this->fetchScopedServiceCounts($permittedHostBins, $config)
            : [];

        // Build cluster rollups, related clusters, and normalized member host list
        $hostCounts = ClusterBuilder::emptyHostCounts();
        $serviceCounts = ClusterBuilder::emptyServiceCounts();
        $relatedMap = [];
        $allMembers = [];

        foreach ($rawHostsByBin as $idBin => $rawHost) {
            $svcSummary = $serviceCountsByBin[$idBin] ?? ClusterBuilder::emptyServiceSummary();
            $host = ClusterBuilder::normalizeHost($rawHost, $svcSummary, $useHard, $includeServices);

            $rawAppIds = $appIdsByHostBin[$idBin] ?? [$targetLabel];
            $labels = [];
            $otherAppIds = [];
            $seenKeys = [];
            foreach ($rawAppIds as $aid) {
                $k = $caseSensitive ? $aid : strtolower($aid);
                if (isset($seenKeys[$k])) {
                    continue;
                }
                $seenKeys[$k] = true;
                $labels[] = $aid;
                if ($k !== $targetKey) {
                    $otherAppIds[] = $aid;
                }
            }
            sort($labels, SORT_NATURAL | SORT_FLAG_CASE);
            sort($otherAppIds, SORT_NATURAL | SORT_FLAG_CASE);

            $host['appids'] = $labels;
            $host['other_appids'] = $otherAppIds;
            $host['is_multi_app'] = count($labels) > 1;
            $host['_bin'] = $idBin;

            // Update cluster host & service rollups
            $hostCounts['total']++;
            if ($host['host_state'] === 'up') {
                $hostCounts['up']++;
            } elseif ($host['host_state'] === 'down') {
                $hostCounts['down']++;
            } elseif ($host['host_state'] === 'unreachable') {
                $hostCounts['unreachable']++;
            } else {
                $hostCounts['pending']++;
            }

            if ($host['effective_status'] !== ClusterBuilder::STATUS_OK && $host['effective_status'] !== ClusterBuilder::STATUS_PENDING) {
                $hostCounts['problems']++;
                if (! $host['is_handled']) {
                    $hostCounts['unhandled_problems']++;
                }
            }
            if ($host['is_acknowledged']) {
                $hostCounts['acknowledged']++;
            }
            if ($host['in_downtime']) {
                $hostCounts['in_downtime']++;
            }
            if ($host['is_overdue']) {
                $hostCounts['overdue']++;
            }
            if ($host['is_multi_app']) {
                $hostCounts['multi_app']++;
            }

            $serviceCounts['total'] += $svcSummary['total'];
            $serviceCounts['ok'] += $svcSummary['ok'];
            $serviceCounts['warning'] += $svcSummary['warning'];
            $serviceCounts['critical'] += $svcSummary['critical'];
            $serviceCounts['unknown'] += $svcSummary['unknown'];
            $serviceCounts['pending'] += $svcSummary['pending'];
            $serviceCounts['overdue'] += $svcSummary['overdue'];
            $serviceCounts['unhandled_problems'] += $svcSummary['unhandled_problems'];

            foreach ($otherAppIds as $otherLabel) {
                $otherKey = $caseSensitive ? $otherLabel : strtolower($otherLabel);
                if (! isset($relatedMap[$otherKey])) {
                    $relatedMap[$otherKey] = [
                        'id'           => $otherLabel,
                        'shared_count' => 0,
                        'shared_hosts' => [],
                        'status'       => ClusterBuilder::STATUS_OK,
                    ];
                }
                $relatedMap[$otherKey]['shared_count']++;
                $relatedMap[$otherKey]['status'] = ClusterBuilder::worseStatus(
                    $relatedMap[$otherKey]['status'],
                    $host['effective_status']
                );
                if (count($relatedMap[$otherKey]['shared_hosts']) < self::MAX_SHARED_HOST_PREVIEW) {
                    $relatedMap[$otherKey]['shared_hosts'][] = $host['display_name'];
                }
            }

            $allMembers[] = $host;
        }

        // Release raw maps
        $rawHostsByBin = [];
        $serviceCountsByBin = [];
        $appIdsByHostBin = [];

        $related = array_values($relatedMap);
        usort($related, static function (array $a, array $b): int {
            if ($a['shared_count'] !== $b['shared_count']) {
                return $b['shared_count'] <=> $a['shared_count'];
            }

            return strnatcasecmp($a['id'], $b['id']);
        });

        // Filter member hosts (problems_only & search) before sorting & paginating
        $needle = strtolower($search);
        $filteredMembers = [];
        foreach ($allMembers as $m) {
            if ($problemsOnly && $m['effective_status'] === ClusterBuilder::STATUS_OK) {
                continue;
            }
            if ($needle !== '') {
                $hit = stripos($m['name'], $needle) !== false
                    || stripos($m['display_name'], $needle) !== false
                    || stripos($m['address'], $needle) !== false;
                if (! $hit) {
                    continue;
                }
            }
            $filteredMembers[] = $m;
        }
        $allMembers = [];

        ClusterBuilder::sortHosts($filteredMembers);

        $totalFiltered = count($filteredMembers);
        $totalPages = max(1, (int) ceil($totalFiltered / $limit));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $limit;
        $pageHosts = array_slice($filteredMembers, $offset, $limit);
        $filteredMembers = [];

        // Query 5: Enrich ONLY the active page's hosts with live outputs (if deferred) & problem services
        if (! empty($pageHosts)) {
            $pageHostBins = [];
            foreach ($pageHosts as $ph) {
                $pageHostBins[] = $ph['_bin'];
            }

            if (! $fetchOutputInline) {
                $outputsByBin = $this->fetchLiveHostOutputs($pageHostBins);
                foreach ($pageHosts as &$ph) {
                    $bin = $ph['_bin'];
                    if (isset($outputsByBin[$bin])) {
                        $ph['output'] = $outputsByBin[$bin];
                    }
                }
                unset($ph);
            }

            if ($includeServices) {
                $problemsByBin = $this->fetchProblemServicesForHosts($pageHostBins, $config);
                foreach ($pageHosts as &$ph) {
                    $bin = $ph['_bin'];
                    if (isset($problemsByBin[$bin])) {
                        $ph['services']['problem_services'] = $problemsByBin[$bin];
                    }
                }
                unset($ph);
            }

            foreach ($pageHosts as &$ph) {
                unset($ph['_bin']);
            }
            unset($ph);
        }

        $clusterStatus = ClusterBuilder::computeClusterStatus($hostCounts, $serviceCounts, $includeServices);

        return [
            'cluster' => [
                'id'               => $targetLabel,
                'status'           => $clusterStatus,
                'severity_rank'    => ClusterBuilder::severityRank($clusterStatus),
                'host_counts'      => $hostCounts,
                'service_counts'   => $serviceCounts,
                'related_clusters' => $related,
                'related_count'    => count($related),
                'hosts'            => $pageHosts,
            ],
            'pagination' => [
                'page'        => $page,
                'limit'       => $limit,
                'total_items' => $totalFiltered,
                'total_pages' => $totalPages,
                'has_prev'    => $page > 1,
                'has_next'    => $page < $totalPages,
            ],
            'meta' => [
                'appid_var'        => $config->getAppIdVar(),
                'include_services' => $includeServices,
                'use_hard_state'   => $useHard,
                'case_sensitive'   => $caseSensitive,
                'elapsed_ms'       => $this->elapsedMs($startedAt),
                'generated_at'     => time(),
            ],
        ];
    }

    /**
     * Drill down into shared multi-app hosts bridging two clusters (for Map Link Inspector).
     *
     * @param array<string, mixed> $options Keys: page (int), limit (int)
     * @return array<string, mixed>|null
     */
    public function fetchLinkHosts(
        ModuleConfig $config,
        string $sourceId,
        string $targetId,
        ?AccessControl $access = null,
        array $options = []
    ): ?array {
        $startedAt = microtime(true);
        $access = $access ?? AccessControl::current();

        $sourceId = trim($sourceId);
        $targetId = trim($targetId);
        if (
            $sourceId === ''
            || $targetId === ''
            || ! $access->isAppIdAllowed($sourceId)
            || ! $access->isAppIdAllowed($targetId)
        ) {
            return null;
        }

        $caseSensitive = $config->isCaseSensitive();
        $includeServices = $config->includeServices();
        $useHard = $config->useHardState();
        $limit = max(1, min(100, (int) ($options['limit'] ?? 25)));
        $page = max(1, (int) ($options['page'] ?? 1));

        [$sourceBins, $resolvedSource] = $this->fetchHostIdsForCluster($config->getAppIdVar(), $sourceId, $caseSensitive);
        if (empty($sourceBins)) {
            return null;
        }
        [$targetBins, $resolvedTarget] = $this->fetchHostIdsForCluster($config->getAppIdVar(), $targetId, $caseSensitive);
        if (empty($targetBins)) {
            return null;
        }

        $sourceSet = array_fill_keys($sourceBins, true);
        $sharedBins = [];
        foreach ($targetBins as $bin) {
            if (isset($sourceSet[$bin])) {
                $sharedBins[] = $bin;
            }
        }
        if (empty($sharedBins)) {
            return null;
        }

        $appIdsByHostBin = $this->fetchAppIdsForHostIds($config->getAppIdVar(), $sharedBins, $caseSensitive, $access);
        $fetchOutputInline = count($sharedBins) <= $limit;
        $rawHostsByBin = $this->fetchScopedHosts($sharedBins, $fetchOutputInline);
        if (empty($rawHostsByBin)) {
            return null;
        }

        $permittedBins = array_keys($rawHostsByBin);
        $serviceCountsByBin = $includeServices
            ? $this->fetchScopedServiceCounts($permittedBins, $config)
            : [];

        $hosts = [];
        foreach ($rawHostsByBin as $idBin => $rawHost) {
            $svcSummary = $serviceCountsByBin[$idBin] ?? ClusterBuilder::emptyServiceSummary();
            $host = ClusterBuilder::normalizeHost($rawHost, $svcSummary, $useHard, $includeServices);

            $labels = array_values(array_unique($appIdsByHostBin[$idBin] ?? []));
            sort($labels, SORT_NATURAL | SORT_FLAG_CASE);
            $host['appids'] = $labels;
            $host['is_multi_app'] = count($labels) > 1;
            $host['_bin'] = $idBin;
            $hosts[] = $host;
        }

        ClusterBuilder::sortHosts($hosts);

        $total = count($hosts);
        $totalPages = max(1, (int) ceil($total / $limit));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $pageHosts = array_slice($hosts, ($page - 1) * $limit, $limit);

        if (! empty($pageHosts)) {
            $pageBins = [];
            foreach ($pageHosts as $ph) {
                $pageBins[] = $ph['_bin'];
            }
            if (! $fetchOutputInline) {
                $outputsByBin = $this->fetchLiveHostOutputs($pageBins);
                foreach ($pageHosts as &$ph) {
                    if (isset($outputsByBin[$ph['_bin']])) {
                        $ph['output'] = $outputsByBin[$ph['_bin']];
                    }
                }
                unset($ph);
            }
            foreach ($pageHosts as &$ph) {
                unset($ph['_bin']);
            }
            unset($ph);
        }

        return [
            'source' => $resolvedSource !== '' ? $resolvedSource : $sourceId,
            'target' => $resolvedTarget !== '' ? $resolvedTarget : $targetId,
            'hosts'  => $pageHosts,
            'pagination' => [
                'page'        => $page,
                'limit'       => $limit,
                'total_items' => $total,
                'total_pages' => $totalPages,
                'has_prev'    => $page > 1,
                'has_next'    => $page < $totalPages,
            ],
            'meta' => [
                'elapsed_ms'   => $this->elapsedMs($startedAt),
                'generated_at' => time(),
            ],
        ];
    }

    /**
     * Query 1 (Summary): Stream host_customvar + customvar_flat row-by-row with PDO::FETCH_NUM
     * and intern distinct App IDs to compact integer IDs.
     *
     * @return array{0: array<int, string>, 1: array<string, int[]>}
     */
    private function fetchHostAppIdIndex(string $varName, bool $caseSensitive, AccessControl $access): array
    {
        $db = $this->getDb();
        $escapedPrefix = self::escapeLikePrefix($varName) . '[%';

        $select = (new Select())
            ->from(['hc' => 'host_customvar'])
            ->join(['cf' => 'customvar_flat'], 'cf.customvar_id = hc.customvar_id')
            ->columns([
                'host_id'   => 'hc.host_id',
                'flatname'  => 'cf.flatname',
                'flatvalue' => 'cf.flatvalue',
            ])
            ->where(['cf.flatname = ?' => $varName])
            ->orWhere(['cf.flatname LIKE ?' => $escapedPrefix]);

        $stmt = $db->select($select);

        $prefix = $varName . '[';
        $keyToCid = [];
        $cidToLabel = [];
        $hostToCids = [];
        $nextCid = 0;

        while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
            $flatName = (string) ($row[1] ?? '');
            if ($flatName !== $varName && strpos($flatName, $prefix) !== 0) {
                continue;
            }

            $hostIdBin = self::normalizeBinaryId($row[0] ?? null);
            if ($hostIdBin === '') {
                continue;
            }

            $flatValue = $row[2] !== null ? trim((string) $row[2]) : '';
            if ($flatValue === '') {
                continue;
            }

            if (! $access->isAppIdAllowed($flatValue)) {
                continue;
            }

            $key = $caseSensitive ? $flatValue : strtolower($flatValue);
            if (! isset($keyToCid[$key])) {
                $cid = $nextCid++;
                $keyToCid[$key] = $cid;
                $cidToLabel[$cid] = $flatValue;
            } else {
                $cid = $keyToCid[$key];
            }

            if (! isset($hostToCids[$hostIdBin])) {
                $hostToCids[$hostIdBin] = [$cid];
            } elseif (! in_array($cid, $hostToCids[$hostIdBin], true)) {
                $hostToCids[$hostIdBin][] = $cid;
            }
        }

        return [$cidToLabel, $hostToCids];
    }

    /**
     * Optional search helper (only called when user provides a non-empty search query on Overview):
     * finds cluster IDs containing any permitted host matching name, display_name, or address.
     *
     * @param array<string, int[]> $hostToCids
     * @return array<int, bool>
     */
    private function findClusterIdsMatchingHostSearch(string $search, array $hostToCids): array
    {
        $db = $this->getDb();
        $pattern = '*' . str_replace('*', '', $search) . '*';

        $query = Host::on($db)
            ->columns(['id'])
            ->filter(Filter::any(
                Filter::like('name', $pattern),
                Filter::like('display_name', $pattern),
                Filter::like('address', $pattern)
            ));

        $this->applyRestrictions($query);

        $matchedCids = [];
        try {
            $select = clone $query->assembleSelect();
            $select->resetOrderBy();
            $stmt = $db->select($select);
            while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
                $idBin = self::normalizeBinaryId($row[0] ?? null);
                if ($idBin !== '' && isset($hostToCids[$idBin])) {
                    foreach ($hostToCids[$idBin] as $cid) {
                        $matchedCids[$cid] = true;
                    }
                }
            }
        } catch (\Throwable $e) {
            Logger::debug('appclusters: host search SQL fast-path fell back to ORM: %s', $e->getMessage());
            foreach ($query->execute() as $host) {
                $idBin = self::normalizeBinaryId($host->id);
                if ($idBin !== '' && isset($hostToCids[$idBin])) {
                    foreach ($hostToCids[$idBin] as $cid) {
                        $matchedCids[$cid] = true;
                    }
                }
            }
        }

        return $matchedCids;
    }

    /**
     * Query 2 (Summary): Stream permitted host states without allocating ORM objects or
     * fetching string columns (name, address, output).
     *
     * @param array<string, int[]> $hostToCids
     * @return array{0: array<string, int>, 1: array<int, array<string, int>>, 2: int, 3: int, 4: int, 5: int}
     */
    private function streamPermittedHostStates(
        array $hostToCids,
        ModuleConfig $config,
        bool $countUnclustered
    ): array {
        $db = $this->getDb();
        $stateCol = $config->useHardState() ? 'state.hard_state' : 'state.soft_state';
        $stateColLeaf = $config->useHardState() ? 'hard_state' : 'soft_state';

        $query = Host::on($db)
            ->with('state')
            ->columns([
                'id',
                $stateCol,
                'state.is_handled',
                'state.is_acknowledged',
                'state.in_downtime',
                'state.is_overdue',
            ]);

        $this->applyRestrictions($query);

        $hostFlags = [];
        $clusterHostCounts = [];
        $clusteredHostCount = 0;
        $multiAppHostCount = 0;
        $totalMemberships = 0;
        $unclusteredCount = 0;

        $accumulate = static function (
            string $idBin,
            int $stateNum,
            bool $isHandled,
            bool $isAck,
            bool $inDowntime,
            bool $isOverdue
        ) use (
            &$hostToCids,
            &$hostFlags,
            &$clusterHostCounts,
            &$clusteredHostCount,
            &$multiAppHostCount,
            &$totalMemberships,
            &$unclusteredCount,
            $countUnclustered
        ): void {
            if ($idBin === '') {
                return;
            }

            if (! isset($hostToCids[$idBin])) {
                if ($countUnclustered) {
                    $unclusteredCount++;
                }

                return;
            }

            // Guard against duplicate rows from multi-join restrictions
            if (isset($hostFlags[$idBin])) {
                return;
            }

            $cids = $hostToCids[$idBin];
            $isMultiApp = count($cids) > 1;

            if ($stateNum === 0) {
                $stateCode = self::HOST_STATE_UP;
                $effCode = $isOverdue ? self::EFF_CRITICAL : self::EFF_OK;
            } elseif ($stateNum === 1) {
                $stateCode = self::HOST_STATE_DOWN;
                $effCode = self::EFF_CRITICAL;
            } elseif ($stateNum === 2) {
                $stateCode = self::HOST_STATE_UNREACHABLE;
                $effCode = self::EFF_WARNING;
            } else {
                $stateCode = self::HOST_STATE_PENDING;
                $effCode = self::EFF_PENDING;
            }

            $flags = $stateCode
                | ($isHandled ? self::FLAG_HANDLED : 0)
                | ($isMultiApp ? self::FLAG_MULTI_APP : 0)
                | ($effCode << self::EFF_SHIFT);

            $hostFlags[$idBin] = $flags;
            $clusteredHostCount++;
            if ($isMultiApp) {
                $multiAppHostCount++;
            }

            foreach ($cids as $cid) {
                if (! isset($clusterHostCounts[$cid])) {
                    $clusterHostCounts[$cid] = ClusterBuilder::emptyHostCounts();
                }

                $totalMemberships++;
                $clusterHostCounts[$cid]['total']++;
                if ($stateCode === self::HOST_STATE_UP) {
                    $clusterHostCounts[$cid]['up']++;
                } elseif ($stateCode === self::HOST_STATE_DOWN) {
                    $clusterHostCounts[$cid]['down']++;
                } elseif ($stateCode === self::HOST_STATE_UNREACHABLE) {
                    $clusterHostCounts[$cid]['unreachable']++;
                } else {
                    $clusterHostCounts[$cid]['pending']++;
                }

                if ($isAck) {
                    $clusterHostCounts[$cid]['acknowledged']++;
                }
                if ($inDowntime) {
                    $clusterHostCounts[$cid]['in_downtime']++;
                }
                if ($isOverdue) {
                    $clusterHostCounts[$cid]['overdue']++;
                }
                if ($isMultiApp) {
                    $clusterHostCounts[$cid]['multi_app']++;
                }
            }
        };

        // Fast path: stream raw PDO::FETCH_NUM directly from ORM-assembled Select (zero ORM hydration)
        try {
            $select = clone $query->assembleSelect();
            $exprs = self::resolveSelectColumns($select, [
                'id'         => ['leaf' => 'id', 'exclude_state' => true],
                'state'      => ['leaf' => $stateColLeaf, 'exclude_state' => false],
                'handled'    => ['leaf' => 'is_handled', 'exclude_state' => false],
                'ack'        => ['leaf' => 'is_acknowledged', 'exclude_state' => false],
                'downtime'   => ['leaf' => 'in_downtime', 'exclude_state' => false],
                'overdue'    => ['leaf' => 'is_overdue', 'exclude_state' => false],
            ]);

            if ($exprs !== null) {
                $select->resetOrderBy();
                $select->resetColumns()->columns([
                    'id' => $exprs['id'],
                    'st' => $exprs['state'],
                    'h'  => $exprs['handled'],
                    'a'  => $exprs['ack'],
                    'd'  => $exprs['downtime'],
                    'o'  => $exprs['overdue'],
                ]);

                $seenUnclustered = [];
                $isDistinct = (bool) $select->getDistinct();
                $stmt = $db->select($select);

                while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
                    $idBin = self::normalizeBinaryId($row[0] ?? null);
                    if ($idBin === '') {
                        continue;
                    }
                    if (! isset($hostToCids[$idBin])) {
                        if ($countUnclustered) {
                            if (! $isDistinct) {
                                $unclusteredCount++;
                            } elseif (! isset($seenUnclustered[$idBin])) {
                                $seenUnclustered[$idBin] = true;
                                $unclusteredCount++;
                            }
                        }
                        continue;
                    }

                    $accumulate(
                        $idBin,
                        $row[1] !== null ? (int) $row[1] : 99,
                        self::toBool($row[2] ?? null),
                        self::toBool($row[3] ?? null),
                        self::toBool($row[4] ?? null),
                        self::toBool($row[5] ?? null)
                    );
                }

                return [
                    $hostFlags,
                    $clusterHostCounts,
                    $clusteredHostCount,
                    $multiAppHostCount,
                    $totalMemberships,
                    $unclusteredCount,
                ];
            }
        } catch (\Throwable $e) {
            Logger::debug('appclusters: host summary SQL fast-path fell back to ORM: %s', $e->getMessage());
            $hostFlags = [];
            $clusterHostCounts = [];
            $clusteredHostCount = 0;
            $multiAppHostCount = 0;
            $totalMemberships = 0;
            $unclusteredCount = 0;
        }

        // Fallback path: stream fresh ORM Host query
        $fallbackQuery = Host::on($db)
            ->with('state')
            ->columns([
                'id',
                $stateCol,
                'state.is_handled',
                'state.is_acknowledged',
                'state.in_downtime',
                'state.is_overdue',
            ]);
        $this->applyRestrictions($fallbackQuery);

        foreach ($fallbackQuery->execute() as $host) {
            $state = $host->state;
            $stateNum = $state !== null
                ? ($config->useHardState() ? (int) ($state->hard_state ?? 99) : (int) ($state->soft_state ?? 99))
                : 99;
            $accumulate(
                self::normalizeBinaryId($host->id),
                $stateNum,
                $state !== null && self::toBool($state->is_handled),
                $state !== null && self::toBool($state->is_acknowledged),
                $state !== null && self::toBool($state->in_downtime),
                $state !== null && self::toBool($state->is_overdue)
            );
        }

        return [
            $hostFlags,
            $clusterHostCounts,
            $clusteredHostCount,
            $multiAppHostCount,
            $totalMemberships,
            $unclusteredCount,
        ];
    }

    /**
     * Query 3 (Summary): Aggregate service states in SQL (`GROUP BY host_id`) and fold directly
     * into per-cluster counters + per-host effective status bitmasks.
     *
     * @param array<string, int> $hostFlags
     * @param array<string, int[]> $hostToCids
     * @return array<int, array<string, int>>
     */
    private function aggregateServicesIntoClusters(
        array &$hostFlags,
        array $hostToCids,
        ModuleConfig $config
    ): array {
        $clusterServiceCounts = [];

        $applyHostServiceRow = static function (
            string $hostIdBin,
            int $total,
            int $ok,
            int $warning,
            int $critical,
            int $unknown,
            int $overdue,
            int $unhandled
        ) use (&$hostFlags, &$hostToCids, &$clusterServiceCounts): void {
            if ($hostIdBin === '' || ! isset($hostFlags[$hostIdBin], $hostToCids[$hostIdBin])) {
                return;
            }

            $pending = max(0, $total - $ok - $warning - $critical - $unknown);

            foreach ($hostToCids[$hostIdBin] as $cid) {
                if (! isset($clusterServiceCounts[$cid])) {
                    $clusterServiceCounts[$cid] = ClusterBuilder::emptyServiceCounts();
                }
                $clusterServiceCounts[$cid]['total'] += $total;
                $clusterServiceCounts[$cid]['ok'] += $ok;
                $clusterServiceCounts[$cid]['warning'] += $warning;
                $clusterServiceCounts[$cid]['critical'] += $critical;
                $clusterServiceCounts[$cid]['unknown'] += $unknown;
                $clusterServiceCounts[$cid]['pending'] += $pending;
                $clusterServiceCounts[$cid]['overdue'] += $overdue;
                $clusterServiceCounts[$cid]['unhandled_problems'] += $unhandled;
            }

            $svcEff = self::EFF_OK;
            if ($critical > 0 || $overdue > 0) {
                $svcEff = self::EFF_CRITICAL;
            } elseif ($warning > 0 || $unknown > 0) {
                $svcEff = self::EFF_WARNING;
            }

            if ($svcEff > self::EFF_OK) {
                $curFlags = $hostFlags[$hostIdBin];
                $curEff = ($curFlags >> self::EFF_SHIFT) & self::EFF_MASK;
                if ($svcEff > $curEff) {
                    $hostFlags[$hostIdBin] = ($curFlags & ~(self::EFF_MASK << self::EFF_SHIFT))
                        | ($svcEff << self::EFF_SHIFT);
                }
            }
        };

        $this->runGroupedServiceRollup($config, null, $applyHostServiceRow);

        return $clusterServiceCounts;
    }

    /**
     * Execute SQL `GROUP BY host_id` service aggregation while enforcing Icinga DB restrictions.
     * Falls back cleanly to streaming ORM if an unusual DB driver/restriction blocks SQL aggregation.
     *
     * @param string[]|null $scopedHostBins Optional binary host_ids to restrict SQL to
     * @param callable(string, int, int, int, int, int, int, int): void $onHostRow
     */
    private function runGroupedServiceRollup(
        ModuleConfig $config,
        ?array $scopedHostBins,
        callable $onHostRow
    ): void {
        $db = $this->getDb();
        $useHard = $config->useHardState();
        $stateCol = $useHard ? 'state.hard_state' : 'state.soft_state';
        $stateColLeaf = $useHard ? 'hard_state' : 'soft_state';

        $chunks = $scopedHostBins === null
            ? [null]
            : array_chunk($scopedHostBins, self::SQL_ID_CHUNK_SIZE);

        foreach ($chunks as $chunk) {
            $query = Service::on($db)
                ->with('state')
                ->columns([
                    'id',
                    'host_id',
                    $stateCol,
                    'state.is_handled',
                    'state.is_overdue',
                ]);

            if ($chunk !== null) {
                $query->getSelectBase()->where(['service.host_id IN (?)' => $chunk]);
            }

            $this->applyRestrictions($query);

            $usedSqlFastPath = false;
            try {
                $inner = clone $query->assembleSelect();
                $exprs = self::resolveSelectColumns($inner, [
                    'id'      => ['leaf' => 'id', 'exclude_state' => true],
                    'host_id' => ['leaf' => 'host_id', 'exclude_state' => true],
                    'state'   => ['leaf' => $stateColLeaf, 'exclude_state' => false],
                    'handled' => ['leaf' => 'is_handled', 'exclude_state' => false],
                    'overdue' => ['leaf' => 'is_overdue', 'exclude_state' => false],
                ]);

                if ($exprs !== null) {
                    $inner->resetOrderBy();

                    if (! $inner->getDistinct()) {
                        $st = $exprs['state'];
                        $ov = $exprs['overdue'];
                        $hd = $exprs['handled'];

                        $inner->resetColumns()->columns([
                            'host_id'   => $exprs['host_id'],
                            'total'     => new Expression('COUNT(*)'),
                            'ok'        => new Expression("SUM(CASE WHEN {$st} = 0 THEN 1 ELSE 0 END)"),
                            'warning'   => new Expression("SUM(CASE WHEN {$st} = 1 THEN 1 ELSE 0 END)"),
                            'critical'  => new Expression("SUM(CASE WHEN {$st} = 2 THEN 1 ELSE 0 END)"),
                            'unknown'   => new Expression("SUM(CASE WHEN {$st} = 3 THEN 1 ELSE 0 END)"),
                            'overdue'   => new Expression("SUM(CASE WHEN {$ov} = 'y' THEN 1 ELSE 0 END)"),
                            'unhandled' => new Expression("SUM(CASE WHEN ({$st} IN (1, 2, 3) OR {$ov} = 'y') AND COALESCE({$hd}, 'n') = 'n' THEN 1 ELSE 0 END)"),
                        ]);
                        $inner->groupBy([$exprs['host_id']]);
                        $aggSelect = $inner;
                    } else {
                        // Wrap DISTINCT inner select in derived table so multi-join restrictions never double-count
                        $inner->resetColumns()->columns([
                            'svc_id'     => $exprs['id'],
                            'host_id'    => $exprs['host_id'],
                            'state_val'  => $exprs['state'],
                            'is_handled' => $exprs['handled'],
                            'is_overdue' => $exprs['overdue'],
                        ]);

                        $aggSelect = (new Select())
                            ->from(['ac_svc' => $inner])
                            ->columns([
                                'host_id'   => 'ac_svc.host_id',
                                'total'     => new Expression('COUNT(*)'),
                                'ok'        => new Expression('SUM(CASE WHEN ac_svc.state_val = 0 THEN 1 ELSE 0 END)'),
                                'warning'   => new Expression('SUM(CASE WHEN ac_svc.state_val = 1 THEN 1 ELSE 0 END)'),
                                'critical'  => new Expression('SUM(CASE WHEN ac_svc.state_val = 2 THEN 1 ELSE 0 END)'),
                                'unknown'   => new Expression('SUM(CASE WHEN ac_svc.state_val = 3 THEN 1 ELSE 0 END)'),
                                'overdue'   => new Expression("SUM(CASE WHEN ac_svc.is_overdue = 'y' THEN 1 ELSE 0 END)"),
                                'unhandled' => new Expression("SUM(CASE WHEN (ac_svc.state_val IN (1, 2, 3) OR ac_svc.is_overdue = 'y') AND COALESCE(ac_svc.is_handled, 'n') = 'n' THEN 1 ELSE 0 END)"),
                            ])
                            ->groupBy(['ac_svc.host_id']);
                    }

                    $stmt = $db->select($aggSelect);
                    while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
                        $onHostRow(
                            self::normalizeBinaryId($row[0] ?? null),
                            (int) ($row[1] ?? 0),
                            (int) ($row[2] ?? 0),
                            (int) ($row[3] ?? 0),
                            (int) ($row[4] ?? 0),
                            (int) ($row[5] ?? 0),
                            (int) ($row[6] ?? 0),
                            (int) ($row[7] ?? 0)
                        );
                    }
                    $usedSqlFastPath = true;
                }
            } catch (\Throwable $e) {
                Logger::debug('appclusters: service SQL aggregation fell back to ORM: %s', $e->getMessage());
            }

            if ($usedSqlFastPath) {
                continue;
            }

            // Safe fallback: aggregate via ORM stream for this chunk
            $fallbackQuery = Service::on($db)
                ->with('state')
                ->columns([
                    'id',
                    'host_id',
                    $stateCol,
                    'state.is_handled',
                    'state.is_overdue',
                ]);
            if ($chunk !== null) {
                $fallbackQuery->filter(Filter::equal('host_id', array_map('bin2hex', $chunk)));
            }
            $this->applyRestrictions($fallbackQuery);

            $perHost = [];
            foreach ($fallbackQuery->execute() as $service) {
                $hBin = self::normalizeBinaryId($service->host_id);
                if ($hBin === '') {
                    continue;
                }
                if (! isset($perHost[$hBin])) {
                    $perHost[$hBin] = [0, 0, 0, 0, 0, 0, 0];
                }
                $state = $service->state;
                $sNum = $state !== null
                    ? ($useHard ? (int) ($state->hard_state ?? 99) : (int) ($state->soft_state ?? 99))
                    : 99;
                $isHandled = $state !== null && self::toBool($state->is_handled);
                $isOverdue = $state !== null && self::toBool($state->is_overdue);

                $perHost[$hBin][0]++;
                if ($sNum === 0) {
                    $perHost[$hBin][1]++;
                } elseif ($sNum === 1) {
                    $perHost[$hBin][2]++;
                } elseif ($sNum === 2) {
                    $perHost[$hBin][3]++;
                } elseif ($sNum === 3) {
                    $perHost[$hBin][4]++;
                }
                if ($isOverdue) {
                    $perHost[$hBin][5]++;
                }
                if (($sNum === 1 || $sNum === 2 || $sNum === 3 || $isOverdue) && ! $isHandled) {
                    $perHost[$hBin][6]++;
                }
            }

            foreach ($perHost as $hBin => $c) {
                $onHostRow($hBin, $c[0], $c[1], $c[2], $c[3], $c[4], $c[5], $c[6]);
            }
        }
    }

    /**
     * Drilldown Query 1: Fetch ONLY binary host_ids belonging to a single App ID cluster.
     *
     * @return array{0: string[], 1: string}
     */
    private function fetchHostIdsForCluster(string $varName, string $clusterId, bool $caseSensitive): array
    {
        $db = $this->getDb();
        $escapedPrefix = self::escapeLikePrefix($varName) . '[%';
        $prefix = $varName . '[';

        $select = (new Select())
            ->from(['hc' => 'host_customvar'])
            ->join(['cf' => 'customvar_flat'], 'cf.customvar_id = hc.customvar_id')
            ->columns([
                'host_id'   => 'hc.host_id',
                'flatname'  => 'cf.flatname',
                'flatvalue' => 'cf.flatvalue',
            ]);

        if ($caseSensitive) {
            $select
                ->where([
                    'cf.flatname = ?'  => $varName,
                    'cf.flatvalue = ?' => $clusterId,
                ])
                ->orWhere([
                    'cf.flatname LIKE ?' => $escapedPrefix,
                    'cf.flatvalue = ?'   => $clusterId,
                ]);
        } else {
            $lowerTarget = strtolower($clusterId);
            $select
                ->where([
                    'cf.flatname = ?'         => $varName,
                    'LOWER(cf.flatvalue) = ?' => $lowerTarget,
                ])
                ->orWhere([
                    'cf.flatname LIKE ?'      => $escapedPrefix,
                    'LOWER(cf.flatvalue) = ?' => $lowerTarget,
                ]);
        }

        $stmt = $db->select($select);
        $hostSet = [];
        $resolvedLabel = '';

        while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
            $flatName = (string) ($row[1] ?? '');
            if ($flatName !== $varName && strpos($flatName, $prefix) !== 0) {
                continue;
            }

            $hostIdBin = self::normalizeBinaryId($row[0] ?? null);
            if ($hostIdBin === '') {
                continue;
            }

            $val = $row[2] !== null ? trim((string) $row[2]) : '';
            if ($val === '') {
                continue;
            }
            if ($caseSensitive ? ($val !== $clusterId) : (strtolower($val) !== strtolower($clusterId))) {
                continue;
            }

            if ($resolvedLabel === '') {
                $resolvedLabel = $val;
            }
            $hostSet[$hostIdBin] = true;
        }

        return [array_keys($hostSet), $resolvedLabel];
    }

    /**
     * Drilldown Query 2: Fetch all permitted App IDs strictly for a scoped set of binary host_ids.
     *
     * @param string[] $hostIdBins
     * @return array<string, string[]>
     */
    private function fetchAppIdsForHostIds(
        string $varName,
        array $hostIdBins,
        bool $caseSensitive,
        AccessControl $access
    ): array {
        $db = $this->getDb();
        $escapedPrefix = self::escapeLikePrefix($varName) . '[%';
        $prefix = $varName . '[';
        $map = [];
        $canonicalLabels = [];

        foreach (array_chunk($hostIdBins, self::SQL_ID_CHUNK_SIZE) as $chunk) {
            $select = (new Select())
                ->from(['hc' => 'host_customvar'])
                ->join(['cf' => 'customvar_flat'], 'cf.customvar_id = hc.customvar_id')
                ->columns([
                    'host_id'   => 'hc.host_id',
                    'flatname'  => 'cf.flatname',
                    'flatvalue' => 'cf.flatvalue',
                ])
                ->where([
                    'hc.host_id IN (?)' => $chunk,
                    'cf.flatname = ?'   => $varName,
                ])
                ->orWhere([
                    'hc.host_id IN (?)'  => $chunk,
                    'cf.flatname LIKE ?' => $escapedPrefix,
                ]);

            $stmt = $db->select($select);
            while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
                $flatName = (string) ($row[1] ?? '');
                if ($flatName !== $varName && strpos($flatName, $prefix) !== 0) {
                    continue;
                }

                $idBin = self::normalizeBinaryId($row[0] ?? null);
                if ($idBin === '') {
                    continue;
                }

                $val = $row[2] !== null ? trim((string) $row[2]) : '';
                if ($val === '' || ! $access->isAppIdAllowed($val)) {
                    continue;
                }

                $key = $caseSensitive ? $val : strtolower($val);
                if (! isset($canonicalLabels[$key])) {
                    $canonicalLabels[$key] = $val;
                }
                $map[$idBin][] = $canonicalLabels[$key];
            }
        }

        return $map;
    }

    /**
     * Drilldown Query 3: Fetch permitted Host records strictly for a scoped set of binary host_ids.
     *
     * @param string[] $hostIdBins
     * @return array<string, array<string, mixed>> Keyed by raw binary host_id
     */
    private function fetchScopedHosts(array $hostIdBins, bool $includeOutputAndVolatile): array
    {
        $db = $this->getDb();
        $columns = [
            'id',
            'name',
            'display_name',
            'address',
            'address6',
            'state.soft_state',
            'state.hard_state',
            'state.is_problem',
            'state.is_handled',
            'state.is_acknowledged',
            'state.in_downtime',
            'state.is_reachable',
            'state.is_overdue',
            'state.last_state_change',
        ];
        if ($includeOutputAndVolatile) {
            $columns[] = 'state.output';
        }

        $hostsByBin = [];

        foreach (array_chunk($hostIdBins, self::SQL_ID_CHUNK_SIZE) as $chunk) {
            $rows = $this->executeScopedHostQuery($db, $chunk, $columns, $includeOutputAndVolatile);

            foreach ($rows as $host) {
                $idBin = self::normalizeBinaryId($host->id);
                if ($idBin === '') {
                    continue;
                }

                $state = $host->state;
                $address = '';
                if ($host->address !== null && (string) $host->address !== '') {
                    $address = (string) $host->address;
                } elseif ($host->address6 !== null && (string) $host->address6 !== '') {
                    $address = (string) $host->address6;
                }

                $hostsByBin[$idBin] = [
                    'id'                => bin2hex($idBin),
                    'name'              => (string) $host->name,
                    'display_name'      => (string) ($host->display_name ?: $host->name),
                    'address'           => $address,
                    'soft_state'        => $state !== null && $state->soft_state !== null ? (int) $state->soft_state : 99,
                    'hard_state'        => $state !== null && $state->hard_state !== null ? (int) $state->hard_state : 99,
                    'is_problem'        => $state !== null && self::toBool($state->is_problem),
                    'is_handled'        => $state !== null && self::toBool($state->is_handled),
                    'is_acknowledged'   => $state !== null && self::toBool($state->is_acknowledged),
                    'in_downtime'       => $state !== null && self::toBool($state->in_downtime),
                    'is_reachable'      => $state === null || $state->is_reachable === null || self::toBool($state->is_reachable),
                    'is_overdue'        => $state !== null && self::toBool($state->is_overdue),
                    'output'            => $includeOutputAndVolatile && $state !== null && $state->output !== null
                        ? (string) $state->output
                        : '',
                    'last_state_change' => $state !== null ? self::toUnixTimestamp($state->last_state_change) : null,
                ];
            }
        }

        return $hostsByBin;
    }

    /**
     * Fetch live Redis-backed check outputs ONLY for hosts on the active drilldown page.
     *
     * @param string[] $pageHostBins
     * @return array<string, string>
     */
    private function fetchLiveHostOutputs(array $pageHostBins): array
    {
        $db = $this->getDb();
        $outputs = [];

        foreach (array_chunk($pageHostBins, self::SQL_ID_CHUNK_SIZE) as $chunk) {
            $rows = $this->executeScopedHostQuery($db, $chunk, ['id', 'state.output'], true);
            foreach ($rows as $host) {
                $idBin = self::normalizeBinaryId($host->id);
                if ($idBin !== '' && $host->state !== null && $host->state->output !== null) {
                    $outputs[$idBin] = (string) $host->state->output;
                }
            }
        }

        return $outputs;
    }

    /**
     * @param \ipl\Sql\Connection $db
     * @param string[] $binaryChunk
     * @param string[] $columns
     * @return iterable<mixed>
     */
    private function executeScopedHostQuery($db, array $binaryChunk, array $columns, bool $useVolatile): iterable
    {
        $query = Host::on($db)
            ->with('state')
            ->columns($columns);
        $query->getSelectBase()->where(['host.id IN (?)' => $binaryChunk]);
        $this->applyRestrictions($query);
        $usingVolatile = $useVolatile && $this->enableVolatileStates($query);

        try {
            return $this->executeSafely($query, $usingVolatile);
        } catch (\Throwable $e) {
            // PostgreSQL fallback when binary bytea requires ORM Binary filter conversion
            $fallback = Host::on($db)
                ->with('state')
                ->columns($columns)
                ->filter(Filter::equal('id', array_map('bin2hex', $binaryChunk)));
            $this->applyRestrictions($fallback);
            $usingFallbackVolatile = $useVolatile && $this->enableVolatileStates($fallback);

            return $this->executeSafely($fallback, $usingFallbackVolatile);
        }
    }

    /**
     * Drilldown Query 4: Fetch SQL-aggregated service counts strictly for a scoped set of hosts.
     *
     * @param string[] $hostIdBins
     * @return array<string, array<string, mixed>>
     */
    private function fetchScopedServiceCounts(array $hostIdBins, ModuleConfig $config): array
    {
        $summaries = [];

        $this->runGroupedServiceRollup(
            $config,
            $hostIdBins,
            static function (
                string $hostIdBin,
                int $total,
                int $ok,
                int $warning,
                int $critical,
                int $unknown,
                int $overdue,
                int $unhandled
            ) use (&$summaries): void {
                if ($hostIdBin === '') {
                    return;
                }
                $summaries[$hostIdBin] = [
                    'total'              => $total,
                    'ok'                 => $ok,
                    'warning'            => $warning,
                    'critical'           => $critical,
                    'unknown'            => $unknown,
                    'pending'            => max(0, $total - $ok - $warning - $critical - $unknown),
                    'overdue'            => $overdue,
                    'unhandled_problems' => $unhandled,
                    'problem_services'   => [],
                ];
            }
        );

        return $summaries;
    }

    /**
     * Drilldown Query 5: Fetch ONLY problem services (non-OK or overdue) for the active page of hosts.
     *
     * @param string[] $pageHostBins
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function fetchProblemServicesForHosts(array $pageHostBins, ModuleConfig $config): array
    {
        $db = $this->getDb();
        $useHard = $config->useHardState();
        $stateCol = $useHard ? 'state.hard_state' : 'state.soft_state';
        $columns = [
            'id',
            'host_id',
            'name',
            'display_name',
            $stateCol,
            'state.is_handled',
            'state.is_acknowledged',
            'state.in_downtime',
            'state.is_overdue',
            'state.output',
        ];

        $problemFilter = Filter::any(
            Filter::equal($stateCol, [1, 2, 3]),
            Filter::equal('state.is_overdue', 'y')
        );

        $problemsByBin = [];

        foreach (array_chunk($pageHostBins, self::SQL_ID_CHUNK_SIZE) as $chunk) {
            $query = Service::on($db)
                ->with('state')
                ->columns($columns)
                ->filter($problemFilter);
            $query->getSelectBase()->where(['service.host_id IN (?)' => $chunk]);
            $this->applyRestrictions($query);
            $usingVolatile = $this->enableVolatileStates($query);

            try {
                $rows = $this->executeSafely($query, $usingVolatile);
            } catch (\Throwable $e) {
                $fallback = Service::on($db)
                    ->with('state')
                    ->columns($columns)
                    ->filter(Filter::all(
                        Filter::equal('host_id', array_map('bin2hex', $chunk)),
                        $problemFilter
                    ));
                $this->applyRestrictions($fallback);
                $usingFallbackVolatile = $this->enableVolatileStates($fallback);
                $rows = $this->executeSafely($fallback, $usingFallbackVolatile);
            }

            foreach ($rows as $service) {
                $hostIdBin = self::normalizeBinaryId($service->host_id);
                if ($hostIdBin === '') {
                    continue;
                }
                if (isset($problemsByBin[$hostIdBin]) && count($problemsByBin[$hostIdBin]) >= self::MAX_PROBLEM_SERVICES_PER_HOST) {
                    continue;
                }

                $state = $service->state;
                $stateNum = $state !== null
                    ? ($useHard ? (int) ($state->hard_state ?? 99) : (int) ($state->soft_state ?? 99))
                    : 99;
                $isHandled = $state !== null && self::toBool($state->is_handled);
                $isOverdue = $state !== null && self::toBool($state->is_overdue);

                if ($stateNum === 1) {
                    $stateName = 'warning';
                } elseif ($stateNum === 2) {
                    $stateName = 'critical';
                } elseif ($stateNum === 3) {
                    $stateName = 'unknown';
                } elseif ($stateNum === 0) {
                    $stateName = 'ok';
                } else {
                    $stateName = 'pending';
                }

                if ($stateNum !== 1 && $stateNum !== 2 && $stateNum !== 3 && ! $isOverdue) {
                    continue;
                }

                $problemsByBin[$hostIdBin][] = [
                    'name'            => (string) $service->name,
                    'display_name'    => (string) ($service->display_name ?: $service->name),
                    'state'           => $stateName,
                    'is_handled'      => $isHandled,
                    'is_acknowledged' => $state !== null && self::toBool($state->is_acknowledged),
                    'in_downtime'     => $state !== null && self::toBool($state->in_downtime),
                    'is_overdue'      => $isOverdue,
                    'output'          => $state !== null && $state->output !== null ? (string) $state->output : '',
                ];
            }
        }

        return $problemsByBin;
    }

    /**
     * Resolve exact SQL column expressions (e.g. "service_state.soft_state") from an ORM-assembled
     * ipl\Sql\Select so SQL aggregation remains version- and alias-independent and strictly validated.
     *
     * @param array<string, array{leaf: string, exclude_state: bool}> $spec
     * @return array<string, string>|null
     */
    private static function resolveSelectColumns(Select $select, array $spec): ?array
    {
        $cols = $select->getColumns();
        if (! is_array($cols) || empty($cols)) {
            return null;
        }

        $resolved = [];
        foreach ($spec as $key => $rule) {
            $leaf = $rule['leaf'];
            $excludeState = $rule['exclude_state'];
            $found = null;

            foreach ($cols as $colExpr) {
                if (! is_string($colExpr)) {
                    continue;
                }
                if (! preg_match('/^([A-Za-z0-9_]+)\.([A-Za-z0-9_]+)$/', $colExpr, $m)) {
                    continue;
                }
                if ($m[2] !== $leaf) {
                    continue;
                }
                if ($excludeState && stripos($m[1], 'state') !== false) {
                    continue;
                }
                $found = $colExpr;
                break;
            }

            if ($found === null) {
                return null;
            }
            $resolved[$key] = $found;
        }

        return $resolved;
    }

    /**
     * @param \ipl\Orm\Query $query
     */
    private function enableVolatileStates($query): bool
    {
        if (class_exists(VolatileStateResults::class)) {
            $query->setResultSetClass(VolatileStateResults::class);

            return true;
        }

        return false;
    }

    /**
     * @param \ipl\Orm\Query $query
     * @return iterable<mixed>
     */
    private function executeSafely($query, bool $usingVolatile): iterable
    {
        try {
            return $query->execute();
        } catch (\Throwable $e) {
            if ($usingVolatile) {
                $query->setResultSetClass(ResultSet::class);

                return $query->execute();
            }

            throw $e;
        }
    }

    private static function effCodeToStatus(int $effCode): string
    {
        if ($effCode === self::EFF_CRITICAL) {
            return ClusterBuilder::STATUS_CRITICAL;
        }
        if ($effCode === self::EFF_WARNING) {
            return ClusterBuilder::STATUS_WARNING;
        }
        if ($effCode === self::EFF_PENDING) {
            return ClusterBuilder::STATUS_PENDING;
        }

        return ClusterBuilder::STATUS_OK;
    }

    private static function escapeLikePrefix(string $varName): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $varName);
    }

    /**
     * Normalize binary(20) / PostgreSQL bytea stream / 40-char hex ID into canonical raw 20-byte binary string.
     *
     * @param mixed $value
     */
    private static function normalizeBinaryId($value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_resource($value)) {
            $value = stream_get_contents($value);
        }

        if (! is_string($value) || $value === '') {
            return '';
        }

        if (strlen($value) === 40 && ctype_xdigit($value)) {
            $bin = hex2bin($value);
            if ($bin !== false) {
                return $bin;
            }
        }

        return $value;
    }

    /**
     * @param mixed $value
     */
    private static function toBool($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return false;
        }

        if (is_string($value)) {
            $lower = strtolower($value);

            return $lower !== 'n' && $lower !== 'false' && $lower !== 'no';
        }

        return (bool) $value;
    }

    /**
     * @param mixed $value
     */
    private static function toUnixTimestamp($value): ?int
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }

        if (is_numeric($value)) {
            $num = (int) $value;
            if ($num <= 0) {
                return null;
            }

            return $num > 9999999999 ? (int) floor($num / 1000) : $num;
        }

        return null;
    }

    private function elapsedMs(float $startedAt): float
    {
        return round((microtime(true) - $startedAt) * 1000, 1);
    }
}
