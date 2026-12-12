<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Functional\Finisher;

use PHPUnit\Framework\Attributes\Test;
use Rzt\Formstudio\Controller\Backend\FormBuilderAjaxController;
use Rzt\Formstudio\Controller\Frontend\SubmissionController;
use Rzt\Formstudio\Domain\Repository\FormRepository;
use Rzt\Formstudio\Finisher\EmailFinisher;
use Rzt\Formstudio\Security\AltchaService;
use Rzt\Formstudio\Security\PayloadCryptoService;
use Rzt\Formstudio\Security\SubmissionTokenService;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Http\UploadedFile;
use TYPO3\CMS\Core\Mail\FluidEmail;
use TYPO3\CMS\Core\Mail\MailerInterface;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class FinisherAndSubmissionTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'formstudio',
    ];

    #[Test]
    public function submissionControllerEnforcesCsrfValidatesSavedSchemaAndExecutesFinishers(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'functional-test-encryption-key-for-hmac-verification-987654321';

        $repository = $this->get(FormRepository::class);
        $tokenService = $this->get(SubmissionTokenService::class);
        $submissionController = $this->get(SubmissionController::class);
        $connectionPool = $this->get(ConnectionPool::class);
        $streamFactory = new StreamFactory();

        $schema = [
            [
                '$formkit' => 'text',
                'name' => 'customer_name',
                'label' => 'Customer Name',
                'validation' => 'required|length:3,60',
            ],
            [
                '$formkit' => 'email',
                'name' => 'customer_email',
                'label' => 'Customer Email',
                'validation' => 'required|email',
            ],
        ];

        $finishers = [
            ['type' => 'database', 'retentionDays' => 14],
            ['type' => 'redirect', 'target' => 't3://page?uid=99'],
        ];

        $formUid = $repository->save([
            'pid' => 1,
            'title' => 'Customer Feedback',
            'identifier' => 'customer-feedback',
            'schema_json' => json_encode($schema, JSON_THROW_ON_ERROR),
            'finishers_json' => json_encode($finishers, JSON_THROW_ON_ERROR),
        ]);

        // 1. Forged CSRF token must return HTTP 403
        $forgedRequest = (new ServerRequest('https://example.com/_formstudio/submit', 'POST'))
            ->withBody($streamFactory->createStream(json_encode([
                'formUid' => $formUid,
                '_csrfToken' => 'invalid-token',
                'data' => [
                    'customer_name' => 'Alan Turing',
                    'customer_email' => 'alan@bletchley.uk',
                ],
            ], JSON_THROW_ON_ERROR)));

        $forgedResponse = $submissionController->handleSubmission($forgedRequest);
        self::assertSame(403, $forgedResponse->getStatusCode());

        // 2. Valid CSRF token + invalid field payload must return HTTP 422 with setErrors() structure
        $validToken = $tokenService->generateToken($formUid);

        $invalidPayloadRequest = (new ServerRequest('https://example.com/_formstudio/submit', 'POST'))
            ->withBody($streamFactory->createStream(json_encode([
                'formUid' => $formUid,
                '_csrfToken' => $validToken,
                'data' => [
                    'customer_name' => 'A',
                    'customer_email' => 'not-an-email',
                ],
            ], JSON_THROW_ON_ERROR)));

        $invalidResponse = $submissionController->handleSubmission($invalidPayloadRequest);
        self::assertSame(422, $invalidResponse->getStatusCode());
        $invalidBody = json_decode((string)$invalidResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($invalidBody['submitted']);
        self::assertArrayHasKey('customer_name', $invalidBody['errors']);
        self::assertArrayHasKey('customer_email', $invalidBody['errors']);

        // 3. Valid CSRF token + valid payload (with pageUid=35 where form is placed) must return HTTP 200
        $validPayloadRequest = (new ServerRequest(
            'https://example.com/_formstudio/submit',
            'POST',
            'php://input',
            [],
            ['REMOTE_ADDR' => '198.51.100.42']
        ))->withBody($streamFactory->createStream(json_encode([
            'formUid' => $formUid,
            'pageUid' => 35,
            '_csrfToken' => $validToken,
            'data' => [
                'customer_name' => 'Alan Turing',
                'customer_email' => 'alan@bletchley.uk',
            ],
        ], JSON_THROW_ON_ERROR)));

        $validResponse = $submissionController->handleSubmission($validPayloadRequest);
        self::assertSame(200, $validResponse->getStatusCode());
        $validBody = json_decode((string)$validResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($validBody['submitted']);
        self::assertSame('/?id=99', $validBody['redirectUrl']);

        // Verify DatabaseFinisher stored the sanitized payload on pageUid=35 (page where form was placed)
        $submissionRow = $connectionPool
            ->getConnectionForTable('tx_formstudio_domain_model_submission')
            ->select(['*'], 'tx_formstudio_domain_model_submission', ['form' => $formUid])
            ->fetchAssociative();

        self::assertIsArray($submissionRow);
        self::assertSame(35, (int)$submissionRow['pid']);
        $storedPayload = json_decode((string)$submissionRow['payload_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Alan Turing', $storedPayload['customer_name'] ?? null);
        self::assertSame('alan@bletchley.uk', $storedPayload['customer_email'] ?? null);
        self::assertNotEmpty($submissionRow['ip_hash']);
        self::assertGreaterThan(time(), (int)$submissionRow['retention_ttl']);

        // 4. Configured storagePid folder (e.g. t3://page?uid=120) overrides the page where the form is placed
        $folderFormUid = $repository->save([
            'pid' => 1,
            'title' => 'Folder Routed Form',
            'identifier' => 'folder-routed-form',
            'schema_json' => json_encode($schema, JSON_THROW_ON_ERROR),
            'finishers_json' => json_encode([
                ['type' => 'database', 'retentionDays' => 30, 'storagePid' => 't3://page?uid=120'],
            ], JSON_THROW_ON_ERROR),
        ]);
        $folderToken = $tokenService->generateToken($folderFormUid);
        $folderRequest = (new ServerRequest('https://example.com/_formstudio/submit', 'POST'))
            ->withBody($streamFactory->createStream(json_encode([
                'formUid' => $folderFormUid,
                'pageUid' => 35,
                '_csrfToken' => $folderToken,
                'data' => [
                    'customer_name' => 'Grace Hopper',
                    'customer_email' => 'grace@navy.mil',
                ],
            ], JSON_THROW_ON_ERROR)));

        $folderResponse = $submissionController->handleSubmission($folderRequest);
        self::assertSame(200, $folderResponse->getStatusCode());

        $folderSubmissionRow = $connectionPool
            ->getConnectionForTable('tx_formstudio_domain_model_submission')
            ->select(['*'], 'tx_formstudio_domain_model_submission', ['form' => $folderFormUid])
            ->fetchAssociative();

        self::assertIsArray($folderSubmissionRow);
        self::assertSame(120, (int)$folderSubmissionRow['pid']);
    }

    #[Test]
    public function purgeExpiredSubmissionsDeletesOnlyExpiredRecords(): void
    {
        $repository = $this->get(FormRepository::class);
        $connectionPool = $this->get(ConnectionPool::class);

        $expiredId = $repository->storeSubmission(1, 1, ['name' => 'Expired User'], 'hash1', 1);
        $activeId = $repository->storeSubmission(1, 1, ['name' => 'Active User'], 'hash2', 30);

        // Manually backdate the expired submission's retention_ttl to the past
        $submissionConnection = $connectionPool->getConnectionForTable('tx_formstudio_domain_model_submission');
        $submissionConnection->update(
            'tx_formstudio_domain_model_submission',
            ['retention_ttl' => time() - 3600],
            ['uid' => $expiredId]
        );

        $deletedCount = $repository->purgeExpiredSubmissions(time());
        self::assertSame(1, $deletedCount);

        $remainingRows = $submissionConnection
            ->select(['uid'], 'tx_formstudio_domain_model_submission')
            ->fetchAllAssociative();

        self::assertCount(1, $remainingRows);
        self::assertSame($activeId, (int)$remainingRows[0]['uid']);
    }

    #[Test]
    public function multipartFileUploadAndAltchaSubmissionPersistsFileAndRejectsReplay(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'functional-test-encryption-key-altcha-upload-1234567890';

        $repository = $this->get(FormRepository::class);
        $tokenService = $this->get(SubmissionTokenService::class);
        $altchaService = $this->get(AltchaService::class);
        $submissionController = $this->get(SubmissionController::class);
        $connectionPool = $this->get(ConnectionPool::class);
        $streamFactory = new StreamFactory();

        $schema = [
            [
                '$formkit' => 'text',
                'name' => 'applicant_name',
                'label' => 'Applicant Name',
                'validation' => 'required',
            ],
            [
                '$formkit' => 'file',
                'name' => 'cv_document',
                'label' => 'CV Document',
                'validation' => 'required|mime:application/pdf',
                'maxSize' => 50000,
            ],
            [
                '$formkit' => 'altcha',
                'name' => 'security_check',
                'label' => 'Security Verification',
                'validation' => 'required|altcha',
            ],
        ];

        $formUid = $repository->save([
            'pid' => 1,
            'title' => 'Job Application',
            'identifier' => 'job-application',
            'schema_json' => json_encode($schema, JSON_THROW_ON_ERROR),
            'finishers_json' => json_encode([
                ['type' => 'database', 'retentionDays' => 30, 'storagePid' => 't3://page?uid=88'],
            ], JSON_THROW_ON_ERROR),
        ]);

        // 1. Request ALTCHA challenge via controller and solve it
        $challengeResponse = $submissionController->handleChallengeRequest();
        self::assertSame(200, $challengeResponse->getStatusCode());
        $challengeData = json_decode((string)$challengeResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $solvedAltcha = $altchaService->solveChallenge($challengeData);
        $csrfToken = $tokenService->generateToken($formUid);

        // 2. Spoofed PDF containing shell script must return HTTP 422
        $spoofStream = $streamFactory->createStream("#!/bin/bash\nwhoami\n");
        $spoofUpload = new UploadedFile($spoofStream, $spoofStream->getSize() ?? 0, UPLOAD_ERR_OK, 'fake.pdf', 'application/pdf');
        $spoofRequest = (new ServerRequest(
            'https://example.com/_formstudio/submit',
            'POST',
            'php://input',
            ['Content-Type' => 'multipart/form-data; boundary=test'],
            ['REMOTE_ADDR' => '198.51.100.77']
        ))
            ->withParsedBody([
                'formUid' => (string)$formUid,
                'pageUid' => '35',
                '_csrfToken' => $csrfToken,
                'data' => json_encode([
                    'applicant_name' => 'Ada Lovelace',
                    'security_check' => 'invalid-altcha',
                ], JSON_THROW_ON_ERROR),
            ])
            ->withUploadedFiles(['files' => ['cv_document' => [$spoofUpload]]]);

        $spoofResponse = $submissionController->handleSubmission($spoofRequest);
        self::assertSame(422, $spoofResponse->getStatusCode());
        $spoofBody = json_decode((string)$spoofResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('cv_document', $spoofBody['errors']);
        self::assertArrayHasKey('security_check', $spoofBody['errors']);

        // 3. Valid PDF + valid solved ALTCHA succeeds and stores file metadata in Folder 88
        $pdfStream = $streamFactory->createStream("%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF\n");
        $pdfUpload = new UploadedFile($pdfStream, $pdfStream->getSize() ?? 0, UPLOAD_ERR_OK, 'ada-cv.pdf', 'application/pdf');
        $validRequest = (new ServerRequest(
            'https://example.com/_formstudio/submit',
            'POST',
            'php://input',
            ['Content-Type' => 'multipart/form-data; boundary=test'],
            ['REMOTE_ADDR' => '198.51.100.77']
        ))
            ->withParsedBody([
                'formUid' => (string)$formUid,
                'pageUid' => '35',
                '_csrfToken' => $csrfToken,
                'data' => json_encode([
                    'applicant_name' => 'Ada Lovelace',
                    'security_check' => $solvedAltcha,
                ], JSON_THROW_ON_ERROR),
            ])
            ->withUploadedFiles(['files' => ['cv_document' => [$pdfUpload]]]);

        $validResponse = $submissionController->handleSubmission($validRequest);
        self::assertSame(200, $validResponse->getStatusCode());

        $row = $connectionPool
            ->getConnectionForTable('tx_formstudio_domain_model_submission')
            ->select(['*'], 'tx_formstudio_domain_model_submission', ['form' => $formUid])
            ->fetchAssociative();

        self::assertIsArray($row);
        self::assertSame(88, (int)$row['pid']);
        $storedPayload = json_decode((string)$row['payload_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($storedPayload['cv_document'] ?? null);
        self::assertSame('ada-cv.pdf', $storedPayload['cv_document'][0]['name'] ?? null);
        self::assertSame('application/pdf', $storedPayload['cv_document'][0]['mime'] ?? null);
        self::assertArrayNotHasKey('tmp_name', $storedPayload['cv_document'][0]);

        // 4. Replaying the exact same ALTCHA solution MUST be rejected with HTTP 422
        $pdfStream2 = $streamFactory->createStream("%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF\n");
        $pdfUpload2 = new UploadedFile($pdfStream2, $pdfStream2->getSize() ?? 0, UPLOAD_ERR_OK, 'ada-cv-2.pdf', 'application/pdf');
        $replayRequest = (new ServerRequest(
            'https://example.com/_formstudio/submit',
            'POST',
            'php://input',
            ['Content-Type' => 'multipart/form-data; boundary=test'],
            ['REMOTE_ADDR' => '198.51.100.77']
        ))
            ->withParsedBody([
                'formUid' => (string)$formUid,
                'pageUid' => '35',
                '_csrfToken' => $csrfToken,
                'data' => json_encode([
                    'applicant_name' => 'Ada Lovelace',
                    'security_check' => $solvedAltcha,
                ], JSON_THROW_ON_ERROR),
            ])
            ->withUploadedFiles(['files' => ['cv_document' => [$pdfUpload2]]]);

        $replayResponse = $submissionController->handleSubmission($replayRequest);
        self::assertSame(422, $replayResponse->getStatusCode());
        $replayBody = json_decode((string)$replayResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('security_check', $replayBody['errors']);
    }

    #[Test]
    public function encryptedSubmissionsAreDecryptedInBackendManagerExportedSafelyAndErased(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'functional-test-aes256-gcm-key-9876543210abcdef';

        $repository = $this->get(FormRepository::class);
        $tokenService = $this->get(SubmissionTokenService::class);
        $submissionController = $this->get(SubmissionController::class);
        $ajaxController = $this->get(FormBuilderAjaxController::class);
        $cryptoService = $this->get(PayloadCryptoService::class);
        $connectionPool = $this->get(ConnectionPool::class);
        $streamFactory = new StreamFactory();

        $schema = [
            ['$formkit' => 'text', 'name' => 'full_name', 'label' => 'Full Name', 'validation' => 'required'],
            ['$formkit' => 'text', 'name' => 'formula_note', 'label' => 'Note'],
        ];

        $formUid = $repository->save([
            'pid' => 1,
            'title' => 'Encrypted HR Form',
            'identifier' => 'encrypted-hr-form',
            'schema_json' => json_encode($schema, JSON_THROW_ON_ERROR),
            'finishers_json' => json_encode([
                ['type' => 'database', 'retentionDays' => 30, 'storagePid' => '55', 'encryptPayload' => true],
            ], JSON_THROW_ON_ERROR),
        ]);

        $token = $tokenService->generateToken($formUid);
        $submitReq = (new ServerRequest('https://example.com/_formstudio/submit', 'POST'))
            ->withBody($streamFactory->createStream(json_encode([
                'formUid' => $formUid,
                'pageUid' => 35,
                '_csrfToken' => $token,
                'data' => [
                    'full_name' => 'Confidential Candidate',
                    'formula_note' => '=SUM(1+1)',
                ],
            ], JSON_THROW_ON_ERROR)));

        $submitRes = $submissionController->handleSubmission($submitReq);
        self::assertSame(200, $submitRes->getStatusCode());

        // Raw database value MUST be AES-256-GCM encrypted
        $rawRow = $connectionPool
            ->getConnectionForTable('tx_formstudio_domain_model_submission')
            ->select(['uid', 'pid', 'payload_json'], 'tx_formstudio_domain_model_submission', ['form' => $formUid])
            ->fetchAssociative();

        self::assertIsArray($rawRow);
        self::assertSame(55, (int)$rawRow['pid']);
        self::assertTrue($cryptoService->isEncrypted((string)$rawRow['payload_json']));
        self::assertStringNotContainsString('Confidential Candidate', (string)$rawRow['payload_json']);

        $submissionUid = (int)$rawRow['uid'];

        // Authenticate mock admin BE_USER for backend AJAX controller
        $beUser = self::createStub(BackendUserAuthentication::class);
        $beUser->method('isAdmin')->willReturn(true);
        $previousBeUser = $GLOBALS['BE_USER'] ?? null;
        $GLOBALS['BE_USER'] = $beUser;

        try {
            // 1. List submissions transparently decrypts the payload
            $listReq = (new ServerRequest('https://example.com/typo3/ajax/formstudio/submissions/list', 'GET'))
                ->withQueryParams(['formUid' => (string)$formUid]);
            $listRes = $ajaxController->listSubmissionsAction($listReq);
            self::assertSame(200, $listRes->getStatusCode());
            $listBody = json_decode((string)$listRes->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(1, $listBody['total']);
            self::assertTrue($listBody['submissions'][0]['encrypted']);
            self::assertSame('Confidential Candidate', $listBody['submissions'][0]['flatFields']['full_name'] ?? null);

            // 2. CSV export decrypts and neutralizes spreadsheet formula injection
            $csvReq = (new ServerRequest('https://example.com/typo3/ajax/formstudio/submissions/export', 'GET'))
                ->withQueryParams(['formUid' => (string)$formUid, 'format' => 'csv']);
            $csvRes = $ajaxController->exportSubmissionsAction($csvReq);
            self::assertSame(200, $csvRes->getStatusCode());
            self::assertStringContainsString('text/csv', $csvRes->getHeaderLine('Content-Type'));
            $csvBody = (string)$csvRes->getBody();
            self::assertStringContainsString('Confidential Candidate', $csvBody);
            self::assertStringContainsString("'=SUM(1+1)", $csvBody);

            // 3. GDPR Delete permanently erases the submission
            $delReq = (new ServerRequest('https://example.com/typo3/ajax/formstudio/submissions/delete', 'POST'))
                ->withBody($streamFactory->createStream(json_encode(['uid' => $submissionUid], JSON_THROW_ON_ERROR)));
            $delRes = $ajaxController->deleteSubmissionAction($delReq);
            self::assertSame(200, $delRes->getStatusCode());
            $delBody = json_decode((string)$delRes->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($delBody['deleted']);

            $remaining = $connectionPool
                ->getConnectionForTable('tx_formstudio_domain_model_submission')
                ->select(['uid'], 'tx_formstudio_domain_model_submission', ['uid' => $submissionUid])
                ->fetchAssociative();
            self::assertFalse($remaining);
        } finally {
            $GLOBALS['BE_USER'] = $previousBeUser;
        }
    }

    #[Test]
    public function contentElementOverridesAndGermanLocaleValidationWorkEndToEnd(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'functional-test-overrides-i18n-key-1234567890';

        $repository = $this->get(FormRepository::class);
        $tokenService = $this->get(SubmissionTokenService::class);
        $submissionController = $this->get(SubmissionController::class);
        $connectionPool = $this->get(ConnectionPool::class);
        $streamFactory = new StreamFactory();

        $schema = [
            ['$formkit' => 'text', 'name' => 'full_name', 'label' => 'Vollständiger Name', 'validation' => 'required'],
            [
                '$formkit' => 'select',
                'name' => 'topic',
                'label' => 'Thema',
                'options' => [
                    ['label' => 'Studium', 'value' => 'study'],
                    ['label' => 'Forschung', 'value' => 'research'],
                ],
                'validation' => 'required',
            ],
        ];

        $formUid = $repository->save([
            'pid' => 1,
            'title' => 'Kontaktformular',
            'identifier' => 'kontakt-de',
            'schema_json' => json_encode($schema, JSON_THROW_ON_ERROR),
            'finishers_json' => json_encode([
                ['type' => 'database', 'retentionDays' => 30, 'storagePid' => '10'],
                ['type' => 'redirect', 'target' => 't3://page?uid=10'],
            ], JSON_THROW_ON_ERROR),
        ]);

        // Create a tt_content placement with page-specific finisher overrides
        $contentConn = $connectionPool->getConnectionForTable('tt_content');
        $contentConn->insert('tt_content', [
            'pid' => 35,
            'CType' => 'formstudio_form',
            'header' => 'Override Placement',
            'tx_formstudio_form' => $formUid,
            'tx_formstudio_overrides' => json_encode([
                'database' => ['storagePid' => '77'],
                'redirect' => ['target' => 't3://page?uid=150'],
            ], JSON_THROW_ON_ERROR),
        ]);
        $ceUid = (int)$contentConn->lastInsertId();

        $token = $tokenService->generateToken($formUid);

        // 1. Invalid submission in German returns German error messages + rejects forged select option
        $invalidReq = (new ServerRequest('https://example.com/_formstudio/submit', 'POST'))
            ->withBody($streamFactory->createStream(json_encode([
                'formUid' => $formUid,
                'pageUid' => 35,
                'contentElementUid' => $ceUid,
                'locale' => 'de',
                '_csrfToken' => $token,
                'data' => [
                    'full_name' => '',
                    'topic' => 'forged_value',
                ],
            ], JSON_THROW_ON_ERROR)));

        $invalidRes = $submissionController->handleSubmission($invalidReq);
        self::assertSame(422, $invalidRes->getStatusCode());
        $invalidBody = json_decode((string)$invalidRes->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['Vollständiger Name ist ein Pflichtfeld.'], $invalidBody['errors']['full_name']);
        self::assertSame(['Thema enthält eine ungültige Auswahl.'], $invalidBody['errors']['topic']);

        // 2. Valid submission applies trusted DB overrides (storagePid=77, redirect=/?id=150)
        $validReq = (new ServerRequest('https://example.com/_formstudio/submit', 'POST'))
            ->withBody($streamFactory->createStream(json_encode([
                'formUid' => $formUid,
                'pageUid' => 35,
                'contentElementUid' => $ceUid,
                'locale' => 'de',
                '_csrfToken' => $token,
                'data' => [
                    'full_name' => 'Max Mustermann',
                    'topic' => 'study',
                ],
            ], JSON_THROW_ON_ERROR)));

        $validRes = $submissionController->handleSubmission($validReq);
        self::assertSame(200, $validRes->getStatusCode());
        $validBody = json_decode((string)$validRes->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('/?id=150', $validBody['redirectUrl']);

        $storedRow = $connectionPool
            ->getConnectionForTable('tx_formstudio_domain_model_submission')
            ->select(['pid'], 'tx_formstudio_domain_model_submission', ['form' => $formUid])
            ->fetchAssociative();

        self::assertIsArray($storedRow);
        self::assertSame(77, (int)$storedRow['pid']);
    }

    #[Test]
    public function phase0EndToEndSecurityInvariantsHoldForSubmissionsSchemaEndpointAndBackendRbac(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'functional-test-phase0-security-key-1234567890abcdef';

        $repository = $this->get(FormRepository::class);
        $tokenService = $this->get(SubmissionTokenService::class);
        $altchaService = $this->get(AltchaService::class);
        $submissionController = $this->get(SubmissionController::class);
        $ajaxController = $this->get(FormBuilderAjaxController::class);
        $connectionPool = $this->get(ConnectionPool::class);
        $streamFactory = new StreamFactory();

        // 1. Multi-step form with ALTCHA + special chars preserving raw UTF-8 + response hiding finisher results
        $schema = [
            [
                '$formkit' => 'multi-step',
                'name' => 'wizard',
                'children' => [
                    [
                        '$formkit' => 'step',
                        'name' => 'step_1',
                        'children' => [
                            ['$formkit' => 'text', 'name' => 'company', 'label' => 'Company', 'validation' => 'required'],
                            ['$formkit' => 'email', 'name' => 'email', 'label' => 'Email', 'validation' => 'required|email'],
                            ['$formkit' => 'altcha', 'name' => 'bot_check', 'label' => 'Bot Check', 'validation' => 'required|altcha'],
                        ],
                    ],
                ],
            ],
        ];

        $formUid = $repository->save([
            'pid' => 42,
            'title' => 'Multi-Step Security Form',
            'identifier' => 'multi-step-security',
            'schema_json' => json_encode($schema, JSON_THROW_ON_ERROR),
            'finishers_json' => json_encode([
                ['type' => 'database', 'retentionDays' => 30, 'storagePid' => '42'],
            ], JSON_THROW_ON_ERROR),
        ]);

        // Unmounted form must NOT be exposed by GET /_formstudio/schema
        $schemaReq = (new ServerRequest('https://example.org/_formstudio/schema', 'GET', 'php://input', [], ['REMOTE_ADDR' => '198.51.100.88']))
            ->withQueryParams(['formUid' => (string)$formUid]);
        self::assertSame(404, $submissionController->handleSchemaRequest($schemaReq)->getStatusCode());

        // Mount on an fe_group-restricted tt_content element (group 5) -> still 404 for anonymous
        $contentConn = $connectionPool->getConnectionForTable('tt_content');
        $contentConn->insert('tt_content', [
            'pid' => 42,
            'CType' => 'formstudio_form',
            'header' => 'VIP Only Form',
            'fe_group' => '5',
            'tx_formstudio_form' => $formUid,
            'tx_formstudio_overrides' => json_encode(['database' => ['storagePid' => '999']], JSON_THROW_ON_ERROR),
        ]);
        $vipCeUid = (int)$contentConn->lastInsertId();
        self::assertSame(404, $submissionController->handleSchemaRequest($schemaReq)->getStatusCode());

        // Solve ALTCHA once: first submit fails on invalid email (422) -> ALTCHA must NOT be burned
        $challengeData = json_decode((string)$submissionController->handleChallengeRequest()->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $solvedAltcha = $altchaService->solveChallenge($challengeData);
        $csrfToken = $tokenService->generateToken($formUid);

        $firstTry = (new ServerRequest('https://example.org/_formstudio/submit', 'POST', 'php://input', [], ['REMOTE_ADDR' => '198.51.100.89']))
            ->withBody($streamFactory->createStream(json_encode([
                'formUid' => $formUid,
                'contentElementUid' => $vipCeUid,
                '_csrfToken' => $csrfToken,
                'data' => [
                    'wizard' => [
                        'step_1' => [
                            'company' => "O'Brien & Co <Partners>",
                            'email' => 'bad-email',
                            'bot_check' => $solvedAltcha,
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR)));
        $firstRes = $submissionController->handleSubmission($firstTry);
        self::assertSame(422, $firstRes->getStatusCode());
        $firstBody = json_decode((string)$firstRes->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('wizard.step_1.email', $firstBody['errors']);
        self::assertArrayNotHasKey('wizard.step_1.bot_check', $firstBody['errors']);

        // Second submit with fixed email + SAME ALTCHA token succeeds (200), ignores VIP override, strips injected keys & altcha, omits raw results
        $secondTry = (new ServerRequest('https://example.org/_formstudio/submit', 'POST', 'php://input', [], ['REMOTE_ADDR' => '198.51.100.89']))
            ->withBody($streamFactory->createStream(json_encode([
                'formUid' => $formUid,
                'contentElementUid' => $vipCeUid,
                '_csrfToken' => $csrfToken,
                'data' => [
                    'wizard' => [
                        'step_1' => [
                            'company' => "O'Brien & Co <Partners>",
                            'email' => 'ada@example.org',
                            'bot_check' => $solvedAltcha,
                        ],
                    ],
                    'injected_extra' => 'must_not_be_stored',
                ],
            ], JSON_THROW_ON_ERROR)));
        $secondRes = $submissionController->handleSubmission($secondTry);
        self::assertSame(200, $secondRes->getStatusCode());
        $secondBody = json_decode((string)$secondRes->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($secondBody['submitted']);
        self::assertArrayNotHasKey('results', $secondBody);

        // Verify stored DB row: pid=42 (VIP override 999 blocked!), raw UTF-8 preserved (not double-encoded), injected key & altcha stripped
        $storedRow = $connectionPool
            ->getConnectionForTable('tx_formstudio_domain_model_submission')
            ->select(['uid', 'pid', 'payload_json'], 'tx_formstudio_domain_model_submission', ['form' => $formUid])
            ->fetchAssociative();
        self::assertIsArray($storedRow);
        self::assertSame(42, (int)$storedRow['pid']);
        $storedPayload = json_decode((string)$storedRow['payload_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame("O'Brien & Co <Partners>", $storedPayload['wizard']['step_1']['company'] ?? null);
        self::assertArrayNotHasKey('bot_check', $storedPayload['wizard']['step_1']);
        self::assertArrayNotHasKey('injected_extra', $storedPayload);

        // Third submit replaying the consumed ALTCHA MUST fail with 422
        $replayRes = $submissionController->handleSubmission($secondTry);
        self::assertSame(422, $replayRes->getStatusCode());

        // 2. Backend AJAX Controller: rejects $el XSS schema (422) and blocks non-admin without table/page perms (403)
        $previousBeUser = $GLOBALS['BE_USER'] ?? null;
        try {
            $adminUser = self::createStub(BackendUserAuthentication::class);
            $adminUser->method('isAdmin')->willReturn(true);
            $GLOBALS['BE_USER'] = $adminUser;

            $xssSaveReq = (new ServerRequest('https://example.org/typo3/ajax/formstudio/schema/save', 'POST'))
                ->withBody($streamFactory->createStream(json_encode([
                    'title' => 'XSS Attempt',
                    'identifier' => 'xss-attempt',
                    'schema' => [
                        ['$el' => 'script', 'children' => 'alert(1)'],
                    ],
                ], JSON_THROW_ON_ERROR)));
            self::assertSame(422, $ajaxController->saveAction($xssSaveReq)->getStatusCode());

            // Non-admin user with module access ONLY (no table permissions) -> 403 on load/listSubmissions/deleteSubmission
            $limitedUser = self::createStub(BackendUserAuthentication::class);
            $limitedUser->method('isAdmin')->willReturn(false);
            $limitedUser->method('check')->willReturnCallback(
                static fn(string $type, string $value): bool => $type === 'modules' && $value === 'web_formstudio'
            );
            $GLOBALS['BE_USER'] = $limitedUser;

            $loadReq = (new ServerRequest('https://example.org/typo3/ajax/formstudio/schema/load', 'GET'))
                ->withQueryParams(['uid' => (string)$formUid]);
            self::assertSame(403, $ajaxController->loadAction($loadReq)->getStatusCode());

            $subListReq = new ServerRequest('https://example.org/typo3/ajax/formstudio/submissions/list', 'GET');
            self::assertSame(403, $ajaxController->listSubmissionsAction($subListReq)->getStatusCode());

            $subDelReq = (new ServerRequest('https://example.org/typo3/ajax/formstudio/submissions/delete', 'POST'))
                ->withBody($streamFactory->createStream(json_encode(['uid' => (int)$storedRow['uid']], JSON_THROW_ON_ERROR)));
            self::assertSame(403, $ajaxController->deleteSubmissionAction($subDelReq)->getStatusCode());
        } finally {
            $GLOBALS['BE_USER'] = $previousBeUser;
        }
    }

    #[Test]
    public function emailFinisherHardeningBlocksAutoResponderUploadBounceAndCcCommaInjectionAndHandlesErrors(): void
    {
        $sentEmails = [];
        $mailer = self::createStub(MailerInterface::class);
        $mailer->method('send')->willReturnCallback(static function (object $email) use (&$sentEmails): void {
            $sentEmails[] = $email;
        });

        $previousDefaultFrom = $GLOBALS['TYPO3_CONF_VARS']['MAIL']['defaultMailFromAddress'] ?? null;
        $GLOBALS['TYPO3_CONF_VARS']['MAIL']['defaultMailFromAddress'] = 'forms@company.example.org';

        try {
            $finisher = new EmailFinisher($mailer);
            $request = new ServerRequest('https://example.org/_formstudio/submit', 'POST');

            $tmpAttachment = tempnam(sys_get_temp_dir(), 'fk_mail_func_');
            self::assertIsString($tmpAttachment);
            file_put_contents($tmpAttachment, 'hello');

            try {
                $res = $finisher->execute(
                    [
                        'type' => 'email',
                        'recipientAddress' => '{email}',
                        'ccAddress' => '{cc_field}',
                        'subject' => 'Thanks {name}',
                    ],
                    [
                        'uid' => 1,
                        'title' => 'Contact',
                        '_uploadedFiles' => [
                            ['localPath' => $tmpAttachment, 'name' => 'cv.pdf', 'mime' => 'application/pdf'],
                        ],
                    ],
                    [
                        'name' => 'Ada',
                        'email' => 'ada@example.org',
                        'cc_field' => 'victim1@example.org, victim2@example.org',
                    ],
                    $request
                );

                self::assertTrue($res['sent']);
                self::assertSame(0, $res['attachmentsCount']);
                self::assertCount(1, $sentEmails);
                self::assertInstanceOf(FluidEmail::class, $sentEmails[0]);
                self::assertSame('forms@company.example.org', $sentEmails[0]->getFrom()[0]->getAddress());
                self::assertSame([], $sentEmails[0]->getCc());
            } finally {
                @unlink($tmpAttachment);
            }

            $failingMailer = self::createStub(MailerInterface::class);
            $failingMailer->method('send')->willThrowException(new \RuntimeException('SMTP down'));
            $failingFinisher = new EmailFinisher($failingMailer);
            $failRes = $failingFinisher->execute(
                ['type' => 'email', 'recipientAddress' => 'admin@example.org'],
                ['uid' => 1, 'title' => 'Contact'],
                ['name' => 'Ada'],
                $request
            );
            self::assertFalse($failRes['sent']);
            self::assertSame('Email delivery failed', $failRes['reason']);
        } finally {
            $GLOBALS['TYPO3_CONF_VARS']['MAIL']['defaultMailFromAddress'] = $previousDefaultFrom;
        }
    }
}
