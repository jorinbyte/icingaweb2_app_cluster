<?php

namespace Icinga\Module\Appclusters\Widget;

use ipl\Html\Attributes;
use ipl\Html\BaseHtmlElement;
use ipl\Html\HtmlElement;
use ipl\Html\Text;
use ipl\I18n\Translation;
use ipl\Web\Url;
use ipl\Web\Widget\EmptyState;
use ipl\Web\Widget\Icon;
use ipl\Web\Widget\Link;

/**
 * Native IPL detail widget for a single App ID cluster (opened in Icinga Web 2's detail column).
 */
class ClusterDetail extends BaseHtmlElement
{
    use Translation;

    protected $tag = 'div';

    protected $defaultAttributes = ['class' => 'ac-detail'];

    /** @var array<string, mixed> */
    private $cluster;

    /** @var bool */
    private $includeServices;

    /** @var bool */
    private $problemsOnly;

    /**
     * @param array<string, mixed> $cluster
     */
    public function __construct(array $cluster, bool $includeServices = true, bool $problemsOnly = false)
    {
        $this->cluster = $cluster;
        $this->includeServices = $includeServices;
        $this->problemsOnly = $problemsOnly;
    }

    protected function assemble(): void
    {
        $clusterId = (string) ($this->cluster['id'] ?? '');
        $status = in_array($this->cluster['status'] ?? '', ['ok', 'warning', 'critical', 'pending'], true)
            ? (string) $this->cluster['status']
            : 'pending';
        $hostCounts = $this->cluster['host_counts'] ?? [];
        $serviceCounts = $this->cluster['service_counts'] ?? [];
        $related = $this->cluster['related_clusters'] ?? [];
        $hosts = $this->cluster['hosts'] ?? [];

        // --- Hero Header ---
        $hero = new HtmlElement('section', Attributes::create(['class' => 'ac-detail-hero ac-status-' . $status]));

        $heroTop = new HtmlElement(
            'div',
            Attributes::create(['class' => 'ac-detail-hero-top']),
            new HtmlElement(
                'div',
                Attributes::create(['class' => 'ac-detail-title-wrap']),
                new Icon('cubes', ['class' => 'ac-detail-icon']),
                new HtmlElement('h2', Attributes::create(['class' => 'ac-detail-title']), Text::create($clusterId)),
                new HtmlElement('span', Attributes::create(['class' => 'ac-badge ac-badge-' . $status]), Text::create(strtoupper($status)))
            ),
            new Link(
                [new Icon('sitemap'), Text::create(' ' . $this->translate('Show on Map'))],
                Url::fromPath('appclusters/map', ['focus' => $clusterId]),
                [
                    'class'            => 'ac-action-btn',
                    'data-base-target' => '_main',
                ]
            )
        );
        $hero->addHtml($heroTop);

        $stats = new HtmlElement('div', Attributes::create(['class' => 'ac-detail-stats']));
        $stats->addHtml(
            $this->buildStatBox((string) (int) ($hostCounts['total'] ?? 0), $this->translate('Total Hosts'), 'neutral'),
            $this->buildStatBox((string) (int) ($hostCounts['up'] ?? 0), $this->translate('UP'), 'ok'),
            $this->buildStatBox((string) (int) ($hostCounts['down'] ?? 0), $this->translate('DOWN'), 'critical'),
            $this->buildStatBox((string) (int) ($hostCounts['multi_app'] ?? 0), $this->translate('Multi-App'), 'accent')
        );

        if ($this->includeServices) {
            $stats->addHtml(
                $this->buildStatBox((string) (int) ($serviceCounts['critical'] ?? 0), $this->translate('Svc CRIT'), 'critical'),
                $this->buildStatBox((string) (int) ($serviceCounts['warning'] ?? 0), $this->translate('Svc WARN'), 'warning'),
                $this->buildStatBox((string) (int) ($serviceCounts['ok'] ?? 0), $this->translate('Svc OK'), 'ok')
            );
        }

        $hero->addHtml($stats);
        $this->addHtml($hero);

        // --- Related / Connected Clusters ---
        if (! empty($related)) {
            $relSection = new HtmlElement('section', Attributes::create(['class' => 'ac-detail-section']));
            $relSection->addHtml(new HtmlElement(
                'h3',
                Attributes::create(['class' => 'ac-section-title']),
                new Icon('project-diagram'),
                Text::create(' ' . sprintf($this->translate('Connected Clusters (%d)'), count($related)))
            ));

            $relGrid = new HtmlElement('div', Attributes::create(['class' => 'ac-related-grid']));
            foreach ($related as $rel) {
                $relId = (string) $rel['id'];
                $sharedCount = (int) $rel['shared_count'];
                $sharedHosts = $rel['shared_hosts'] ?? [];
                $relStatus = in_array($rel['status'] ?? '', ['ok', 'warning', 'critical', 'pending'], true)
                    ? (string) $rel['status']
                    : 'ok';

                $relCard = new Link(
                    [
                        new HtmlElement(
                            'div',
                            Attributes::create(['class' => 'ac-related-card-head']),
                            new HtmlElement('span', Attributes::create(['class' => 'ac-dot ac-dot-' . $relStatus])),
                            new HtmlElement('strong', null, Text::create($relId)),
                            new HtmlElement(
                                'span',
                                Attributes::create(['class' => 'ac-chip-count']),
                                Text::create(sprintf($sharedCount === 1 ? '%d shared host' : '%d shared hosts', $sharedCount))
                            )
                        ),
                        new HtmlElement(
                            'div',
                            Attributes::create(['class' => 'ac-related-card-hosts']),
                            Text::create(implode(', ', $sharedHosts))
                        ),
                    ],
                    Url::fromPath('appclusters/cluster', ['id' => $relId]),
                    [
                        'class'            => 'ac-related-card',
                        'data-base-target' => '_self',
                    ]
                );
                $relGrid->addHtml($relCard);
            }
            $relSection->addHtml($relGrid);
            $this->addHtml($relSection);
        }

        // --- Member Hosts ---
        $hostsSection = new HtmlElement('section', Attributes::create(['class' => 'ac-detail-section']));

        $filteredHosts = $this->problemsOnly
            ? array_values(array_filter($hosts, static function (array $h): bool {
                return ($h['effective_status'] ?? 'ok') !== 'ok';
            }))
            : $hosts;

        $hostsHeader = new HtmlElement(
            'div',
            Attributes::create(['class' => 'ac-section-header']),
            new HtmlElement(
                'h3',
                Attributes::create(['class' => 'ac-section-title']),
                new Icon('server'),
                Text::create(' ' . sprintf($this->translate('Cluster Hosts (%d)'), count($filteredHosts)))
            ),
            new Link(
                Text::create($this->problemsOnly ? $this->translate('Show All Hosts') : $this->translate('Problems Only')),
                Url::fromPath('appclusters/cluster', $this->problemsOnly
                    ? ['id' => $clusterId]
                    : ['id' => $clusterId, 'problems' => '1']),
                [
                    'class'            => 'ac-filter-pill' . ($this->problemsOnly ? ' ac-filter-pill-active' : ''),
                    'data-base-target' => '_self',
                ]
            )
        );
        $hostsSection->addHtml($hostsHeader);

        if (empty($filteredHosts)) {
            $hostsSection->addHtml(new EmptyState(
                $this->problemsOnly
                    ? $this->translate('All hosts and services in this cluster are healthy.')
                    : $this->translate('No hosts found in this cluster.')
            ));
        } else {
            $list = new HtmlElement('div', Attributes::create(['class' => 'ac-host-rows']));
            foreach ($filteredHosts as $host) {
                $list->addHtml(new HostRow($host, $this->includeServices));
            }
            $hostsSection->addHtml($list);
        }

        $this->addHtml($hostsSection);
    }

    private function buildStatBox(string $value, string $label, string $tone): HtmlElement
    {
        return new HtmlElement(
            'div',
            Attributes::create(['class' => 'ac-stat-box ac-stat-' . $tone]),
            new HtmlElement('span', Attributes::create(['class' => 'ac-stat-value']), Text::create($value)),
            new HtmlElement('span', Attributes::create(['class' => 'ac-stat-label']), Text::create($label))
        );
    }
}
