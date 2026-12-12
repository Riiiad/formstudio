<?php

declare(strict_types=1);

use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;

defined('TYPO3') or die();

ExtensionManagementUtility::addTcaSelectItem(
    'tt_content',
    'CType',
    [
        'label' => 'LLL:EXT:formstudio/Resources/Private/Language/locallang.xlf:ctype.formstudio_form.title',
        'value' => 'formstudio_form',
        'icon' => 'extension-formstudio',
        'group' => 'forms',
        'description' => 'LLL:EXT:formstudio/Resources/Private/Language/locallang.xlf:ctype.formstudio_form.description',
    ]
);

$tempColumns = [
    'tx_formstudio_form' => [
        'exclude' => false,
        'label' => 'LLL:EXT:formstudio/Resources/Private/Language/locallang.xlf:tt_content.tx_formstudio_form',
        'config' => [
            'type' => 'select',
            'renderType' => 'selectSingle',
            'foreign_table' => 'tx_formstudio_domain_model_form',
            'foreign_table_where' => 'AND {#tx_formstudio_domain_model_form}.{#sys_language_uid} IN (-1, 0) ORDER BY {#tx_formstudio_domain_model_form}.{#title} ASC',
            'default' => 0,
            'items' => [
                [
                    'label' => 'LLL:EXT:formstudio/Resources/Private/Language/locallang.xlf:tt_content.tx_formstudio_form.select',
                    'value' => 0,
                ],
            ],
        ],
    ],
    'tx_formstudio_overrides' => [
        'exclude' => true,
        'label' => 'LLL:EXT:formstudio/Resources/Private/Language/locallang.xlf:tt_content.tx_formstudio_overrides',
        'config' => [
            'type' => 'flex',
            'ds' => (new Typo3Version())->getMajorVersion() >= 14
                ? 'FILE:EXT:formstudio/Configuration/FlexForms/FormOverrides.xml'
                : ['default' => 'FILE:EXT:formstudio/Configuration/FlexForms/FormOverrides.xml'],
        ],
    ],
];

ExtensionManagementUtility::addTCAcolumns('tt_content', $tempColumns);

$GLOBALS['TCA']['tt_content']['types']['formstudio_form'] = [
    'showitem' => '
        --div--;LLL:EXT:core/Resources/Private/Language/Form/locallang_tabs.xlf:general,
            --palette--;;general,
            --palette--;;headers,
            tx_formstudio_form,
            tx_formstudio_overrides,
        --div--;LLL:EXT:core/Resources/Private/Language/Form/locallang_tabs.xlf:appearance,
            --palette--;;frames,
            --palette--;;appearanceLinks,
        --div--;LLL:EXT:core/Resources/Private/Language/Form/locallang_tabs.xlf:language,
            --palette--;;language,
        --div--;LLL:EXT:core/Resources/Private/Language/Form/locallang_tabs.xlf:access,
            --palette--;;hidden,
            --palette--;;access,
        --div--;LLL:EXT:core/Resources/Private/Language/Form/locallang_tabs.xlf:categories,
            categories,
        --div--;LLL:EXT:core/Resources/Private/Language/Form/locallang_tabs.xlf:notes,
            rowDescription,
    ',
];
