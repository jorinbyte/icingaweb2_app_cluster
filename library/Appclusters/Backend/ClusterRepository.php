<?php

namespace Icinga\Module\Appclusters\Backend;

use Icinga\Module\Appclusters\Auth\AccessControl;
use Icinga\Module\Appclusters\Config\ModuleConfig;
use Icinga\Module\Appclusters\Model\ClusterBuilder;
use Icinga\Module\Icingadb\Common\Auth;
use Icinga\Module\Icingadb\Common\Database;
use Icinga\Module\Icingadb\Model\Host;
use Icinga\Module\Icingadb\Model\Service;
use Icinga\Module\Icingadb\Redis\VolatileStateResults;
use ipl\Orm\ResultSet;
use ipl\Sql\Select;
use PDO;

/**
 * Native Icinga DB & icinga-php-library (IPL) repository for App Clusters.
 *
 * Supports host.vars.appid stored as a list/array (customvar_flat rows `appid[0]`, `appid[1]`, ...)
 * as well as a single scalar string (`appid`), while enforcing both Icinga DB object restrictions
 * (`Auth::applyRestrictions`) and native App Clusters role restrictions.
 */
class ClusterRepository
{
    use Auth;
    use Database;

    /**
     * Fetch all permitted App ID clusters, host health, service rollups, and cross-cluster links.
     *
     * @return array<string, mixed>
     */
    public function fetchClusters(
        ModuleConfig $config,
        ?AccessControl $access = null,
        ?string $sortOverride = null,
        bool $includeProblemServices = false
    ): array {
        $startedAt = microtime(true);
        $access = $access ?? AccessControl::current();

        if (! $access->canView()) {
            return ClusterBuilder::build([], [], [], $config, $this->elapsedMs($startedAt), 0, $sortOverride);
        }

        // Query 1: Indexed customvar_flat lookup for host.vars.<appid_var> (list elements & scalars)
        $appIdsByHostId = $this->fetchHostAppIds($config->getAppIdVar(), $access);

        // Query 2: Permitted hosts with live volatile Redis state (automatically enforces IcingaDB restrictions).
        // Only count unclustered hosts for unrestricted users so restricted roles cannot infer out-of-scope clusters.
        [$hostsById, $unclusteredCount] = $this->fetchPermittedHosts($appIdsByHostId, $access->isUnrestricted());

        if (empty($hostsById)) {
            return ClusterBuilder::build(
                [],
                [],
                [],
                $config,
                $this->elapsedMs($startedAt),
                $unclusteredCount,
                $sortOverride
            );
        }

        // Query 3: Optional service health rollup for clustered hosts
        $serviceSummaryByHostId = $config->includeServices()
            ? $this->fetchServiceSummaries($hostsById, $config, $includeProblemServices)
            : [];

        return ClusterBuilder::build(
            $hostsById,
            $appIdsByHostId,
            $serviceSummaryByHostId,
            $config,
            $this->elapsedMs($startedAt),
            $unclusteredCount,
            $sortOverride
        );
    }

    /**
     * Fetch detailed data for a single App ID cluster, including problem services on each host
     * and all related clusters linked through multi-app hosts.
     *
     * @return array<string, mixed>|null
     */
    public function fetchSingleCluster(
        ModuleConfig $config,
        string $clusterId,
        ?AccessControl $access = null
    ): ?array {
        $startedAt = microtime(true);
        $access = $access ?? AccessControl::current();

        $clusterId = trim($clusterId);
        if ($clusterId === '' || ! $access->isAppIdAllowed($clusterId)) {
            return null;
        }

        $allAppIdsByHostId = $this->fetchHostAppIds($config->getAppIdVar(), $access);
        if (empty($allAppIdsByHostId)) {
            return null;
        }

        $caseSensitive = $config->isCaseSensitive();
        $targetKey = $caseSensitive ? $clusterId : strtolower($clusterId);

        // Keep only hosts belonging to the target cluster, while preserving ALL of their appids
        // so multi-app badges and related clusters remain accurate!
        $scopedAppIdsByHostId = [];
        foreach ($allAppIdsByHostId as $hostIdHex => $appIds) {
            foreach ($appIds as $aid) {
                $key = $caseSensitive ? $aid : strtolower($aid);
                if ($key === $targetKey) {
                    $scopedAppIdsByHostId[$hostIdHex] = $appIds;
                    break;
                }
            }
        }

        if (empty($scopedAppIdsByHostId)) {
            return null;
        }

        [$hostsById] = $this->fetchPermittedHosts($scopedAppIdsByHostId, false);
        if (empty($hostsById)) {
            return null;
        }

        $serviceSummaryByHostId = $config->includeServices()
            ? $this->fetchServiceSummaries($hostsById, $config, true)
            : [];

        $dataset = ClusterBuilder::build(
            $hostsById,
            $scopedAppIdsByHostId,
            $serviceSummaryByHostId,
            $config,
            $this->elapsedMs($startedAt)
        );

        foreach ($dataset['clusters'] as $cluster) {
            $matchKey = $caseSensitive ? $cluster['id'] : strtolower($cluster['id']);
            if ($matchKey === $targetKey) {
                return [
                    'cluster' => $cluster,
                    'meta'    => $dataset['meta'],
                ];
            }
        }

        return null;
    }

    /**
     * Query 1: Fetch all list elements (`appid[0]`, `appid[1]`, ...) and scalar values (`appid`)
     * from Icinga DB's `host_customvar` + `customvar_flat` tables.
     *
     * @return array<string, string[]>
     */
    private function fetchHostAppIds(string $varName, AccessControl $access): array
    {
        $db = $this->getDb();
        $escapedPrefix = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $varName) . '[%';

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
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $prefix = $varName . '[';
        $map = [];

        foreach ($rows as $row) {
            $flatName = (string) ($row['flatname'] ?? '');
            if ($flatName !== $varName && strpos($flatName, $prefix) !== 0) {
                continue;
            }

            $hostIdHex = self::binaryToHex($row['host_id'] ?? null);
            if ($hostIdHex === '') {
                continue;
            }

            $flatValue = $row['flatvalue'] !== null ? trim((string) $row['flatvalue']) : '';
            if ($flatValue === '') {
                continue;
            }

            if (! $access->isAppIdAllowed($flatValue)) {
                continue;
            }

            $map[$hostIdHex][] = $flatValue;
        }

        return $map;
    }

    /**
     * Query 2: Fetch permitted hosts via Icinga DB ORM with live volatile Redis state.
     *
     * @param array<string, string[]> $appIdsByHostId
     * @return array{0: array<string, array<string, mixed>>, 1: int}
     */
    private function fetchPermittedHosts(array $appIdsByHostId, bool $countUnclustered = true): array
    {
        $db = $this->getDb();

        $query = Host::on($db)
            ->with('state')
            ->columns([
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
                'state.output',
                'state.last_state_change',
            ]);

        $this->applyRestrictions($query);
        $usingVolatile = $this->enableVolatileStates($query);

        $hostsById = [];
        $unclustered = 0;

        foreach ($this->executeSafely($query, $usingVolatile) as $host) {
            $idHex = self::binaryToHex($host->id);
            if ($idHex === '') {
                continue;
            }

            if (! isset($appIdsByHostId[$idHex])) {
                if ($countUnclustered) {
                    $unclustered++;
                }
                continue;
            }

            $state = $host->state;
            $address = '';
            if ($host->address !== null && (string) $host->address !== '') {
                $address = (string) $host->address;
            } elseif ($host->address6 !== null && (string) $host->address6 !== '') {
                $address = (string) $host->address6;
            }

            $hostsById[$idHex] = [
                'id'                => $idHex,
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
                'output'            => $state !== null && $state->output !== null ? (string) $state->output : '',
                'last_state_change' => $state !== null ? self::toUnixTimestamp($state->last_state_change) : null,
            ];
        }

        return [$hostsById, $unclustered];
    }

    /**
     * Query 3: Fetch service state summaries for clustered hosts via Icinga DB ORM.
     *
     * @param array<string, array<string, mixed>> $hostsById
     * @return array<string, array<string, mixed>>
     */
    private function fetchServiceSummaries(
        array $hostsById,
        ModuleConfig $config,
        bool $includeProblemServices
    ): array {
        $db = $this->getDb();
        $useHard = $config->useHardState();

        $columns = [
            'id',
            'host_id',
            'state.soft_state',
            'state.hard_state',
            'state.is_problem',
            'state.is_handled',
            'state.is_overdue',
        ];

        if ($includeProblemServices) {
            $columns[] = 'name';
            $columns[] = 'display_name';
            $columns[] = 'state.is_acknowledged';
            $columns[] = 'state.in_downtime';
            $columns[] = 'state.output';
        }

        $query = Service::on($db)
            ->with('state')
            ->columns($columns);

        $this->applyRestrictions($query);
        $usingVolatile = $this->enableVolatileStates($query);

        $summaries = [];
        foreach ($this->executeSafely($query, $usingVolatile) as $service) {
            $hostIdHex = self::binaryToHex($service->host_id);
            if ($hostIdHex === '' || ! isset($hostsById[$hostIdHex])) {
                continue;
            }

            if (! isset($summaries[$hostIdHex])) {
                $summaries[$hostIdHex] = ClusterBuilder::emptyServiceSummary();
            }

            $state = $service->state;
            $stateNum = $state !== null
                ? ($useHard ? (int) ($state->hard_state ?? 99) : (int) ($state->soft_state ?? 99))
                : 99;
            $isHandled = $state !== null && self::toBool($state->is_handled);
            $isOverdue = $state !== null && self::toBool($state->is_overdue);

            $summaries[$hostIdHex]['total']++;

            // Icinga DB service states: 0=OK, 1=WARNING, 2=CRITICAL, 3=UNKNOWN, 99=PENDING
            $stateName = 'pending';
            if ($stateNum === 0) {
                $summaries[$hostIdHex]['ok']++;
                $stateName = 'ok';
            } elseif ($stateNum === 1) {
                $summaries[$hostIdHex]['warning']++;
                $stateName = 'warning';
            } elseif ($stateNum === 2) {
                $summaries[$hostIdHex]['critical']++;
                $stateName = 'critical';
            } elseif ($stateNum === 3) {
                $summaries[$hostIdHex]['unknown']++;
                $stateName = 'unknown';
            } else {
                $summaries[$hostIdHex]['pending']++;
            }

            if ($isOverdue) {
                $summaries[$hostIdHex]['overdue']++;
            }

            $isProblem = ($stateNum === 1 || $stateNum === 2 || $stateNum === 3 || $isOverdue);
            if ($isProblem && ! $isHandled) {
                $summaries[$hostIdHex]['unhandled_problems']++;
            }

            if ($includeProblemServices && $isProblem && count($summaries[$hostIdHex]['problem_services']) < 10) {
                $summaries[$hostIdHex]['problem_services'][] = [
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

        return $summaries;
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

    /**
     * @param mixed $value
     */
    private static function binaryToHex($value): string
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
            return strtolower($value);
        }

        return bin2hex($value);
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
