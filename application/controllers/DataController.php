<?php

namespace Icinga\Module\Appclusters\Controllers;

use Icinga\Application\Logger;
use Icinga\Module\Appclusters\Auth\AccessControl;
use Icinga\Module\Appclusters\Backend\ClusterRepository;
use Icinga\Module\Appclusters\Config\ModuleConfig;
use Icinga\Web\Controller;

/**
 * Lightweight GET-only JSON API for Cluster Map summary polling and on-demand
 * lazy drilldowns (single cluster hosts and shared link hosts).
 */
class DataController extends Controller
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_HEX_TAG
        | JSON_HEX_AMP
        | JSON_HEX_APOS
        | JSON_HEX_QUOT;

    /** @var AccessControl */
    private $access;

    public function init()
    {
        $this->assertPermission(AccessControl::PERM_VIEW);
        $this->access = AccessControl::current();
    }

    /**
     * GET /appclusters/data — lightweight cluster & link summaries (no per-host arrays).
     */
    public function indexAction()
    {
        if (! $this->prepareJsonGetResponse()) {
            return;
        }

        try {
            $config = ModuleConfig::load();
            $repo = new ClusterRepository();
            $dataset = $repo->fetchClusterSummaries($config, $this->access, ModuleConfig::SORT_SEVERITY);

            $this->sendJson(200, ['ok' => true, 'data' => $dataset]);
        } catch (\Throwable $e) {
            Logger::error('appclusters: failed to serve JSON cluster summary payload: %s', $e->getMessage());
            $this->sendJson(500, ['ok' => false, 'error' => 'Unable to load cluster data.']);
        }
    }

    /**
     * GET /appclusters/data/cluster?id=<appid>&page=1&limit=25&problems=0 — lazy single-cluster drilldown.
     */
    public function clusterAction()
    {
        if (! $this->prepareJsonGetResponse()) {
            return;
        }

        $clusterId = substr(ModuleConfig::stripControlChars((string) $this->params->get('id', '')), 0, 256);
        $problemsOnly = (bool) $this->params->get('problems', false);
        $search = substr(ModuleConfig::stripControlChars((string) $this->params->get('q', '')), 0, 120);
        $page = max(1, (int) $this->params->get('page', 1));
        $limit = max(1, min(100, (int) $this->params->get('limit', 25)));

        if ($clusterId === '' || ! $this->access->isAppIdAllowed($clusterId)) {
            $this->sendJson(404, ['ok' => false, 'error' => 'Cluster not found.']);

            return;
        }

        try {
            $config = ModuleConfig::load();
            $repo = new ClusterRepository();
            $result = $repo->fetchSingleCluster($config, $clusterId, $this->access, [
                'problems_only' => $problemsOnly,
                'search'        => $search,
                'page'          => $page,
                'limit'         => $limit,
            ]);

            if ($result === null) {
                $this->sendJson(404, ['ok' => false, 'error' => 'Cluster not found.']);

                return;
            }

            $this->sendJson(200, ['ok' => true, 'data' => $result]);
        } catch (\Throwable $e) {
            Logger::error('appclusters: failed to serve JSON cluster drilldown for "%s": %s', $clusterId, $e->getMessage());
            $this->sendJson(500, ['ok' => false, 'error' => 'Unable to load cluster hosts.']);
        }
    }

    /**
     * GET /appclusters/data/link?source=<A>&target=<B>&page=1&limit=25 — lazy shared-link hosts drilldown.
     */
    public function linkAction()
    {
        if (! $this->prepareJsonGetResponse()) {
            return;
        }

        $source = substr(ModuleConfig::stripControlChars((string) $this->params->get('source', '')), 0, 256);
        $target = substr(ModuleConfig::stripControlChars((string) $this->params->get('target', '')), 0, 256);
        $page = max(1, (int) $this->params->get('page', 1));
        $limit = max(1, min(100, (int) $this->params->get('limit', 25)));

        if (
            $source === ''
            || $target === ''
            || ! $this->access->isAppIdAllowed($source)
            || ! $this->access->isAppIdAllowed($target)
        ) {
            $this->sendJson(404, ['ok' => false, 'error' => 'Link not found.']);

            return;
        }

        try {
            $config = ModuleConfig::load();
            $repo = new ClusterRepository();
            $result = $repo->fetchLinkHosts($config, $source, $target, $this->access, [
                'page'  => $page,
                'limit' => $limit,
            ]);

            if ($result === null) {
                $this->sendJson(404, ['ok' => false, 'error' => 'No shared hosts found.']);

                return;
            }

            $this->sendJson(200, ['ok' => true, 'data' => $result]);
        } catch (\Throwable $e) {
            Logger::error('appclusters: failed to serve JSON link drilldown for "%s" <-> "%s": %s', $source, $target, $e->getMessage());
            $this->sendJson(500, ['ok' => false, 'error' => 'Unable to load shared hosts.']);
        }
    }

    private function prepareJsonGetResponse(): bool
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender(true);

        $response = $this->getResponse();
        $response->setHeader('Content-Type', 'application/json; charset=utf-8', true);
        $response->setHeader('X-Content-Type-Options', 'nosniff', true);
        $response->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, private', true);
        $response->setHeader('Pragma', 'no-cache', true);

        if (! $this->access->canView()) {
            $this->sendJson(403, ['ok' => false, 'error' => 'Forbidden']);

            return false;
        }

        if (! $this->getRequest()->isGet()) {
            $response->setHeader('Allow', 'GET', true);
            $this->sendJson(405, ['ok' => false, 'error' => 'Method Not Allowed']);

            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function sendJson(int $statusCode, array $payload): void
    {
        $response = $this->getResponse();
        $encoded = json_encode($payload, self::JSON_FLAGS);
        if ($encoded === false) {
            $response->setHttpResponseCode(500);
            $response->setBody('{"ok":false,"error":"Internal serialization error"}');

            return;
        }

        $response->setHttpResponseCode($statusCode);
        $response->setBody($encoded);
    }
}
