<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Functional;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\UriInterface;
use Rzt\Formstudio\Configuration\FormstudioSettingsService;
use Rzt\Formstudio\Controller\Frontend\SubmissionController;
use Rzt\Formstudio\Domain\Repository\FormRepository;
use Rzt\Formstudio\Security\NoJsStateService;
use Rzt\Formstudio\Security\PayloadCryptoService;
use Rzt\Formstudio\Security\SubmissionTokenService;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Crypto\HashService;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Http\UploadedFile;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Routing\RouterInterface;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteSettings;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class Phase4NoJsFunctionalTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'formstudio',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'phase4-nojs-functional-key-0123456789abcdef';
        $this->insertPage(1, 'Form Page');
    }

    #[Test]
    public function cacheHashExcludedParametersIncludeNoJsParams(): void
    {
        $excluded = $GLOBALS['TYPO3_CONF_VARS']['FE']['cacheHash']['excludedParameters'] ?? [];
        self::assertIsArray($excluded);
        self::assertContains('formstudio_result', $excluded);
        self::assertContains('formstudio_state', $excluded);
    }

    #[Test]
    public function noJsStateServiceRoundTripsEncryptedStateAndSignedResult(): void
    {
        $service = $this->createNoJsStateService();
        $streamFactory = new StreamFactory();
        $uploadStream = $streamFactory->createStream('hello');
        $uploadedFile = new UploadedFile($uploadStream, 5, UPLOAD_ERR_OK, 'doc.txt', 'text/plain');

        $stateId = $service->storeValidationState(
            12,
            34,
            [
                'name' => 'Alice',
                'attachment' => $uploadedFile,
                'nested' => [
                    'city' => 'Berlin',
                    'files' => [
                        ['name' => 'cv.pdf', 'mime' => 'application/pdf', 'size' => 100, 'tmp_name' => '/tmp/x', '_staged' => true],
                    ],
                ],
            ],
            ['email' => ['Email is required.']],
            'Check fields below.'
        );

        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $stateId);

        // Wrong formUid or contentElementUid is rejected
        self::assertNull($service->loadValidationState($stateId, 99, 34));
        self::assertNull($service->loadValidationState($stateId, 12, 99));
        self::assertNull($service->loadValidationState('invalid-id', 12, 34));

        $loaded = $service->loadValidationState($stateId, 12, 34);
        self::assertIsArray($loaded);
        self::assertSame('Alice', $loaded['values']['name'] ?? null);
        self::assertArrayNotHasKey('attachment', $loaded['values']);
        self::assertSame('Berlin', $loaded['values']['nested']['city'] ?? null);
        self::assertArrayNotHasKey('files', $loaded['values']['nested']);
        self::assertSame(['email' => ['Email is required.']], $loaded['errors']);
        self::assertSame('Check fields below.', $loaded['formError']);

        // Signed result round-trip & tamper rejection
        $signedResult = $service->storeResult(12, 34, '<p>Thank you!</p>', [
            ['url' => '/download/1', 'fileName' => 'guide.pdf', 'buttonLabel' => 'Download', 'autoDownload' => false],
        ]);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}\.[A-Za-z0-9_-]+$/', $signedResult);

        self::assertNull($service->loadResult($signedResult, 99, 34));
        self::assertNull($service->loadResult($signedResult, 12, 99));
        self::assertNull($service->loadResult($signedResult . 'tampered', 12, 34));

        $result = $service->loadResult($signedResult, 12, 34);
        self::assertIsArray($result);
        self::assertSame('<p>Thank you!</p>', $result['thankYouHtml']);
        self::assertCount(1, $result['downloads']);
        self::assertSame('/download/1', $result['downloads'][0]['url']);
    }

    #[Test]
    public function noJsValidationErrorRedirectsWithEncryptedStateAndKeptValues(): void
    {
        $formUid = $this->createBasicForm();
        $controller = $this->get(SubmissionController::class);
        $token = $this->get(SubmissionTokenService::class)->generateNoJsToken($formUid);

        $request = $this->createUrlEncodedNoJsRequest([
            'formUid' => (string)$formUid,
            'contentElementUid' => '55',
            '_csrfToken' => $token,
            '_formstudio_nojs' => '1',
            '_formstudio_return_url' => '/contact?foo=bar&formstudio_state=stale&formstudio_result=stale',
            'data' => [
                'full_name' => 'Alice Example',
                'email' => '',
            ],
        ], '198.51.100.10');

        $response = $controller->handleSubmission($request);
        self::assertSame(303, $response->getStatusCode());

        $location = $response->getHeaderLine('Location');
        self::assertStringStartsWith('/contact?foo=bar&formstudio_state=', $location);
        self::assertStringEndsWith('#formstudio-form-55-' . $formUid, $location);
        self::assertStringNotContainsString('stale', $location);

        $stateId = $this->extractQueryParamFromLocation($location, 'formstudio_state');
        self::assertNotSame('', $stateId);

        $state = $this->createNoJsStateService()->loadValidationState($stateId, $formUid, 55);
        self::assertIsArray($state);
        self::assertSame('Alice Example', $state['values']['full_name'] ?? null);
        self::assertArrayHasKey('email', $state['errors']);
        self::assertSame(0, $this->countSubmissionsForForm($formUid));
    }

    #[Test]
    public function noJsHoneypotBlocksSpamAndSkipsFinishers(): void
    {
        $formUid = $this->createBasicForm();
        $controller = $this->get(SubmissionController::class);
        $token = $this->get(SubmissionTokenService::class)->generateNoJsToken($formUid);

        $request = $this->createUrlEncodedNoJsRequest([
            'formUid' => (string)$formUid,
            'contentElementUid' => '56',
            '_csrfToken' => $token,
            '_formstudio_nojs' => '1',
            '_formstudio_hp' => 'https://spam.example.com',
            '_formstudio_return_url' => '/contact',
            'data' => [
                'full_name' => 'Spam Bot',
                'email' => 'bot@example.org',
            ],
        ], '198.51.100.11');

        $response = $controller->handleSubmission($request);
        self::assertSame(303, $response->getStatusCode());

        $location = $response->getHeaderLine('Location');
        $stateId = $this->extractQueryParamFromLocation($location, 'formstudio_state');
        self::assertNotSame('', $stateId);

        $state = $this->createNoJsStateService()->loadValidationState($stateId, $formUid, 56);
        self::assertIsArray($state);
        self::assertNotSame('', $state['formError']);
        self::assertSame(0, $this->countSubmissionsForForm($formUid));
    }

    #[Test]
    public function noJsOffSettingRefusesSubmission(): void
    {
        $formUid = $this->createBasicForm();
        $controller = $this->get(SubmissionController::class);
        $token = $this->get(SubmissionTokenService::class)->generateNoJsToken($formUid);

        $site = $this->createSite([
            'formstudio' => [
                'noJs' => [
                    'spamProtection' => 'off',
                ],
            ],
        ]);

        $request = $this->createUrlEncodedNoJsRequest([
            'formUid' => (string)$formUid,
            'contentElementUid' => '57',
            '_csrfToken' => $token,
            '_formstudio_nojs' => '1',
            '_formstudio_return_url' => 'https://evil.example.com/phish',
            'data' => [
                'full_name' => 'Alice',
                'email' => 'alice@example.org',
            ],
        ], '198.51.100.12')->withAttribute('site', $site);

        $response = $controller->handleSubmission($request);
        self::assertSame(303, $response->getStatusCode());

        // External _formstudio_return_url must fall back to '/'
        $location = $response->getHeaderLine('Location');
        self::assertStringStartsWith('/?formstudio_state=', $location);

        $stateId = $this->extractQueryParamFromLocation($location, 'formstudio_state');
        $state = $this->createNoJsStateService()->loadValidationState($stateId, $formUid, 57);
        self::assertIsArray($state);
        self::assertStringContainsString('JavaScript', $state['formError']);
        self::assertSame(0, $this->countSubmissionsForForm($formUid));
    }

    #[Test]
    public function noJsValidSubmissionWith24hTokenAndAltchaWidgetSucceeds(): void
    {
        $schema = [
            ['$formkit' => 'text', 'name' => 'full_name', 'label' => 'Full Name', 'validation' => 'required'],
            ['$formkit' => 'email', 'name' => 'email', 'label' => 'Email', 'validation' => 'required|email'],
            ['$formkit' => 'altcha', 'name' => 'captcha', 'label' => 'Security Check', 'validation' => 'required|altcha'],
        ];
        $finishers = [
            ['type' => 'database', 'retentionDays' => 30, 'storagePid' => '1'],
        ];
        $formUid = $this->createForm($schema, $finishers, 'NoJS Altcha Form');
        $controller = $this->get(SubmissionController::class);

        // Generate a no-JS token 10 hours in the past (exceeds 2h JS TTL, valid within 24h no-JS TTL)
        $token = $this->get(SubmissionTokenService::class)->generateNoJsToken($formUid, time() - 36000);

        $request = $this->createUrlEncodedNoJsRequest([
            'formUid' => (string)$formUid,
            'pageUid' => '1',
            'contentElementUid' => '58',
            '_csrfToken' => $token,
            '_formstudio_nojs' => '1',
            '_formstudio_return_url' => '/en/contact',
            'data' => [
                'full_name' => 'Bob Builder',
                'email' => 'bob@example.org',
            ],
        ], '198.51.100.13');

        $response = $controller->handleSubmission($request);
        self::assertSame(303, $response->getStatusCode());

        $location = $response->getHeaderLine('Location');
        self::assertStringStartsWith('/en/contact?formstudio_result=', $location);
        self::assertStringEndsWith('#formstudio-form-58-' . $formUid, $location);

        $resultToken = $this->extractQueryParamFromLocation($location, 'formstudio_result');
        self::assertNotSame('', $resultToken);

        $result = $this->createNoJsStateService()->loadResult($resultToken, $formUid, 58);
        self::assertIsArray($result);
        self::assertSame(1, $this->countSubmissionsForForm($formUid));
    }

    #[Test]
    public function noJsRedirectFinisherRedirectsDirectlyWith303(): void
    {
        $schema = [
            ['$formkit' => 'text', 'name' => 'full_name', 'label' => 'Full Name', 'validation' => 'required'],
        ];
        $finishers = [
            ['type' => 'database', 'retentionDays' => 30, 'storagePid' => '1'],
            ['type' => 'redirect', 'target' => '/thank-you-page'],
        ];
        $formUid = $this->createForm($schema, $finishers, 'NoJS Redirect Form');
        $controller = $this->get(SubmissionController::class);
        $token = $this->get(SubmissionTokenService::class)->generateNoJsToken($formUid);

        $request = $this->createUrlEncodedNoJsRequest([
            'formUid' => (string)$formUid,
            'pageUid' => '1',
            'contentElementUid' => '59',
            '_csrfToken' => $token,
            '_formstudio_nojs' => '1',
            '_formstudio_return_url' => '/contact',
            'data' => [
                'full_name' => 'Redirect User',
            ],
        ], '198.51.100.14');

        $response = $controller->handleSubmission($request);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/thank-you-page', $response->getHeaderLine('Location'));
        self::assertSame(1, $this->countSubmissionsForForm($formUid));
    }

    #[Test]
    public function noJsRateLimitExceededRedirectsWithStateError(): void
    {
        $formUid = $this->createBasicForm();
        $controller = $this->get(SubmissionController::class);
        $token = $this->get(SubmissionTokenService::class)->generateNoJsToken($formUid);

        $site = $this->createSite([
            'formstudio' => [
                'security' => [
                    'rateLimitMax' => 1,
                    'rateLimitWindow' => 60,
                ],
            ],
        ]);

        $makeRequest = function () use ($formUid, $token, $site): ServerRequest {
            return $this->createUrlEncodedNoJsRequest([
                'formUid' => (string)$formUid,
                'pageUid' => '1',
                'contentElementUid' => '60',
                '_csrfToken' => $token,
                '_formstudio_nojs' => '1',
                '_formstudio_return_url' => '/contact',
                'data' => [
                    'full_name' => 'Rate Test',
                    'email' => 'rate@example.org',
                ],
            ], '198.51.100.15')->withAttribute('site', $site);
        };

        $firstResponse = $controller->handleSubmission($makeRequest());
        self::assertSame(303, $firstResponse->getStatusCode());
        self::assertStringContainsString('formstudio_result=', $firstResponse->getHeaderLine('Location'));

        $secondResponse = $controller->handleSubmission($makeRequest());
        self::assertSame(303, $secondResponse->getStatusCode());
        $location = $secondResponse->getHeaderLine('Location');
        self::assertStringContainsString('formstudio_state=', $location);

        $stateId = $this->extractQueryParamFromLocation($location, 'formstudio_state');
        $state = $this->createNoJsStateService()->loadValidationState($stateId, $formUid, 60);
        self::assertIsArray($state);
        self::assertNotSame('', $state['formError']);
        self::assertSame(1, $this->countSubmissionsForForm($formUid));
    }

    #[Test]
    public function noJsMultipartFileUploadPersistsFileAndReturnsResult(): void
    {
        $schema = [
            ['$formkit' => 'text', 'name' => 'applicant', 'label' => 'Applicant', 'validation' => 'required'],
            ['$formkit' => 'file', 'name' => 'resume', 'label' => 'Resume', 'validation' => 'required|mime:application/pdf'],
        ];
        $finishers = [
            ['type' => 'database', 'retentionDays' => 30, 'storagePid' => '1'],
        ];
        $formUid = $this->createForm($schema, $finishers, 'NoJS Upload Form');
        $controller = $this->get(SubmissionController::class);
        $token = $this->get(SubmissionTokenService::class)->generateNoJsToken($formUid);

        $streamFactory = new StreamFactory();
        $pdfStream = $streamFactory->createStream("%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF\n");
        $pdfUpload = new UploadedFile($pdfStream, $pdfStream->getSize() ?? 0, UPLOAD_ERR_OK, 'resume.pdf', 'application/pdf');

        $request = (new ServerRequest(
            'https://example.org/_formstudio/submit',
            'POST',
            'php://input',
            [
                'Content-Type' => 'multipart/form-data; boundary=nojsboundary',
                'Accept' => 'text/html,application/xhtml+xml',
            ],
            ['REMOTE_ADDR' => '198.51.100.16']
        ))
            ->withParsedBody([
                'formUid' => (string)$formUid,
                'pageUid' => '1',
                'contentElementUid' => '61',
                '_csrfToken' => $token,
                '_formstudio_nojs' => '1',
                '_formstudio_return_url' => '/apply',
                'data' => [
                    'applicant' => 'Clara Upload',
                ],
            ])
            ->withUploadedFiles([
                'data' => [
                    'resume' => $pdfUpload,
                ],
            ]);

        $response = $controller->handleSubmission($request);
        self::assertSame(303, $response->getStatusCode());

        $location = $response->getHeaderLine('Location');
        self::assertStringStartsWith('/apply?formstudio_result=', $location);
        self::assertSame(1, $this->countSubmissionsForForm($formUid));

        $row = $this->get(ConnectionPool::class)
            ->getConnectionForTable('tx_formstudio_domain_model_submission')
            ->select(['payload_json'], 'tx_formstudio_domain_model_submission', ['form' => $formUid])
            ->fetchAssociative();
        self::assertIsArray($row);
        $storedPayload = $this->get(PayloadCryptoService::class)->decodeStoredPayload((string)$row['payload_json']);
        self::assertSame('Clara Upload', $storedPayload['applicant'] ?? null);
        self::assertIsArray($storedPayload['resume'] ?? null);
        self::assertSame('resume.pdf', $storedPayload['resume'][0]['name'] ?? null);
    }

    #[Test]
    public function noJsSettingsServiceResolvesDefaultsAndOverrides(): void
    {
        $settingsService = $this->get(FormstudioSettingsService::class);
        $defaults = $settingsService->getNoJsConfig();
        self::assertSame('honeypot', $defaults['spamProtection']);
        self::assertSame(86400, $defaults['tokenTtl']);

        $site = $this->createSite([
            'formstudio' => [
                'noJs' => [
                    'spamProtection' => 'OFF',
                    'tokenTtl' => 15,
                ],
            ],
        ]);
        $request = (new ServerRequest('https://example.org/test', 'GET'))->withAttribute('site', $site);
        $overridden = $settingsService->getNoJsConfig($request);
        self::assertSame('off', $overridden['spamProtection']);
        self::assertSame(60, $overridden['tokenTtl']);
    }

    private function createNoJsStateService(): NoJsStateService
    {
        return new NoJsStateService(
            new HashService(),
            $this->get(PayloadCryptoService::class),
            $this->get(CacheManager::class),
        );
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

    private function createBasicForm(): int
    {
        return $this->createForm(
            [
                ['$formkit' => 'text', 'name' => 'full_name', 'label' => 'Full Name', 'validation' => 'required'],
                ['$formkit' => 'email', 'name' => 'email', 'label' => 'Email', 'validation' => 'required|email'],
            ],
            [
                ['type' => 'database', 'retentionDays' => 30, 'storagePid' => '1'],
            ],
            'NoJS Contact Form',
        );
    }

    /**
     * @param list<array<string, mixed>> $schema
     * @param list<array<string, mixed>> $finishers
     */
    private function createForm(array $schema, array $finishers, string $title): int
    {
        return $this->get(FormRepository::class)->save([
            'pid' => 1,
            'title' => $title,
            'identifier' => 'nojs-test-' . bin2hex(random_bytes(4)),
            'schema_json' => json_encode($schema, JSON_THROW_ON_ERROR),
            'finishers_json' => json_encode($finishers, JSON_THROW_ON_ERROR),
        ]);
    }

    /**
     * @param array<string, mixed> $parsedBody
     */
    private function createUrlEncodedNoJsRequest(array $parsedBody, string $remoteAddr): ServerRequest
    {
        return (new ServerRequest(
            'https://example.org/_formstudio/submit',
            'POST',
            'php://input',
            [
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            ],
            ['REMOTE_ADDR' => $remoteAddr]
        ))->withParsedBody($parsedBody);
    }

    /**
     * @param array<string, mixed> $settingsTree
     */
    private function createSite(array $settingsTree): Site
    {
        $router = self::createStub(RouterInterface::class);
        $router->method('generateUri')->willReturnCallback(
            static fn(string $route): UriInterface => new Uri('/page-' . $route)
        );

        $site = self::createStub(Site::class);
        $site->method('getRouter')->willReturn($router);
        $site->method('getSettings')->willReturn(SiteSettings::createFromSettingsTree($settingsTree));

        return $site;
    }

    private function extractQueryParamFromLocation(string $location, string $paramName): string
    {
        $query = parse_url($location, PHP_URL_QUERY);
        if (!is_string($query) || $query === '') {
            return '';
        }
        parse_str($query, $params);
        $value = $params[$paramName] ?? '';
        return is_string($value) ? $value : '';
    }

    private function countSubmissionsForForm(int $formUid): int
    {
        return (int)$this->get(ConnectionPool::class)
            ->getConnectionForTable('tx_formstudio_domain_model_submission')
            ->count('uid', 'tx_formstudio_domain_model_submission', ['form' => $formUid]);
    }
}
