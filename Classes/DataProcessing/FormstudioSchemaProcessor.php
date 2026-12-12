<?php

declare(strict_types=1);

namespace Rzt\Formstudio\DataProcessing;

use Doctrine\DBAL\ParameterType;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ServerRequestInterface;
use Rzt\Formstudio\Configuration\FormstudioSettingsService;
use Rzt\Formstudio\Domain\Repository\FormRepository;
use Rzt\Formstudio\Event\BeforeSchemaRenderEvent;
use Rzt\Formstudio\Event\ResolveFormSchemaEvent;
use Rzt\Formstudio\FormDefinition\FormDefinitionRegistry;
use Rzt\Formstudio\Rendering\SchemaHtmlRenderer;
use Rzt\Formstudio\Security\NoJsStateService;
use Rzt\Formstudio\Security\SchemaSanitizer;
use Rzt\Formstudio\Security\SubmissionTokenService;
use Rzt\Formstudio\Service\OverrideParserService;
use Rzt\Formstudio\Service\SchemaTranslationService;
use Rzt\Formstudio\Service\UploadMimePolicy;
use Rzt\Formstudio\Validation\ValidationTranslator;
use TYPO3\CMS\Core\Cache\CacheDataCollectorInterface;
use TYPO3\CMS\Core\Cache\CacheTag;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\CMS\Frontend\ContentObject\DataProcessorInterface;

final class FormstudioSchemaProcessor implements DataProcessorInterface
{
    /**
     * Process-wide recursion guard preventing direct or mutual contentElement cycles (A -> B -> A).
     *
     * @var array<int, true>
     */
    private static array $activeCeStack = [];

    public function __construct(
        private readonly FormRepository $formRepository,
        private readonly SubmissionTokenService $tokenService,
        private readonly PageRenderer $pageRenderer,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly ?SchemaSanitizer $schemaSanitizer = null,
        private readonly ?ConnectionPool $connectionPool = null,
        private readonly ?ValidationTranslator $validationTranslator = null,
        private readonly ?SchemaTranslationService $translationService = null,
        private readonly ?OverrideParserService $overrideParserService = null,
        private readonly ?FormstudioSettingsService $settingsService = null,
        private readonly ?FormDefinitionRegistry $formDefinitionRegistry = null,
        private readonly ?NoJsStateService $noJsStateService = null,
        private readonly ?SchemaHtmlRenderer $schemaHtmlRenderer = null,
    ) {}

    /**
     * @param array<string, mixed> $contentObjectConfiguration
     * @param array<string, mixed> $processorConfiguration
     * @param array<string, mixed> $processedData
     * @return array<string, mixed>
     */
    public function process(
        ContentObjectRenderer $cObj,
        array $contentObjectConfiguration,
        array $processorConfiguration,
        array $processedData,
    ): array {
        $targetVariableName = $cObj->stdWrapValue('as', $processorConfiguration, 'formstudioConfig');
        $data = is_array($processedData['data'] ?? null) ? $processedData['data'] : [];
        $formUid = isset($data['tx_formstudio_form']) ? (int)$data['tx_formstudio_form'] : 0;
        $overrides = ($this->overrideParserService ?? new OverrideParserService())->parse($data['tx_formstudio_overrides'] ?? null);

        $request = $cObj->getRequest();
        $language = $request->getAttribute('language');

        $formRecord = null;
        if ($formUid > 0) {
            $formRecord = $this->formRepository->findByUidWithOverlay(
                $formUid,
                $language instanceof SiteLanguage ? $language : null
            );
        } elseif (isset($overrides['formIdentifier']) && is_string($overrides['formIdentifier']) && trim($overrides['formIdentifier']) !== '') {
            $formRecord = $this->formDefinitionRegistry?->findByIdentifier(trim($overrides['formIdentifier']));
        }

        if ($formRecord === null) {
            $processedData[(string)$targetVariableName] = null;
            return $processedData;
        }

        $this->pageRenderer->loadJavaScriptModule('@rzt/formstudio/frontend-form.js');

        $resolvedFormUid = (int)($formRecord['uid'] ?? 0);
        $formIdentifier = (string)($formRecord['identifier'] ?? '');
        $cacheDataCollector = $request->getAttribute('frontend.cache.collector');
        if ($cacheDataCollector instanceof CacheDataCollectorInterface) {
            if ($resolvedFormUid > 0) {
                $cacheDataCollector->addCacheTags(new CacheTag('tx_formstudio_form_' . $resolvedFormUid));
            } elseif ($formIdentifier !== '') {
                $cacheDataCollector->addCacheTags(new CacheTag('tx_formstudio_form_' . $formIdentifier));
            }
        }

        $sanitizer = $this->schemaSanitizer ?? new SchemaSanitizer();

        $rawSchema = json_decode((string)($formRecord['schema_json'] ?? '[]'), true);
        $schema = $sanitizer->sanitizeSchema(is_array($rawSchema) ? $rawSchema : []);

        $schemaConfig = $this->settingsService?->getSchemaConfig($request);
        $allowedNodeTypes = $schemaConfig['allowedNodeTypes'] ?? [];
        $schema = $sanitizer->filterByAllowedTypes($schema, $allowedNodeTypes);
        $allowRawHtmlNodes = ($schemaConfig['allowRawHtmlNodes'] ?? true) !== false;
        if ($allowRawHtmlNodes === false) {
            $schema = $this->stripRawHtmlNodes($schema);
        }

        $rawStyling = json_decode((string)($formRecord['styling_json'] ?? ''), true);
        $styling = $sanitizer->sanitizeStyling(is_array($rawStyling) ? $rawStyling : []);

        $pageUid = isset($data['pid']) && (int)$data['pid'] > 0
            ? (int)$data['pid']
            : (int)($formRecord['pid'] ?? 0);
        $contentElementUid = isset($data['uid']) ? (int)$data['uid'] : 0;

        $locale = 'en';
        $endpointBase = '';
        if ($language instanceof SiteLanguage) {
            $fullLocale = str_replace('_', '-', trim($language->getLocale()->getName()));
            $locale = $fullLocale !== '' ? $fullLocale : strtolower($language->getLocale()->getLanguageCode());
            $basePath = rtrim($language->getBase()->getPath(), '/');
            if ($basePath !== '' && str_starts_with($basePath, '/')) {
                $endpointBase = $basePath;
            }
        }
        $normalizedLocale = $locale !== '' ? $locale : 'en';
        $localeTarget = $language instanceof SiteLanguage ? $language : $normalizedLocale;

        $translationService = $this->translationService ?? new SchemaTranslationService(schemaSanitizer: $sanitizer);
        $translations = $translationService->buildOverlayMapForLocale($formRecord, $localeTarget);
        $translationFile = isset($overrides['translationFile']) && is_string($overrides['translationFile']) && trim($overrides['translationFile']) !== ''
            ? trim($overrides['translationFile'])
            : null;
        if ($translationFile === null && $this->settingsService !== null) {
            $settingsTranslationFile = trim($this->settingsService->getString('i18n.translationOverrideFile', '', $request));
            if ($settingsTranslationFile !== '') {
                $translationFile = $settingsTranslationFile;
            }
        }

        $title = $translationService->translateTitle(
            (string)($formRecord['title'] ?? ''),
            $translations,
            $localeTarget,
            $translationFile
        );
        $styling = $sanitizer->sanitizeStyling(
            $translationService->translateStyling($styling, $translations, $localeTarget, $translationFile)
        );
        $schema = $translationService->translateSchema($schema, $translations, $localeTarget, $translationFile);
        $schema = $translationService->resolveTypoLinksInSchema($schema, $request, $cObj);

        if (isset($overrides['thankYouHtml']) && is_string($overrides['thankYouHtml']) && trim($overrides['thankYouHtml']) !== '') {
            $resolvedThankYou = $translationService->resolveTypoLinksInHtml($overrides['thankYouHtml'], $request, $cObj);
            $overrides['thankYouHtml'] = trim($sanitizer->sanitizeBlockHtml($resolvedThankYou));
        }

        // Resolve embedded TYPO3 contentElement nodes server-side via RECORDS cObject
        $pushedSelf = false;
        if ($contentElementUid > 0 && !isset(self::$activeCeStack[$contentElementUid])) {
            self::$activeCeStack[$contentElementUid] = true;
            $pushedSelf = true;
        }
        try {
            $schema = $this->resolveEmbeddedContentElements($schema, $cObj);
        } finally {
            if ($pushedSelf) {
                unset(self::$activeCeStack[$contentElementUid]);
            }
        }

        // Dispatch ResolveFormSchemaEvent before BeforeSchemaRenderEvent so dynamic schema changes stay in sync with submission validation
        $resolveEvent = new ResolveFormSchemaEvent(
            $formRecord,
            $schema,
            $pageUid,
            $contentElementUid,
            $normalizedLocale,
            $request
        );
        /** @var ResolveFormSchemaEvent $resolveEvent */
        $resolveEvent = $this->eventDispatcher->dispatch($resolveEvent);
        $schema = $resolveEvent->getSchema();

        // Allow project extensions to inject dynamic options, prefills, or custom schema tweaks
        $event = new BeforeSchemaRenderEvent(
            $formRecord,
            $schema,
            $overrides,
            [],
            $pageUid,
            $contentElementUid,
            $normalizedLocale,
            $request,
            $cObj
        );
        /** @var BeforeSchemaRenderEvent $event */
        $event = $this->eventDispatcher->dispatch($event);

        $translator = $this->validationTranslator ?? new ValidationTranslator();
        // Defense in depth: event listeners must not re-introduce node types the site does not allow
        $finalSchema = $sanitizer->filterByAllowedTypes($event->getSchema(), $allowedNodeTypes);
        if ($allowRawHtmlNodes === false) {
            $finalSchema = $this->stripRawHtmlNodes($finalSchema);
        }

        // Honest file picker: `accept` reflects what the server will really take (field mime rule ∩ site allowedMimes)
        /** @var array<int, mixed> $finalSchema */
        $finalSchema = UploadMimePolicy::applyAcceptToSchema(
            $finalSchema,
            $this->settingsService?->getUploadConfig($request)['allowedMimes'] ?? UploadMimePolicy::DEFAULT_ALLOWED_MIMES
        );

        $tokenScopeUid = $resolvedFormUid > 0
            ? $resolvedFormUid
            : (((int)crc32($formIdentifier) & 0x7FFFFFFF) ?: 1);

        $formQueryParam = $resolvedFormUid > 0
            ? 'formUid=' . $resolvedFormUid
            : 'formIdentifier=' . rawurlencode($formIdentifier);

        $fallbackLocale = trim($this->settingsService?->getString('i18n.fallbackLocale', 'en', $request) ?? 'en');
        if (preg_match('/^[a-zA-Z]{2,3}(?:[_-][a-zA-Z0-9]{2,8})*$/', $fallbackLocale) !== 1) {
            $fallbackLocale = 'en';
        }

        $i18n = $translator->getFrontendI18nBundle($localeTarget);
        $noJsI18nDefaults = [
            'ui.conditional_hint' => 'Only needed if the matching condition above applies.',
            'ui.error_summary_heading' => 'Please correct the following errors:',
            'ui.honeypot_label' => 'Leave this field empty',
            'error.nojs_disabled' => 'Form submission without JavaScript is disabled on this site. Please enable JavaScript and reload the page.',
            'error.spam_detected' => 'Your submission could not be accepted. Please try again.',
        ];
        foreach ($noJsI18nDefaults as $i18nKey => $fallbackText) {
            if (!isset($i18n[$i18nKey]) || $i18n[$i18nKey] === '' || $i18n[$i18nKey] === $i18nKey) {
                $resolved = $translator->resolve($i18nKey, [], $localeTarget);
                $i18n[$i18nKey] = ($resolved !== '' && $resolved !== $i18nKey) ? $resolved : $fallbackText;
            }
        }

        $resolvedOverrides = $event->getOverrides();
        $submitEndpoint = $endpointBase . '/_formstudio/submit';

        $queryParams = $request->getQueryParams();
        $stateId = isset($queryParams['formstudio_state']) && is_string($queryParams['formstudio_state'])
            ? trim($queryParams['formstudio_state'])
            : '';
        $resultToken = isset($queryParams['formstudio_result']) && is_string($queryParams['formstudio_result'])
            ? trim($queryParams['formstudio_result'])
            : '';

        $noJsResult = ($resultToken !== '' && $this->noJsStateService !== null)
            ? $this->noJsStateService->loadResult($resultToken, $resolvedFormUid, $contentElementUid)
            : null;
        $validationState = ($noJsResult === null && $stateId !== '' && $this->noJsStateService !== null)
            ? $this->noJsStateService->loadValidationState($stateId, $resolvedFormUid, $contentElementUid)
            : null;

        if (
            $noJsResult !== null
            && $noJsResult['thankYouHtml'] === ''
            && isset($resolvedOverrides['thankYouHtml'])
            && is_string($resolvedOverrides['thankYouHtml'])
            && trim($resolvedOverrides['thankYouHtml']) !== ''
        ) {
            $noJsResult['thankYouHtml'] = trim($resolvedOverrides['thankYouHtml']);
        }

        $noJsConfig = $this->settingsService?->getNoJsConfig($request) ?? [
            'spamProtection' => 'honeypot',
            'tokenTtl' => 86400,
        ];
        $noJsSpamProtection = ($noJsConfig['spamProtection'] ?? 'honeypot') === 'off' ? 'off' : 'honeypot';
        $noJsToken = $this->tokenService->generateNoJsToken($tokenScopeUid);
        $returnUrl = $this->buildNoJsReturnUrl($request);

        $submitLabel = '';
        if (isset($resolvedOverrides['submitLabel']) && is_string($resolvedOverrides['submitLabel']) && trim($resolvedOverrides['submitLabel']) !== '') {
            $submitLabel = trim($resolvedOverrides['submitLabel']);
        } elseif (isset($styling['submitLabel']) && is_string($styling['submitLabel']) && trim($styling['submitLabel']) !== '') {
            $submitLabel = trim($styling['submitLabel']);
        }

        $formDomId = $contentElementUid > 0
            ? sprintf('formstudio-form-%d-%d', $contentElementUid, $resolvedFormUid)
            : sprintf('formstudio-form-%d', $resolvedFormUid);

        $noJsValues = $validationState !== null ? $validationState['values'] : $event->getInitialValues();
        $noJsErrors = $validationState !== null ? $validationState['errors'] : [];
        $noJsFormError = $validationState !== null ? $validationState['formError'] : '';

        $renderer = $this->schemaHtmlRenderer ?? new SchemaHtmlRenderer($sanitizer);
        $noJsHtml = $renderer->render($finalSchema, [
            'formUid' => $resolvedFormUid,
            'formIdentifier' => $formIdentifier,
            'pageUid' => $pageUid,
            'contentElementUid' => $contentElementUid,
            'locale' => $normalizedLocale,
            'submitEndpoint' => $submitEndpoint,
            'returnUrl' => $returnUrl,
            'noJsToken' => $noJsToken,
            'styling' => $styling,
            'submitLabel' => $submitLabel,
            'i18n' => $i18n,
            'spamProtection' => $noJsSpamProtection,
            'values' => $noJsValues,
            'errors' => $noJsErrors,
            'formError' => $noJsFormError,
            'hasState' => $validationState !== null,
            'result' => $noJsResult,
            'formDomId' => $formDomId,
        ]);

        $configPayload = [
            'formUid' => $resolvedFormUid,
            'pageUid' => $pageUid,
            'contentElementUid' => $contentElementUid,
            'locale' => $normalizedLocale,
            'fallbackLocale' => $fallbackLocale,
            'identifier' => $formIdentifier,
            'title' => $title,
            'schema' => $finalSchema,
            'styling' => $styling,
            'overrides' => $resolvedOverrides,
            'initialValues' => $event->getInitialValues(),
            'i18n' => $i18n,
            'csrfToken' => $this->tokenService->generateToken($tokenScopeUid),
            'submitEndpoint' => $submitEndpoint,
            'schemaEndpoint' => $endpointBase . '/_formstudio/schema?' . $formQueryParam,
            'challengeEndpoint' => $endpointBase . '/_formstudio/challenge',
            'tokenEndpoint' => $endpointBase . '/_formstudio/token?' . $formQueryParam,
        ];

        $processedData[(string)$targetVariableName] = [
            'uid' => $resolvedFormUid,
            'title' => $title,
            'identifier' => $formIdentifier,
            'jsonAttributes' => json_encode($configPayload, JSON_THROW_ON_ERROR),
            'noJsHtml' => $noJsHtml,
        ];

        return $processedData;
    }

    private function buildNoJsReturnUrl(ServerRequestInterface $request): string
    {
        $uri = $request->getUri();
        $path = $uri->getPath();
        if ($path === '') {
            $path = '/';
        }

        $rawQuery = $uri->getQuery();
        if ($rawQuery === '') {
            return $path;
        }

        parse_str($rawQuery, $queryParams);
        unset($queryParams['formstudio_state'], $queryParams['formstudio_result']);
        if ($queryParams === []) {
            return $path;
        }

        return $path . '?' . http_build_query($queryParams);
    }

    /**
     * @param array<int, mixed> $nodes
     * @return list<array<string, mixed>>
     */
    private function stripRawHtmlNodes(array $nodes): array
    {
        $filtered = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            if (($node['$formkit'] ?? null) === 'html') {
                continue;
            }
            if (isset($node['children']) && is_array($node['children'])) {
                $node['children'] = $this->stripRawHtmlNodes($node['children']);
            }
            if (isset($node['then']) && is_array($node['then'])) {
                if (array_is_list($node['then'])) {
                    $node['then'] = $this->stripRawHtmlNodes($node['then']);
                } elseif (($node['then']['$formkit'] ?? null) === 'html') {
                    unset($node['then']);
                } else {
                    $cleanedThen = $this->stripRawHtmlNodes([$node['then']]);
                    if ($cleanedThen !== []) {
                        $node['then'] = $cleanedThen[0];
                    } else {
                        unset($node['then']);
                    }
                }
            }
            $filtered[] = $node;
        }
        return $filtered;
    }

    /**
     * @param array<int, mixed> $nodes
     * @return array<int, mixed>
     */
    private function resolveEmbeddedContentElements(array $nodes, ContentObjectRenderer $cObj): array
    {
        foreach ($nodes as $index => $node) {
            if (!is_array($node)) {
                continue;
            }

            if (($node['$formkit'] ?? null) === 'contentElement') {
                $ceUid = isset($node['contentElementUid']) ? (int)$node['contentElementUid'] : 0;
                if ($ceUid > 0 && !isset(self::$activeCeStack[$ceUid]) && $this->isContentElementPageAccessible($ceUid)) {
                    self::$activeCeStack[$ceUid] = true;
                    try {
                        $node['_renderedHtml'] = $cObj->cObjGetSingle('RECORDS', [
                            'tables' => 'tt_content',
                            'source' => (string)$ceUid,
                            'dontCheckPid' => 1,
                        ]);
                    } finally {
                        unset(self::$activeCeStack[$ceUid]);
                    }
                }
            }

            if (isset($node['children']) && is_array($node['children'])) {
                $node['children'] = $this->resolveEmbeddedContentElements($node['children'], $cObj);
            }

            $nodes[$index] = $node;
        }

        return $nodes;
    }

    private function isContentElementPageAccessible(int $ceUid): bool
    {
        if ($this->connectionPool === null) {
            return true;
        }

        $contentQb = $this->connectionPool->getQueryBuilderForTable('tt_content');
        $contentRow = $contentQb
            ->select('uid', 'pid', 'fe_group')
            ->from('tt_content')
            ->where(
                $contentQb->expr()->eq('uid', $contentQb->createNamedParameter($ceUid, ParameterType::INTEGER))
            )
            ->executeQuery()
            ->fetchAssociative();

        if (!is_array($contentRow)) {
            return false;
        }

        $pid = (int)($contentRow['pid'] ?? 0);
        if ($pid <= 0) {
            return false;
        }

        $pageQb = $this->connectionPool->getQueryBuilderForTable('pages');
        $pageRow = $pageQb
            ->select('uid', 'fe_group')
            ->from('pages')
            ->where(
                $pageQb->expr()->eq('uid', $pageQb->createNamedParameter($pid, ParameterType::INTEGER))
            )
            ->executeQuery()
            ->fetchAssociative();

        return is_array($pageRow);
    }
}
