<?php

declare(strict_types=1);

use Rzt\Formstudio\Controller\Backend\FormBuilderAjaxController;

return [
    'formstudio_schema_list' => [
        'path' => '/formstudio/schema/list',
        'methods' => ['GET'],
        'target' => FormBuilderAjaxController::class . '::listAction',
    ],
    'formstudio_schema_load' => [
        'path' => '/formstudio/schema/load',
        'methods' => ['GET'],
        'target' => FormBuilderAjaxController::class . '::loadAction',
    ],
    'formstudio_schema_save' => [
        'path' => '/formstudio/schema/save',
        'methods' => ['POST'],
        'target' => FormBuilderAjaxController::class . '::saveAction',
    ],
    'formstudio_schema_delete' => [
        'path' => '/formstudio/schema/delete',
        'methods' => ['POST'],
        'target' => FormBuilderAjaxController::class . '::deleteAction',
    ],
    'formstudio_schema_clone' => [
        'path' => '/formstudio/schema/clone',
        'methods' => ['POST'],
        'target' => FormBuilderAjaxController::class . '::cloneAction',
    ],
    'formstudio_schema_export' => [
        'path' => '/formstudio/schema/export',
        'methods' => ['GET'],
        'target' => FormBuilderAjaxController::class . '::exportAction',
    ],
    'formstudio_schema_import' => [
        'path' => '/formstudio/schema/import',
        'methods' => ['POST'],
        'target' => FormBuilderAjaxController::class . '::importAction',
    ],
    'formstudio_schema_localize' => [
        'path' => '/formstudio/schema/localize',
        'methods' => ['POST'],
        'target' => FormBuilderAjaxController::class . '::localizeAction',
    ],
    'formstudio_schema_save_translation' => [
        'path' => '/formstudio/schema/save-translation',
        'methods' => ['POST'],
        'target' => FormBuilderAjaxController::class . '::saveTranslationAction',
    ],
    'formstudio_submissions_list' => [
        'path' => '/formstudio/submissions/list',
        'methods' => ['GET'],
        'target' => FormBuilderAjaxController::class . '::listSubmissionsAction',
    ],
    'formstudio_submissions_delete' => [
        'path' => '/formstudio/submissions/delete',
        'methods' => ['POST'],
        'target' => FormBuilderAjaxController::class . '::deleteSubmissionAction',
    ],
    'formstudio_submissions_export' => [
        'path' => '/formstudio/submissions/export',
        'methods' => ['GET'],
        'target' => FormBuilderAjaxController::class . '::exportSubmissionsAction',
    ],
    'formstudio_submission_file' => [
        'path' => '/formstudio/submission/file',
        'methods' => ['GET'],
        'target' => FormBuilderAjaxController::class . '::downloadSubmissionFileAction',
    ],
    'formstudio_submission_export' => [
        'path' => '/formstudio/submission/export',
        'methods' => ['GET'],
        'target' => FormBuilderAjaxController::class . '::exportSingleSubmissionAction',
    ],
];
