<?php

namespace Icinga\Module\Appclusters\Controllers;

use Icinga\Application\Logger;
use Icinga\Module\Appclusters\Auth\AccessControl;
use Icinga\Module\Appclusters\Backend\ClusterRepository;
use Icinga\Module\Appclusters\Config\ModuleConfig;
use Icinga\Module\Appclusters\Widget\ClusterMapWidget;
use ipl\Html\Attributes;
use ipl\Html\HtmlElement;
use ipl\Html\Text;
use ipl\Web\Compat\CompatController;
use ipl\Web\Widget\Icon;

/**
 * Interactive Cluster Relationship Map controller built natively on IPL CompatController.
 *
 * Loads only lightweight cluster & link summaries up front; individual member hosts are
 * fetched lazily on demand when the user drills into a cluster node or shared link.
 */
class MapController extends CompatController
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
        $focus = substr(ModuleConfig::stripControlChars((string) $this->params->get('focus', '')), 0, 256);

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
        $tabs->activate('map');

        $this->setTitle($this->translate('App Clusters — Map'));

        try {
            $repo = new ClusterRepository();
            $dataset = $repo->fetchClusterSummaries($config, $this->access, ModuleConfig::SORT_SEVERITY);
        } catch (\Throwable $e) {
            Logger::error('appclusters: failed to load cluster map data: %s', $e->getMessage());
            $this->addContent(new HtmlElement(
                'div',
                Attributes::create(['class' => 'ac-error-banner']),
                new Icon('exclamation-circle'),
                Text::create(' ' . $this->translate(
                    'Could not load cluster data from Icinga DB. Please verify that the icingadb module is configured and running.'
                ))
            ));

            return;
        }

        $this->addContent(new ClusterMapWidget($dataset, $config->getRefreshInterval(), $focus));
    }
}
