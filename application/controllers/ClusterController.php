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
 * Native IPL secondary-column detail view for a single App ID cluster.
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
            $result = $repo->fetchSingleCluster($config, $clusterId, $this->access);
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
        $resolvedId = (string) $cluster['id'];

        $this->getTabs()->add('detail', [
            'label' => $resolvedId,
            'title' => sprintf($this->translate('App Cluster: %s'), $resolvedId),
            'url'   => Url::fromRequest(),
        ])->activate('detail');

        $this->setTitle(sprintf($this->translate('App Cluster: %s'), $resolvedId));
        $this->addContent(new ClusterDetail($cluster, $config->includeServices(), $problemsOnly));
    }
}
