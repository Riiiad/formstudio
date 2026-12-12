<?php

declare(strict_types=1);

use TYPO3\CMS\Core\Imaging\IconProvider\SvgIconProvider;

return [
    'extension-formstudio' => [
        'provider' => SvgIconProvider::class,
        'source' => 'EXT:formstudio/Resources/Public/Icons/Extension.svg',
    ],
    'module-formstudio' => [
        'provider' => SvgIconProvider::class,
        'source' => 'EXT:formstudio/Resources/Public/Icons/module-formstudio.svg',
    ],
];
