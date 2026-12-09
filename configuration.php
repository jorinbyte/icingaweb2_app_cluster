<?php

/** @var \Icinga\Application\Modules\Module $this */

// Native Icinga Web 2 Role Permissions (Configuration -> Authentication -> Roles)
$this->providePermission(
    'appclusters/view',
    $this->translate('Allow viewing App Clusters overview, cluster details, and cluster map')
);

$this->providePermission(
    'appclusters/config',
    $this->translate('Allow configuring App Clusters module settings')
);

// Native Icinga Web 2 Role Restrictions
$this->provideRestriction(
    'appclusters/filter/appids',
    $this->translate('Restrict access to matching App IDs (comma-separated patterns, supports * wildcards)')
);

// Module configuration tab
$this->provideConfigTab('config', [
    'label' => $this->translate('Configuration'),
    'title' => $this->translate('Configure App Clusters settings'),
    'url'   => 'config',
]);

// Navigation menu section
$section = $this->menuSection(N_('App Clusters'), [
    'icon'       => 'cubes',
    'url'        => 'appclusters',
    'permission' => 'appclusters/view',
    'priority'   => 46,
]);

$section->add(N_('Cluster Overview'), [
    'icon'       => 'cubes',
    'url'        => 'appclusters',
    'permission' => 'appclusters/view',
    'priority'   => 10,
]);

$section->add(N_('Cluster Map'), [
    'icon'       => 'sitemap',
    'url'        => 'appclusters/map',
    'permission' => 'appclusters/view',
    'priority'   => 20,
]);
