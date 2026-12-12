<?php

declare(strict_types=1);

use Rzt\Formstudio\Middleware\FormSubmissionMiddleware;

return [
    'frontend' => [
        'rzt/formstudio/submission-endpoint' => [
            'target' => FormSubmissionMiddleware::class,
            'after' => [
                'typo3/cms-frontend/site',
                'typo3/cms-frontend/authentication',
            ],
            'before' => [
                'typo3/cms-frontend/page-resolver',
            ],
        ],
    ],
];
