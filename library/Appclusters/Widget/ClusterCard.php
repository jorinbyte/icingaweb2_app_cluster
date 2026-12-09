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
 * Native IPL card representing a single App ID cluster, its host & service health,
 * preview of member hosts (with multi-app badges), and links to related clusters.
 */
class ClusterCard extends BaseHtmlElement
{
    use Translation;

    protected $tag = 'article';

    /** @var array<string, mixed> */
    private $cluster;

    /** @var int */
    private $maxPreviewHosts;

    /** @var bool */
    private $includeServices;

    /**
     * @param array<string, mixed> $cluster
     */
    public function __construct(array $cluster, int $maxPreviewHosts = 6, bool $includeServices = true)
    {
        $this->cluster = $cluster;
        $this->maxPreviewHosts = max(1, $maxPreviewHosts);
        $this->includeServices = $includeServices;
    }

    protected function assemble(): void
    {
        $status = self::safeStatus((string) ($this->cluster['status'] ?? 'pending'));
        $clusterId = (string) ($this->cluster['id'] ?? '');
        $hostCounts = $this->cluster['host_counts'] ?? [];
        $serviceCounts = $this->cluster['service_counts'] ?? [];
        $hosts = $this->cluster['hosts'] ?? [];
        $related = $this->cluster['related_clusters'] ?? [];

        $this->getAttributes()->add('class', ['ac-cluster-card', 'ac-status-' . $status]);

        $detailUrl = Url::fromPath('appclusters/cluster', ['id' => $clusterId]);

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
                'title'            => sprintf($this->translate('Inspect cluster "%s"'), $clusterId),
            ]
        );

        $statusBadge = new HtmlElement(
            'span',
            Attributes::create(['class' => 'ac-badge ac-badge-' . $status]),
            Text::create(strtoupper($status))
        );

        $header = new HtmlElement(
            'header',
            Attributes::create(['class' => 'ac-card-header']),
            $titleLink,
            $statusBadge
        );
        $this->addHtml($header);

        // --- Metrics row ---
        $totalHosts = (int) ($hostCounts['total'] ?? 0);
        $upHosts = (int) ($hostCounts['up'] ?? 0);
        $downHosts = (int) ($hostCounts['down'] ?? 0);
        $unreachableHosts = (int) ($hostCounts['unreachable'] ?? 0);
        $pendingHosts = (int) ($hostCounts['pending'] ?? 0);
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

        // --- Proportional health bar ---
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

        // --- Host preview list ---
        $hostList = new HtmlElement('ul', Attributes::create(['class' => 'ac-host-preview-list']));
        $previewHosts = array_slice($hosts, 0, $this->maxPreviewHosts);

        foreach ($previewHosts as $host) {
            $effStatus = self::safeStatus((string) ($host['effective_status'] ?? 'pending'));
            $hostName = (string) ($host['name'] ?? '');
            $displayName = (string) ($host['display_name'] ?? $hostName);
            $otherAppIds = $host['other_appids'] ?? [];
            $hostStateLabel = (string) ($host['state_label'] ?? 'PENDING');

            $row = new HtmlElement('li', Attributes::create(['class' => 'ac-host-preview-item']));

            $dot = new HtmlElement('span', Attributes::create([
                'class' => 'ac-dot ac-dot-' . $effStatus,
                'title' => $hostStateLabel,
            ]));

            $hostLink = new Link(
                Text::create($displayName),
                Url::fromPath('icingadb/host', ['name' => $hostName]),
                [
                    'class'            => 'ac-host-link',
                    'data-base-target' => '_next',
                    'title'            => $hostName . ($host['address'] !== '' ? ' (' . $host['address'] . ')' : ''),
                ]
            );

            $row->addHtml($dot, $hostLink);

            $tags = new HtmlElement('span', Attributes::create(['class' => 'ac-host-preview-tags']));
            if ($host['host_state'] !== 'up') {
                $tags->addHtml(new HtmlElement(
                    'span',
                    Attributes::create(['class' => 'ac-mini-tag ac-mini-' . $effStatus]),
                    Text::create($hostStateLabel)
                ));
            } elseif ($this->includeServices && ((int) ($host['services']['critical'] ?? 0) > 0 || (int) ($host['services']['warning'] ?? 0) > 0)) {
                $svcIssues = (int) ($host['services']['critical'] ?? 0) + (int) ($host['services']['warning'] ?? 0);
                $tags->addHtml(new HtmlElement(
                    'span',
                    Attributes::create(['class' => 'ac-mini-tag ac-mini-' . $effStatus]),
                    Text::create($svcIssues . ' svc')
                ));
            }

            if (! empty($otherAppIds)) {
                $otherCount = count($otherAppIds);
                $tags->addHtml(new HtmlElement(
                    'span',
                    Attributes::create([
                        'class' => 'ac-mini-tag ac-mini-multi',
                        'title' => sprintf($this->translate('Also in: %s'), implode(', ', $otherAppIds)),
                    ]),
                    Text::create('+' . $otherCount)
                ));
            }

            $row->addHtml($tags);
            $hostList->addHtml($row);
        }

        $this->addHtml($hostList);

        $remaining = count($hosts) - count($previewHosts);
        if ($remaining > 0) {
            $this->addHtml(new Link(
                Text::create(sprintf(
                    $remaining === 1 ? $this->translate('+%d more host') : $this->translate('+%d more hosts'),
                    $remaining
                )),
                $detailUrl,
                [
                    'class'            => 'ac-more-hosts-link',
                    'data-base-target' => '_next',
                ]
            ));
        }

        // --- Related / Overlapping Clusters footer ---
        if (! empty($related)) {
            $footer = new HtmlElement('footer', Attributes::create(['class' => 'ac-card-footer']));
            $footer->addHtml(new HtmlElement(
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
                            $this->translate('Shares %d host(s): %s'),
                            $sharedCount,
                            implode(', ', $rel['shared_hosts'] ?? [])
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

            $footer->addHtml($chips);
            $this->addHtml($footer);
        }
    }

    private static function safeStatus(string $status): string
    {
        return in_array($status, ['ok', 'warning', 'critical', 'pending'], true) ? $status : 'pending';
    }
}
