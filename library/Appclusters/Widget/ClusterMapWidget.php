<?php

namespace Icinga\Module\Appclusters\Widget;

use Icinga\Web\Url as WebUrl;
use ipl\Html\Attributes;
use ipl\Html\BaseHtmlElement;
use ipl\Html\HtmlElement;
use ipl\Html\Text;
use ipl\I18n\Translation;
use ipl\Web\Widget\Icon;

/**
 * Native IPL container widget that bootstraps the interactive Cluster Relationship Map
 * with lightweight cluster summaries and lazy on-demand host drilldown endpoints.
 */
class ClusterMapWidget extends BaseHtmlElement
{
    use Translation;

    protected $tag = 'div';

    /** @var array<string, mixed> */
    private $dataset;

    /** @var int */
    private $refreshInterval;

    /** @var string */
    private $focusCluster;

    /**
     * @param array<string, mixed> $dataset
     */
    public function __construct(array $dataset, int $refreshInterval = 30, string $focusCluster = '')
    {
        $this->dataset = $dataset;
        $this->refreshInterval = $refreshInterval;
        $this->focusCluster = $focusCluster;
    }

    protected function assemble(): void
    {
        $jsonFlags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        $encoded = json_encode($this->dataset, $jsonFlags);
        if ($encoded === false) {
            $encoded = '{"clusters":[],"links":[],"summary":{}}';
        }

        $this->getAttributes()->add([
            'class'                     => 'ac-map-root',
            'data-ac-map-root'          => '1',
            'data-ac-refresh'           => (string) $this->refreshInterval,
            'data-ac-focus'             => $this->focusCluster,
            'data-ac-data-url'          => WebUrl::fromPath('appclusters/data')->getAbsoluteUrl(),
            'data-ac-cluster-data-url'  => WebUrl::fromPath('appclusters/data/cluster')->getAbsoluteUrl(),
            'data-ac-link-data-url'     => WebUrl::fromPath('appclusters/data/link')->getAbsoluteUrl(),
            'data-ac-cluster-url'       => WebUrl::fromPath('appclusters/cluster')->getAbsoluteUrl(),
            'data-ac-host-url'          => WebUrl::fromPath('icingadb/host')->getAbsoluteUrl(),
            'data-ac-services-url'      => WebUrl::fromPath('icingadb/services')->getAbsoluteUrl(),
            'data-ac-initial'           => $encoded,
        ]);

        // --- Map Toolbar ---
        $toolbar = new HtmlElement('div', Attributes::create(['class' => 'ac-map-toolbar']));

        $leftTools = new HtmlElement('div', Attributes::create(['class' => 'ac-map-tools-group']));
        $leftTools->addHtml(
            new HtmlElement('input', Attributes::create([
                'type'           => 'search',
                'class'          => 'ac-map-search',
                'placeholder'    => $this->translate('Find cluster...'),
                'data-ac-search' => '1',
                'aria-label'     => $this->translate('Find cluster'),
            ])),
            new HtmlElement(
                'button',
                Attributes::create([
                    'type'           => 'button',
                    'class'          => 'ac-map-btn',
                    'data-ac-toggle' => 'problems',
                    'aria-pressed'   => 'false',
                ]),
                new Icon('exclamation-triangle'),
                Text::create(' ' . $this->translate('Problems Only'))
            ),
            new HtmlElement(
                'button',
                Attributes::create([
                    'type'           => 'button',
                    'class'          => 'ac-map-btn',
                    'data-ac-toggle' => 'shared',
                    'aria-pressed'   => 'false',
                ]),
                new Icon('project-diagram'),
                Text::create(' ' . $this->translate('Linked Only'))
            )
        );

        $rightTools = new HtmlElement('div', Attributes::create(['class' => 'ac-map-tools-group']));
        $rightTools->addHtml(
            new HtmlElement('span', Attributes::create(['class' => 'ac-map-status-note', 'data-ac-meta' => '1'])),
            new HtmlElement(
                'button',
                Attributes::create([
                    'type'           => 'button',
                    'class'          => 'ac-map-btn',
                    'data-ac-action' => 'zoom-in',
                    'title'          => $this->translate('Zoom in'),
                ]),
                new Icon('plus')
            ),
            new HtmlElement(
                'button',
                Attributes::create([
                    'type'           => 'button',
                    'class'          => 'ac-map-btn',
                    'data-ac-action' => 'zoom-out',
                    'title'          => $this->translate('Zoom out'),
                ]),
                new Icon('minus')
            ),
            new HtmlElement(
                'button',
                Attributes::create([
                    'type'           => 'button',
                    'class'          => 'ac-map-btn',
                    'data-ac-action' => 'fit',
                    'title'          => $this->translate('Fit all clusters to view'),
                ]),
                new Icon('expand'),
                Text::create(' ' . $this->translate('Fit'))
            ),
            new HtmlElement(
                'button',
                Attributes::create([
                    'type'           => 'button',
                    'class'          => 'ac-map-btn',
                    'data-ac-action' => 'refresh',
                    'title'          => $this->translate('Refresh now'),
                ]),
                new Icon('sync-alt')
            )
        );

        $toolbar->addHtml($leftTools, $rightTools);
        $this->addHtml($toolbar);

        // --- Workspace: SVG Stage + Slide-out Inspector ---
        $stageWrap = new HtmlElement('div', Attributes::create(['class' => 'ac-map-stage-wrap']));

        $canvas = new HtmlElement('div', Attributes::create(['class' => 'ac-map-canvas', 'data-ac-canvas' => '1']));
        $svg = new HtmlElement('svg', Attributes::create([
            'class'       => 'ac-map-svg',
            'data-ac-svg' => '1',
            'role'        => 'img',
            'aria-label'  => $this->translate('App Clusters Relationship Map'),
        ]));
        $canvas->addHtml($svg);

        // Legend overlay
        $legend = new HtmlElement(
            'div',
            Attributes::create(['class' => 'ac-map-legend']),
            $this->legendItem('ok', $this->translate('OK')),
            $this->legendItem('warning', $this->translate('Warning')),
            $this->legendItem('critical', $this->translate('Critical')),
            new HtmlElement(
                'span',
                Attributes::create(['class' => 'ac-legend-item']),
                new HtmlElement('span', Attributes::create(['class' => 'ac-legend-line'])),
                Text::create($this->translate('Shared Multi-App Host(s)'))
            )
        );
        $canvas->addHtml($legend);

        // Slide-out Inspector drawer (lazily loads member hosts on click)
        $inspector = new HtmlElement('aside', Attributes::create([
            'class'             => 'ac-map-inspector ac-inspector-hidden',
            'data-ac-inspector' => '1',
        ]));

        $stageWrap->addHtml($canvas, $inspector);
        $this->addHtml($stageWrap);
    }

    private function legendItem(string $tone, string $label): HtmlElement
    {
        return new HtmlElement(
            'span',
            Attributes::create(['class' => 'ac-legend-item']),
            new HtmlElement('span', Attributes::create(['class' => 'ac-dot ac-dot-' . $tone])),
            Text::create($label)
        );
    }
}
