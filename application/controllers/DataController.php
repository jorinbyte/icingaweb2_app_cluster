<?php

namespace Icinga\Module\Appclusters\Controllers;

use Icinga\Application\Logger;
use Icinga\Module\Appclusters\Auth\AccessControl;
use Icinga\Module\Appclusters\Backend\ClusterRepository;
use Icinga\Module\Appclusters\Config\ModuleConfig;
use Icinga\Web\Controller;

/**
 * Lightweight GET-only JSON endpoint for background Cluster Map polling.
 */
class DataController extends Controller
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
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender(true);

        $response = $this->getResponse();
        $response->setHeader('Content-Type', 'application/json; charset=utf-8', true);
        $response->setHeader('X-Content-Type-Options', 'nosniff', true);
        $response->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, private', true);
        $response->setHeader('Pragma', 'no-cache', true);

        if (! $this->access->canView()) {
            $response->setHttpResponseCode(403);
            $response->setBody('{"ok":false,"error":"Forbidden"}');

            return;
        }

        if (! $this->getRequest()->isGet()) {
            $response->setHttpResponseCode(405);
            $response->setHeader('Allow', 'GET', true);
            $response->setBody('{"ok":false,"error":"Method Not Allowed"}');

            return;
        }

        try {
            $config = ModuleConfig::load();
            $repo = new ClusterRepository();
            $dataset = $repo->fetchClusters($config, $this->access, ModuleConfig::SORT_SEVERITY, true);

            $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
            $encoded = json_encode(['ok' => true, 'data' => $dataset], $flags);
            if ($encoded === false) {
                $response->setHttpResponseCode(500);
                $response->setBody('{"ok":false,"error":"Internal serialization error"}');

                return;
            }

            $response->setHttpResponseCode(200);
            $response->setBody($encoded);
        } catch (\Throwable $e) {
            Logger::error('appclusters: failed to serve JSON cluster payload: %s', $e->getMessage());
            $response->setHttpResponseCode(500);
            $response->setBody('{"ok":false,"error":"Unable to load cluster data."}');
        }
    }
}
