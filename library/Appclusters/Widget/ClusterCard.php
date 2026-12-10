<?php

namespace Icinga\Module\Appclusters\Widget;

use ipl\Html\Attributes;
use ipl\Html\BaseHtmlElement;
use ipl\Html\HtmlElement;
use ipl\Html\Text;
use ipl\I18n\Translation;
use ipl\Web\Url;
use ipl\Web\Widget\Icon;
use ipl\Web\Widget\Link;

/**
 * Lightweight native IPL summary card for a single App ID cluster.
 *
 * Intentionally renders aggregated host/service counts and connected-cluster chips without
 * listing individual hosts, offering direct drilldowns into the paginated Cluster Detail view.
 */
class ClusterCard extends BaseHtmlElement
{
    use Translation;

    protected $tag = 'article';

    /** @var array<string, mixed> */
    private $cluster;

    /** @var bool */
    private $includeServices;

    /**
     * @param array<string, mixed> $cluster
     */
    public function __construct(array $cluster, bool $includeServices = true)
    {
        $this->cluster = $cluster;
        $this->includeServices = $includeServices;
    }

    protected function assemble(): void
    {
        $status = self::safeStatus((string) ($this->cluster['status'] ?? 'pending'));
        $clusterId = (string) ($this->cluster['id'] ?? '');
        $hostCounts = $this->cluster['host_counts'] ?? [];
        $serviceCounts = $this->cluster['service_counts'] ?? [];
        $related = $this->cluster['related_clusters'] ?? [];

        $this->getAttributes()->add('class', ['ac-cluster-card', 'ac-status-' . $status]);

        $detailUrl = Url::fromPath('appclusters/cluster', ['id' => $clusterId]);
        $problemsUrl = Url::fromPath('appclusters/cluster', ['id' => $clusterId, 'problems' => '1']);
        $mapUrl = Url::fromPath('appclusters/map', ['focus' => $clusterId]);

        // --- Header ---
        $titleLink = new Link(
            [
                new Icon('cubes', ['class' => 'ac-card-icon']),
                new HtmlElement('span', Attributes::create(['class' => 'ac-card-title-text']), Text::create($clusterId)),
            ],
            $detailUrl,
            [
                'class'            => 'ac-card-title',
                'data-base-target' => '_next',
                'title'            => sprintf($this->translate('Inspect hosts in cluster "%s"'), $clusterId),
            ]
        );

        $statusBadge = new HtmlElement(
            'span',
            Attributes::create(['class' => 'ac-badge ac-badge-' . $status]),
            Text::create(strtoupper($status))
        );

        $this->addHtml(new HtmlElement(
            'header',
            Attributes::create(['class' => 'ac-card-header']),
            $titleLink,
            $statusBadge
        ));

        // --- Host & Multi-App Metrics ---
        $totalHosts = (int) ($hostCounts['total'] ?? 0);
        $upHosts = (int) ($hostCounts['up'] ?? 0);
        $downHosts = (int) ($hostCounts['down'] ?? 0);
        $unreachableHosts = (int) ($hostCounts['unreachable'] ?? 0);
        $pendingHosts = (int) ($hostCounts['pending'] ?? 0);
        $problemHosts = (int) ($hostCounts['problems'] ?? 0);
        $multiAppCount = (int) ($hostCounts['multi_app'] ?? 0);

        $metrics = new HtmlElement('div', Attributes::create(['class' => 'ac-card-metrics']));
        $metrics->addHtml(new HtmlElement(
            'span',
            Attributes::create(['class' => 'ac-metric-pill']),
            new Icon('server'),
            Text::create(sprintf(
                $totalHosts === 1 ? $this->translate('%d host') : $this->translate('%d hosts'),
                $totalHosts
            ))
        ));

        if ($multiAppCount > 0) {
            $metrics->addHtml(new HtmlElement(
                'span',
                Attributes::create([
                    'class' => 'ac-metric-pill ac-metric-multi',
                    'title' => $this->translate('Hosts in this cluster that also belong to other App IDs'),
                ]),
                new Icon('project-diagram'),
                Text::create(sprintf($this->translate('%d multi-app'), $multiAppCount))
            ));
        }

        if ($this->includeServices && (int) ($serviceCounts['total'] ?? 0) > 0) {
            $svcWrap = new HtmlElement('span', Attributes::create(['class' => 'ac-svc-pills']));
            $svcCrit = (int) ($serviceCounts['critical'] ?? 0);
            $svcWarn = (int) ($serviceCounts['warning'] ?? 0);
            $svcUnk = (int) ($serviceCounts['unknown'] ?? 0);
            $svcOk = (int) ($serviceCounts['ok'] ?? 0);

            if ($svcCrit > 0) {
                $svcWrap->addHtml(new HtmlElement(
                    'span',
                    Attributes::create(['class' => 'ac-state-pill ac-pill-critical', 'title' => $this->translate('Critical services')]),
                    Text::create($svcCrit . ' CRIT')
                ));
            }
            if ($svcWarn > 0) {
                $svcWrap->addHtml(new HtmlElement(
                    'span',
                    Attributes::create(['class' => 'ac-state-pill ac-pill-warning', 'title' => $this->translate('Warning services')]),
                    Text::create($svcWarn . ' WARN')
                ));
            }
            if ($svcUnk > 0) {
                $svcWrap->addHtml(new HtmlElement(
                    'span',
                    Attributes::create(['class' => 'ac-state-pill ac-pill-unknown', 'title' => $this->translate('Unknown services')]),
                    Text::create($svcUnk . ' UNK')
                ));
            }
            if ($svcOk > 0) {
                $svcWrap->addHtml(new HtmlElement(
                    'span',
                    Attributes::create(['class' => 'ac-state-pill ac-pill-ok', 'title' => $this->translate('OK services')]),
                    Text::create($svcOk . ' OK')
                ));
            }
            $metrics->addHtml($svcWrap);
        }

        $this->addHtml($metrics);

        // --- Proportional Host Health Bar ---
        if ($totalHosts > 0) {
            $bar = new HtmlElement('div', Attributes::create([
                'class' => 'ac-health-bar',
                'title' => sprintf(
                    $this->translate('Hosts: %d UP, %d DOWN, %d UNREACHABLE, %d PENDING'),
                    $upHosts,
                    $downHosts,
                    $unreachableHosts,
                    $pendingHosts
                ),
            ]));

            $segments = [
                'ok'       => $upHosts,
                'warning'  => $unreachableHosts,
                'critical' => $downHosts,
                'pending'  => $pendingHosts,
            ];
            foreach ($segments as $segKey => $count) {
                if ($count <= 0) {
                    continue;
                }
                $pct = round(($count / $totalHosts) * 100, 2);
                $bar->addHtml(new HtmlElement('span', Attributes::create([
                    'class' => 'ac-health-seg ac-health-' . $segKey,
                    'style' => 'width:' . $pct . '%',
                ])));
            }

            $this->addHtml($bar);
        }

        // --- Compact Host State Breakdown (replaces per-host listing) ---
        $breakdown = new HtmlElement('div', Attributes::create(['class' => 'ac-host-breakdown']));
        $breakdown->addHtml(
            $this->buildStateCounter('ok', $upHosts, $this->translate('UP'))
        );
        if ($downHosts > 0) {
            $breakdown->addHtml($this->buildStateCounter('critical', $downHosts, $this->translate('DOWN')));
        }
        if ($unreachableHosts > 0) {
            $breakdown->addHtml($this->buildStateCounter('warning', $unreachableHosts, $this->translate('UNREACH')));
        }
        if ($pendingHosts > 0) {
            $breakdown->addHtml($this->buildStateCounter('pending', $pendingHosts, $this->translate('PENDING')));
        }
        if ($problemHosts > 0) {
            $breakdown->addHtml(new HtmlElement(
                'span',
                Attributes::create(['class' => 'ac-breakdown-note ac-breakdown-problem']),
                Text::create(sprintf(
                    $problemHosts === 1 ? $this->translate('%d host w/ issues') : $this->translate('%d hosts w/ issues'),
                    $problemHosts
                ))
            ));
        }
        $this->addHtml($breakdown);

        // --- Related / Overlapping Clusters ---
        if (! empty($related)) {
            $relWrap = new HtmlElement('div', Attributes::create(['class' => 'ac-card-related']));
            $relWrap->addHtml(new HtmlElement(
                'span',
                Attributes::create(['class' => 'ac-related-label']),
                Text::create($this->translate('Shares hosts with:'))
            ));

            $chips = new HtmlElement('div', Attributes::create(['class' => 'ac-related-chips']));
            $shownRelated = array_slice($related, 0, 4);
            foreach ($shownRelated as $rel) {
                $relId = (string) $rel['id'];
                $sharedCount = (int) $rel['shared_count'];
                $chips->addHtml(new Link(
                    [
                        Text::create($relId),
                        new HtmlElement('span', Attributes::create(['class' => 'ac-chip-count']), Text::create((string) $sharedCount)),
                    ],
                    Url::fromPath('appclusters/cluster', ['id' => $relId]),
                    [
                        'class'            => 'ac-related-chip',
                        'data-base-target' => '_next',
                        'title'            => sprintf(
                            $sharedCount === 1
                                ? $this->translate('Shares %d host — click to drill down')
                                : $this->translate('Shares %d hosts — click to drill down'),
                            $sharedCount
                        ),
                    ]
                ));
            }

            if (count($related) > 4) {
                $chips->addHtml(new Link(
                    Text::create('+' . (count($related) - 4)),
                    $detailUrl,
                    [
                        'class'            => 'ac-related-chip ac-related-more',
                        'data-base-target' => '_next',
                    ]
                ));
            }

            $relWrap->addHtml($chips);
            $this->addHtml($relWrap);
        }

        // --- Drilldown Action Footer ---
        $actions = new HtmlElement('footer', Attributes::create(['class' => 'ac-card-actions']));

        $actions->addHtml(new Link(
            [
                new Icon('search-plus'),
                Text::create(' ' . sprintf($this->translate('Drill down (%d)'), $totalHosts)),
            ],
            $detailUrl,
            [
                'class'            => 'ac-drilldown-btn ac-drilldown-primary',
                'data-base-target' => '_next',
                'title'            => sprintf($this->translate('Inspect all hosts in "%s"'), $clusterId),
            ]
        ));

        if ($problemHosts > 0) {
            $actions->addHtml(new Link(
                [
                    new Icon('exclamation-triangle'),
                    Text::create(' ' . sprintf($this->translate('Problems (%d)'), $problemHosts)),
                ],
                $problemsUrl,
                [
                    'class'            => 'ac-drilldown-btn ac-drilldown-problems',
                    'data-base-target' => '_next',
                    'title'            => sprintf($this->translate('Inspect problem hosts in "%s"'), $clusterId),
                ]
            ));
        }

        $actions->addHtml(new Link(
            [
                new Icon('sitemap'),
                Text::create(' ' . $this->translate('Map')),
            ],
            $mapUrl,
            [
                'class'            => 'ac-drilldown-btn ac-drilldown-map',
                'data-base-target' => '_main',
                'title'            => sprintf($this->translate('Focus "%s" on Cluster Map'), $clusterId),
            ]
        ));

        $this->addHtml($actions);
    }

    private function buildStateCounter(string $tone, int $count, string $label): HtmlElement
    {
        return new HtmlElement(
            'span',
            Attributes::create(['class' => 'ac-state-counter']),
            new HtmlElement('span', Attributes::create(['class' => 'ac-dot ac-dot-' . $tone])),
            new HtmlElement('strong', null, Text::create((string) $count)),
            Text::create(' ' . $label)
        );
    }

    private static function safeStatus(string $status): string
    {
        return in_array($status, ['ok', 'warning', 'critical', 'pending'], true) ? $status : 'pending';
    }
}
