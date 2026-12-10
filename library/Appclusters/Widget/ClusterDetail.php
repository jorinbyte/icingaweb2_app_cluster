<?php

namespace Icinga\Module\Appclusters\Widget;

use Icinga\Web\Url as WebUrl;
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
 * Native IPL drilldown detail widget for a single App ID cluster (opened in Icinga Web 2's
 * secondary detail column), featuring searchable & paginated member hosts and Icinga DB links.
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

    /** @var string */
    private $search;

    /** @var array<string, mixed> */
    private $pagination;

    /** @var string */
    private $appIdVar;

    /**
     * @param array<string, mixed> $cluster
     * @param array<string, mixed> $pagination
     */
    public function __construct(
        array $cluster,
        bool $includeServices = true,
        bool $problemsOnly = false,
        string $search = '',
        array $pagination = [],
        string $appIdVar = 'appid'
    ) {
        $this->cluster = $cluster;
        $this->includeServices = $includeServices;
        $this->problemsOnly = $problemsOnly;
        $this->search = $search;
        $this->pagination = $pagination;
        $this->appIdVar = $appIdVar;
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

        $page = max(1, (int) ($this->pagination['page'] ?? 1));
        $limit = max(1, (int) ($this->pagination['limit'] ?? max(1, count($hosts))));
        $totalItems = (int) ($this->pagination['total_items'] ?? count($hosts));
        $totalPages = max(1, (int) ($this->pagination['total_pages'] ?? 1));

        // --- Hero Header ---
        $hero = new HtmlElement('section', Attributes::create(['class' => 'ac-detail-hero ac-status-' . $status]));

        $heroActions = new HtmlElement(
            'div',
            Attributes::create(['class' => 'ac-detail-hero-actions']),
            new Link(
                [new Icon('server'), Text::create(' ' . $this->translate('Open in Icinga DB'))],
                Url::fromPath('icingadb/hosts', ['host.vars.' . $this->appIdVar => $clusterId]),
                [
                    'class'            => 'ac-action-btn',
                    'data-base-target' => '_next',
                    'title'            => $this->translate('Open filtered host list directly in Icinga DB'),
                ]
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
            $heroActions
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

                $previewText = implode(', ', $sharedHosts);
                if ($sharedCount > count($sharedHosts) && $previewText !== '') {
                    $previewText .= sprintf($this->translate(' +%d more'), $sharedCount - count($sharedHosts));
                }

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
                            Text::create($previewText)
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

        // --- Member Hosts (Searchable & Paginated) ---
        $hostsSection = new HtmlElement('section', Attributes::create(['class' => 'ac-detail-section']));

        $toggleParams = ['id' => $clusterId];
        if (! $this->problemsOnly) {
            $toggleParams['problems'] = '1';
        }
        if ($this->search !== '') {
            $toggleParams['q'] = $this->search;
        }

        $rangeNote = $totalItems > 0 && $totalPages > 1
            ? sprintf(' (%d–%d of %d)', (($page - 1) * $limit) + 1, (($page - 1) * $limit) + count($hosts), $totalItems)
            : sprintf(' (%d)', $totalItems);

        $hostsHeader = new HtmlElement(
            'div',
            Attributes::create(['class' => 'ac-section-header']),
            new HtmlElement(
                'h3',
                Attributes::create(['class' => 'ac-section-title']),
                new Icon('server'),
                Text::create(' ' . $this->translate('Cluster Hosts') . $rangeNote)
            ),
            new Link(
                Text::create($this->problemsOnly ? $this->translate('Show All Hosts') : $this->translate('Problems Only')),
                Url::fromPath('appclusters/cluster', $toggleParams),
                [
                    'class'            => 'ac-filter-pill' . ($this->problemsOnly ? ' ac-filter-pill-active' : ''),
                    'data-base-target' => '_self',
                ]
            )
        );
        $hostsSection->addHtml($hostsHeader);

        // Inline host filter form within this cluster
        $searchForm = new HtmlElement('form', Attributes::create([
            'method'           => 'get',
            'action'           => WebUrl::fromPath('appclusters/cluster')->getAbsoluteUrl(),
            'class'            => 'ac-detail-search-form',
            'data-base-target' => '_self',
        ]));
        $searchForm->addHtml(new HtmlElement('input', Attributes::create([
            'type'  => 'hidden',
            'name'  => 'id',
            'value' => $clusterId,
        ])));
        if ($this->problemsOnly) {
            $searchForm->addHtml(new HtmlElement('input', Attributes::create([
                'type'  => 'hidden',
                'name'  => 'problems',
                'value' => '1',
            ])));
        }
        $searchForm->addHtml(new HtmlElement('input', Attributes::create([
            'type'        => 'search',
            'name'        => 'q',
            'value'       => $this->search,
            'placeholder' => $this->translate('Filter hosts in this cluster...'),
            'class'       => 'ac-search-input ac-detail-search-input',
            'aria-label'  => $this->translate('Filter hosts in this cluster'),
        ])));
        $searchForm->addHtml(new HtmlElement(
            'button',
            Attributes::create(['type' => 'submit', 'class' => 'ac-submit-btn']),
            new Icon('search'),
            Text::create(' ' . $this->translate('Filter'))
        ));
        if ($this->search !== '') {
            $clearParams = ['id' => $clusterId];
            if ($this->problemsOnly) {
                $clearParams['problems'] = '1';
            }
            $searchForm->addHtml(new Link(
                Text::create($this->translate('Clear')),
                Url::fromPath('appclusters/cluster', $clearParams),
                [
                    'class'            => 'ac-reset-link',
                    'data-base-target' => '_self',
                ]
            ));
        }
        $hostsSection->addHtml($searchForm);

        if (empty($hosts)) {
            $hostsSection->addHtml(new EmptyState(
                $this->search !== ''
                    ? $this->translate('No hosts in this cluster match your filter.')
                    : ($this->problemsOnly
                        ? $this->translate('All hosts and services in this cluster are healthy.')
                        : $this->translate('No hosts found in this cluster.'))
            ));
        } else {
            $list = new HtmlElement('div', Attributes::create(['class' => 'ac-host-rows']));
            foreach ($hosts as $host) {
                $list->addHtml(new HostRow($host, $this->includeServices));
            }
            $hostsSection->addHtml($list);

            if ($totalPages > 1) {
                $hostsSection->addHtml($this->buildPaginationBar($clusterId, $page, $totalPages, $totalItems, $limit, count($hosts)));
            }
        }

        $this->addHtml($hostsSection);
    }

    private function buildPaginationBar(
        string $clusterId,
        int $page,
        int $totalPages,
        int $totalItems,
        int $limit,
        int $pageCount
    ): HtmlElement {
        $baseParams = ['id' => $clusterId];
        if ($this->problemsOnly) {
            $baseParams['problems'] = '1';
        }
        if ($this->search !== '') {
            $baseParams['q'] = $this->search;
        }

        $fromItem = (($page - 1) * $limit) + 1;
        $toItem = (($page - 1) * $limit) + $pageCount;

        $bar = new HtmlElement('nav', Attributes::create([
            'class'      => 'ac-pagination',
            'aria-label' => $this->translate('Cluster host pages'),
        ]));

        $bar->addHtml(new HtmlElement(
            'span',
            Attributes::create(['class' => 'ac-pagination-info']),
            Text::create(sprintf(
                $this->translate('Showing %d–%d of %d hosts (Page %d of %d)'),
                $fromItem,
                $toItem,
                $totalItems,
                $page,
                $totalPages
            ))
        ));

        $controls = new HtmlElement('div', Attributes::create(['class' => 'ac-pagination-controls']));
        if ($page > 1) {
            $prevParams = $baseParams;
            if ($page - 1 > 1) {
                $prevParams['page'] = (string) ($page - 1);
            }
            $controls->addHtml(new Link(
                [new Icon('chevron-left'), Text::create(' ' . $this->translate('Previous'))],
                Url::fromPath('appclusters/cluster', $prevParams),
                [
                    'class'            => 'ac-action-btn',
                    'data-base-target' => '_self',
                ]
            ));
        }
        if ($page < $totalPages) {
            $nextParams = $baseParams;
            $nextParams['page'] = (string) ($page + 1);
            $controls->addHtml(new Link(
                [Text::create($this->translate('Next') . ' '), new Icon('chevron-right')],
                Url::fromPath('appclusters/cluster', $nextParams),
                [
                    'class'            => 'ac-action-btn',
                    'data-base-target' => '_self',
                ]
            ));
        }
        $bar->addHtml($controls);

        return $bar;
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
