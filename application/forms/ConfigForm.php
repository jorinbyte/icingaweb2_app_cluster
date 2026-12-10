<?php

namespace Icinga\Module\Appclusters\Forms;

use Icinga\Application\Config;
use Icinga\Module\Appclusters\Auth\AccessControl;
use Icinga\Module\Appclusters\Config\ModuleConfig;
use Icinga\Security\SecurityException;
use Icinga\Web\Form;
use Icinga\Web\Notification;

/**
 * Native Icinga Web 2 configuration form backed by /etc/icingaweb2/modules/appclusters/config.ini.
 */
class ConfigForm extends Form
{
    public function init()
    {
        $this->setName('form_config_appclusters');
        $this->setSubmitLabel($this->translate('Save Changes'));
    }

    public function createElements(array $formData)
    {
        $cfg = ModuleConfig::load();

        $this->addElement('text', 'appid_var', [
            'label'       => $this->translate('App ID Host Variable'),
            'description' => $this->translate(
                'Name of the Icinga 2 host custom variable containing the App ID list or string (default: appid). '
                . 'Macro syntax like $appid$ or host.vars.appid is normalized automatically.'
            ),
            'value'       => $cfg->getAppIdVar(),
            'placeholder' => ModuleConfig::DEFAULT_APPID_VAR,
            'maxlength'   => ModuleConfig::MAX_VAR_NAME_LENGTH,
            'required'    => true,
            'validators'  => [
                ['StringLength', false, ['min' => 1, 'max' => ModuleConfig::MAX_VAR_NAME_LENGTH]],
                ['Regex', true, [
                    'pattern'  => '/^\$?(?:(?:host\.)?vars\.)?[A-Za-z0-9_.-]+\$?$/',
                    'messages' => ['regexNotMatch' => $this->translate('Only letters, digits, _, ., -, and optional $...$ / vars. prefix are allowed.')],
                ]],
            ],
        ]);

        $this->addElement('checkbox', 'case_sensitive', [
            'label'       => $this->translate('Case-Sensitive App ID Matching'),
            'description' => $this->translate(
                'When enabled, "App-A" and "app-a" form separate clusters. Disable to merge case variants automatically.'
            ),
            'value'       => $cfg->isCaseSensitive() ? 1 : 0,
        ]);

        $this->addElement('checkbox', 'include_services', [
            'label'       => $this->translate('Include Service Health in Cluster Status'),
            'description' => $this->translate(
                'Aggregate service WARNING / CRITICAL / UNKNOWN states in SQL into each cluster summary.'
            ),
            'value'       => $cfg->includeServices() ? 1 : 0,
        ]);

        $this->addElement('checkbox', 'use_hard_state', [
            'label'       => $this->translate('Use Hard States Only'),
            'description' => $this->translate(
                'Evaluate clusters using hard host/service states instead of immediate soft states.'
            ),
            'value'       => $cfg->useHardState() ? 1 : 0,
        ]);

        $this->addElement('select', 'default_sort', [
            'label'        => $this->translate('Default Cluster Sort Order'),
            'description'  => $this->translate('Initial ordering of clusters in the overview.'),
            'multiOptions' => [
                ModuleConfig::SORT_SEVERITY => $this->translate('Severity (Critical first)'),
                ModuleConfig::SORT_NAME     => $this->translate('App ID Name (A-Z)'),
                ModuleConfig::SORT_HOSTS    => $this->translate('Host Count (Largest first)'),
                ModuleConfig::SORT_SHARED   => $this->translate('Multi-App Overlap (Most shared hosts first)'),
            ],
            'value'        => $cfg->getDefaultSort(),
        ]);

        $this->addElement('number', 'refresh_interval', [
            'label'       => $this->translate('Auto-Refresh Interval (seconds)'),
            'description' => $this->translate('Set to 0 to disable automatic refreshing.'),
            'value'       => $cfg->getRefreshInterval(),
            'required'    => true,
            'min'         => 0,
            'max'         => 3600,
            'validators'  => [
                ['Digits', false],
                ['Between', false, ['min' => 0, 'max' => 3600]],
            ],
        ]);

        $this->addElement('number', 'clusters_per_page', [
            'label'       => $this->translate('Clusters per Overview Page'),
            'description' => $this->translate('Maximum number of cluster summary cards rendered per page (12–500).'),
            'value'       => $cfg->getClustersPerPage(),
            'required'    => true,
            'min'         => 12,
            'max'         => 500,
            'validators'  => [
                ['Digits', false],
                ['Between', false, ['min' => 12, 'max' => 500]],
            ],
        ]);

        $this->addElement('number', 'hosts_per_page', [
            'label'       => $this->translate('Hosts per Drilldown Page'),
            'description' => $this->translate('Maximum number of member hosts loaded per page when drilling into a cluster (10–250).'),
            'value'       => $cfg->getHostsPerPage(),
            'required'    => true,
            'min'         => 10,
            'max'         => 250,
            'validators'  => [
                ['Digits', false],
                ['Between', false, ['min' => 10, 'max' => 250]],
            ],
        ]);
    }

    public function onSuccess()
    {
        if (! AccessControl::current()->canConfigure()) {
            throw new SecurityException('No permission for App Clusters configuration');
        }

        $values = $this->getValues();
        $appIdVar = ModuleConfig::normalizeVarName(
            (string) ($values['appid_var'] ?? ModuleConfig::DEFAULT_APPID_VAR),
            ModuleConfig::DEFAULT_APPID_VAR
        );

        $refresh = (int) ($values['refresh_interval'] ?? ModuleConfig::DEFAULT_REFRESH_INTERVAL);
        $refresh = $refresh <= 0 ? 0 : max(5, min(3600, $refresh));
        $clustersPerPage = max(12, min(500, (int) ($values['clusters_per_page'] ?? ModuleConfig::DEFAULT_CLUSTERS_PER_PAGE)));
        $hostsPerPage = max(10, min(250, (int) ($values['hosts_per_page'] ?? ModuleConfig::DEFAULT_HOSTS_PER_PAGE)));
        $defaultSort = ModuleConfig::normalizeSort((string) ($values['default_sort'] ?? ModuleConfig::SORT_SEVERITY));

        $config = Config::module('appclusters');
        $config->setSection('variables', [
            'appid_var'      => $appIdVar,
            'case_sensitive' => ! empty($values['case_sensitive']) ? '1' : '0',
        ]);
        $config->setSection('health', [
            'include_services' => ! empty($values['include_services']) ? '1' : '0',
            'use_hard_state'   => ! empty($values['use_hard_state']) ? '1' : '0',
        ]);
        $config->setSection('display', [
            'default_sort'      => $defaultSort,
            'refresh_interval'  => (string) $refresh,
            'clusters_per_page' => (string) $clustersPerPage,
            'hosts_per_page'    => (string) $hostsPerPage,
        ]);
        $config->saveIni();

        Notification::success($this->translate('App Clusters configuration has been saved.'));

        return true;
    }
}
