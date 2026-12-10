<?php

namespace Icinga\Module\Appclusters\Controllers;

use Icinga\Application\Logger;
use Icinga\Module\Appclusters\Auth\AccessControl;
use Icinga\Module\Appclusters\Backend\ClusterRepository;
use Icinga\Module\Appclusters\Config\ModuleConfig;
use Icinga\Module\Appclusters\Widget\ClusterDetail;
use Icinga\Web\Url;
use ipl\Web\Compat\CompatController;

/**
 * Native IPL secondary-column drilldown view for a single App ID cluster.
 *
 * Scopes all database queries to the target cluster and paginates member hosts
 * so even clusters with thousands of hosts remain fast and low-memory.
 */
class ClusterController extends CompatController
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
        $clusterId = substr(ModuleConfig::stripControlChars((string) $this->params->getRequired('id')), 0, 256);
        $problemsOnly = (bool) $this->params->get('problems', false);
        $search = substr(ModuleConfig::stripControlChars((string) $this->params->get('q', '')), 0, 120);
        $page = max(1, (int) $this->params->get('page', 1));

        if ($clusterId === '' || ! $this->access->isAppIdAllowed($clusterId)) {
            $this->httpNotFound($this->translate('Cluster not found'));

            return;
        }

        $config = ModuleConfig::load();
        $refresh = $config->getRefreshInterval();
        if ($refresh > 0) {
            $this->setAutorefreshInterval($refresh);
        }

        try {
            $repo = new ClusterRepository();
            $result = $repo->fetchSingleCluster($config, $clusterId, $this->access, [
                'problems_only' => $problemsOnly,
                'search'        => $search,
                'page'          => $page,
                'limit'         => $config->getHostsPerPage(),
            ]);
        } catch (\Throwable $e) {
            Logger::error('appclusters: failed to fetch cluster detail for "%s": %s', $clusterId, $e->getMessage());
            $this->httpNotFound($this->translate('Unable to load cluster details from Icinga DB.'));

            return;
        }

        if ($result === null) {
            $this->httpNotFound($this->translate('Cluster not found'));

            return;
        }

        $cluster = $result['cluster'];
        $pagination = $result['pagination'] ?? [];
        $resolvedId = (string) $cluster['id'];

        $this->getTabs()->add('detail', [
            'label' => $resolvedId,
            'title' => sprintf($this->translate('App Cluster: %s'), $resolvedId),
            'url'   => Url::fromRequest(),
        ])->activate('detail');

        $this->setTitle(sprintf($this->translate('App Cluster: %s'), $resolvedId));
        $this->addContent(new ClusterDetail(
            $cluster,
            $config->includeServices(),
            $problemsOnly,
            $search,
            $pagination,
            $config->getAppIdVar()
        ));
    }
}
