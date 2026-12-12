<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Functional;

use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rzt\Formstudio\Configuration\FormstudioSettingsService;
use Rzt\Formstudio\Controller\Backend\FormBuilderAjaxController;
use Rzt\Formstudio\Controller\Frontend\SubmissionController;
use Rzt\Formstudio\DataProcessing\FormstudioSchemaProcessor;
use Rzt\Formstudio\Domain\Repository\FormRepository;
use Rzt\Formstudio\Finisher\FinisherRunner;
use Rzt\Formstudio\FormDefinition\DatabaseFormProvider;
use Rzt\Formstudio\FormDefinition\FileFormProvider;
use Rzt\Formstudio\FormDefinition\FormDefinitionRegistry;
use Rzt\Formstudio\Middleware\FormSubmissionMiddleware;
use Rzt\Formstudio\Security\AltchaService;
use Rzt\Formstudio\Security\PayloadCryptoService;
use Rzt\Formstudio\Security\SchemaSanitizer;
use Rzt\Formstudio\Security\SignedDownloadService;
use Rzt\Formstudio\Security\SubmissionTokenService;
use Rzt\Formstudio\Service\FileUploadService;
use Rzt\Formstudio\Service\OverrideParserService;
use Rzt\Formstudio\Service\SchemaTranslationService;
use Rzt\Formstudio\Validation\SchemaValidator;
use Rzt\Formstudio\Validation\ValidationTranslator;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Crypto\HashService;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Http\UploadedFile;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteSettings;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class Phase2CoreAlignmentFunctionalTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'formstudio',
    ];

    #[Test]
    public function backendSupportsHiddenFormsSoftDeleteIdentifierReuse409ConflictAndFileCloning(): void
    {
        $adminUser = self::createStub(BackendUserAuthentication::class);
        $adminUser->method('isAdmin')->willReturn(true);
        $previousBeUser = $GLOBALS['BE_USER'] ?? null;
        $GLOBALS['BE_USER'] = $adminUser;

        $tmpDir = sys_get_temp_dir() . '/formkit_p2_func_' . bin2hex(random_bytes(4));
        mkdir($tmpDir, 0775, true);
        $gitOpsFile = $tmpDir . '/starter.formstudio.json';
        file_put_contents($gitOpsFile, json_encode([
            'title' => 'GitOps Lead Form',
            'identifier' => 'gitops-lead',
            'schema' => [
                ['$formkit' => 'email', 'name' => 'email', 'label' => 'Email', 'validation' => 'required|email'],
            ],
            'finishers' => [
                ['type' => 'database', 'retentionDays' => 30],
            ],
        ], JSON_THROW_ON_ERROR));

        try {
            $repository = $this->get(FormRepository::class);
            $fileProvider = new FileFormProvider(
                schemaSanitizer: $this->get(SchemaSanitizer::class),
                extraPaths: [$tmpDir],
            );
            $registry = new FormDefinitionRegistry([
                new DatabaseFormProvider($repository),
                $fileProvider,
            ]);

            $controller = new FormBuilderAjaxController(
                $repository,
                $this->get(SchemaValidator::class),
                $this->get(PayloadCryptoService::class),
                $this->get(SchemaSanitizer::class),
                null,
                $this->get(CacheManager::class),
                $registry,
            );
            $streamFactory = new StreamFactory();

            // 1. Create a DB form
            $createReq = (new ServerRequest('https://example.org/typo3/ajax/formstudio/schema/save', 'POST'))
                ->withBody($streamFactory->createStream(json_encode([
                    'uid' => 0,
                    'pid' => 1,
                    'title' => 'First Contact',
                    'identifier' => 'reusable-slug',
                    'schema' => [
                        ['$formkit' => 'text', 'name' => 'name', 'label' => 'Name', 'validation' => 'required'],
                    ],
                    'finishers' => [],
                ], JSON_THROW_ON_ERROR)));
            $createResp = $controller->saveAction($createReq);
            self::assertSame(200, $createResp->getStatusCode());
            $firstUid = (int)json_decode((string)$createResp->getBody(), true, 512, JSON_THROW_ON_ERROR)['uid'];
            self::assertGreaterThan(0, $firstUid);

            // 2. Creating a second DB form with the same identifier must return HTTP 409 Conflict (no silent overwrite)
            $conflictResp = $controller->saveAction($createReq);
            self::assertSame(409, $conflictResp->getStatusCode());
            $conflictBody = json_decode((string)$conflictResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($conflictBody['conflict']);

            // 3. Hide the form: hidden form stays invisible to FE findByUid(), but visible & editable in Backend!
            $this->get(ConnectionPool::class)
                ->getConnectionForTable('tx_formstudio_domain_model_form')
                ->update('tx_formstudio_domain_model_form', ['hidden' => 1], ['uid' => $firstUid]);

            self::assertNull($repository->findByUid($firstUid));
            $backendLoaded = $controller->loadAction(
                (new ServerRequest('https://example.org/typo3/ajax/formstudio/schema/load', 'GET'))
                    ->withQueryParams(['uid' => (string)$firstUid])
            );
            self::assertSame(200, $backendLoaded->getStatusCode());
            $loadedBody = json_decode((string)$backendLoaded->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($loadedBody['form']['hidden']);

            // Updating the hidden form updates in-place instead of inserting a duplicate
            $updateHiddenReq = (new ServerRequest('https://example.org/typo3/ajax/formstudio/schema/save', 'POST'))
                ->withBody($streamFactory->createStream(json_encode([
                    'uid' => $firstUid,
                    'pid' => 1,
                    'title' => 'First Contact Edited',
                    'identifier' => 'reusable-slug',
                    'schema' => [
                        ['$formkit' => 'text', 'name' => 'name', 'label' => 'Name', 'validation' => 'required'],
                    ],
                    'finishers' => [],
                ], JSON_THROW_ON_ERROR)));
            $updateHiddenResp = $controller->saveAction($updateHiddenReq);
            self::assertSame(200, $updateHiddenResp->getStatusCode());
            self::assertSame($firstUid, (int)json_decode((string)$updateHiddenResp->getBody(), true, 512, JSON_THROW_ON_ERROR)['uid']);

            // 4. Soft-delete the form, then reuse the exact same identifier cleanly!
            $deleteResp = $controller->deleteAction(
                (new ServerRequest('https://example.org/typo3/ajax/formstudio/schema/delete', 'POST'))
                    ->withBody($streamFactory->createStream(json_encode(['uid' => $firstUid], JSON_THROW_ON_ERROR)))
            );
            self::assertSame(200, $deleteResp->getStatusCode());

            $reuseResp = $controller->saveAction($createReq);
            self::assertSame(200, $reuseResp->getStatusCode());
            $reusedUid = (int)json_decode((string)$reuseResp->getBody(), true, 512, JSON_THROW_ON_ERROR)['uid'];
            self::assertNotSame($firstUid, $reusedUid);

            // 5. File-based .formstudio.json form appears in listAction, rejects direct save (403), and clones to DB cleanly!
            $listResp = $controller->listAction(new ServerRequest('https://example.org/typo3/ajax/formstudio/schema/list', 'GET'));
            $listBody = json_decode((string)$listResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $fileEntries = array_values(array_filter(
                $listBody['forms'],
                static fn(array $f): bool => ($f['source'] ?? '') === 'file' && ($f['identifier'] ?? '') === 'gitops-lead'
            ));
            self::assertCount(1, $fileEntries);

            $readOnlySaveResp = $controller->saveAction(
                (new ServerRequest('https://example.org/typo3/ajax/formstudio/schema/save', 'POST'))
                    ->withBody($streamFactory->createStream(json_encode([
                        'uid' => 0,
                        'pid' => 1,
                        'source' => 'file',
                        'readOnly' => true,
                        'title' => 'Trying to edit file',
                        'identifier' => 'gitops-lead',
                        'schema' => [],
                    ], JSON_THROW_ON_ERROR)))
            );
            self::assertSame(403, $readOnlySaveResp->getStatusCode());

            $cloneResp = $controller->cloneAction(
                (new ServerRequest('https://example.org/typo3/ajax/formstudio/schema/clone', 'POST'))
                    ->withBody($streamFactory->createStream(json_encode([
                        'identifier' => 'gitops-lead',
                        'source' => 'file',
                        'pid' => 1,
                    ], JSON_THROW_ON_ERROR)))
            );
            self::assertSame(200, $cloneResp->getStatusCode());
            $cloneBody = json_decode((string)$cloneResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($cloneBody['cloned']);
            self::assertGreaterThan(0, (int)$cloneBody['uid']);
            self::assertSame('gitops-lead', $cloneBody['identifier']);
        } finally {
            $GLOBALS['BE_USER'] = $previousBeUser;
            @unlink($gitOpsFile);
            @rmdir($tmpDir);
        }
    }

    #[Test]
    public function flexFormOverridesAndFileFormRenderAndSubmitEndToEnd(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'phase2-flexform-file-form-key-1234567890123456';

        $tmpDir = sys_get_temp_dir() . '/formkit_p2_fe_' . bin2hex(random_bytes(4));
        mkdir($tmpDir, 0775, true);
        $gitOpsFile = $tmpDir . '/newsletter.formstudio.json';
        file_put_contents($gitOpsFile, json_encode([
            'title' => 'Newsletter Signup',
            'identifier' => 'newsletter-file',
            'schema' => [
                ['$formkit' => 'email', 'name' => 'subscriber', 'label' => 'Email', 'validation' => 'required|email'],
                ['$formkit' => 'html', 'name' => 'notice', 'innerHtml' => '<p>Raw Notice</p>'],
            ],
            'finishers' => [],
        ], JSON_THROW_ON_ERROR));

        try {
            $repository = $this->get(FormRepository::class);
            $registry = new FormDefinitionRegistry([
                new DatabaseFormProvider($repository),
                new FileFormProvider(schemaSanitizer: $this->get(SchemaSanitizer::class), extraPaths: [$tmpDir]),
            ]);

            $processor = new FormstudioSchemaProcessor(
                $repository,
                $this->get(SubmissionTokenService::class),
                $this->get(PageRenderer::class),
                $this->get(EventDispatcherInterface::class),
                $this->get(SchemaSanitizer::class),
                $this->get(ConnectionPool::class),
                $this->get(ValidationTranslator::class),
                $this->get(SchemaTranslationService::class),
                $this->get(OverrideParserService::class),
                $this->get(FormstudioSettingsService::class),
                $registry,
            );

            // Site Settings disables raw HTML nodes (`allowRawHtmlNodes: false`)
            $site = self::createStub(Site::class);
            $site->method('getSettings')->willReturn(SiteSettings::createFromSettingsTree([
                'formstudio' => [
                    'schema' => [
                        'allowRawHtmlNodes' => false,
                    ],
                ],
            ]));

            $request = (new ServerRequest('https://example.org/newsletter', 'GET'))
                ->withAttribute('site', $site);
            $cObj = $this->get(ContentObjectRenderer::class);
            $cObj->setRequest($request);

            $flexXml = <<<'XML'
<?xml version="1.0" encoding="utf-8" standalone="yes" ?>
<T3FlexForms>
    <data>
        <sheet index="sGeneral">
            <language index="lDEF">
                <field index="settings.general.formIdentifier">
                    <value index="vDEF">newsletter-file</value>
                </field>
                <field index="settings.general.thankYouHtml">
                    <value index="vDEF">&lt;p&gt;FlexForm Thank You!&lt;/p&gt;</value>
                </field>
            </language>
        </sheet>
    </data>
</T3FlexForms>
XML;

            $processed = $processor->process($cObj, [], [], [
                'data' => [
                    'uid' => 901,
                    'pid' => 1,
                    'tx_formstudio_form' => 0,
                    'tx_formstudio_overrides' => $flexXml,
                ],
            ]);

            $config = json_decode((string)$processed['formstudioConfig']['jsonAttributes'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('newsletter-file', $config['identifier']);
            self::assertSame('/_formstudio/token?formIdentifier=newsletter-file', $config['tokenEndpoint']);
            self::assertSame('<p>FlexForm Thank You!</p>', $config['overrides']['thankYouHtml']);
            // Site Settings `allowRawHtmlNodes: false` stripped the `$formkit: 'html'` node!
            self::assertCount(1, $config['schema']);
            self::assertSame('email', $config['schema'][0]['$formkit']);

            // Submit the file-based form via SubmissionController + Middleware using fresh token from tokenEndpoint!
            $controller = new SubmissionController(
                $repository,
                $this->get(SchemaValidator::class),
                $this->get(FinisherRunner::class),
                $this->get(SubmissionTokenService::class),
                $this->get(AltchaService::class),
                $this->get(FileUploadService::class),
                $this->get(SchemaSanitizer::class),
                $this->get(EventDispatcherInterface::class),
                null,
                null,
                $this->get(ValidationTranslator::class),
                $this->get(SchemaTranslationService::class),
                $this->get(FormstudioSettingsService::class),
                $this->get(SignedDownloadService::class),
                $this->get(ResourceFactory::class),
                $registry,
            );
            $middleware = new FormSubmissionMiddleware($controller);
            $fallback = self::createStub(RequestHandlerInterface::class);

            $tokenResp = $middleware->process(
                (new ServerRequest('https://example.org/_formstudio/token', 'GET'))
                    ->withQueryParams(['formIdentifier' => 'newsletter-file']),
                $fallback
            );
            self::assertSame(200, $tokenResp->getStatusCode());
            $token = (string)json_decode((string)$tokenResp->getBody(), true, 512, JSON_THROW_ON_ERROR)['csrfToken'];

            $submitResp = $middleware->process(
                (new ServerRequest('https://example.org/_formstudio/submit', 'POST'))
                    ->withBody((new StreamFactory())->createStream(json_encode([
                        'formUid' => 0,
                        'formIdentifier' => 'newsletter-file',
                        '_csrfToken' => $token,
                        'data' => ['subscriber' => 'ada@example.org'],
                    ], JSON_THROW_ON_ERROR))),
                $fallback
            );
            self::assertSame(200, $submitResp->getStatusCode());
            self::assertTrue(json_decode((string)$submitResp->getBody(), true, 512, JSON_THROW_ON_ERROR)['submitted']);
        } finally {
            @unlink($gitOpsFile);
            @rmdir($tmpDir);
        }
    }

    #[Test]
    public function privateFalUploadSignedDownloadEndpointAndSubmissionFileCleanupWorkEndToEnd(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'phase2-private-upload-download-key-9876543210';

        // 1. Non-public FAL storage upload produces empty publicUrl + stored fileUid
        $privateFile = self::createStub(File::class);
        $privateFile->method('exists')->willReturn(true);
        $privateFile->method('getUid')->willReturn(777);
        $privateFile->method('getName')->willReturn('secret-contract.pdf');
        $privateFile->method('getSize')->willReturn(24);
        $privateFile->method('getIdentifier')->willReturn('/formstudio_uploads/contracts/secret-contract.pdf');
        $privateFile->method('getMimeType')->willReturn('application/pdf');
        $privateFile->method('getContents')->willReturn("%PDF-1.4\nPrivate\n%%EOF\n");
        $privateFile->method('getForLocalProcessing')->willReturn('/tmp/secret-contract.pdf');

        $folder = self::createStub(Folder::class);
        $folder->method('hasFolder')->willReturn(true);
        $folder->method('getSubfolder')->willReturn($folder);

        $privateStorage = self::createStub(ResourceStorage::class);
        $privateStorage->method('isOnline')->willReturn(true);
        $privateStorage->method('isPublic')->willReturn(false);
        $privateStorage->method('getUid')->willReturn(2);
        $privateStorage->method('getRootLevelFolder')->willReturn($folder);
        $privateStorage->method('addFile')->willReturn($privateFile);

        $storageRepository = self::createStub(StorageRepository::class);
        $storageRepository->method('findByUid')->willReturn($privateStorage);

        $site = self::createStub(Site::class);
        $site->method('getSettings')->willReturn(SiteSettings::createFromSettingsTree([
            'formstudio' => [
                'uploads' => [
                    'storageUid' => 2,
                    'folderPath' => 'private_forms',
                ],
            ],
        ]));
        $uploadReq = (new ServerRequest('https://example.org/_formstudio/submit', 'POST'))
            ->withAttribute('site', $site);

        $uploadService = new FileUploadService(
            $storageRepository,
            $this->get(FormstudioSettingsService::class),
        );
        $stream = (new StreamFactory())->createStream("%PDF-1.4\nPrivate\n%%EOF\n");
        $uploadedFile = new UploadedFile($stream, $stream->getSize() ?? 0, UPLOAD_ERR_OK, 'secret-contract.pdf', 'application/pdf');
        $schema = [[
            '$formkit' => 'file',
            'name' => 'contract',
            'label' => 'Contract',
            'validation' => 'mime:application/pdf',
        ]];

        $prep = $uploadService->prepareUploadedFiles($schema, [], ['files' => ['contract' => [$uploadedFile]]], 'en', $uploadReq);
        self::assertSame([], $prep['errors']);
        $persisted = $uploadService->persistStagedFiles($prep['staged'], $prep['payload'], 'contracts', $uploadReq);
        self::assertCount(1, $persisted['storedFiles']);
        self::assertSame(777, $persisted['storedFiles'][0]['fileUid']);
        self::assertSame(2, $persisted['storedFiles'][0]['storageUid']);
        self::assertSame('', $persisted['storedFiles'][0]['publicUrl']);
        $uploadService->cleanupStagedFiles($prep['staged']);

        // 2. Signed download endpoint validates HMAC and streams private FAL file safely
        $deletedCount = 0;
        $deletableFile = $this->createMock(File::class);
        $deletableFile->method('exists')->willReturn(true);
        $deletableFile->method('getName')->willReturn('secret-contract.pdf');
        $deletableFile->method('getMimeType')->willReturn('application/pdf');
        $deletableFile->method('getContents')->willReturn("%PDF-1.4\nPrivate\n%%EOF\n");
        $deletableFile->expects($this->once())
            ->method('delete')
            ->willReturnCallback(static function () use (&$deletedCount): bool {
                $deletedCount++;
                return true;
            });

        $resourceFactory = self::createStub(ResourceFactory::class);
        $resourceFactory->method('getFileObject')->willReturn($deletableFile);

        $signedService = new SignedDownloadService(new HashService());
        $controller = new SubmissionController(
            $this->get(FormRepository::class),
            $this->get(SchemaValidator::class),
            $this->get(FinisherRunner::class),
            $this->get(SubmissionTokenService::class),
            $this->get(AltchaService::class),
            $uploadService,
            $this->get(SchemaSanitizer::class),
            $this->get(EventDispatcherInterface::class),
            null,
            null,
            $this->get(ValidationTranslator::class),
            $this->get(SchemaTranslationService::class),
            $this->get(FormstudioSettingsService::class),
            $signedService,
            $resourceFactory,
        );
        $middleware = new FormSubmissionMiddleware($controller);
        $fallback = self::createStub(RequestHandlerInterface::class);

        // Tampered signature -> 403
        $badDownload = $middleware->process(
            (new ServerRequest('https://example.org/_formstudio/download', 'GET'))
                ->withQueryParams(['file' => '777', 'exp' => (string)(time() + 300), 'sig' => 'forged']),
            $fallback
        );
        self::assertSame(403, $badDownload->getStatusCode());

        // Valid signed URL -> 200 attachment with nosniff & no-store
        $signedUrl = $signedService->createSignedDownloadUrl(777);
        parse_str((string)parse_url($signedUrl, PHP_URL_QUERY), $dlParams);
        $okDownload = $middleware->process(
            (new ServerRequest('https://example.org/_formstudio/download', 'GET'))
                ->withQueryParams($dlParams),
            $fallback
        );
        self::assertSame(200, $okDownload->getStatusCode());
        self::assertSame('application/pdf', $okDownload->getHeaderLine('Content-Type'));
        self::assertSame('nosniff', $okDownload->getHeaderLine('X-Content-Type-Options'));
        self::assertStringContainsString('attachment; filename="secret-contract.pdf"', $okDownload->getHeaderLine('Content-Disposition'));
        self::assertStringContainsString('no-store', $okDownload->getHeaderLine('Cache-Control'));
        self::assertSame("%PDF-1.4\nPrivate\n%%EOF\n", (string)$okDownload->getBody());

        // 3. Deleting submission automatically deletes linked FAL file!
        $repository = $this->get(FormRepository::class);
        $submissionUid = $repository->storeSubmission(1, 1, $persisted['payload'], 'hash', 30);
        $deleteRes = $repository->deleteSubmissionWithFiles($submissionUid, $this->get(PayloadCryptoService::class), $resourceFactory, true);
        self::assertSame(1, $deleteRes['deletedRows']);
        self::assertSame(1, $deleteRes['deletedFiles']);
        self::assertSame(1, $deletedCount);
    }
}
