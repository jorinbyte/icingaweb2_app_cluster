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
 * Native IPL summary KPI bar showing cluster counts, health breakdown,
 * clustered hosts, and multi-app shared hosts.
 */
class ClusterSummaryBar extends BaseHtmlElement
{
    use Translation;

    protected $tag = 'div';

    protected $defaultAttributes = ['class' => 'ac-summary-bar'];

    /** @var array<string, int> */
    private $summary;

    /** @var string */
    private $activeFilter;

    /** @var string */
    private $activeSearch;

    /** @var string */
    private $activeSort;

    /**
     * @param array<string, int> $summary
     */
    public function __construct(
        array $summary,
        string $activeFilter = 'all',
        string $activeSearch = '',
        string $activeSort = 'severity'
    ) {
        $this->summary = $summary;
        $this->activeFilter = $activeFilter;
        $this->activeSearch = $activeSearch;
        $this->activeSort = $activeSort;
    }

    protected function assemble(): void
    {
        $items = [
            [
                'key'    => 'all',
                'label'  => $this->translate('Clusters'),
                'value'  => (int) ($this->summary['total_clusters'] ?? 0),
                'icon'   => 'cubes',
                'tone'   => 'neutral',
                'filter' => 'all',
            ],
            [
                'key'    => 'critical',
                'label'  => $this->translate('Critical'),
                'value'  => (int) ($this->summary['critical_clusters'] ?? 0),
                'icon'   => 'exclamation-circle',
                'tone'   => 'critical',
                'filter' => 'critical',
            ],
            [
                'key'    => 'warning',
                'label'  => $this->translate('Warning'),
                'value'  => (int) ($this->summary['warning_clusters'] ?? 0),
                'icon'   => 'exclamation-triangle',
                'tone'   => 'warning',
                'filter' => 'warning',
            ],
            [
                'key'    => 'ok',
                'label'  => $this->translate('Healthy'),
                'value'  => (int) ($this->summary['ok_clusters'] ?? 0),
                'icon'   => 'check-circle',
                'tone'   => 'ok',
                'filter' => 'ok',
            ],
            [
                'key'    => 'shared',
                'label'  => $this->translate('Multi-App Hosts'),
                'value'  => (int) ($this->summary['multi_app_hosts'] ?? 0),
                'icon'   => 'project-diagram',
                'tone'   => 'accent',
                'filter' => 'shared',
            ],
        ];

        foreach ($items as $item) {
            $params = [];
            if ($item['filter'] !== 'all') {
                $params['filter'] = $item['filter'];
            }
            if ($this->activeSearch !== '') {
                $params['q'] = $this->activeSearch;
            }
            if ($this->activeSort !== '') {
                $params['sort'] = $this->activeSort;
            }

            $isActive = $this->activeFilter === $item['filter'];
            $classes = ['ac-kpi', 'ac-kpi-' . $item['tone']];
            if ($isActive) {
                $classes[] = 'ac-kpi-active';
            }

            $content = [
                new HtmlElement(
                    'span',
                    Attributes::create(['class' => 'ac-kpi-icon']),
                    new Icon($item['icon'])
                ),
                new HtmlElement(
                    'span',
                    Attributes::create(['class' => 'ac-kpi-meta']),
                    new HtmlElement(
                        'span',
                        Attributes::create(['class' => 'ac-kpi-value']),
                        Text::create((string) $item['value'])
                    ),
                    new HtmlElement(
                        'span',
                        Attributes::create(['class' => 'ac-kpi-label']),
                        Text::create($item['label'])
                    )
                ),
            ];

            $this->addHtml(new Link(
                $content,
                Url::fromPath('appclusters', $params),
                ['class' => implode(' ', $classes)]
            ));
        }

        // Informational chip for total clustered hosts & unclustered hosts
        $clusteredHosts = (int) ($this->summary['clustered_hosts'] ?? 0);
        $unclusteredHosts = (int) ($this->summary['unclustered_hosts'] ?? 0);
        $sharedLinks = (int) ($this->summary['shared_links'] ?? 0);

        $infoChip = new HtmlElement(
            'div',
            Attributes::create(['class' => 'ac-kpi ac-kpi-info']),
            new HtmlElement(
                'span',
                Attributes::create(['class' => 'ac-kpi-icon']),
                new Icon('server')
            ),
            new HtmlElement(
                'span',
                Attributes::create(['class' => 'ac-kpi-meta']),
                new HtmlElement(
                    'span',
                    Attributes::create(['class' => 'ac-kpi-value']),
                    Text::create((string) $clusteredHosts)
                ),
                new HtmlElement(
                    'span',
                    Attributes::create(['class' => 'ac-kpi-label']),
                    Text::create(
                        $unclusteredHosts > 0
                            ? sprintf($this->translate('Hosts (%d links, %d unclustered)'), $sharedLinks, $unclusteredHosts)
                            : sprintf($this->translate('Clustered Hosts (%d links)'), $sharedLinks)
                    )
                )
            )
        );

        $this->addHtml($infoChip);
    }
}
