<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Functional\Localization;

use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\UriInterface;
use Rzt\Formstudio\Controller\Backend\FormBuilderAjaxController;
use Rzt\Formstudio\Controller\Frontend\SubmissionController;
use Rzt\Formstudio\DataProcessing\FormstudioSchemaProcessor;
use Rzt\Formstudio\Domain\Repository\FormRepository;
use Rzt\Formstudio\Finisher\EmailFinisher;
use Rzt\Formstudio\Finisher\FinisherRunner;
use Rzt\Formstudio\Finisher\RedirectFinisher;
use Rzt\Formstudio\Middleware\FormSubmissionMiddleware;
use Rzt\Formstudio\Security\AltchaService;
use Rzt\Formstudio\Security\PayloadCryptoService;
use Rzt\Formstudio\Security\SchemaSanitizer;
use Rzt\Formstudio\Security\SubmissionTokenService;
use Rzt\Formstudio\Service\FileUploadService;
use Rzt\Formstudio\Service\SchemaTranslationService;
use Rzt\Formstudio\Validation\SchemaValidator;
use Rzt\Formstudio\Validation\ValidationTranslator;
use TYPO3\CMS\Core\Cache\CacheDataCollector;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Mail\FluidEmail;
use TYPO3\CMS\Core\Mail\MailerInterface;
use TYPO3\CMS\Core\Routing\RouterInterface;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Site\Entity\SiteSettings;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class Phase1MultilingualFunctionalTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'formstudio',
    ];

    #[Test]
    public function validationTranslatorLoadsXliffFilesAndRespectsTypo3ResourceOverrides(): void
    {
        $translator = $this->get(ValidationTranslator::class);

        // Built-in DE & FR XLIFF files loaded by TYPO3 LanguageServiceFactory
        self::assertSame('Name ist ein Pflichtfeld.', $translator->resolve('required', ['Name'], 'de'));
        self::assertSame('Nom est obligatoire.', $translator->resolve('required', ['Nom'], 'fr'));

        $deBundle = $translator->getFrontendI18nBundle('de');
        self::assertSame('Weiter', $deBundle['ui.next']);
        self::assertSame('Ich bin kein Roboter', $deBundle['altcha.idle']);
        self::assertSame('Vielen Dank! Ihre Einsendung wurde übermittelt.', $deBundle['ui.success_default']);

        $frBundle = $translator->getFrontendI18nBundle('fr');
        self::assertSame('Suivant', $frBundle['ui.next']);
        self::assertSame('Je ne suis pas un robot', $frBundle['altcha.idle']);
    }

    #[Test]
    public function validationTranslatorRespectsTypo3LangResourceOverrides(): void
    {
        $fileadminDir = Environment::getPublicPath() . '/fileadmin';
        if (!is_dir($fileadminDir)) {
            mkdir($fileadminDir, 0775, true);
        }
        $relativeOverride = 'fileadmin/de.formkit_override_' . bin2hex(random_bytes(4)) . '.xlf';
        $overrideFile = Environment::getPublicPath() . '/' . $relativeOverride;
        $overrideXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<xliff version="1.2" xmlns="urn:oasis:names:tc:xliff:document:1.2">
    <file source-language="en" target-language="de" datatype="plaintext" original="EXT:formstudio/Resources/Private/Language/locallang_frontend.xlf" product-name="formstudio">
        <body>
            <trans-unit id="validation.required" resname="validation.required">
                <source>%s is required.</source>
                <target>Bitte füllen Sie %s unbedingt aus.</target>
            </trans-unit>
        </body>
    </file>
</xliff>
XML;
        file_put_contents($overrideFile, $overrideXml);

        // TYPO3 v14 reads LANG/resourceOverrides, v13 reads the legacy SYS/locallangXMLOverride.
        $previousOverrides = $GLOBALS['TYPO3_CONF_VARS']['LANG']['resourceOverrides'] ?? null;
        $previousLegacyOverrides = $GLOBALS['TYPO3_CONF_VARS']['SYS']['locallangXMLOverride'] ?? null;
        $GLOBALS['TYPO3_CONF_VARS']['LANG']['resourceOverrides']['de'][ValidationTranslator::FRONTEND_XLF][] = $relativeOverride;
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['locallangXMLOverride']['de'][ValidationTranslator::FRONTEND_XLF][] = $relativeOverride;

        $cacheManager = $this->get(CacheManager::class);
        $cacheManager->getCache('l10n')->flush();
        $cacheManager->getCache('runtime')->flush();

        try {
            $translator = $this->get(ValidationTranslator::class);
            self::assertSame(
                'Bitte füllen Sie E-Mail unbedingt aus.',
                $translator->resolve('required', ['E-Mail'], 'de')
            );
        } finally {
            if ($previousOverrides === null) {
                unset($GLOBALS['TYPO3_CONF_VARS']['LANG']['resourceOverrides']);
            } else {
                $GLOBALS['TYPO3_CONF_VARS']['LANG']['resourceOverrides'] = $previousOverrides;
            }
            if ($previousLegacyOverrides === null) {
                unset($GLOBALS['TYPO3_CONF_VARS']['SYS']['locallangXMLOverride']);
            } else {
                $GLOBALS['TYPO3_CONF_VARS']['SYS']['locallangXMLOverride'] = $previousLegacyOverrides;
            }
            @unlink($overrideFile);
            $cacheManager->getCache('l10n')->flush();
            $cacheManager->getCache('runtime')->flush();
        }
    }

    #[Test]
    public function schemaProcessorEmitsLanguagePrefixedEndpointsCacheTagsTranslationsAndResolvedTypoLinks(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'phase1-functional-test-key-12345678901234567890';

        $repository = $this->get(FormRepository::class);
        $processor = $this->get(FormstudioSchemaProcessor::class);

        $formUid = $repository->save([
            'pid' => 1,
            'title' => 'Contact Form',
            'identifier' => 'phase1-multilingual-contact',
            'schema_json' => json_encode([
                [
                    '$formkit' => 'text',
                    'name' => 'full_name',
                    'label' => 'LLL:EXT:formstudio/Resources/Private/Language/locallang.xlf:tx_formstudio_domain_model_form.title',
                    'help' => 'Read t3://page?uid=12.',
                    'validation' => 'required',
                ],
                [
                    '$formkit' => 'checkbox',
                    'name' => 'privacy',
                    'label' => 'Privacy',
                    'labelHtml' => 'Accept <a href="t3://page?uid=12">Privacy Policy</a>',
                    'validation' => 'accepted',
                ],
            ], JSON_THROW_ON_ERROR),
            'finishers_json' => '[]',
            'styling_json' => json_encode(['submitLabel' => 'Send'], JSON_THROW_ON_ERROR),
        ]);

        $this->get(ConnectionPool::class)
            ->getConnectionForTable('tx_formstudio_domain_model_form')
            ->insert('tx_formstudio_domain_model_form', [
                'pid' => 1,
                'sys_language_uid' => 1,
                'l10n_parent' => $formUid,
                'l10n_source' => $formUid,
                'title' => 'Kontaktformular DE',
                'identifier' => '',
                'schema_json' => '[]',
                'finishers_json' => '[]',
                'styling_json' => '{}',
                'translation_overlay_json' => json_encode([
                    'submitLabel' => 'Absenden DE',
                    'fields' => [
                        'privacy' => [
                            'label' => 'Datenschutz',
                            'labelHtml' => 'Ich akzeptiere die <a href="t3://page?uid=12">Datenschutzerklärung</a>',
                        ],
                    ],
                ], JSON_THROW_ON_ERROR),
                'crdate' => 1700000000,
                'tstamp' => 1700000000,
            ]);

        $deLanguage = new SiteLanguage(1, 'de-DE', new Uri('/de/'), ['title' => 'Deutsch']);
        $site = $this->createSiteWithPrefixedRouter();
        $cacheCollector = new CacheDataCollector();

        $request = (new ServerRequest('https://example.org/de/kontakt', 'GET'))
            ->withAttribute('site', $site)
            ->withAttribute('language', $deLanguage)
            ->withAttribute('frontend.cache.collector', $cacheCollector);

        $cObj = $this->get(ContentObjectRenderer::class);
        $cObj->setRequest($request);

        $processed = $processor->process($cObj, [], [], [
            'data' => [
                'uid' => 501,
                'pid' => 1,
                'tx_formstudio_form' => $formUid,
                'tx_formstudio_overrides' => json_encode([
                    'thankYouHtml' => '<p>Danke! <a href="t3://page?uid=1">Zur Startseite</a></p>',
                ], JSON_THROW_ON_ERROR),
            ],
        ]);

        $formstudioConfig = $processed['formstudioConfig'];
        self::assertIsArray($formstudioConfig);
        self::assertSame('Kontaktformular DE', $formstudioConfig['title']);

        /** @var array<string, mixed> $payload */
        $payload = json_decode((string)$formstudioConfig['jsonAttributes'], true, 512, JSON_THROW_ON_ERROR);

        // Language-prefixed endpoints
        self::assertSame('/de/_formstudio/submit', $payload['submitEndpoint']);
        self::assertSame('/de/_formstudio/schema?formUid=' . $formUid, $payload['schemaEndpoint']);
        self::assertSame('/de/_formstudio/challenge', $payload['challengeEndpoint']);
        self::assertSame('/de/_formstudio/token?formUid=' . $formUid, $payload['tokenEndpoint']);

        // Translations (both overlay and LLL: resolution)
        self::assertSame('Kontaktformular DE', $payload['title']);
        self::assertSame('Absenden DE', $payload['styling']['submitLabel']);
        self::assertSame('Formulartitel', $payload['schema'][0]['label']);
        self::assertSame('Read /de/page-12.', $payload['schema'][0]['help']);
        self::assertSame('Datenschutz', $payload['schema'][1]['label']);
        self::assertStringContainsString('href="/de/page-12"', $payload['schema'][1]['labelHtml']);
        self::assertStringContainsString('href="/de/page-1"', $payload['overrides']['thankYouHtml']);

        // Frontend i18n bundle resolved from German XLIFF
        self::assertSame('Weiter', $payload['i18n']['ui.next']);
        self::assertSame('Ich bin kein Roboter', $payload['i18n']['altcha.idle']);

        // Page cache tag registered on CacheDataCollector
        $tagNames = array_map(static fn($tag): string => $tag->name, $cacheCollector->getCacheTags());
        self::assertContains('tx_formstudio_form_' . $formUid, $tagNames);
    }

    #[Test]
    public function backendAjaxSaveAndDeleteFlushFormCacheTagAndPersistTranslations(): void
    {
        $connectionPool = $this->get(ConnectionPool::class);
        $connectionPool->getConnectionForTable('pages')->insert('pages', [
            'uid' => 1,
            'pid' => 0,
            'title' => 'Forms Page',
            'doktype' => 1,
            'perms_everybody' => 31,
        ]);
        $userConn = $connectionPool->getConnectionForTable('be_users');
        $userConn->insert('be_users', [
            'pid' => 0,
            'username' => 'phase1_admin_' . bin2hex(random_bytes(3)),
            'password' => '$argon2id$v=19$m=65536,t=16,p=1$fakehash',
            'admin' => 1,
            'options' => 3,
        ]);
        $adminUid = (int)$userConn->lastInsertId();

        $previousBeUser = $GLOBALS['BE_USER'] ?? null;
        $this->setUpBackendUser($adminUid);

        try {
            $flushedTags = [];
            $cacheManager = $this->createMock(CacheManager::class);
            $cacheManager->expects($this->exactly(4))
                ->method('flushCachesByTag')
                ->willReturnCallback(static function (string $tag) use (&$flushedTags): void {
                    $flushedTags[] = $tag;
                });

            $controller = new FormBuilderAjaxController(
                $this->get(FormRepository::class),
                $this->get(SchemaValidator::class),
                $this->get(PayloadCryptoService::class),
                $this->get(SchemaSanitizer::class),
                null,
                $cacheManager
            );

            $streamFactory = new StreamFactory();
            $saveRequest = (new ServerRequest('https://example.org/typo3/ajax/formstudio/schema/save', 'POST'))
                ->withBody($streamFactory->createStream(json_encode([
                    'uid' => 0,
                    'pid' => 1,
                    'title' => 'Cached Form',
                    'identifier' => 'cached-multilingual-form',
                    'schema' => [
                        ['$formkit' => 'text', 'name' => 'name', 'label' => 'Name', 'validation' => 'required'],
                    ],
                    'finishers' => [],
                    'styling' => ['submitLabel' => 'Submit'],
                ], JSON_THROW_ON_ERROR)));

            $saveResponse = $controller->saveAction($saveRequest);
            self::assertSame(200, $saveResponse->getStatusCode());
            $saveBody = json_decode((string)$saveResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $savedUid = (int)$saveBody['uid'];
            self::assertGreaterThan(0, $savedUid);

            // Localize to language 1 (German) and persist translation overlay
            $localizeRequest = (new ServerRequest('https://example.org/typo3/ajax/formstudio/schema/localize', 'POST'))
                ->withBody($streamFactory->createStream(json_encode([
                    'uid' => $savedUid,
                    'languageId' => 1,
                ], JSON_THROW_ON_ERROR)));
            $localizeResponse = $controller->localizeAction($localizeRequest);
            self::assertSame(200, $localizeResponse->getStatusCode());
            $localizeBody = json_decode((string)$localizeResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($localizeBody['localized']);
            $translationUid = (int)$localizeBody['translation']['uid'];
            self::assertGreaterThan(0, $translationUid);

            $saveTranslationRequest = (new ServerRequest('https://example.org/typo3/ajax/formstudio/schema/save-translation', 'POST'))
                ->withBody($streamFactory->createStream(json_encode([
                    'uid' => $translationUid,
                    'parentUid' => $savedUid,
                    'languageId' => 1,
                    'title' => 'Zwischengespeichertes Formular',
                    'overlay' => [
                        'fields' => ['name' => ['label' => 'Ihr Name']],
                    ],
                ], JSON_THROW_ON_ERROR)));
            $saveTranslationResponse = $controller->saveTranslationAction($saveTranslationRequest);
            self::assertSame(200, $saveTranslationResponse->getStatusCode());

            // Load back translations via loadAction
            $loadRequest = (new ServerRequest('https://example.org/typo3/ajax/formstudio/schema/load', 'GET'))
                ->withQueryParams(['uid' => (string)$savedUid]);
            $loadResponse = $controller->loadAction($loadRequest);
            self::assertSame(200, $loadResponse->getStatusCode());
            $loadBody = json_decode((string)$loadResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('Zwischengespeichertes Formular', $loadBody['form']['recordTranslations']['1']['title']);
            self::assertSame('Ihr Name', $loadBody['form']['recordTranslations']['1']['overlay']['fields']['name']['label']);

            // Delete form and verify cache tag flushed again
            $deleteRequest = (new ServerRequest('https://example.org/typo3/ajax/formstudio/schema/delete', 'POST'))
                ->withBody($streamFactory->createStream(json_encode(['uid' => $savedUid], JSON_THROW_ON_ERROR)));
            $deleteResponse = $controller->deleteAction($deleteRequest);
            self::assertSame(200, $deleteResponse->getStatusCode());

            self::assertSame(
                [
                    'tx_formstudio_form_' . $savedUid,
                    'tx_formstudio_form_' . $savedUid,
                    'tx_formstudio_form_' . $savedUid,
                    'tx_formstudio_form_' . $savedUid,
                ],
                $flushedTags
            );
        } finally {
            $GLOBALS['BE_USER'] = $previousBeUser;
        }
    }

    #[Test]
    public function multilingualSubmissionTrustsSiteLanguageRefreshesTokensLocalizesEmailAndPreservesRedirectLanguage(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'phase1-submission-functional-key-9876543210123456';

        $repository = $this->get(FormRepository::class);
        $connectionPool = $this->get(ConnectionPool::class);
        $streamFactory = new StreamFactory();

        // Insert an accessible page & tt_content placement
        $connectionPool->getConnectionForTable('pages')->insert('pages', [
            'uid' => 77,
            'pid' => 0,
            'title' => 'Kontakt',
            'deleted' => 0,
            'hidden' => 0,
        ]);

        $formUid = $repository->save([
            'pid' => 77,
            'title' => 'Support Inquiry',
            'identifier' => 'phase1-support-inquiry',
            'schema_json' => json_encode([
                [
                    '$formkit' => 'text',
                    'name' => 'full_name',
                    'label' => 'Full Name',
                    'validation' => 'required|length:3,50',
                ],
                [
                    '$formkit' => 'select',
                    'name' => 'priority',
                    'label' => 'Priority',
                    'options' => [
                        ['value' => 'high', 'label' => 'High'],
                        ['value' => 'low', 'label' => 'Low'],
                    ],
                ],
                [
                    '$formkit' => 'checkbox',
                    'name' => 'callback',
                    'label' => 'Request Callback',
                ],
            ], JSON_THROW_ON_ERROR),
            'finishers_json' => json_encode([
                [
                    'type' => 'email',
                    'recipientAddress' => 'support@example.org',
                ],
                [
                    'type' => 'redirect',
                    'target' => 't3://page?uid=88',
                ],
            ], JSON_THROW_ON_ERROR),
        ]);

        $connectionPool->getConnectionForTable('tx_formstudio_domain_model_form')->insert('tx_formstudio_domain_model_form', [
            'pid' => 77,
            'sys_language_uid' => 1,
            'l10n_parent' => $formUid,
            'l10n_source' => $formUid,
            'title' => 'Support-Anfrage',
            'identifier' => '',
            'schema_json' => '[]',
            'finishers_json' => '[]',
            'styling_json' => '{}',
            'translation_overlay_json' => json_encode([
                'fields' => [
                    'full_name' => ['label' => 'Vollständiger Name'],
                    'priority' => [
                        'label' => 'Priorität',
                        'options' => ['high' => 'Hoch', 'low' => 'Niedrig'],
                    ],
                    'callback' => ['label' => 'Rückruf erwünscht'],
                ],
            ], JSON_THROW_ON_ERROR),
            'crdate' => 1700000000,
            'tstamp' => 1700000000,
        ]);

        // Capturing mailer to inspect localized FluidEmail
        $sentEmails = [];
        $capturingMailer = $this->createMock(MailerInterface::class);
        $capturingMailer->expects($this->once())
            ->method('send')
            ->willReturnCallback(static function ($email) use (&$sentEmails): void {
                $sentEmails[] = $email;
            });

        $finisherRunner = new FinisherRunner(
            [
                new EmailFinisher($capturingMailer, null, $this->get(ValidationTranslator::class)),
                new RedirectFinisher(null, $this->get(SchemaSanitizer::class)),
            ],
            $this->get(EventDispatcherInterface::class),
            $this->get(SchemaValidator::class),
        );

        $submissionController = new SubmissionController(
            $repository,
            $this->get(SchemaValidator::class),
            $finisherRunner,
            $this->get(SubmissionTokenService::class),
            $this->get(AltchaService::class),
            $this->get(FileUploadService::class),
            $this->get(SchemaSanitizer::class),
            $this->get(EventDispatcherInterface::class),
            null,
            null,
            $this->get(ValidationTranslator::class),
            $this->get(SchemaTranslationService::class),
        );
        $middleware = new FormSubmissionMiddleware($submissionController);

        $deLanguage = new SiteLanguage(1, 'de-DE', new Uri('/de/'), ['title' => 'Deutsch']);
        $site = $this->createSiteWithPrefixedRouter();
        $fallbackHandler = self::createStub(\Psr\Http\Server\RequestHandlerInterface::class);

        // 1. Token endpoint rejects forms without accessible tt_content placement (HTTP 404, localized in German)
        $tokenReqDenied = (new ServerRequest('https://example.org/de/_formstudio/token', 'GET'))
            ->withQueryParams(['formUid' => (string)$formUid])
            ->withAttribute('site', $site)
            ->withAttribute('language', $deLanguage);
        $tokenRespDenied = $middleware->process($tokenReqDenied, $fallbackHandler);
        self::assertSame(404, $tokenRespDenied->getStatusCode());
        $deniedBody = json_decode((string)$tokenRespDenied->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('existiert nicht', $deniedBody['error']);

        // Place form on accessible page 77 and request a fresh cache-safe token
        $connectionPool->getConnectionForTable('tt_content')->insert('tt_content', [
            'pid' => 77,
            'CType' => 'formstudio_form',
            'tx_formstudio_form' => $formUid,
            'deleted' => 0,
            'hidden' => 0,
            'fe_group' => '',
        ]);

        $tokenReq = (new ServerRequest('https://example.org/de/_formstudio/token', 'GET'))
            ->withQueryParams(['formUid' => (string)$formUid])
            ->withAttribute('site', $site)
            ->withAttribute('language', $deLanguage);
        $tokenResp = $middleware->process($tokenReq, $fallbackHandler);
        self::assertSame(200, $tokenResp->getStatusCode());
        self::assertStringContainsString('no-store', $tokenResp->getHeaderLine('Cache-Control'));
        $tokenBody = json_decode((string)$tokenResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertNotEmpty($tokenBody['csrfToken']);
        $freshToken = (string)$tokenBody['csrfToken'];

        // 2. Expired CSRF token returns 403 with tokenExpired: true and German message
        $expiredReq = (new ServerRequest('https://example.org/de/_formstudio/submit', 'POST'))
            ->withAttribute('site', $site)
            ->withAttribute('language', $deLanguage)
            ->withBody($streamFactory->createStream(json_encode([
                'formUid' => $formUid,
                'locale' => 'en',
                '_csrfToken' => '1000.expired',
                'data' => ['full_name' => 'Erika'],
            ], JSON_THROW_ON_ERROR)));
        $expiredResp = $middleware->process($expiredReq, $fallbackHandler);
        self::assertSame(403, $expiredResp->getStatusCode());
        $expiredBody = json_decode((string)$expiredResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($expiredBody['tokenExpired']);
        self::assertStringContainsString('Sicherheitstoken', $expiredBody['formErrors'][0]);

        // 3. Invalid payload with client spoofing locale='en' MUST still return German error + translated German label!
        $invalidReq = (new ServerRequest('https://example.org/de/_formstudio/submit', 'POST'))
            ->withAttribute('site', $site)
            ->withAttribute('language', $deLanguage)
            ->withBody($streamFactory->createStream(json_encode([
                'formUid' => $formUid,
                'locale' => 'en',
                '_csrfToken' => $freshToken,
                'data' => ['full_name' => 'A'],
            ], JSON_THROW_ON_ERROR)));
        $invalidResp = $middleware->process($invalidReq, $fallbackHandler);
        self::assertSame(422, $invalidResp->getStatusCode());
        $invalidBody = json_decode((string)$invalidResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(
            ['Vollständiger Name muss mindestens 3 Zeichen lang sein.'],
            $invalidBody['errors']['full_name']
        );

        // 4. Valid submission sends German email & preserves German SiteLanguage in RedirectFinisher!
        $validReq = (new ServerRequest('https://example.org/de/_formstudio/submit', 'POST', 'php://input', [], [
            'HTTP_HOST' => 'example.org',
            'HTTPS' => 'on',
            'REQUEST_URI' => '/de/_formstudio/submit',
        ]))
            ->withAttribute('site', $site)
            ->withAttribute('language', $deLanguage)
            ->withBody($streamFactory->createStream(json_encode([
                'formUid' => $formUid,
                'pageUid' => 77,
                'locale' => 'en',
                '_csrfToken' => $freshToken,
                'data' => [
                    'full_name' => 'Erika Musterfrau',
                    'priority' => 'high',
                    'callback' => true,
                ],
            ], JSON_THROW_ON_ERROR)));
        $validReq = $validReq
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_FE)
            ->withAttribute('normalizedParams', NormalizedParams::createFromRequest($validReq));
        $validResp = $middleware->process($validReq, $fallbackHandler);
        self::assertSame(200, $validResp->getStatusCode());
        $validBody = json_decode((string)$validResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($validBody['submitted']);
        self::assertSame('/de/page-88', $validBody['redirectUrl']);

        self::assertCount(1, $sentEmails);
        self::assertInstanceOf(FluidEmail::class, $sentEmails[0]);
        self::assertSame('Neue Formulareinsendung: Support-Anfrage', $sentEmails[0]->getSubject());
        $htmlBody = (string)$sentEmails[0]->getHtmlBody();
        self::assertStringContainsString('Feld', $htmlBody);
        self::assertStringContainsString('Übermittelter Wert', $htmlBody);
        self::assertStringContainsString('Vollständiger Name', $htmlBody);
        self::assertStringContainsString('Priorität', $htmlBody);
        self::assertStringContainsString('Hoch (high)', $htmlBody);
        self::assertStringContainsString('Rückruf erwünscht', $htmlBody);
        self::assertStringContainsString('>Ja<', $htmlBody);
    }

    private function createSiteWithPrefixedRouter(): Site
    {
        $router = self::createStub(RouterInterface::class);
        $router->method('generateUri')->willReturnCallback(
            static function (string $route, array $parameters, string $fragment): UriInterface {
                $langPrefix = isset($parameters['_language']) && $parameters['_language'] instanceof SiteLanguage
                    ? rtrim($parameters['_language']->getBase()->getPath(), '/')
                    : '';
                $suffix = $fragment !== '' ? '#' . $fragment : '';
                return new Uri($langPrefix . '/page-' . $route . $suffix);
            }
        );

        $site = self::createStub(Site::class);
        $site->method('getRouter')->willReturn($router);
        $site->method('getSettings')->willReturn(SiteSettings::createFromSettingsTree([]));

        return $site;
    }
}
