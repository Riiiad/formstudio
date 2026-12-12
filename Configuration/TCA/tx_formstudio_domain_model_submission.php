<?php

declare(strict_types=1);

return [
    'ctrl' => [
        'title' => 'LLL:EXT:formstudio/Resources/Private/Language/locallang.xlf:tx_formstudio_domain_model_submission',
        'label' => 'payload_json',
        'label_alt' => 'form, crdate',
        'label_alt_force' => true,
        'default_sortby' => 'crdate DESC',
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'hideTable' => false,
        'rootLevel' => -1,
        'readOnly' => false,
        'typeicon_classes' => [
            'default' => 'extension-formstudio',
        ],
        'security' => [
            'ignorePageTypeRestriction' => true,
        ],
    ],
    'types' => [
        '1' => [
            'showitem' => 'form, payload_json, ip_hash, retention_ttl',
        ],
    ],
    'columns' => [
        'crdate' => [
            'config' => [
                'type' => 'passthrough',
            ],
        ],
        'form' => [
            'exclude' => true,
            'label' => 'LLL:EXT:formstudio/Resources/Private/Language/locallang.xlf:tx_formstudio_domain_model_submission.form',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'foreign_table' => 'tx_formstudio_domain_model_form',
                'default' => 0,
                'readOnly' => true,
            ],
        ],
        'payload_json' => [
            'exclude' => true,
            'label' => 'LLL:EXT:formstudio/Resources/Private/Language/locallang.xlf:tx_formstudio_domain_model_submission.payload_json',
            'config' => [
                'type' => 'text',
                'rows' => 8,
                'cols' => 50,
                'readOnly' => true,
            ],
        ],
        'ip_hash' => [
            'exclude' => true,
            'label' => 'LLL:EXT:formstudio/Resources/Private/Language/locallang.xlf:tx_formstudio_domain_model_submission.ip_hash',
            'config' => [
                'type' => 'input',
                'size' => 30,
                'readOnly' => true,
            ],
        ],
        'retention_ttl' => [
            'exclude' => true,
            'label' => 'LLL:EXT:formstudio/Resources/Private/Language/locallang.xlf:tx_formstudio_domain_model_submission.retention_ttl',
            'config' => [
                'type' => 'datetime',
                'default' => 0,
                'readOnly' => true,
            ],
        ],
    ],
];
