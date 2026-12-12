<?php

declare(strict_types=1);

return [
    'ctrl' => [
        'title' => 'LLL:EXT:formstudio/Resources/Private/Language/locallang.xlf:tx_formstudio_domain_model_form',
        'label' => 'title',
        'label_alt' => 'identifier',
        'label_alt_force' => true,
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'enablecolumns' => [
            'disabled' => 'hidden',
            'starttime' => 'starttime',
            'endtime' => 'endtime',
        ],
        'typeicon_classes' => [
            'default' => 'extension-formstudio',
        ],
        'rootLevel' => -1,
        'languageField' => 'sys_language_uid',
        'transOrigPointerField' => 'l10n_parent',
        'transOrigDiffSourceField' => 'l10n_diffsource',
        'translationSource' => 'l10n_source',
        'security' => [
            'ignorePageTypeRestriction' => true,
        ],
    ],
    'types' => [
        '1' => [
            'showitem' => '
                --div--;LLL:EXT:core/Resources/Private/Language/Form/locallang_tabs.xlf:general,
                    title, identifier, schema_json, finishers_json, styling_json, translation_overlay_json, submissions,
                --div--;LLL:EXT:core/Resources/Private/Language/Form/locallang_tabs.xlf:language,
                    sys_language_uid, l10n_parent,
                --div--;LLL:EXT:core/Resources/Private/Language/Form/locallang_tabs.xlf:access,
                    hidden, starttime, endtime
            ',
        ],
    ],
    'columns' => [
        'sys_language_uid' => [
            'exclude' => true,
            'label' => 'LLL:EXT:core/Resources/Private/Language/locallang_general.xlf:LGL.language',
            'config' => [
                'type' => 'language',
            ],
        ],
        'l10n_parent' => [
            'displayCond' => 'FIELD:sys_language_uid:>:0',
            'label' => 'LLL:EXT:core/Resources/Private/Language/locallang_general.xlf:LGL.l18n_parent',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [
                    ['label' => '', 'value' => 0],
                ],
                'foreign_table' => 'tx_formstudio_domain_model_form',
                'foreign_table_where' => 'AND {#tx_formstudio_domain_model_form}.{#pid}=###CURRENT_PID### AND {#tx_formstudio_domain_model_form}.{#sys_language_uid} IN (-1,0)',
                'default' => 0,
            ],
        ],
        'l10n_source' => [
            'config' => [
                'type' => 'passthrough',
            ],
        ],
        'l10n_diffsource' => [
            'config' => [
                'type' => 'passthrough',
            ],
        ],
        'hidden' => [
            'exclude' => true,
            'label' => 'LLL:EXT:core/Resources/Private/Language/locallang_general.xlf:LGL.visible',
            'config' => [
                'type' => 'check',
                'renderType' => 'checkboxToggle',
                'items' => [
                    [
                        'label' => '',
                        'invertStateDisplay' => true,
                    ],
                ],
            ],
        ],
        'starttime' => [
            'exclude' => true,
            'label' => 'LLL:EXT:core/Resources/Private/Language/locallang_general.xlf:LGL.starttime',
            'config' => [
                'type' => 'datetime',
                'default' => 0,
                'searchable' => false,
            ],
        ],
        'endtime' => [
            'exclude' => true,
            'label' => 'LLL:EXT:core/Resources/Private/Language/locallang_general.xlf:LGL.endtime',
            'config' => [
                'type' => 'datetime',
                'default' => 0,
                'searchable' => false,
                'range' => [
                    'upper' => mktime(0, 0, 0, 1, 1, 2038),
                ],
            ],
        ],
        'title' => [
            'exclude' => false,
            'label' => 'LLL:EXT:formstudio/Resources/Private/Language/locallang.xlf:tx_formstudio_domain_model_form.title',
            'config' => [
                'type' => 'input',
                'size' => 40,
                'max' => 255,
                'eval' => 'trim',
                'required' => true,
            ],
        ],
        'identifier' => [
            'exclude' => false,
            'l10n_mode' => 'exclude',
            'label' => 'LLL:EXT:formstudio/Resources/Private/Language/locallang.xlf:tx_formstudio_domain_model_form.identifier',
            'config' => [
                'type' => 'slug',
                'size' => 40,
                'generatorOptions' => [
                    'fields' => ['title'],
                    'replacements' => [
                        '/' => '-',
                    ],
                ],
                'fallbackCharacter' => '-',
                'eval' => 'unique',
                'default' => '',
            ],
        ],
        'schema_json' => [
            'exclude' => false,
            'l10n_mode' => 'exclude',
            'label' => 'LLL:EXT:formstudio/Resources/Private/Language/locallang.xlf:tx_formstudio_domain_model_form.schema_json',
            'config' => [
                'type' => 'text',
                'rows' => 10,
                'cols' => 50,
                'default' => '[]',
                'searchable' => false,
            ],
        ],
        'finishers_json' => [
            'exclude' => false,
            'l10n_mode' => 'exclude',
            'label' => 'LLL:EXT:formstudio/Resources/Private/Language/locallang.xlf:tx_formstudio_domain_model_form.finishers_json',
            'config' => [
                'type' => 'text',
                'rows' => 8,
                'cols' => 50,
                'default' => '[]',
                'searchable' => false,
            ],
        ],
        'styling_json' => [
            'exclude' => false,
            'l10n_mode' => 'exclude',
            'label' => 'LLL:EXT:formstudio/Resources/Private/Language/locallang.xlf:tx_formstudio_domain_model_form.styling_json',
            'config' => [
                'type' => 'text',
                'rows' => 6,
                'cols' => 50,
                'default' => '{}',
                'searchable' => false,
            ],
        ],
        'translation_overlay_json' => [
            'exclude' => false,
            'displayCond' => 'FIELD:sys_language_uid:>:0',
            'label' => 'LLL:EXT:formstudio/Resources/Private/Language/locallang.xlf:tx_formstudio_domain_model_form.translation_overlay_json',
            'config' => [
                'type' => 'text',
                'rows' => 8,
                'cols' => 50,
                'default' => '{}',
                'searchable' => false,
            ],
        ],
        'submissions' => [
            'exclude' => true,
            'l10n_mode' => 'exclude',
            'label' => 'LLL:EXT:formstudio/Resources/Private/Language/locallang.xlf:tx_formstudio_domain_model_form.submissions',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_formstudio_domain_model_submission',
                'foreign_field' => 'form',
                'maxitems' => 999999,
                'appearance' => [
                    'collapseAll' => true,
                    'useSortable' => false,
                    'enabledControls' => [
                        'info' => true,
                        'new' => false,
                        'dragdrop' => false,
                        'sort' => false,
                        'hide' => false,
                        'delete' => true,
                    ],
                ],
            ],
        ],
    ],
];
