<?php

declare(strict_types=1);

use Rzt\Formstudio\Security\BackendPermissionService;
use TYPO3\CMS\Core\Cache\Backend\FileBackend;
use TYPO3\CMS\Core\Cache\Frontend\VariableFrontend;

defined('TYPO3') or die();

$GLOBALS['TYPO3_CONF_VARS']['BE']['customPermOptions']['formstudio'] = BackendPermissionService::getCustomPermOptionsConfig();

$GLOBALS['TYPO3_CONF_VARS']['MAIL']['templateRootPaths'][20] = 'EXT:formstudio/Resources/Private/Templates/Email/';

$GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations']['formstudio_security'] ??= [
    'frontend' => VariableFrontend::class,
    'backend' => FileBackend::class,
    'options' => [
        'defaultLifetime' => 7200,
    ],
];

$GLOBALS['TYPO3_CONF_VARS']['FE']['cacheHash']['excludedParameters'] ??= [];
if (is_array($GLOBALS['TYPO3_CONF_VARS']['FE']['cacheHash']['excludedParameters'])) {
    foreach (['formstudio_result', 'formstudio_state'] as $excludedParam) {
        if (!in_array($excludedParam, $GLOBALS['TYPO3_CONF_VARS']['FE']['cacheHash']['excludedParameters'], true)) {
            $GLOBALS['TYPO3_CONF_VARS']['FE']['cacheHash']['excludedParameters'][] = $excludedParam;
        }
    }
}
