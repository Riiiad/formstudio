<?php

declare(strict_types=1);

use Rzt\Formstudio\Controller\Backend\FormModuleController;
use TYPO3\CMS\Core\Information\Typo3Version;

$isV14OrNewer = (new Typo3Version())->getMajorVersion() >= 14;

return [
    'web_formstudio' => [
        'parent' => $isV14OrNewer ? 'content' : 'web',
        'position' => ['after' => $isV14OrNewer ? 'content_status' : 'web_info'],
        'access' => 'user',
        'workspaces' => 'live',
        'path' => '/module/web/formstudio',
        'labels' => 'LLL:EXT:formstudio/Resources/Private/Language/locallang_mod.xlf',
        'iconIdentifier' => 'module-formstudio',
        'inheritNavigationComponentFromMainModule' => false,
        'navigationComponent' => '',
        'routes' => [
            '_default' => [
                'target' => FormModuleController::class . '::handleRequest',
            ],
        ],
    ],
];
