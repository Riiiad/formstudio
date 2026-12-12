<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Functional\MultiStep;

use PHPUnit\Framework\Attributes\Test;
use Rzt\Formstudio\Controller\Frontend\SubmissionController;
use Rzt\Formstudio\Domain\Repository\FormRepository;
use Rzt\Formstudio\Finisher\EmailFinisher;
use Rzt\Formstudio\Security\SubmissionTokenService;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Http\UploadedFile;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Submits nested multi-step payloads (as the frontend sends them: values nested by multi-step / step name,
 * files as `files[application_steps.role_documents.resume_pdf][]`) for the "Job Application" reference form.
 *
 * The schema fixture is generated from the `job_application` template in Build/src/utils/formTemplates.ts,
 * see Tests/Functional/Fixtures/Forms/job-application.json (`_source`).
 */
final class JobApplicationMultiStepTest extends FunctionalTestCase
{
    private const TABLE = 'tx_formstudio_domain_model_submission';
    private const PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF\n";

    protected array $testExtensionsToLoad = [
        'formstudio',
    ];

    #[Test]
    public function validNestedPayloadWithPdfIsStoredWithNestedValuesAndFileDescriptor(): void
    {
        $formUid = $this->createJobApplicationForm();

        $response = $this->submit($formUid, $this->validData(), $this->pdfUpload('ada-cv.pdf'));

        self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        self::assertTrue($this->decode($response)['submitted']);

        $stored = $this->storedPayload($formUid);
        $steps = $stored['application_steps'] ?? null;
        self::assertIsArray($steps, 'Values must stay nested under the multi-step name.');
        self::assertSame('Ada Lovelace', $steps['personal_info']['applicant_name'] ?? null);
        self::assertSame('ada@example.org', $steps['personal_info']['applicant_email'] ?? null);
        self::assertSame('+49 123 456789', $steps['personal_info']['applicant_phone'] ?? null);
        self::assertSame('backend', $steps['role_documents']['position'] ?? null);
        self::assertSame('2027-01-15', $steps['role_documents']['earliest_start_date'] ?? null);
        self::assertSame('Hello', $steps['role_documents']['cover_note'] ?? null);

        $file = $steps['role_documents']['resume_pdf'][0] ?? null;
        self::assertIsArray($file, 'The file field inside a step must be replaced by its stored-file descriptor.');
        self::assertSame('ada-cv.pdf', $file['name'] ?? null);
        self::assertSame('application/pdf', $file['mime'] ?? null);
        self::assertArrayNotHasKey('tmp_name', $file);
    }

    #[Test]
    public function missingRequiredFieldInSecondStepIsRejectedWithNestedFieldPath(): void
    {
        $formUid = $this->createJobApplicationForm();
        $data = $this->validData();
        unset($data['application_steps']['role_documents']['position']);

        $response = $this->submit($formUid, $data, null);

        self::assertSame(422, $response->getStatusCode());
        $body = $this->decode($response);
        self::assertFalse($body['submitted']);
        self::assertArrayHasKey('application_steps.role_documents.position', $body['errors']);
        self::assertArrayNotHasKey('application_steps.personal_info.applicant_name', $body['errors']);
        self::assertSame(0, $this->submissionCount($formUid), 'A rejected submission must not be stored.');
    }

    #[Test]
    public function missingRequiredFieldInFirstStepAndInvalidEmailAreReportedTogether(): void
    {
        $formUid = $this->createJobApplicationForm();
        $data = $this->validData();
        unset($data['application_steps']['personal_info']['applicant_name']);
        $data['application_steps']['personal_info']['applicant_email'] = 'not-an-email';

        $response = $this->submit($formUid, $data, null);

        self::assertSame(422, $response->getStatusCode());
        $errors = $this->decode($response)['errors'];
        self::assertArrayHasKey('application_steps.personal_info.applicant_name', $errors);
        self::assertArrayHasKey('application_steps.personal_info.applicant_email', $errors);
    }

    #[Test]
    public function unknownKeysAtEveryLevelAreStrippedBeforeStorage(): void
    {
        $formUid = $this->createJobApplicationForm();
        $data = $this->validData();
        $data['evil_root'] = 'x';
        $data['application_steps']['evil_step'] = ['a' => 'b'];
        $data['application_steps']['personal_info']['evil_field'] = '<script>alert(1)</script>';
        $data['application_steps']['role_documents']['isAdmin'] = true;

        $response = $this->submit($formUid, $data, $this->pdfUpload('cv.pdf'));

        self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        $stored = $this->storedPayload($formUid);
        self::assertArrayNotHasKey('evil_root', $stored);
        self::assertArrayNotHasKey('evil_step', $stored['application_steps']);
        self::assertArrayNotHasKey('evil_field', $stored['application_steps']['personal_info']);
        self::assertArrayNotHasKey('isAdmin', $stored['application_steps']['role_documents']);
        self::assertSame(['application_steps'], array_keys($stored));
    }

    #[Test]
    public function spoofedPdfInsideAStepIsRejectedWithTheNestedFilePath(): void
    {
        $formUid = $this->createJobApplicationForm();
        $fake = new UploadedFile((new StreamFactory())->createStream("#!/bin/bash\nwhoami\n"), 20, UPLOAD_ERR_OK, 'fake.pdf', 'application/pdf');

        $response = $this->submit($formUid, $this->validData(), $fake);

        self::assertSame(422, $response->getStatusCode());
        self::assertArrayHasKey('application_steps.role_documents.resume_pdf', $this->decode($response)['errors']);
        self::assertSame(0, $this->submissionCount($formUid));
    }

    #[Test]
    public function clientSuppliedFileDescriptorWithoutRealUploadIsDiscarded(): void
    {
        $formUid = $this->createJobApplicationForm();
        $data = $this->validData();
        $data['application_steps']['role_documents']['resume_pdf'] = [['name' => 'etc-passwd.pdf', 'tmp_name' => '/etc/passwd', 'mime' => 'application/pdf']];

        $response = $this->submit($formUid, $data, null);

        self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        $stored = $this->storedPayload($formUid);
        self::assertStringNotContainsString('etc-passwd', json_encode($stored, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('/etc/passwd', json_encode($stored, JSON_THROW_ON_ERROR));
    }

    /**
     * Regression: the template's e-mail finisher used `{personal_info.applicant_email}` / `{role_documents.position}`
     * which do not exist in the nested payload (the multi-step name is part of the path) and resolved to an empty
     * subject and reply-to address. Placeholders must use the full path, exactly as in the shipped template.
     */
    #[Test]
    public function templateEmailPlaceholdersResolveAgainstTheNestedPayload(): void
    {
        $templateSource = (string)file_get_contents(dirname(__DIR__, 3) . '/Build/src/utils/formTemplates.ts');
        self::assertSame(1, preg_match("/replyToAddress: '(\{[^']+\})',\s*subject: '([^']+)'/", $templateSource, $m, 0, (int)strpos($templateSource, "id: 'job_application'")));
        [, $replyToTemplate, $subjectTemplate] = $m;

        $payload = $this->validData();
        $finisher = $this->get(EmailFinisher::class);

        self::assertSame('ada@example.org', $finisher->resolvePlaceholders($replyToTemplate, $payload, 'Job Application Form', '', true));
        self::assertSame('New Application: backend', $finisher->resolvePlaceholders($subjectTemplate, $payload, 'Job Application Form'));
    }

    /**
     * @return array<string, mixed>
     */
    private function validData(): array
    {
        return [
            'application_steps' => [
                'personal_info' => [
                    'applicant_name' => 'Ada Lovelace',
                    'applicant_email' => 'ada@example.org',
                    'applicant_phone' => '+49 123 456789',
                ],
                'role_documents' => [
                    'position' => 'backend',
                    'earliest_start_date' => '2027-01-15',
                    'resume_pdf' => [],
                    'cover_note' => 'Hello',
                ],
            ],
        ];
    }

    private function pdfUpload(string $name): UploadedFile
    {
        $stream = (new StreamFactory())->createStream(self::PDF);

        return new UploadedFile($stream, $stream->getSize() ?? 0, UPLOAD_ERR_OK, $name, 'application/pdf');
    }

    private function createJobApplicationForm(): int
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'functional-test-multistep-key-0123456789abcdef';
        $definition = json_decode(
            (string)file_get_contents(__DIR__ . '/../Fixtures/Forms/job-application.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        return $this->get(FormRepository::class)->save([
            'pid' => 1,
            'title' => $definition['title'],
            'identifier' => $definition['identifier'],
            'schema_json' => json_encode($definition['schema'], JSON_THROW_ON_ERROR),
            'finishers_json' => json_encode($definition['finishers'], JSON_THROW_ON_ERROR),
        ]);
    }

    /**
     * Submits like the frontend does: multipart (JSON `data` + `files[<dotted path>][]`) when a file is given,
     * plain JSON otherwise.
     *
     * @param array<string, mixed> $data
     */
    private function submit(int $formUid, array $data, ?UploadedFile $file): \Psr\Http\Message\ResponseInterface
    {
        $token = $this->get(SubmissionTokenService::class)->generateToken($formUid);
        $server = ['REMOTE_ADDR' => '198.51.100.' . random_int(2, 250)];
        $controller = $this->get(SubmissionController::class);

        if ($file !== null) {
            $request = (new ServerRequest('https://example.com/_formstudio/submit', 'POST', 'php://input', ['Content-Type' => 'multipart/form-data; boundary=test'], $server))
                ->withParsedBody([
                    'formUid' => (string)$formUid,
                    'pageUid' => '35',
                    '_csrfToken' => $token,
                    'data' => json_encode($data, JSON_THROW_ON_ERROR),
                ])
                ->withUploadedFiles(['files' => ['application_steps.role_documents.resume_pdf' => [$file]]]);

            return $controller->handleSubmission($request);
        }

        $request = (new ServerRequest('https://example.com/_formstudio/submit', 'POST', 'php://input', [], $server))
            ->withBody((new StreamFactory())->createStream(json_encode([
                'formUid' => $formUid,
                'pageUid' => 35,
                '_csrfToken' => $token,
                'data' => $data,
            ], JSON_THROW_ON_ERROR)));

        return $controller->handleSubmission($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(\Psr\Http\Message\ResponseInterface $response): array
    {
        return json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function storedPayload(int $formUid): array
    {
        $row = $this->get(ConnectionPool::class)->getConnectionForTable(self::TABLE)
            ->select(['payload_json'], self::TABLE, ['form' => $formUid])->fetchAssociative();
        self::assertIsArray($row, 'No submission was stored.');

        return json_decode((string)$row['payload_json'], true, 512, JSON_THROW_ON_ERROR);
    }

    private function submissionCount(int $formUid): int
    {
        return (int)$this->get(ConnectionPool::class)->getConnectionForTable(self::TABLE)
            ->count('*', self::TABLE, ['form' => $formUid]);
    }
}
