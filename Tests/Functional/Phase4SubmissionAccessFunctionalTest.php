<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Functional;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Rzt\Formstudio\Controller\Backend\FormBuilderAjaxController;
use Rzt\Formstudio\Domain\Repository\FormRepository;
use Rzt\Formstudio\Security\BackendPermissionService;
use Rzt\Formstudio\Security\PayloadCryptoService;
use Rzt\Formstudio\Security\SchemaSanitizer;
use Rzt\Formstudio\Service\SubmissionExportService;
use Rzt\Formstudio\Validation\SchemaValidator;
use Rzt\Formstudio\Validation\ValidationTranslator;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class Phase4SubmissionAccessFunctionalTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'formstudio',
    ];

    private mixed $previousBeUser = null;
    private mixed $previousRequest = null;

    /**
     * @var list<string>
     */
    private array $tempDirsToClean = [];

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'phase4-submission-access-key-1234567890';
        $this->previousBeUser = $GLOBALS['BE_USER'] ?? null;
        $this->previousRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $this->insertPage(1, 'Forms Page');
    }

    protected function tearDown(): void
    {
        $GLOBALS['BE_USER'] = $this->previousBeUser;
        $GLOBALS['TYPO3_REQUEST'] = $this->previousRequest;

        foreach ($this->tempDirsToClean as $dir) {
            $this->removeDirectoryRecursive($dir);
        }
        $this->tempDirsToClean = [];

        parent::tearDown();
    }

    private function removeDirectoryRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $entries = scandir($dir);
        if (!is_array($entries)) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $this->removeDirectoryRecursive($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function controller(): FormBuilderAjaxController
    {
        return new FormBuilderAjaxController(
            $this->get(FormRepository::class),
            $this->get(SchemaValidator::class),
            $this->get(PayloadCryptoService::class),
            $this->get(SchemaSanitizer::class),
            null,
            $this->get(CacheManager::class),
            null,
            $this->get(ResourceFactory::class),
            null,
            null,
            $this->get(BackendPermissionService::class),
            $this->get(SubmissionExportService::class),
        );
    }

    /**
     * @param array<string, mixed> $query
     */
    private function get_(string $action, array $query = []): ResponseInterface
    {
        $request = (new ServerRequest('https://example.org/typo3/ajax/formstudio', 'GET'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withQueryParams($query);
        $GLOBALS['TYPO3_REQUEST'] = $request;

        return $this->controller()->$action($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(ResponseInterface $response): array
    {
        return json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function insertPage(int $uid, string $title): void
    {
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('pages');
        if ($connection->select(['uid'], 'pages', ['uid' => $uid])->fetchAssociative() === false) {
            $connection->insert('pages', [
                'uid' => $uid,
                'pid' => 0,
                'title' => $title,
                'doktype' => 1,
                'perms_everybody' => 31,
            ]);
        }
    }

    /**
     * @param list<int|string> $schema
     */
    private function insertForm(int $pid, string $title, string $identifier, array $schema): int
    {
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('tx_formstudio_domain_model_form');
        $connection->insert('tx_formstudio_domain_model_form', [
            'pid' => $pid,
            'title' => $title,
            'identifier' => $identifier,
            'schema_json' => json_encode($schema, JSON_THROW_ON_ERROR),
            'finishers_json' => '[]',
            'styling_json' => '{}',
            'crdate' => 1700000000,
            'tstamp' => 1700000000,
        ]);

        return (int)$connection->lastInsertId();
    }

    private function insertSubmission(int $pid, int $formUid, string $payloadJson, int $retentionTtl = 0): int
    {
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('tx_formstudio_domain_model_submission');
        $connection->insert('tx_formstudio_domain_model_submission', [
            'pid' => $pid,
            'form' => $formUid,
            'payload_json' => $payloadJson,
            'ip_hash' => '',
            'retention_ttl' => $retentionTtl,
            'crdate' => 1700000000,
            'tstamp' => 1700000000,
        ]);

        return (int)$connection->lastInsertId();
    }

    /**
     * Creates a real non-public (`is_public = 0`) local FAL storage and stores a file in it.
     */
    private function createPrivateFalFile(string $filename, string $contents): File
    {
        $storageDir = $this->instancePath . '/private_fal_' . bin2hex(random_bytes(4));
        mkdir($storageDir, 0775, true);
        $this->tempDirsToClean[] = $storageDir;

        $storageRepository = $this->get(StorageRepository::class);
        $storageUid = $storageRepository->createLocalStorage(
            'Private FormKit Uploads',
            $storageDir,
            'absolute',
            'Private test storage',
            false
        );

        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('sys_file_storage');
        $connection->update('sys_file_storage', ['is_public' => 0], ['uid' => $storageUid]);
        $storageRepository->flush();

        $storage = $storageRepository->findByUid($storageUid);
        self::assertNotNull($storage);
        self::assertFalse($storage->isPublic());

        $tmpFile = $this->instancePath . '/_upload_' . bin2hex(random_bytes(4)) . '_' . $filename;
        file_put_contents($tmpFile, $contents);

        $storage->setEvaluatePermissions(false);
        try {
            $file = $storage->addFile($tmpFile, $storage->getRootLevelFolder(), $filename);
        } finally {
            @unlink($tmpFile);
        }
        self::assertInstanceOf(File::class, $file);
        self::assertTrue($file->exists());

        return $file;
    }

    /**
     * Creates a real non-admin backend user + group with the given `formkit:*` custom permissions.
     *
     * @param list<string> $customPermissions
     */
    private function setRealEditorUser(array $customPermissions, string $dbMountpoints = '1'): BackendUserAuthentication
    {
        $customOptions = implode(',', array_map(
            static fn(string $perm): string => 'formstudio:' . $perm,
            $customPermissions
        ));

        $groupConn = $this->get(ConnectionPool::class)->getConnectionForTable('be_groups');
        $groupConn->insert('be_groups', [
            'pid' => 0,
            'title' => 'FormKit Editor ' . bin2hex(random_bytes(3)),
            'groupMods' => 'web_formstudio',
            'tables_select' => 'tx_formstudio_domain_model_form,tx_formstudio_domain_model_submission',
            'tables_modify' => 'tx_formstudio_domain_model_form,tx_formstudio_domain_model_submission',
            'custom_options' => $customOptions,
            'db_mountpoints' => $dbMountpoints,
        ]);
        $groupUid = (int)$groupConn->lastInsertId();

        $userConn = $this->get(ConnectionPool::class)->getConnectionForTable('be_users');
        $userConn->insert('be_users', [
            'pid' => 0,
            'username' => 'fk_editor_' . bin2hex(random_bytes(3)),
            'password' => '$argon2id$v=19$m=65536,t=16,p=1$fakehash',
            'admin' => 0,
            'usergroup' => (string)$groupUid,
            'db_mountpoints' => $dbMountpoints,
            'options' => 3,
        ]);
        $userUid = (int)$userConn->lastInsertId();

        return $this->setUpBackendUser($userUid);
    }

    #[Test]
    public function ajaxRoutesAreRegisteredForSubmissionFileAndExport(): void
    {
        $routes = require __DIR__ . '/../../Configuration/Backend/AjaxRoutes.php';
        self::assertIsArray($routes);
        self::assertArrayHasKey('formstudio_submission_file', $routes);
        self::assertSame('/formstudio/submission/file', $routes['formstudio_submission_file']['path']);
        self::assertSame(['GET'], $routes['formstudio_submission_file']['methods']);
        self::assertSame(
            FormBuilderAjaxController::class . '::downloadSubmissionFileAction',
            $routes['formstudio_submission_file']['target']
        );

        self::assertArrayHasKey('formstudio_submission_export', $routes);
        self::assertSame('/formstudio/submission/export', $routes['formstudio_submission_export']['path']);
        self::assertSame(['GET'], $routes['formstudio_submission_export']['methods']);
        self::assertSame(
            FormBuilderAjaxController::class . '::exportSingleSubmissionAction',
            $routes['formstudio_submission_export']['target']
        );
    }

    #[Test]
    public function accessDeniedWithoutRequiredCustomPermissions(): void
    {
        $file = $this->createPrivateFalFile('doc.pdf', '%PDF-1.4 test');
        $formUid = $this->insertForm(1, 'Contact', 'contact', [
            ['$formkit' => 'file', 'name' => 'attachment', 'label' => 'Attachment'],
        ]);
        $subUid = $this->insertSubmission(1, $formUid, json_encode([
            'attachment' => [[
                'name' => $file->getName(),
                'mime' => 'application/pdf',
                'size' => $file->getSize(),
                'fileUid' => $file->getUid(),
                'identifier' => $file->getIdentifier(),
            ]],
        ], JSON_THROW_ON_ERROR));

        $expectedDenied = ValidationTranslator::translateBackend('formstudio.error.permission_denied');

        // 1. Editor with NO custom permissions gets 403 on file download and single export
        $this->setRealEditorUser([]);
        $fileResp = $this->get_('downloadSubmissionFileAction', [
            'submission' => (string)$subUid,
            'field' => 'attachment',
            'file' => (string)$file->getUid(),
        ]);
        self::assertSame(403, $fileResp->getStatusCode());
        self::assertSame($expectedDenied, $this->json($fileResp)['error']);

        $exportResp = $this->get_('exportSingleSubmissionAction', [
            'uid' => (string)$subUid,
            'format' => 'json',
        ]);
        self::assertSame(403, $exportResp->getStatusCode());
        self::assertSame($expectedDenied, $this->json($exportResp)['error']);

        // 2. Editor with submissions_export ONLY gets 403 on format=zip (requires submissions_files too)
        $this->setRealEditorUser([BackendPermissionService::PERM_SUBMISSIONS_EXPORT]);
        $zipResp = $this->get_('exportSingleSubmissionAction', [
            'uid' => (string)$subUid,
            'format' => 'zip',
        ]);
        self::assertSame(403, $zipResp->getStatusCode());
        self::assertSame($expectedDenied, $this->json($zipResp)['error']);

        // 3. Editor with submissions_files on an unmounted page gets 403
        $this->insertPage(99, 'Secret Page');
        $secretSubUid = $this->insertSubmission(99, $formUid, json_encode([
            'attachment' => [[
                'name' => $file->getName(),
                'mime' => 'application/pdf',
                'size' => $file->getSize(),
                'fileUid' => $file->getUid(),
                'identifier' => $file->getIdentifier(),
            ]],
        ], JSON_THROW_ON_ERROR));
        $this->setRealEditorUser([BackendPermissionService::PERM_SUBMISSIONS_FILES], '1');
        $unmountedResp = $this->get_('downloadSubmissionFileAction', [
            'submission' => (string)$secretSubUid,
            'field' => 'attachment',
            'file' => (string)$file->getUid(),
        ]);
        self::assertSame(403, $unmountedResp->getStatusCode());
    }

    #[Test]
    public function anotherSubmissionsFileAndUnreferencedFileBothReturn404(): void
    {
        $fileA = $this->createPrivateFalFile('sub-a.pdf', "%PDF-1.4\ncontent-a\n%%EOF\n");
        $fileB = $this->createPrivateFalFile('sub-b.pdf', "%PDF-1.4\ncontent-b\n%%EOF\n");
        $fileOrphan = $this->createPrivateFalFile('orphan.pdf', "%PDF-1.4\ncontent-orphan\n%%EOF\n");

        $formUid = $this->insertForm(1, 'Upload Form', 'upload-form', [
            ['$formkit' => 'file', 'name' => 'attachment', 'label' => 'Attachment'],
        ]);

        $subA = $this->insertSubmission(1, $formUid, json_encode([
            'attachment' => [[
                'name' => $fileA->getName(),
                'mime' => 'application/pdf',
                'size' => $fileA->getSize(),
                'fileUid' => $fileA->getUid(),
                'identifier' => $fileA->getIdentifier(),
            ]],
        ], JSON_THROW_ON_ERROR));

        $this->insertSubmission(1, $formUid, json_encode([
            'attachment' => [[
                'name' => $fileB->getName(),
                'mime' => 'application/pdf',
                'size' => $fileB->getSize(),
                'fileUid' => $fileB->getUid(),
                'identifier' => $fileB->getIdentifier(),
            ]],
        ], JSON_THROW_ON_ERROR));

        $this->setRealEditorUser([BackendPermissionService::PERM_SUBMISSIONS_FILES]);

        // File belonging to submission B requested via submission A -> 404
        $otherSubResp = $this->get_('downloadSubmissionFileAction', [
            'submission' => (string)$subA,
            'field' => 'attachment',
            'file' => (string)$fileB->getUid(),
        ]);
        self::assertSame(404, $otherSubResp->getStatusCode());

        // File not present in any payload -> 404
        $orphanResp = $this->get_('downloadSubmissionFileAction', [
            'submission' => (string)$subA,
            'field' => 'attachment',
            'file' => (string)$fileOrphan->getUid(),
        ]);
        self::assertSame(404, $orphanResp->getStatusCode());

        // File A requested under wrong field name -> 404
        $wrongFieldResp = $this->get_('downloadSubmissionFileAction', [
            'submission' => (string)$subA,
            'field' => 'other_field',
            'file' => (string)$fileA->getUid(),
        ]);
        self::assertSame(404, $wrongFieldResp->getStatusCode());
    }

    #[Test]
    public function privateStorageFileDownloadStreamsExactBytesWithSecurityHeadersAndWritesSysLog(): void
    {
        $rawBytes = "%PDF-1.4\nConfidential binary payload \x00\x01\x02\n%%EOF\n";
        $file = $this->createPrivateFalFile('private-contract.pdf', $rawBytes);

        $formUid = $this->insertForm(1, 'Contract Form', 'contract-form', [
            [
                '$formkit' => 'step',
                'name' => 'step_docs',
                'label' => 'Documents',
                'children' => [
                    ['$formkit' => 'file', 'name' => 'contract', 'label' => 'Signed Contract'],
                ],
            ],
        ]);

        $crypto = $this->get(PayloadCryptoService::class);
        $encryptedPayload = $crypto->encrypt(json_encode([
            'step_docs' => [
                'contract' => [[
                    'name' => $file->getName(),
                    'mime' => 'application/pdf',
                    'size' => strlen($rawBytes),
                    'fileUid' => $file->getUid(),
                    'identifier' => $file->getIdentifier(),
                    'publicUrl' => '',
                ]],
            ],
        ], JSON_THROW_ON_ERROR));

        $subUid = $this->insertSubmission(1, $formUid, $encryptedPayload);

        // Non-admin editor with no FAL file mounts, only FormStudio submissions_files permission
        $this->setRealEditorUser([BackendPermissionService::PERM_SUBMISSIONS_FILES]);

        $response = $this->get_('downloadSubmissionFileAction', [
            'submission' => (string)$subUid,
            'field' => 'step_docs.contract',
            'file' => (string)$file->getUid(),
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($rawBytes, (string)$response->getBody());
        self::assertSame('attachment; filename="private-contract.pdf"', $response->getHeaderLine('Content-Disposition'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));

        // Verify sys_log entry was written
        $logConn = $this->get(ConnectionPool::class)->getConnectionForTable('sys_log');
        $logRow = $logConn->select(
            ['uid', 'type', 'tablename', 'recuid', 'event_pid', 'details', 'log_data'],
            'sys_log',
            [
                'tablename' => 'tx_formstudio_domain_model_submission',
                'recuid' => $subUid,
            ]
        )->fetchAssociative();

        self::assertIsArray($logRow);
        self::assertSame(4, (int)$logRow['type']);
        self::assertSame(1, (int)$logRow['event_pid']);
        self::assertStringContainsString('downloaded from field', (string)$logRow['details']);
    }

    #[Test]
    public function singleSubmissionExportSupportsEncryptedPayloadsAndJsonCsvZipFormats(): void
    {
        $rawBytes = "Hello private attachment!\nLine 2.";
        $file = $this->createPrivateFalFile('notes.txt', $rawBytes);

        $formUid = $this->insertForm(1, 'GDPR Request Form', 'gdpr-form', [
            ['$formkit' => 'text', 'name' => 'full_name', 'label' => 'Full Name'],
            [
                '$formkit' => 'group',
                'name' => 'contact',
                'label' => 'Contact',
                'children' => [
                    ['$formkit' => 'email', 'name' => 'email', 'label' => 'Email Address'],
                    ['$formkit' => 'text', 'name' => 'formula_note', 'label' => 'Note'],
                ],
            ],
            ['$formkit' => 'file', 'name' => 'upload', 'label' => 'Supporting Document'],
        ]);

        $crypto = $this->get(PayloadCryptoService::class);
        $encryptedPayload = $crypto->encrypt(json_encode([
            'full_name' => 'Alice Example',
            'contact' => [
                'email' => 'alice@example.org',
                'formula_note' => '=SUM(A1:A2)',
            ],
            'upload' => [[
                'name' => $file->getName(),
                'mime' => 'text/plain',
                'size' => strlen($rawBytes),
                'fileUid' => $file->getUid(),
                'identifier' => $file->getIdentifier(),
                'publicUrl' => '',
            ]],
        ], JSON_THROW_ON_ERROR));

        $subUid = $this->insertSubmission(1, $formUid, $encryptedPayload, 1800000000);

        $this->setRealEditorUser([
            BackendPermissionService::PERM_SUBMISSIONS_EXPORT,
            BackendPermissionService::PERM_SUBMISSIONS_FILES,
        ]);

        // 1. JSON format
        $jsonResp = $this->get_('exportSingleSubmissionAction', [
            'uid' => (string)$subUid,
            'format' => 'json',
        ]);
        self::assertSame(200, $jsonResp->getStatusCode());
        self::assertStringContainsString('application/json', $jsonResp->getHeaderLine('Content-Type'));
        self::assertSame(
            sprintf('attachment; filename="formstudio-submission-%d.json"', $subUid),
            $jsonResp->getHeaderLine('Content-Disposition')
        );
        self::assertSame('nosniff', $jsonResp->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('no-store', $jsonResp->getHeaderLine('Cache-Control'));

        $exportData = $this->json($jsonResp);
        self::assertSame($subUid, $exportData['meta']['uid']);
        self::assertSame(1, $exportData['meta']['pid']);
        self::assertSame($formUid, $exportData['meta']['formUid']);
        self::assertSame('GDPR Request Form', $exportData['meta']['formTitle']);
        self::assertTrue($exportData['meta']['encrypted']);
        self::assertSame(gmdate('c', 1700000000), $exportData['meta']['submittedAt']);
        self::assertSame(gmdate('c', 1800000000), $exportData['meta']['retentionExpiresAt']);

        $fieldsByPath = [];
        foreach ($exportData['fields'] as $field) {
            $fieldsByPath[$field['path']] = $field;
        }
        self::assertSame('Full Name', $fieldsByPath['full_name']['label']);
        self::assertSame('Alice Example', $fieldsByPath['full_name']['value']);
        self::assertSame('Email Address', $fieldsByPath['contact.email']['label']);
        self::assertSame('alice@example.org', $fieldsByPath['contact.email']['value']);
        self::assertSame('Note', $fieldsByPath['contact.formula_note']['label']);
        self::assertSame('=SUM(A1:A2)', $fieldsByPath['contact.formula_note']['value']);
        self::assertSame('Supporting Document', $fieldsByPath['upload']['label']);

        self::assertCount(1, $exportData['files']);
        self::assertSame('upload', $exportData['files'][0]['field']);
        self::assertSame($file->getUid(), $exportData['files'][0]['fileUid']);
        self::assertSame('notes.txt', $exportData['files'][0]['name']);

        // 2. CSV format (UTF-8 BOM, labels, formula escaping)
        $csvResp = $this->get_('exportSingleSubmissionAction', [
            'uid' => (string)$subUid,
            'format' => 'csv',
        ]);
        self::assertSame(200, $csvResp->getStatusCode());
        self::assertStringContainsString('text/csv', $csvResp->getHeaderLine('Content-Type'));
        self::assertSame(
            sprintf('attachment; filename="formstudio-submission-%d.csv"', $subUid),
            $csvResp->getHeaderLine('Content-Disposition')
        );
        self::assertSame('nosniff', $csvResp->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('no-store', $csvResp->getHeaderLine('Cache-Control'));

        $csvBody = (string)$csvResp->getBody();
        self::assertStringStartsWith("\xEF\xBB\xBF", $csvBody);
        self::assertStringContainsString('Section,Field,Path,Value', $csvBody);
        self::assertStringContainsString('"Full Name",full_name,"Alice Example"', $csvBody);
        self::assertStringContainsString('"Email Address",contact.email,alice@example.org', $csvBody);
        self::assertStringContainsString("Note,contact.formula_note,'=SUM(A1:A2)", $csvBody);
        self::assertStringContainsString('File,notes.txt,upload,', $csvBody);

        // 3. ZIP format (JSON + CSV + attached private file bytes)
        $zipResp = $this->get_('exportSingleSubmissionAction', [
            'uid' => (string)$subUid,
            'format' => 'zip',
        ]);
        self::assertSame(200, $zipResp->getStatusCode());
        self::assertSame('application/zip', $zipResp->getHeaderLine('Content-Type'));
        self::assertSame(
            sprintf('attachment; filename="formstudio-submission-%d.zip"', $subUid),
            $zipResp->getHeaderLine('Content-Disposition')
        );
        self::assertSame('nosniff', $zipResp->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('no-store', $zipResp->getHeaderLine('Cache-Control'));

        $tmpZip = tempnam(sys_get_temp_dir(), 'fk_test_zip_');
        self::assertIsString($tmpZip);
        try {
            file_put_contents($tmpZip, (string)$zipResp->getBody());
            $zip = new \ZipArchive();
            self::assertTrue($zip->open($tmpZip) === true);

            $zipJson = $zip->getFromName(sprintf('submission-%d.json', $subUid));
            $zipCsv = $zip->getFromName(sprintf('submission-%d.csv', $subUid));
            $zipFile = $zip->getFromName(sprintf('files/%d_notes.txt', $file->getUid()));
            $zip->close();

            self::assertIsString($zipJson);
            $decodedZipJson = json_decode($zipJson, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($subUid, $decodedZipJson['meta']['uid']);
            self::assertSame($csvBody, $zipCsv);
            self::assertSame($rawBytes, $zipFile);
        } finally {
            @unlink($tmpZip);
        }
    }
}
