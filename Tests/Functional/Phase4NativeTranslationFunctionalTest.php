<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Functional;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Rzt\Formstudio\Controller\Backend\FormBuilderAjaxController;
use Rzt\Formstudio\Controller\Backend\FormModuleController;
use Rzt\Formstudio\Domain\Repository\FormRepository;
use Rzt\Formstudio\Security\BackendPermissionService;
use Rzt\Formstudio\Security\PayloadCryptoService;
use Rzt\Formstudio\Security\SchemaSanitizer;
use Rzt\Formstudio\Validation\SchemaValidator;
use Rzt\Formstudio\Validation\ValidationTranslator;
use TYPO3\CMS\Backend\Routing\Route;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class Phase4NativeTranslationFunctionalTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'formstudio',
    ];

    private mixed $previousBeUser = null;
    private mixed $previousRequest = null;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'phase4-native-translation-key-1234567890';
        $this->previousBeUser = $GLOBALS['BE_USER'] ?? null;
        $this->previousRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $this->insertPage(1, 'Forms Page');
    }

    protected function tearDown(): void
    {
        $GLOBALS['BE_USER'] = $this->previousBeUser;
        $GLOBALS['TYPO3_REQUEST'] = $this->previousRequest;
        parent::tearDown();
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
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(string $action, array $body): ResponseInterface
    {
        $request = (new ServerRequest('https://example.org/typo3/ajax/formstudio', 'POST'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withBody((new StreamFactory())->createStream(json_encode($body, JSON_THROW_ON_ERROR)));
        $GLOBALS['TYPO3_REQUEST'] = $request;

        return $this->controller()->$action($request);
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

    private function setRealAdminUser(): BackendUserAuthentication
    {
        $userConn = $this->get(ConnectionPool::class)->getConnectionForTable('be_users');
        $userConn->insert('be_users', [
            'pid' => 0,
            'username' => 'fk_admin_' . bin2hex(random_bytes(3)),
            'password' => '$argon2id$v=19$m=65536,t=16,p=1$fakehash',
            'admin' => 1,
            'options' => 3,
        ]);
        $userUid = (int)$userConn->lastInsertId();

        return $this->setUpBackendUser($userUid);
    }

    private function setRealLanguageRestrictedEditor(string $allowedLanguagesCsv, string $dbMountpoints = '1'): BackendUserAuthentication
    {
        $groupConn = $this->get(ConnectionPool::class)->getConnectionForTable('be_groups');
        $groupConn->insert('be_groups', [
            'pid' => 0,
            'title' => 'Lang Editor ' . bin2hex(random_bytes(3)),
            'groupMods' => 'web_formstudio',
            'tables_select' => 'tx_formstudio_domain_model_form,tx_formstudio_domain_model_submission',
            'tables_modify' => 'tx_formstudio_domain_model_form,tx_formstudio_domain_model_submission',
            'allowed_languages' => $allowedLanguagesCsv,
            'db_mountpoints' => $dbMountpoints,
        ]);
        $groupUid = (int)$groupConn->lastInsertId();

        $userConn = $this->get(ConnectionPool::class)->getConnectionForTable('be_users');
        $userConn->insert('be_users', [
            'pid' => 0,
            'username' => 'fk_lang_editor_' . bin2hex(random_bytes(3)),
            'password' => '$argon2id$v=19$m=65536,t=16,p=1$fakehash',
            'admin' => 0,
            'usergroup' => (string)$groupUid,
            'allowed_languages' => $allowedLanguagesCsv,
            'db_mountpoints' => $dbMountpoints,
            'options' => 3,
        ]);
        $userUid = (int)$userConn->lastInsertId();

        return $this->setUpBackendUser($userUid);
    }

    private function createDefaultForm(string $title = 'Contact Form', string $identifier = 'contact-form'): int
    {
        $resp = $this->post('saveAction', [
            'uid' => 0,
            'pid' => 1,
            'title' => $title,
            'identifier' => $identifier,
            'schema' => [
                ['$formkit' => 'text', 'name' => 'full_name', 'label' => 'Full Name', 'validation' => 'required'],
                ['$formkit' => 'email', 'name' => 'email', 'label' => 'Email', 'validation' => 'required|email'],
            ],
            'finishers' => [
                ['type' => 'email', 'recipientAddress' => 'info@example.org', 'subject' => 'New Inquiry'],
                ['type' => 'database', 'storagePid' => '1'],
            ],
            'styling' => ['submitLabel' => 'Send'],
        ]);
        self::assertSame(200, $resp->getStatusCode());

        return (int)$this->json($resp)['uid'];
    }

    #[Test]
    public function ajaxRoutesAreRegisteredForLocalizeAndSaveTranslation(): void
    {
        $routes = require __DIR__ . '/../../Configuration/Backend/AjaxRoutes.php';
        self::assertIsArray($routes);

        self::assertArrayHasKey('formstudio_schema_localize', $routes);
        self::assertSame('/formstudio/schema/localize', $routes['formstudio_schema_localize']['path']);
        self::assertSame(['POST'], $routes['formstudio_schema_localize']['methods']);
        self::assertSame(
            FormBuilderAjaxController::class . '::localizeAction',
            $routes['formstudio_schema_localize']['target']
        );

        self::assertArrayHasKey('formstudio_schema_save_translation', $routes);
        self::assertSame('/formstudio/schema/save-translation', $routes['formstudio_schema_save_translation']['path']);
        self::assertSame(['POST'], $routes['formstudio_schema_save_translation']['methods']);
        self::assertSame(
            FormBuilderAjaxController::class . '::saveTranslationAction',
            $routes['formstudio_schema_save_translation']['target']
        );
    }

    #[Test]
    public function localizeViaDataHandlerAndLocalizeActionCreateTranslatedRecord(): void
    {
        $this->setRealAdminUser();
        $defaultUid = $this->createDefaultForm('Contact Form', 'native-localize-test');

        // Validation errors on localizeAction
        self::assertSame(400, $this->post('localizeAction', ['uid' => 0, 'languageId' => 1])->getStatusCode());
        self::assertSame(400, $this->post('localizeAction', ['uid' => $defaultUid, 'languageId' => 0])->getStatusCode());
        self::assertSame(404, $this->post('localizeAction', ['uid' => 999999, 'languageId' => 1])->getStatusCode());

        // Localize to language 1 via AJAX action
        $resp = $this->post('localizeAction', ['uid' => $defaultUid, 'languageId' => 1]);
        self::assertSame(200, $resp->getStatusCode());
        $body = $this->json($resp);
        self::assertTrue($body['localized']);
        self::assertSame(1, $body['translation']['languageId']);

        $translationUid = (int)$body['translation']['uid'];
        self::assertGreaterThan(0, $translationUid);
        self::assertNotSame($defaultUid, $translationUid);

        $row = $this->get(ConnectionPool::class)
            ->getConnectionForTable('tx_formstudio_domain_model_form')
            ->select(['uid', 'sys_language_uid', 'l10n_parent', 'l10n_source'], 'tx_formstudio_domain_model_form', ['uid' => $translationUid])
            ->fetchAssociative();
        self::assertIsArray($row);
        self::assertSame(1, (int)$row['sys_language_uid']);
        self::assertSame($defaultUid, (int)$row['l10n_parent']);

        // Attempting to localize a translated record itself must return 404
        self::assertSame(404, $this->post('localizeAction', ['uid' => $translationUid, 'languageId' => 2])->getStatusCode());

        // Direct FormRepository::localizeViaDataHandler for language 2
        $frUid = $this->get(FormRepository::class)->localizeViaDataHandler($defaultUid, 2);
        self::assertGreaterThan(0, $frUid);
        $frRow = $this->get(FormRepository::class)->findTranslationForLanguage($defaultUid, 2);
        self::assertIsArray($frRow);
        self::assertSame($frUid, (int)$frRow['uid']);
        self::assertSame(2, (int)$frRow['sys_language_uid']);
        self::assertSame($defaultUid, (int)$frRow['l10n_parent']);
    }

    #[Test]
    public function saveTranslationActionUpdatesTitleAndSanitizedOverlayWithoutTouchingParentSchema(): void
    {
        $this->setRealAdminUser();
        $defaultUid = $this->createDefaultForm('Original Title', 'save-translation-test');

        $parentBefore = $this->get(FormRepository::class)->findByUidForBackend($defaultUid);
        self::assertIsArray($parentBefore);

        // Saving before localization exists returns 404
        $notLocalizedResp = $this->post('saveTranslationAction', [
            'uid' => 0,
            'parentUid' => $defaultUid,
            'languageId' => 1,
            'title' => 'Kontakt',
            'overlay' => [],
        ]);
        self::assertSame(404, $notLocalizedResp->getStatusCode());

        // Localize first
        $localizeBody = $this->json($this->post('localizeAction', ['uid' => $defaultUid, 'languageId' => 1]));
        $translationUid = (int)$localizeBody['translation']['uid'];

        $saveResp = $this->post('saveTranslationAction', [
            'uid' => $translationUid,
            'parentUid' => $defaultUid,
            'languageId' => 1,
            'title' => 'Kontaktformular',
            'hidden' => false,
            'overlay' => [
                'submitLabel' => 'Absenden',
                'fields' => [
                    'full_name' => [
                        'label' => 'Vollständiger Name',
                        'labelHtml' => '<strong>Name</strong><script>alert(1)</script>',
                    ],
                ],
                'finishers' => [
                    '0' => [
                        'subject' => 'Neue Anfrage',
                        'messageHtml' => '<p>Danke</p><script>evil()</script>',
                    ],
                ],
            ],
        ]);
        self::assertSame(200, $saveResp->getStatusCode());
        $saveBody = $this->json($saveResp);
        self::assertTrue($saveBody['saved']);
        self::assertSame($translationUid, $saveBody['translation']['uid']);
        self::assertSame(1, $saveBody['translation']['languageId']);
        self::assertSame('Kontaktformular', $saveBody['translation']['title']);
        self::assertFalse($saveBody['translation']['hidden']);
        self::assertSame('Absenden', $saveBody['translation']['overlay']['submitLabel']);
        self::assertSame('Vollständiger Name', $saveBody['translation']['overlay']['fields']['full_name']['label']);
        self::assertSame('<strong>Name</strong>', $saveBody['translation']['overlay']['fields']['full_name']['labelHtml']);
        self::assertSame('<p>Danke</p>', $saveBody['translation']['overlay']['finishers']['0']['messageHtml']);

        // Parent default-language record remains untouched
        $parentAfter = $this->get(FormRepository::class)->findByUidForBackend($defaultUid);
        self::assertIsArray($parentAfter);
        self::assertSame('Original Title', $parentAfter['title']);
        self::assertSame($parentBefore['schema_json'], $parentAfter['schema_json']);

        // loadAction exposes recordTranslations keyed by stringified languageId
        $loadBody = $this->json($this->get_('loadAction', ['uid' => (string)$defaultUid]));
        self::assertSame([], $loadBody['form']['fileTranslations']);
        self::assertArrayHasKey('1', $loadBody['form']['recordTranslations']);
        self::assertSame('Kontaktformular', $loadBody['form']['recordTranslations']['1']['title']);
        self::assertSame('Absenden', $loadBody['form']['recordTranslations']['1']['overlay']['submitLabel']);
    }

    #[Test]
    public function findByUidWithOverlayRespectsStrictFallbackAndFreeSiteLanguageModes(): void
    {
        $this->setRealAdminUser();
        $defaultUid = $this->createDefaultForm('Default Contact', 'overlay-modes-test');

        $repository = $this->get(FormRepository::class);
        $deUid = $repository->localizeViaDataHandler($defaultUid, 1);
        $repository->saveTranslationOverlayViaDataHandler($deUid, 'Kontakt DE', [
            'submitLabel' => 'Absenden',
            'fields' => ['full_name' => ['label' => 'Vollständiger Name']],
        ], false);

        // 1. strict: visible translation returned; missing (lang 2) -> null; hidden -> null
        $deStrict = new SiteLanguage(1, 'de-DE', new Uri('/de/'), ['title' => 'German', 'fallbackType' => 'strict']);
        $frStrict = new SiteLanguage(2, 'fr-FR', new Uri('/fr/'), ['title' => 'French', 'fallbackType' => 'strict']);

        $resolvedDeStrict = $repository->findByUidWithOverlay($defaultUid, $deStrict);
        self::assertIsArray($resolvedDeStrict);
        self::assertSame('Kontakt DE', $resolvedDeStrict['title']);
        self::assertNull($repository->findByUidWithOverlay($defaultUid, $frStrict));

        // 2. fallback: visible translation returned; missing (lang 2) -> default record
        $deFallback = new SiteLanguage(1, 'de-DE', new Uri('/de/'), ['title' => 'German', 'fallbackType' => 'fallback', 'fallbacks' => '0']);
        $frFallback = new SiteLanguage(2, 'fr-FR', new Uri('/fr/'), ['title' => 'French', 'fallbackType' => 'fallback', 'fallbacks' => '0']);

        $resolvedDeFallback = $repository->findByUidWithOverlay($defaultUid, $deFallback);
        self::assertIsArray($resolvedDeFallback);
        self::assertSame('Kontakt DE', $resolvedDeFallback['title']);

        $resolvedFrFallback = $repository->findByUidWithOverlay($defaultUid, $frFallback);
        self::assertIsArray($resolvedFrFallback);
        self::assertSame('Default Contact', $resolvedFrFallback['title']);

        // 3. free: visible translation vs missing translation
        $deFree = new SiteLanguage(1, 'de-DE', new Uri('/de/'), ['title' => 'German', 'fallbackType' => 'free']);
        $frFree = new SiteLanguage(2, 'fr-FR', new Uri('/fr/'), ['title' => 'French', 'fallbackType' => 'free']);

        $resolvedDeFree = $repository->findByUidWithOverlay($defaultUid, $deFree);
        self::assertIsArray($resolvedDeFree);
        $resolvedFrFree = $repository->findByUidWithOverlay($defaultUid, $frFree);
        self::assertTrue($resolvedFrFree === null || $resolvedFrFree['title'] === 'Default Contact');

        // 4. Hidden translation: strict -> null, fallback -> default record
        $repository->saveTranslationOverlayViaDataHandler($deUid, 'Kontakt DE', [
            'submitLabel' => 'Absenden',
        ], true);

        self::assertNull($repository->findByUidWithOverlay($defaultUid, $deStrict));
        $resolvedHiddenFallback = $repository->findByUidWithOverlay($defaultUid, $deFallback);
        self::assertIsArray($resolvedHiddenFallback);
        self::assertSame('Default Contact', $resolvedHiddenFallback['title']);
    }

    #[Test]
    public function deniedLanguageIsRejectedAcrossLocalizeSaveTranslationLoadAndModuleLanguages(): void
    {
        $this->setRealAdminUser();
        $defaultUid = $this->createDefaultForm('Restricted Lang Form', 'lang-perm-test');
        $repository = $this->get(FormRepository::class);
        $deUid = $repository->localizeViaDataHandler($defaultUid, 1);
        $frUid = $repository->localizeViaDataHandler($defaultUid, 2);
        self::assertGreaterThan(0, $deUid);
        self::assertGreaterThan(0, $frUid);

        // Non-admin editor allowed ONLY for language 0 and 1 (German), NOT language 2 (French)
        $this->setRealLanguageRestrictedEditor('0,1');

        $deniedMessage = ValidationTranslator::translateBackend('formstudio.error.language_denied');

        $locDenied = $this->post('localizeAction', ['uid' => $defaultUid, 'languageId' => 2]);
        self::assertSame(403, $locDenied->getStatusCode());
        self::assertSame($deniedMessage, $this->json($locDenied)['error']);

        $saveDenied = $this->post('saveTranslationAction', [
            'uid' => $frUid,
            'parentUid' => $defaultUid,
            'languageId' => 2,
            'title' => 'Formulaire FR',
            'overlay' => [],
        ]);
        self::assertSame(403, $saveDenied->getStatusCode());
        self::assertSame($deniedMessage, $this->json($saveDenied)['error']);

        // Allowed language 1 succeeds
        $saveAllowed = $this->post('saveTranslationAction', [
            'uid' => $deUid,
            'parentUid' => $defaultUid,
            'languageId' => 1,
            'title' => 'Formular DE',
            'overlay' => ['submitLabel' => 'Senden'],
        ]);
        self::assertSame(200, $saveAllowed->getStatusCode());

        // loadAction filters out unauthorized language 2 from recordTranslations
        $loadBody = $this->json($this->get_('loadAction', ['uid' => (string)$defaultUid]));
        self::assertArrayHasKey('1', $loadBody['form']['recordTranslations']);
        self::assertArrayNotHasKey('2', $loadBody['form']['recordTranslations']);

        // FormModuleController::collectSiteLanguages filters out unauthorized language 2
        $enLang = new SiteLanguage(0, 'en-US', new Uri('/'), ['title' => 'English']);
        $deLang = new SiteLanguage(1, 'de-DE', new Uri('/de/'), ['title' => 'German']);
        $frLang = new SiteLanguage(2, 'fr-FR', new Uri('/fr/'), ['title' => 'French']);
        $site = self::createStub(Site::class);
        $site->method('getAllLanguages')->willReturn([$enLang, $deLang, $frLang]);

        $siteFinder = self::createStub(SiteFinder::class);
        $siteFinder->method('getAllSites')->willReturn([$site]);

        $moduleController = new FormModuleController(
            $this->get(ModuleTemplateFactory::class),
            $this->get(PageRenderer::class),
            $this->get(UriBuilder::class),
            $repository,
            $this->get(IconFactory::class),
            [],
            $siteFinder,
            $this->get(ValidationTranslator::class),
            null,
            [],
            [],
            null,
            $this->get(BackendPermissionService::class),
        );

        $route = new Route('/module/web/formstudio', ['packageName' => 'rzt/formstudio']);
        $request = (new ServerRequest('https://example.org/typo3/module/web/formstudio', 'GET', 'php://input', [], [
            'HTTP_HOST' => 'example.org',
            'HTTPS' => 'on',
            'REQUEST_URI' => '/typo3/module/web/formstudio',
        ]))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('route', $route)
            ->withQueryParams(['id' => '1']);
        $request = $request->withAttribute('normalizedParams', NormalizedParams::createFromRequest($request));
        $GLOBALS['TYPO3_REQUEST'] = $request;

        $previousLang = $GLOBALS['LANG'] ?? null;
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($GLOBALS['BE_USER']);
        try {
            $moduleResponse = $moduleController->handleRequest($request);
        } finally {
            $GLOBALS['LANG'] = $previousLang;
        }
        $html = (string)$moduleResponse->getBody();
        self::assertSame(1, preg_match('/data-site-languages="([^"]*)"/', $html, $langMatches));
        $siteLanguages = json_decode(html_entity_decode($langMatches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([0, 1], array_column($siteLanguages, 'id'));

        self::assertSame(1, preg_match('/data-ajax-endpoints="([^"]*)"/', $html, $endpointMatches));
        $ajaxEndpoints = json_decode(html_entity_decode($endpointMatches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('localize', $ajaxEndpoints);
        self::assertArrayHasKey('saveTranslation', $ajaxEndpoints);
    }

    #[Test]
    public function backendListActionReturnsOnlyDefaultLanguageRecords(): void
    {
        $this->setRealAdminUser();
        $defaultUid = $this->createDefaultForm('Primary Form', 'list-default-only');

        $repository = $this->get(FormRepository::class);
        $repository->localizeViaDataHandler($defaultUid, 1);
        $repository->localizeViaDataHandler($defaultUid, 2);

        $listBody = $this->json($this->get_('listAction'));
        self::assertCount(1, $listBody['forms']);
        self::assertSame($defaultUid, $listBody['forms'][0]['uid']);
        self::assertSame('Primary Form', $listBody['forms'][0]['title']);
    }
}
