<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Functional;

use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rzt\Formstudio\Command\ReencryptSubmissionsCommand;
use Rzt\Formstudio\Configuration\FormstudioSettingsService;
use Rzt\Formstudio\Controller\Backend\FormBuilderAjaxController;
use Rzt\Formstudio\Controller\Frontend\SubmissionController;
use Rzt\Formstudio\DataProcessing\FormstudioSchemaProcessor;
use Rzt\Formstudio\Domain\Repository\FormRepository;
use Rzt\Formstudio\Finisher\FinisherRunner;
use Rzt\Formstudio\Input\InputMetadataInterface;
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
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteSettings;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class Phase4GapClosureFunctionalTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'formstudio',
    ];

    private mixed $previousBeUser = null;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'phase4-gap-closure-key-1234567890123456';
        $this->previousBeUser = $GLOBALS['BE_USER'] ?? null;
        $user = self::createStub(BackendUserAuthentication::class);
        $user->method('isAdmin')->willReturn(true);
        $GLOBALS['BE_USER'] = $user;
    }

    protected function tearDown(): void
    {
        $GLOBALS['BE_USER'] = $this->previousBeUser;
        parent::tearDown();
    }

    private function customSanitizer(): SchemaSanitizer
    {
        return new SchemaSanitizer([
            new class implements InputMetadataInterface {
                public function getType(): string
                {
                    return 'rating-stars';
                }

                public function getMetadata(): array
                {
                    return [
                        'type' => 'rating-stars',
                        'title' => 'Rating',
                        'category' => 'custom',
                        'defaultNode' => ['$formkit' => 'rating-stars', 'name' => 'rating'],
                    ];
                }
            },
        ]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function save(SchemaSanitizer $sanitizer, array $body): ResponseInterface
    {
        $controller = new FormBuilderAjaxController(
            $this->get(FormRepository::class),
            $this->get(SchemaValidator::class),
            $this->get(PayloadCryptoService::class),
            $sanitizer,
            null,
            $this->get(CacheManager::class),
        );
        $request = (new ServerRequest('https://example.org/typo3/ajax/formstudio', 'POST'))
            ->withBody((new StreamFactory())->createStream(json_encode($body, JSON_THROW_ON_ERROR)));

        return $controller->saveAction($request);
    }

    /**
     * Frontend submission requires the form to be placed on an accessible page.
     */
    private function placeOnPage(int $formUid): void
    {
        $pool = $this->get(ConnectionPool::class);
        $pageUid = 1000 + $formUid;
        $pool->getConnectionForTable('pages')->insert('pages', [
            'uid' => $pageUid, 'pid' => 0, 'title' => 'Form page', 'doktype' => 1,
        ]);
        $pool->getConnectionForTable('tt_content')->insert('tt_content', [
            'pid' => $pageUid, 'CType' => 'formstudio_form', 'tx_formstudio_form' => $formUid,
        ]);
    }

    /**
     * @param array<string, mixed> $siteSettingsTree
     */
    private function processor(SchemaSanitizer $sanitizer): FormstudioSchemaProcessor
    {
        return new FormstudioSchemaProcessor(
            $this->get(FormRepository::class),
            $this->get(SubmissionTokenService::class),
            $this->get(PageRenderer::class),
            $this->get(EventDispatcherInterface::class),
            $sanitizer,
            $this->get(ConnectionPool::class),
            $this->get(ValidationTranslator::class),
            $this->get(SchemaTranslationService::class),
            $this->get(OverrideParserService::class),
            $this->get(FormstudioSettingsService::class),
        );
    }

    /**
     * @param array<string, mixed> $siteSettingsTree
     */
    private function siteRequest(array $siteSettingsTree, string $method = 'GET'): ServerRequest
    {
        $site = self::createStub(Site::class);
        $site->method('getSettings')->willReturn(SiteSettings::createFromSettingsTree($siteSettingsTree));

        return (new ServerRequest('https://example.org/page', $method))->withAttribute('site', $site);
    }

    /**
     * @return array<string, mixed>
     */
    private function render(FormstudioSchemaProcessor $processor, ServerRequest $request, int $formUid): array
    {
        $cObj = $this->get(ContentObjectRenderer::class);
        $cObj->setRequest($request);
        $processed = $processor->process($cObj, [], [], [
            'data' => ['uid' => 900, 'pid' => 1, 'tx_formstudio_form' => $formUid, 'tx_formstudio_overrides' => ''],
        ]);

        return json_decode((string)$processed['formstudioConfig']['jsonAttributes'], true, 512, JSON_THROW_ON_ERROR);
    }

    private function submissionController(SchemaSanitizer $sanitizer): SubmissionController
    {
        return new SubmissionController(
            $this->get(FormRepository::class),
            $this->get(SchemaValidator::class),
            $this->get(FinisherRunner::class),
            $this->get(SubmissionTokenService::class),
            $this->get(AltchaService::class),
            $this->get(FileUploadService::class),
            $sanitizer,
            $this->get(EventDispatcherInterface::class),
            null,
            null,
            $this->get(ValidationTranslator::class),
            $this->get(SchemaTranslationService::class),
            $this->get(FormstudioSettingsService::class),
            $this->get(SignedDownloadService::class),
            $this->get(ResourceFactory::class),
        );
    }

    /**
     * @param array<string, mixed> $data
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function submit(SubmissionController $controller, ServerRequest $baseRequest, int $formUid, array $data): array
    {
        $middleware = new FormSubmissionMiddleware($controller);
        $fallback = self::createStub(RequestHandlerInterface::class);
        $site = $baseRequest->getAttribute('site');

        $tokenRequest = (new ServerRequest('https://example.org/_formstudio/token', 'GET'))
            ->withQueryParams(['formUid' => $formUid]);
        $submitRequestBase = new ServerRequest('https://example.org/_formstudio/submit', 'POST');
        if ($site !== null) {
            $tokenRequest = $tokenRequest->withAttribute('site', $site);
            $submitRequestBase = $submitRequestBase->withAttribute('site', $site);
        }
        $tokenResp = $middleware->process($tokenRequest, $fallback);
        $token = (string)json_decode((string)$tokenResp->getBody(), true, 512, JSON_THROW_ON_ERROR)['csrfToken'];

        $response = $middleware->process(
            $submitRequestBase->withBody((new StreamFactory())->createStream(json_encode([
                'formUid' => $formUid,
                '_csrfToken' => $token,
                'data' => $data,
            ], JSON_THROW_ON_ERROR))),
            $fallback
        );

        return [$response->getStatusCode(), json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR)];
    }

    #[Test]
    public function customInputTypeSurvivesSaveRenderAndSubmissionValidation(): void
    {
        $sanitizer = $this->customSanitizer();
        $schema = [
            ['$formkit' => 'rating-stars', 'name' => 'rating', 'label' => 'Rating', 'validation' => 'required|number'],
            ['$formkit' => 'unknown-type', 'name' => 'evil', 'label' => 'Evil'],
        ];

        // Control: without registration a custom type is rejected on save
        $rejected = $this->save(new SchemaSanitizer(), [
            'uid' => 0, 'pid' => 1, 'title' => 'Plain', 'identifier' => 'plain-rejected', 'schema' => $schema, 'finishers' => [],
        ]);
        self::assertGreaterThanOrEqual(400, $rejected->getStatusCode());

        $schemaOnlyCustom = [$schema[0]];
        $saved = $this->save($sanitizer, [
            'uid' => 0, 'pid' => 1, 'title' => 'Rating form', 'identifier' => 'rating-form',
            'schema' => $schemaOnlyCustom, 'finishers' => [],
        ]);
        self::assertSame(200, $saved->getStatusCode());
        $formUid = (int)json_decode((string)$saved->getBody(), true, 512, JSON_THROW_ON_ERROR)['uid'];
        $this->placeOnPage($formUid);

        // Unregistered type is still rejected by the registered-types sanitizer
        $rejectedUnknown = $this->save($sanitizer, [
            'uid' => 0, 'pid' => 1, 'title' => 'Evil', 'identifier' => 'evil-form', 'schema' => $schema, 'finishers' => [],
        ]);
        self::assertGreaterThanOrEqual(400, $rejectedUnknown->getStatusCode());

        $record = $this->get(FormRepository::class)->findByUid($formUid);
        self::assertIsArray($record);
        $stored = json_decode((string)$record['schema_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('rating-stars', $stored[0]['$formkit']);

        $config = $this->render($this->processor($sanitizer), $this->siteRequest([]), $formUid);
        self::assertCount(1, $config['schema']);
        self::assertSame('rating-stars', $config['schema'][0]['$formkit']);

        // Without the registration the renderer drops the node
        $plainConfig = $this->render($this->processor(new SchemaSanitizer()), $this->siteRequest([]), $formUid);
        self::assertSame([], $plainConfig['schema']);

        $controller = $this->submissionController($sanitizer);
        [$status, $body] = $this->submit($controller, $this->siteRequest([]), $formUid, ['rating' => 'not-a-number']);
        self::assertSame(422, $status);
        self::assertArrayHasKey('rating', $body['errors']);

        [$status, $body] = $this->submit($controller, $this->siteRequest([]), $formUid, ['rating' => '4']);
        self::assertSame(200, $status);
        self::assertTrue($body['submitted']);
    }

    #[Test]
    public function siteAllowedNodeTypesFilterRenderingAndSubmission(): void
    {
        $sanitizer = new SchemaSanitizer();
        $saved = $this->save($sanitizer, [
            'uid' => 0, 'pid' => 1, 'title' => 'Restricted', 'identifier' => 'restricted',
            'schema' => [
                ['$formkit' => 'text', 'name' => 'name', 'label' => 'Name', 'validation' => 'required'],
                ['$formkit' => 'email', 'name' => 'mail', 'label' => 'Mail', 'validation' => 'required|email'],
                ['$formkit' => 'group', 'name' => 'inner', 'children' => [
                    ['$formkit' => 'text', 'name' => 'a', 'label' => 'A'],
                    ['$formkit' => 'tel', 'name' => 'b', 'label' => 'B'],
                ]],
                ['$formkit' => 'submit', 'label' => 'Send'],
            ],
            'finishers' => [],
        ]);
        self::assertSame(200, $saved->getStatusCode());
        $formUid = (int)json_decode((string)$saved->getBody(), true, 512, JSON_THROW_ON_ERROR)['uid'];
        $this->placeOnPage($formUid);

        $restricted = $this->siteRequest(['formstudio' => ['schema' => ['allowedNodeTypes' => ['text']]]]);
        $config = $this->render($this->processor($sanitizer), $restricted, $formUid);
        $types = array_map(static fn(array $n): string => (string)$n['$formkit'], $config['schema']);
        // `email` dropped, structural `group` and `submit` always kept, `tel` inside the group dropped
        self::assertSame(['text', 'group', 'submit'], $types);
        self::assertCount(1, $config['schema'][1]['children']);
        self::assertSame('text', $config['schema'][1]['children'][0]['$formkit']);

        // Unrestricted site keeps everything
        $open = $this->render($this->processor($sanitizer), $this->siteRequest([]), $formUid);
        self::assertCount(4, $open['schema']);

        // Submission: the dropped required `mail` field is neither validated nor stored
        $controller = $this->submissionController($sanitizer);
        [$status] = $this->submit($controller, $this->siteRequest([]), $formUid, ['name' => 'Ada']);
        self::assertSame(422, $status);
        [$status, $body] = $this->submit($controller, $restricted, $formUid, ['name' => 'Ada', 'mail' => 'ignored@example.org']);
        self::assertSame(200, $status);
        self::assertTrue($body['submitted']);
    }

    #[Test]
    public function fallbackLocaleIsExposedInFrontendConfig(): void
    {
        $sanitizer = new SchemaSanitizer();
        $saved = $this->save($sanitizer, [
            'uid' => 0, 'pid' => 1, 'title' => 'Locale', 'identifier' => 'locale-form',
            'schema' => [['$formkit' => 'text', 'name' => 'name', 'label' => 'Name']], 'finishers' => [],
        ]);
        $formUid = (int)json_decode((string)$saved->getBody(), true, 512, JSON_THROW_ON_ERROR)['uid'];

        $default = $this->render($this->processor($sanitizer), $this->siteRequest([]), $formUid);
        self::assertSame('en', $default['fallbackLocale']);

        $custom = $this->render(
            $this->processor($sanitizer),
            $this->siteRequest(['formstudio' => ['i18n' => ['fallbackLocale' => 'de_DE']]]),
            $formUid
        );
        self::assertSame('de_DE', $custom['fallbackLocale']);

        $invalid = $this->render(
            $this->processor($sanitizer),
            $this->siteRequest(['formstudio' => ['i18n' => ['fallbackLocale' => '<script>']]]),
            $formUid
        );
        self::assertSame('en', $invalid['fallbackLocale']);
    }

    #[Test]
    public function reencryptCommandRotatesOldKeyPayloadsAndHonoursDryRun(): void
    {
        $oldCrypto = new PayloadCryptoService('old-secret-aaaaaaaaaaaaaaaa', 'old');
        $legacyV1Crypto = new PayloadCryptoService('old-secret-aaaaaaaaaaaaaaaa');
        $newCrypto = new PayloadCryptoService('new-secret-bbbbbbbbbbbbbbbb', 'new', ['old' => 'old-secret-aaaaaaaaaaaaaaaa']);
        $json = '{"name":"Ada"}';

        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('tx_formstudio_domain_model_submission');
        $insert = static function (string $payload) use ($connection): int {
            $connection->insert('tx_formstudio_domain_model_submission', [
                'pid' => 1, 'form' => 1, 'payload_json' => $payload, 'ip_hash' => '', 'retention_ttl' => 0,
                'crdate' => 1, 'tstamp' => 1,
            ]);

            return (int)$connection->lastInsertId();
        };
        $oldUid = $insert($oldCrypto->encrypt($json));
        $v1Uid = $insert($legacyV1Crypto->encrypt($json));
        $currentPayload = $newCrypto->encrypt($json);
        $currentUid = $insert($currentPayload);
        $plainUid = $insert($json);

        $fetch = static fn(int $uid): string => (string)$connection->select(['payload_json'], 'tx_formstudio_domain_model_submission', ['uid' => $uid])->fetchOne();

        $tester = new CommandTester(new ReencryptSubmissionsCommand($this->get(ConnectionPool::class), $newCrypto));

        // Dry run does not write
        $before = [$fetch($oldUid), $fetch($v1Uid), $fetch($currentUid), $fetch($plainUid)];
        self::assertSame(0, $tester->execute(['--dry-run' => true, '--batch-size' => '2']));
        self::assertSame($before, [$fetch($oldUid), $fetch($v1Uid), $fetch($currentUid), $fetch($plainUid)]);
        self::assertStringContainsString('Would re-encrypt', $tester->getDisplay());
        self::assertStringNotContainsString('Ada', $tester->getDisplay());

        self::assertSame(0, $tester->execute(['--batch-size' => '2']));
        self::assertStringNotContainsString('Ada', $tester->getDisplay());
        self::assertSame('new', $newCrypto->getEnvelopeKeyId($fetch($oldUid)));
        self::assertSame('new', $newCrypto->getEnvelopeKeyId($fetch($v1Uid)));
        self::assertSame($currentPayload, $fetch($currentUid), 'Payloads already on the active key are untouched.');
        self::assertSame($json, $fetch($plainUid), 'Plaintext is skipped without --include-plaintext.');
        // After rotation the retired key is no longer required
        $onlyNew = new PayloadCryptoService('new-secret-bbbbbbbbbbbbbbbb', 'new');
        self::assertSame($json, $onlyNew->decrypt($fetch($oldUid)));
        self::assertSame($json, $onlyNew->decrypt($fetch($v1Uid)));

        // Idempotent second run, then plaintext opt-in
        self::assertSame(0, $tester->execute(['--include-plaintext' => true]));
        self::assertTrue($newCrypto->isEncrypted($fetch($plainUid)));
        self::assertSame($json, $onlyNew->decrypt($fetch($plainUid)));
    }
}
