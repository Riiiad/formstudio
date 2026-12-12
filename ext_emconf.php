<?php

$EM_CONF[$_EXTKEY] = [
    'title' => 'FormStudio',
    'description' => 'Visual Form Builder & Submission Management for TYPO3 (powered by FormKit)',
    'category' => 'be',
    'author' => 'Riad Zejnilagic Trumic',
    'author_email' => 'riiiadzt@gmail.com',
    'state' => 'beta',
    'version' => '0.1.0',
    'constraints' => [
        'depends' => [
            'typo3' => '13.4.0-14.99.99',
            'php' => '8.3.0-8.99.99',
        ],
        'conflicts' => [],
        'suggests' => [],
    ],
    'autoload' => [
        'psr-4' => [
            'Rzt\\Formstudio\\' => 'Classes/',
        ],
    ],
];
