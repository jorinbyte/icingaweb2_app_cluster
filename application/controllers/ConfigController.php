<?php

namespace Icinga\Module\Appclusters\Controllers;

use Icinga\Module\Appclusters\Auth\AccessControl;
use Icinga\Module\Appclusters\Config\ModuleConfig;
use Icinga\Module\Appclusters\Forms\ConfigForm;
use Icinga\Security\SecurityException;
use Icinga\Web\Controller;

class ConfigController extends Controller
{
    public function init()
    {
        if (! AccessControl::current()->canConfigure()) {
            throw new SecurityException('No permission for App Clusters configuration');
        }
    }

    public function indexAction()
    {
        $form = new ConfigForm();
        $form->handleRequest();

        $this->view->tabs = $this->Module()->getConfigTabs()->activate('config');
        $this->view->form = $form;
        $this->view->moduleConfig = ModuleConfig::load();
    }
}
