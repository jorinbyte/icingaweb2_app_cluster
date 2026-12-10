<?php

namespace Icinga\Module\Appclusters\Controllers;

use Icinga\Application\Logger;
use Icinga\Module\Appclusters\Auth\AccessControl;
use Icinga\Module\Appclusters\Backend\ClusterRepository;
use Icinga\Module\Appclusters\Config\ModuleConfig;
use Icinga\Module\Appclusters\Widget\ClusterCard;
use Icinga\Module\Appclusters\Widget\ClusterSummaryBar;
use Icinga\Web\Url as WebUrl;
use ipl\Html\Attributes;
use ipl\Html\HtmlElement;
use ipl\Html\Text;
use ipl\Web\Compat\CompatController;
use ipl\Web\Url;
use ipl\Web\Widget\EmptyState;
use ipl\Web\Widget\Icon;
use ipl\Web\Widget\Link;

/**
 * Native icinga-php-library (IPL) Cluster Overview controller.
 *
 * Uses memory-efficient cluster summaries (no per-host arrays loaded) and paginates
 * cluster cards, offering one-click drilldown into each cluster's member hosts.
 */
class IndexController extends CompatController
{
    /** @var AccessControl */
    private $access;

    public function init()
    {
        $this->assertPermission(AccessControl::PERM_VIEW);
        $this->access = AccessControl::current();
    }

    public function indexAction()
    {
        $config = ModuleConfig::load();

        $this->setupTabs('overview');
        $this->setTitle($this->translate('App Clusters'));

        $refresh = $config->getRefreshInterval();
        if ($refresh > 0) {
            $this->setAutorefreshInterval($refresh);
        }

        $filter = strtolower(ModuleConfig::stripControlChars((string) $this->params->get('filter', 'all')));
        if (! in_array($filter, ['all', 'problems', 'critical', 'warning', 'ok', 'shared'], true)) {
            $filter = 'all';
        }

        $search = substr(ModuleConfig::stripControlChars((string) $this->params->get('q', '')), 0, 120);
        $sort = ModuleConfig::normalizeSort($this->params->get('sort'), $config->getDefaultSort());
        $page = max(1, (int) $this->params->get('page', 1));

        try {
            $repo = new ClusterRepository();
            $dataset = $repo->fetchClusterSummaries($config, $this->access, $sort, $search);
        } catch (\Throwable $e) {
            Logger::error('appclusters: failed to load clusters: %s', $e->getMessage());
            $this->addContent(new HtmlElement(
                'div',
                Attributes::create(['class' => 'ac-error-banner']),
                new Icon('exclamation-circle'),
                Text::create(' ' . $this->translate(
                    'Could not load host data from Icinga DB. Please verify that the icingadb module is configured and running.'
                ))
            ));

            return;
        }

        $summary = $dataset['summary'] ?? [];
        $allClusters = $dataset['clusters'] ?? [];
        $filteredClusters = $this->applyFilters($allClusters, $filter, $search);

        // Controls header (KPI summary + search/filter/sort toolbar)
        $this->addControl(new ClusterSummaryBar($summary, $filter, $search, $sort));
        $this->addControl($this->buildFilterBar($filter, $search, $sort, $config));

        if (empty($allClusters)) {
            $this->addContent(new EmptyState(sprintf(
                $this->translate('No hosts with host.vars.%s found. Assign vars.%s = [ "my-app" ] to Icinga 2 hosts to cluster them automatically.'),
                $config->getAppIdVar(),
                $config->getAppIdVar()
            )));

            return;
        }

        if (empty($filteredClusters)) {
            $this->addContent(new EmptyState(
                $this->translate('No clusters match your active filter or search query.')
            ));

            return;
        }

        $perPage = $config->getClustersPerPage();
        $totalFiltered = count($filteredClusters);
        $totalPages = max(1, (int) ceil($totalFiltered / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $perPage;
        $pageClusters = array_slice($filteredClusters, $offset, $perPage);

        $grid = new HtmlElement('div', Attributes::create(['class' => 'ac-cluster-grid']));
        foreach ($pageClusters as $cluster) {
            $grid->addHtml(new ClusterCard($cluster, $config->includeServices()));
        }

        $this->addContent($grid);

        if ($totalPages > 1) {
            $this->addContent($this->buildPaginationBar($page, $totalPages, $totalFiltered, $offset + 1, $offset + count($pageClusters), $filter, $search, $sort));
        }
    }

    /**
     * @param array<int, array<string, mixed>> $clusters
     * @return array<int, array<string, mixed>>
     */
    private function applyFilters(array $clusters, string $filter, string $search): array
    {
        $needle = strtolower($search);
        $result = [];

        foreach ($clusters as $cluster) {
            $status = (string) ($cluster['status'] ?? 'pending');
            $multiCount = (int) ($cluster['host_counts']['multi_app'] ?? 0);

            if ($filter === 'problems' && $status !== 'critical' && $status !== 'warning') {
                continue;
            }
            if ($filter === 'critical' && $status !== 'critical') {
                continue;
            }
            if ($filter === 'warning' && $status !== 'warning') {
                continue;
            }
            if ($filter === 'ok' && $status !== 'ok') {
                continue;
            }
            if ($filter === 'shared' && $multiCount === 0) {
                continue;
            }

            if ($needle !== '') {
                $matched = stripos((string) ($cluster['id'] ?? ''), $needle) !== false
                    || ! empty($cluster['matched_host']);
                if (! $matched) {
                    continue;
                }
            }

            $result[] = $cluster;
        }

        return $result;
    }

    private function buildPaginationBar(
        int $page,
        int $totalPages,
        int $totalItems,
        int $fromItem,
        int $toItem,
        string $filter,
        string $search,
        string $sort
    ): HtmlElement {
        $baseParams = ['sort' => $sort];
        if ($filter !== 'all') {
            $baseParams['filter'] = $filter;
        }
        if ($search !== '') {
            $baseParams['q'] = $search;
        }

        $bar = new HtmlElement('nav', Attributes::create([
            'class'      => 'ac-pagination',
            'aria-label' => $this->translate('Cluster pages'),
        ]));

        $bar->addHtml(new HtmlElement(
            'span',
            Attributes::create(['class' => 'ac-pagination-info']),
            Text::create(sprintf(
                $this->translate('Showing %d–%d of %d clusters (Page %d of %d)'),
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
                Url::fromPath('appclusters', $prevParams),
                ['class' => 'ac-action-btn']
            ));
        }
        if ($page < $totalPages) {
            $nextParams = $baseParams;
            $nextParams['page'] = (string) ($page + 1);
            $controls->addHtml(new Link(
                [Text::create($this->translate('Next') . ' '), new Icon('chevron-right')],
                Url::fromPath('appclusters', $nextParams),
                ['class' => 'ac-action-btn']
            ));
        }

        $bar->addHtml($controls);

        return $bar;
    }

    private function buildFilterBar(string $filter, string $search, string $sort, ModuleConfig $config): HtmlElement
    {
        $bar = new HtmlElement('div', Attributes::create(['class' => 'ac-toolbar']));

        // GET search form (works natively with Icinga Web 2 XHR navigation)
        $form = new HtmlElement('form', Attributes::create([
            'method' => 'get',
            'action' => WebUrl::fromPath('appclusters')->getAbsoluteUrl(),
            'class'  => 'ac-search-form',
        ]));

        if ($filter !== 'all') {
            $form->addHtml(new HtmlElement('input', Attributes::create([
                'type'  => 'hidden',
                'name'  => 'filter',
                'value' => $filter,
            ])));
        }

        $form->addHtml(new HtmlElement('input', Attributes::create([
            'type'        => 'search',
            'name'        => 'q',
            'value'       => $search,
            'placeholder' => $this->translate('Search App ID or hostname...'),
            'class'       => 'ac-search-input',
            'aria-label'  => $this->translate('Search App ID or hostname'),
        ])));

        // Sort select
        $sortOptions = [
            ModuleConfig::SORT_SEVERITY => $this->translate('Sort: Severity'),
            ModuleConfig::SORT_NAME     => $this->translate('Sort: Name (A-Z)'),
            ModuleConfig::SORT_HOSTS    => $this->translate('Sort: Most Hosts'),
            ModuleConfig::SORT_SHARED   => $this->translate('Sort: Most Multi-App'),
        ];
        $select = new HtmlElement('select', Attributes::create([
            'name'       => 'sort',
            'class'      => 'ac-sort-select autosubmit',
            'aria-label' => $this->translate('Sort clusters'),
        ]));
        foreach ($sortOptions as $val => $label) {
            $optAttrs = ['value' => $val];
            if ($val === $sort) {
                $optAttrs['selected'] = true;
            }
            $select->addHtml(new HtmlElement('option', Attributes::create($optAttrs), Text::create($label)));
        }
        $form->addHtml($select);

        $form->addHtml(new HtmlElement(
            'button',
            Attributes::create(['type' => 'submit', 'class' => 'ac-submit-btn']),
            new Icon('search'),
            Text::create(' ' . $this->translate('Apply'))
        ));

        if ($search !== '' || $filter !== 'all') {
            $form->addHtml(new Link(
                Text::create($this->translate('Reset')),
                Url::fromPath('appclusters', ['sort' => $sort]),
                ['class' => 'ac-reset-link']
            ));
        }

        $bar->addHtml($form);

        // Quick filter pills & settings link
        $right = new HtmlElement('div', Attributes::create(['class' => 'ac-toolbar-right']));
        $quickFilters = [
            'all'      => $this->translate('All'),
            'problems' => $this->translate('Problems'),
            'shared'   => $this->translate('Multi-App'),
        ];

        foreach ($quickFilters as $fKey => $fLabel) {
            $params = ['sort' => $sort];
            if ($fKey !== 'all') {
                $params['filter'] = $fKey;
            }
            if ($search !== '') {
                $params['q'] = $search;
            }
            $right->addHtml(new Link(
                Text::create($fLabel),
                Url::fromPath('appclusters', $params),
                ['class' => 'ac-filter-pill' . ($filter === $fKey ? ' ac-filter-pill-active' : '')]
            ));
        }

        $right->addHtml(new HtmlElement(
            'span',
            Attributes::create(['class' => 'ac-var-chip', 'title' => $this->translate('Configured Icinga 2 host custom variable')]),
            Text::create('host.vars.' . $config->getAppIdVar())
        ));

        if ($this->access->canConfigure()) {
            $right->addHtml(new Link(
                new Icon('sliders-h'),
                Url::fromPath('appclusters/config'),
                [
                    'class' => 'ac-icon-btn',
                    'title' => $this->translate('Configure App Clusters'),
                ]
            ));
        }

        $bar->addHtml($right);

        return $bar;
    }

    private function setupTabs(string $active): void
    {
        $tabs = $this->getTabs();
        $tabs->add('overview', [
            'label' => $this->translate('Cluster Overview'),
            'title' => $this->translate('All hosts automatically clustered by host.vars.appid'),
            'url'   => 'appclusters',
        ]);
        $tabs->add('map', [
            'label' => $this->translate('Cluster Map'),
            'title' => $this->translate('Interactive map of App Clusters and shared multi-app hosts'),
            'url'   => 'appclusters/map',
        ]);
        $tabs->activate($active);
    }
}
