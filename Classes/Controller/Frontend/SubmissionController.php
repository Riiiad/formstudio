<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Controller\Frontend;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Log\LoggerInterface;
use Rzt\Formstudio\Configuration\FormstudioSettingsService;
use Rzt\Formstudio\Domain\Repository\FormRepository;
use Rzt\Formstudio\Event\ResolveFormSchemaEvent;
use Rzt\Formstudio\Finisher\FinisherRunner;
use Rzt\Formstudio\FormDefinition\FormDefinitionRegistry;
use Rzt\Formstudio\Security\AltchaService;
use Rzt\Formstudio\Security\NoJsStateService;
use Rzt\Formstudio\Security\PayloadCryptoService;
use Rzt\Formstudio\Security\SchemaSanitizer;
use Rzt\Formstudio\Security\SignedDownloadService;
use Rzt\Formstudio\Security\SubmissionTokenService;
use Rzt\Formstudio\Service\FileUploadService;
use Rzt\Formstudio\Service\SchemaTranslationService;
use Rzt\Formstudio\Service\UploadMimePolicy;
use Rzt\Formstudio\Validation\SchemaValidator;
use Rzt\Formstudio\Validation\ValidationTranslator;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\UserAspect;
use TYPO3\CMS\Core\Crypto\HashService;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;

final readonly class SubmissionController
{
    public function __construct(
        private FormRepository $formRepository,
        private SchemaValidator $schemaValidator,
        private FinisherRunner $finisherRunner,
        private SubmissionTokenService $tokenService,
        private AltchaService $altchaService,
        private FileUploadService $fileUploadService,
        private ?SchemaSanitizer $schemaSanitizer = null,
        private ?EventDispatcherInterface $eventDispatcher = null,
        private ?Context $context = null,
        private ?LogManager $logManager = null,
        private ?ValidationTranslator $validationTranslator = null,
        private ?SchemaTranslationService $translationService = null,
        private ?FormstudioSettingsService $settingsService = null,
        private ?SignedDownloadService $signedDownloadService = null,
        private ?ResourceFactory $resourceFactory = null,
        private ?FormDefinitionRegistry $formDefinitionRegistry = null,
        private ?LoggerInterface $logger = null,
        private ?NoJsStateService $noJsStateService = null,
    ) {}

    public function handleChallengeRequest(?ServerRequestInterface $request = null): ResponseInterface
    {
        $localeTarget = $request !== null ? $this->resolveRequestLocale($request) : 'en';
        if ($request !== null && !$this->tokenService->checkRateLimit($request, 0, 30, 60)) {
            return new JsonResponse([
                'error' => $this->getTranslator()->resolve('error.rate_limit_challenge', [], $localeTarget),
            ], 429);
        }

        $securityConfig = $this->settingsService?->getSecurityConfig($request) ?? [];
        $maxNumber = isset($securityConfig['altchaMaxNumber']) && is_numeric($securityConfig['altchaMaxNumber']) && (int)$securityConfig['altchaMaxNumber'] > 0
            ? (int)$securityConfig['altchaMaxNumber']
            : 25000;
        $ttl = isset($securityConfig['altchaTtl']) && is_numeric($securityConfig['altchaTtl']) && (int)$securityConfig['altchaTtl'] > 0
            ? (int)$securityConfig['altchaTtl']
            : 300;

        return new JsonResponse(
            $this->altchaService->createChallenge($maxNumber, $ttl),
            200,
            ['Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0']
        );
    }

    public function handleDownloadRequest(ServerRequestInterface $request): ResponseInterface
    {
        $localeTarget = $this->resolveRequestLocale($request);
        if (!$this->tokenService->checkRateLimit($request, 0, 60, 60)) {
            return new JsonResponse([
                'error' => $this->getTranslator()->resolve('error.rate_limit', [], $localeTarget),
            ], 429, ['Cache-Control' => 'no-store']);
        }

        $queryParams = $request->getQueryParams();
        $fileUid = isset($queryParams['file']) && is_numeric($queryParams['file']) ? (int)$queryParams['file'] : 0;
        $exp = isset($queryParams['exp']) && is_numeric($queryParams['exp']) ? (int)$queryParams['exp'] : 0;
        $sig = isset($queryParams['sig']) && is_string($queryParams['sig']) ? $queryParams['sig'] : '';

        if (
            $this->signedDownloadService === null
            || $this->resourceFactory === null
            || $fileUid <= 0
            || !$this->signedDownloadService->validateDownloadSignature($fileUid, $exp, $sig)
        ) {
            return new JsonResponse(
                ['error' => 'Invalid or expired download link.'],
                403,
                ['Cache-Control' => 'no-store']
            );
        }

        try {
            $file = $this->resourceFactory->getFileObject($fileUid);
            if (!$file->exists()) {
                return new JsonResponse(['error' => 'File not found.'], 404, ['Cache-Control' => 'no-store']);
            }

            $contents = $file->getContents();
            $rawName = $file->getName();
            $safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', $rawName);
            $safeName = is_string($safeName) && $safeName !== '' ? $safeName : 'download';
            $mimeType = $file->getMimeType();
            $contentType = $mimeType !== '' ? $mimeType : 'application/octet-stream';

            return (new Response())
                ->withStatus(200)
                ->withHeader('Content-Type', $contentType)
                ->withHeader('Content-Disposition', sprintf('attachment; filename="%s"', $safeName))
                ->withHeader('X-Content-Type-Options', 'nosniff')
                ->withHeader('Cache-Control', 'private, no-store, no-cache, must-revalidate')
                ->withBody((new StreamFactory())->createStream($contents));
        } catch (\Throwable $e) {
            $this->getLogger()?->warning('Signed download delivery failed', [
                'fileUid' => $fileUid,
                'exception' => $e->getMessage(),
            ]);

            return new JsonResponse(['error' => 'File not found.'], 404, ['Cache-Control' => 'no-store']);
        }
    }

    public function handleTokenRequest(ServerRequestInterface $request): ResponseInterface
    {
        $localeTarget = $this->resolveRequestLocale($request);
        $translator = $this->getTranslator();

        if (!$this->tokenService->checkRateLimit($request, 0, 30, 60)) {
            return new JsonResponse([
                'error' => $translator->resolve('error.rate_limit_token', [], $localeTarget),
            ], 429);
        }

        $queryParams = $request->getQueryParams();
        $formUid = isset($queryParams['formUid']) ? (int)$queryParams['formUid'] : 0;
        $formIdentifier = isset($queryParams['formIdentifier']) && is_string($queryParams['formIdentifier'])
            ? trim($queryParams['formIdentifier'])
            : '';

        if ($formUid <= 0 && $formIdentifier === '') {
            return new JsonResponse([
                'error' => $translator->resolve('error.missing_form_uid', [], $localeTarget),
            ], 400);
        }

        if ($formUid > 0) {
            $frontendUserGroupIds = $this->resolveFrontendUserGroupIds($request);
            if (
                !$this->formRepository->isFormAccessibleInFrontend($formUid, $frontendUserGroupIds)
                || $this->formRepository->findByUid($formUid) === null
            ) {
                return new JsonResponse([
                    'error' => $translator->resolve('error.form_not_found', [], $localeTarget),
                ], 404);
            }
            $tokenScopeUid = $formUid;
        } else {
            $fileForm = $this->formDefinitionRegistry?->findByIdentifier($formIdentifier, 'file');
            if ($fileForm === null) {
                return new JsonResponse([
                    'error' => $translator->resolve('error.form_not_found', [], $localeTarget),
                ], 404);
            }
            $tokenScopeUid = ((int)crc32($formIdentifier) & 0x7FFFFFFF) ?: 1;
        }

        return new JsonResponse(
            [
                'csrfToken' => $this->tokenService->generateToken($tokenScopeUid),
            ],
            200,
            [
                'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
                'Pragma' => 'no-cache',
            ]
        );
    }

    public function handleSchemaRequest(ServerRequestInterface $request): ResponseInterface
    {
        $localeTarget = $this->resolveRequestLocale($request);
        $translator = $this->getTranslator();

        if (!$this->tokenService->checkRateLimit($request, 0, 30, 60)) {
            return new JsonResponse([
                'error' => $translator->resolve('error.rate_limit_schema', [], $localeTarget),
            ], 429);
        }

        $queryParams = $request->getQueryParams();
        $formUid = isset($queryParams['formUid']) ? (int)$queryParams['formUid'] : 0;

        if ($formUid <= 0) {
            return new JsonResponse([
                'error' => $translator->resolve('error.missing_form_uid', [], $localeTarget),
            ], 400);
        }

        $frontendUserGroupIds = $this->resolveFrontendUserGroupIds($request);
        if (!$this->formRepository->isFormAccessibleInFrontend($formUid, $frontendUserGroupIds)) {
            return new JsonResponse([
                'error' => $translator->resolve('error.form_not_found', [], $localeTarget),
            ], 404);
        }

        $siteLanguage = $request->getAttribute('language');
        $formRecord = $this->formRepository->findByUidWithOverlay(
            $formUid,
            $siteLanguage instanceof SiteLanguage ? $siteLanguage : null
        );
        if ($formRecord === null) {
            return new JsonResponse([
                'error' => $translator->resolve('error.form_not_found', [], $localeTarget),
            ], 404);
        }

        $schema = json_decode((string)$formRecord['schema_json'], true);
        $schemaList = is_array($schema) ? $schema : [];
        $sanitizer = $this->schemaSanitizer ?? new SchemaSanitizer();
        $schemaList = $sanitizer->sanitizeSchema($schemaList);
        $schemaList = $sanitizer->filterByAllowedTypes(
            $schemaList,
            $this->settingsService?->getSchemaConfig($request)['allowedNodeTypes'] ?? []
        );

        $translationService = $this->getTranslationService();
        $translations = $translationService->buildOverlayMapForLocale($formRecord, $localeTarget);
        $title = $translationService->translateTitle((string)$formRecord['title'], $translations, $localeTarget);
        $schemaList = $translationService->translateSchema($schemaList, $translations, $localeTarget);
        $schemaList = $translationService->resolveTypoLinksInSchema($schemaList, $request);
        /** @var array<int, mixed> $schemaList */
        $schemaList = UploadMimePolicy::applyAcceptToSchema(
            $schemaList,
            $this->settingsService?->getUploadConfig($request)['allowedMimes'] ?? UploadMimePolicy::DEFAULT_ALLOWED_MIMES
        );

        $endpointBase = $this->resolveEndpointBase($request);

        return new JsonResponse(
            [
                'uid' => (int)$formRecord['uid'],
                'title' => $title,
                'identifier' => (string)$formRecord['identifier'],
                'schema' => $schemaList,
                'csrfToken' => $this->tokenService->generateToken((int)$formRecord['uid']),
                'challengeEndpoint' => $endpointBase . '/_formstudio/challenge',
                'tokenEndpoint' => $endpointBase . '/_formstudio/token?formUid=' . (int)$formRecord['uid'],
            ],
            200,
            [
                'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
                'Pragma' => 'no-cache',
            ]
        );
    }

    public function handleSubmission(ServerRequestInterface $request): ResponseInterface
    {
        $contentType = strtolower($request->getHeaderLine('Content-Type'));
        $isMultipart = str_contains($contentType, 'multipart/form-data');
        $isFormUrlEncoded = str_contains($contentType, 'application/x-www-form-urlencoded');

        $body = [];
        $dataWasJsonString = false;
        if ($isMultipart) {
            $parsed = $request->getParsedBody();
            $body = is_array($parsed) ? $parsed : [];
            if (isset($body['data']) && is_string($body['data'])) {
                $dataWasJsonString = true;
                $decodedData = json_decode($body['data'], true);
                $body['data'] = is_array($decodedData) ? $decodedData : [];
            }
        } else {
            $rawBody = (string)$request->getBody();
            $decoded = json_decode($rawBody, true);
            if (is_array($decoded)) {
                $body = $decoded;
            } else {
                $parsed = $request->getParsedBody();
                $body = is_array($parsed) ? $parsed : [];
                if (isset($body['data']) && is_string($body['data'])) {
                    $dataWasJsonString = true;
                    $decodedData = json_decode($body['data'], true);
                    $body['data'] = is_array($decodedData) ? $decodedData : [];
                }
            }
        }

        $isNoJs = !empty($body['_formstudio_nojs'])
            || (
                ($isFormUrlEncoded || $isMultipart)
                && !$this->acceptPrefersJson($request->getHeaderLine('Accept'))
                && !$dataWasJsonString
                && ($isFormUrlEncoded || is_array($body['data'] ?? null))
            );

        $formUid = isset($body['formUid']) ? (int)$body['formUid'] : 0;
        $formIdentifier = isset($body['formIdentifier']) && is_string($body['formIdentifier'])
            ? trim($body['formIdentifier'])
            : '';
        $pageUid = isset($body['pageUid']) ? (int)$body['pageUid'] : 0;
        $contentElementUid = isset($body['contentElementUid']) ? (int)$body['contentElementUid'] : 0;
        $localeTarget = $this->resolveRequestLocale($request, $body);
        $localeCode = $this->extractLocaleCode($localeTarget);
        $translator = $this->getTranslator();

        $token = isset($body['_csrfToken']) && is_string($body['_csrfToken'])
            ? $body['_csrfToken']
            : $request->getHeaderLine('X-FormKit-Token');

        $tokenScopeUid = $formUid > 0
            ? $formUid
            : ($formIdentifier !== '' ? (((int)crc32($formIdentifier) & 0x7FFFFFFF) ?: 1) : 0);

        $rawPayload = $this->extractSubmittedPayload($body);
        $returnUrl = $isNoJs ? $this->resolveSafeReturnUrl($request, $body) : '';

        if ($isNoJs) {
            $noJsConfig = $this->settingsService?->getNoJsConfig($request) ?? [
                'spamProtection' => 'honeypot',
                'tokenTtl' => 86400,
            ];

            if ($noJsConfig['spamProtection'] === 'off') {
                return $this->redirectNoJsWithError(
                    $returnUrl,
                    $formUid,
                    $contentElementUid,
                    $rawPayload,
                    [],
                    $translator->resolve('error.nojs_disabled', [], $localeTarget),
                );
            }

            if ($noJsConfig['spamProtection'] === 'honeypot' && $this->isHoneypotFilled($body['_formstudio_hp'] ?? null)) {
                return $this->redirectNoJsWithError(
                    $returnUrl,
                    $formUid,
                    $contentElementUid,
                    $rawPayload,
                    [],
                    $translator->resolve('error.spam_detected', [], $localeTarget),
                );
            }

            $tokenValid = $this->tokenService->validateNoJsToken($tokenScopeUid, $token, $noJsConfig['tokenTtl'])
                || $this->tokenService->validateToken($tokenScopeUid, $token);
            if (!$tokenValid) {
                return $this->redirectNoJsWithError(
                    $returnUrl,
                    $formUid,
                    $contentElementUid,
                    $rawPayload,
                    [],
                    $translator->resolve('error.csrf_invalid', [], $localeTarget),
                );
            }
        } elseif (!$this->tokenService->validateToken($tokenScopeUid, $token)) {
            return new JsonResponse([
                'submitted' => false,
                'tokenExpired' => true,
                'formErrors' => [$translator->resolve('error.csrf_invalid', [], $localeTarget)],
                'errors' => [],
            ], 403);
        }

        $securityConfig = $this->settingsService?->getSecurityConfig($request) ?? [];
        $rateLimitMax = isset($securityConfig['rateLimitMax']) && is_numeric($securityConfig['rateLimitMax']) && (int)$securityConfig['rateLimitMax'] > 0
            ? (int)$securityConfig['rateLimitMax']
            : 15;
        $rateLimitWindow = isset($securityConfig['rateLimitWindow']) && is_numeric($securityConfig['rateLimitWindow']) && (int)$securityConfig['rateLimitWindow'] > 0
            ? (int)$securityConfig['rateLimitWindow']
            : 60;

        if (!$this->tokenService->checkRateLimit($request, $tokenScopeUid, $rateLimitMax, $rateLimitWindow)) {
            if ($isNoJs) {
                return $this->redirectNoJsWithError(
                    $returnUrl,
                    $formUid,
                    $contentElementUid,
                    $rawPayload,
                    [],
                    $translator->resolve('error.rate_limit', [], $localeTarget),
                );
            }

            return new JsonResponse([
                'submitted' => false,
                'formErrors' => [$translator->resolve('error.rate_limit', [], $localeTarget)],
                'errors' => [],
            ], 429);
        }

        $frontendUserGroupIds = $this->resolveFrontendUserGroupIds($request);

        $siteLanguage = $request->getAttribute('language');
        $formRecord = null;
        if ($formUid > 0) {
            $formRecord = $this->formRepository->findByUidWithOverlay(
                $formUid,
                $siteLanguage instanceof SiteLanguage ? $siteLanguage : null
            );
        } elseif ($formIdentifier !== '') {
            $formRecord = $this->formDefinitionRegistry?->findByIdentifier($formIdentifier);
        }

        if ($formRecord === null) {
            if ($isNoJs) {
                return $this->redirectNoJsWithError(
                    $returnUrl,
                    $formUid,
                    $contentElementUid,
                    $rawPayload,
                    [],
                    $translator->resolve('error.form_not_found', [], $localeTarget),
                );
            }

            return new JsonResponse([
                'submitted' => false,
                'formErrors' => [$translator->resolve('error.form_not_found', [], $localeTarget)],
                'errors' => [],
            ], 404);
        }

        $translationService = $this->getTranslationService();
        $translations = $translationService->buildOverlayMapForLocale($formRecord, $localeTarget);
        $overrides = $contentElementUid > 0
            ? $this->formRepository->findContentElementOverrides(
                $contentElementUid,
                $formUid,
                $frontendUserGroupIds
            )
            : [];
        $translationFile = isset($overrides['translationFile']) && is_string($overrides['translationFile']) && trim($overrides['translationFile']) !== ''
            ? trim($overrides['translationFile'])
            : null;
        if ($translationFile === null && $this->settingsService !== null) {
            $settingsTranslationFile = trim($this->settingsService->getString('i18n.translationOverrideFile', '', $request));
            if ($settingsTranslationFile !== '') {
                $translationFile = $settingsTranslationFile;
            }
        }

        $formRecord['title'] = $translationService->translateTitle(
            (string)($formRecord['title'] ?? ''),
            $translations,
            $localeTarget,
            $translationFile
        );

        $schema = json_decode((string)($formRecord['schema_json'] ?? '[]'), true);
        $schemaList = is_array($schema) ? $schema : [];
        $schemaList = $translationService->translateSchema($schemaList, $translations, $localeTarget, $translationFile);

        if ($this->eventDispatcher !== null) {
            $resolveEvent = new ResolveFormSchemaEvent(
                $formRecord,
                $schemaList,
                $pageUid,
                $contentElementUid,
                $localeCode,
                $request
            );
            /** @var ResolveFormSchemaEvent $resolveEvent */
            $resolveEvent = $this->eventDispatcher->dispatch($resolveEvent);
            $schemaList = $resolveEvent->getSchema();
        }

        // Site-level allowedNodeTypes: nodes of disallowed types are neither validated nor persisted
        $schemaList = ($this->schemaSanitizer ?? new SchemaSanitizer())->filterByAllowedTypes(
            $schemaList,
            $this->settingsService?->getSchemaConfig($request)['allowedNodeTypes'] ?? []
        );

        $formRecord['_locale'] = $localeCode;
        $formRecord['_translatedSchema'] = $schemaList;

        $effectiveFormUid = (int)($formRecord['uid'] ?? $formUid);
        $validationSchema = $isNoJs ? $this->stripAltchaNodes($schemaList) : $schemaList;
        $uploadedFiles = $isNoJs
            ? $this->normalizeNoJsUploadedFiles($request->getUploadedFiles())
            : $request->getUploadedFiles();

        if ($pageUid > 0) {
            $formRecord['_submissionPageUid'] = $pageUid;
            $pageTitle = $this->formRepository->findPageTitle($pageUid);
            if ($pageTitle !== '') {
                $formRecord['_submissionPageTitle'] = $pageTitle;
            }
        }

        $staged = [];
        try {
            // Phase 1: Inspect uploaded files (binary finfo MIME + maxSize) and stage temporarily
            $uploadPrep = $this->fileUploadService->prepareUploadedFiles(
                $validationSchema,
                $rawPayload,
                $uploadedFiles,
                $localeTarget,
                $request
            );
            $staged = $uploadPrep['staged'];

            // Zero-Trust validation across all fields (deferring ALTCHA consumption until all checks pass)
            $validationResult = $this->schemaValidator->validate($validationSchema, $uploadPrep['payload'], $localeCode, true);
            $allErrors = $validationResult->getErrors();
            foreach ($uploadPrep['errors'] as $fieldPath => $fieldUploadErrors) {
                $allErrors[$fieldPath] = array_values(array_merge($allErrors[$fieldPath] ?? [], $fieldUploadErrors));
            }

            if ($allErrors !== []) {
                if ($isNoJs) {
                    return $this->redirectNoJsWithError(
                        $returnUrl,
                        $effectiveFormUid,
                        $contentElementUid,
                        $rawPayload,
                        $allErrors,
                    );
                }

                return new JsonResponse([
                    'submitted' => false,
                    'errors' => $allErrors,
                ], 422);
            }

            // Atomically consume ALTCHA tokens only after all field and file validations succeed
            if (!$isNoJs) {
                $altchaErrors = [];
                foreach ($this->schemaValidator->collectAltchaValues($validationSchema, $uploadPrep['payload']) as $fieldPath => $altchaToken) {
                    if (!$this->altchaService->consumePayload($altchaToken)) {
                        $altchaLabel = $this->resolveFieldLabel($schemaList, $fieldPath);
                        $altchaErrors[$fieldPath][] = $translator->resolve('altcha_invalid', [$altchaLabel], $localeTarget);
                    }
                }
                if ($altchaErrors !== []) {
                    return new JsonResponse([
                        'submitted' => false,
                        'errors' => $altchaErrors,
                    ], 422);
                }
            }

            // Phase 2: Validation & ALTCHA consumption succeeded — persist staged files to TYPO3 FAL
            $persisted = $this->fileUploadService->persistStagedFiles(
                $staged,
                $uploadPrep['payload'],
                (string)($formRecord['identifier'] ?? ''),
                $request
            );

            $finalPayload = $this->schemaValidator->filterPayloadToSchema($schemaList, $persisted['payload']);
            if ($persisted['storedFiles'] !== []) {
                $formRecord['_uploadedFiles'] = $persisted['storedFiles'];
            }

            $finishers = json_decode((string)($formRecord['finishers_json'] ?? '[]'), true);
            $finisherList = is_array($finishers) ? $finishers : [];
            $finisherList = $translationService->translateFinishers($finisherList, $translations, $localeTarget, $translationFile);

            // Apply trusted server-side page/content-element finisher overrides from tt_content.tx_formstudio_overrides
            $thankYouHtml = null;
            if ($overrides !== []) {
                $finisherList = $this->applyFinisherOverrides($finisherList, $overrides);
                if (isset($overrides['thankYouHtml']) && is_string($overrides['thankYouHtml']) && trim($overrides['thankYouHtml']) !== '') {
                    $sanitizer = $this->schemaSanitizer ?? new SchemaSanitizer();
                    $resolvedThankYou = $translationService->resolveTypoLinksInHtml($overrides['thankYouHtml'], $request);
                    $sanitizedThankYou = trim($sanitizer->sanitizeBlockHtml($resolvedThankYou));
                    if ($sanitizedThankYou !== '') {
                        $thankYouHtml = $sanitizedThankYou;
                    }
                }
            }

            $finisherResults = $this->finisherRunner->run($formRecord, $finalPayload, $finisherList, $request);

            $redirectUrl = null;
            $downloads = [];
            foreach ($finisherResults as $resultItem) {
                if (!is_array($resultItem)) {
                    continue;
                }
                if ($redirectUrl === null && isset($resultItem['redirectUrl']) && is_string($resultItem['redirectUrl'])) {
                    $redirectUrl = $resultItem['redirectUrl'];
                }
                if (
                    isset($resultItem['download'])
                    && is_array($resultItem['download'])
                    && isset($resultItem['download']['url'])
                    && is_string($resultItem['download']['url'])
                    && $resultItem['download']['url'] !== ''
                ) {
                    $downloads[] = [
                        'url' => $resultItem['download']['url'],
                        'fileName' => is_string($resultItem['download']['fileName'] ?? null) ? $resultItem['download']['fileName'] : '',
                        'buttonLabel' => is_string($resultItem['download']['buttonLabel'] ?? null)
                            ? $resultItem['download']['buttonLabel']
                            : $translator->resolve('ui.download_default', [], $localeTarget),
                        'autoDownload' => !empty($resultItem['download']['autoDownload']),
                    ];
                }
                if (isset($resultItem['thankYouHtml']) && is_string($resultItem['thankYouHtml']) && trim($resultItem['thankYouHtml']) !== '') {
                    $thankYouHtml = $resultItem['thankYouHtml'];
                }
            }

            if ($isNoJs) {
                if ($redirectUrl !== null && $redirectUrl !== '') {
                    return $this->seeOtherResponse($redirectUrl);
                }

                $signedResult = $this->getNoJsStateService()->storeResult(
                    $effectiveFormUid,
                    $contentElementUid,
                    $thankYouHtml ?? '',
                    $downloads,
                );

                return $this->seeOtherResponse(
                    $this->appendNoJsParam(
                        $returnUrl,
                        'formstudio_result',
                        $signedResult,
                        $effectiveFormUid,
                        $contentElementUid,
                    )
                );
            }

            return new JsonResponse([
                'submitted' => true,
                'redirectUrl' => $redirectUrl,
                'thankYouHtml' => $thankYouHtml,
                'downloads' => $downloads,
            ], 200);
        } catch (\Throwable $e) {
            $this->getLogger()?->error('Form submission processing failed', [
                'formUid' => $formUid,
                'formIdentifier' => $formIdentifier,
                'exception' => $e->getMessage(),
            ]);

            if ($isNoJs) {
                return $this->redirectNoJsWithError(
                    $returnUrl,
                    $effectiveFormUid,
                    $contentElementUid,
                    $rawPayload,
                    [],
                    $translator->resolve('error.unexpected', [], $localeTarget),
                );
            }

            return new JsonResponse([
                'submitted' => false,
                'formErrors' => [$translator->resolve('error.unexpected', [], $localeTarget)],
                'errors' => [],
            ], 500);
        } finally {
            $this->fileUploadService->cleanupStagedFiles($staged);
        }
    }

    private function acceptPrefersJson(string $acceptHeader): bool
    {
        $lower = strtolower($acceptHeader);
        $jsonPos = strpos($lower, 'application/json');
        if ($jsonPos === false) {
            return false;
        }

        $htmlPos = strpos($lower, 'text/html');
        if ($htmlPos === false) {
            return true;
        }

        return $jsonPos < $htmlPos;
    }

    /**
     * @param array<array-key, mixed> $body
     * @return array<string, mixed>
     */
    private function extractSubmittedPayload(array $body): array
    {
        $source = isset($body['data']) && is_array($body['data']) ? $body['data'] : $body;
        $payload = [];
        foreach ($source as $key => $value) {
            $payload[(string)$key] = $value;
        }
        unset(
            $payload['formUid'],
            $payload['formIdentifier'],
            $payload['pageUid'],
            $payload['contentElementUid'],
            $payload['locale'],
            $payload['_csrfToken'],
            $payload['_formstudio_nojs'],
            $payload['_formstudio_hp'],
            $payload['_formstudio_return_url'],
        );

        return $payload;
    }

    private function isHoneypotFilled(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if ($this->isHoneypotFilled($item)) {
                    return true;
                }
            }
            return false;
        }

        return is_scalar($value) && trim((string)$value) !== '';
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private function resolveSafeReturnUrl(ServerRequestInterface $request, array $body): string
    {
        $explicit = isset($body['_formstudio_return_url']) && is_string($body['_formstudio_return_url'])
            ? trim($body['_formstudio_return_url'])
            : '';

        if ($explicit !== '') {
            return $this->sanitizeRelativeReturnUrl($explicit) ?? '/';
        }

        $referer = trim($request->getHeaderLine('Referer'));
        if ($referer !== '') {
            if (str_starts_with($referer, '/')) {
                return $this->sanitizeRelativeReturnUrl($referer) ?? '/';
            }

            if (preg_match('/[\r\n\0\\\\]/', $referer) !== 1) {
                $parts = parse_url($referer);
                $requestHost = strtolower($request->getUri()->getHost());
                $refererHost = is_array($parts) && isset($parts['host']) ? strtolower($parts['host']) : '';
                if (is_array($parts) && $refererHost !== '' && $requestHost !== '' && $refererHost === $requestHost) {
                    $path = $parts['path'] ?? '/';
                    $relative = ($path !== '' ? $path : '/')
                        . (isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '');
                    return $this->sanitizeRelativeReturnUrl($relative) ?? '/';
                }
            }
        }

        return '/';
    }

    private function sanitizeRelativeReturnUrl(string $candidate): ?string
    {
        if ($candidate === '' || preg_match('/[\r\n\0\\\\]/', $candidate) === 1) {
            return null;
        }

        if (!str_starts_with($candidate, '/') || str_starts_with($candidate, '//')) {
            return null;
        }

        $parts = parse_url($candidate);
        if (!is_array($parts) || isset($parts['scheme']) || isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $path = $parts['path'] ?? '/';
        if ($path === '' || !str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return null;
        }

        $query = '';
        if (isset($parts['query']) && $parts['query'] !== '') {
            parse_str($parts['query'], $queryParams);
            unset($queryParams['formstudio_state'], $queryParams['formstudio_result']);
            if ($queryParams !== []) {
                $query = '?' . http_build_query($queryParams);
            }
        }

        return $path . $query;
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, list<string>> $errors
     */
    private function redirectNoJsWithError(
        string $returnUrl,
        int $formUid,
        int $contentElementUid,
        array $values,
        array $errors,
        string $formError = '',
    ): ResponseInterface {
        $stateId = $this->getNoJsStateService()->storeValidationState(
            $formUid,
            $contentElementUid,
            $values,
            $errors,
            $formError,
        );

        return $this->seeOtherResponse(
            $this->appendNoJsParam($returnUrl, 'formstudio_state', $stateId, $formUid, $contentElementUid)
        );
    }

    private function appendNoJsParam(
        string $returnUrl,
        string $paramName,
        string $paramValue,
        int $formUid,
        int $contentElementUid,
    ): string {
        $separator = str_contains($returnUrl, '?') ? '&' : '?';
        $fragment = ($formUid > 0 || $contentElementUid > 0)
            ? '#formstudio-form-' . ($contentElementUid > 0 ? $contentElementUid . '-' : '') . $formUid
            : '';

        return $returnUrl . $separator . $paramName . '=' . rawurlencode($paramValue) . $fragment;
    }

    private function seeOtherResponse(string $location): ResponseInterface
    {
        return (new Response())
            ->withStatus(303)
            ->withHeader('Location', $location)
            ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    private function getNoJsStateService(): NoJsStateService
    {
        if ($this->noJsStateService !== null) {
            return $this->noJsStateService;
        }

        $cacheManager = null;
        try {
            $cacheManager = GeneralUtility::makeInstance(CacheManager::class);
        } catch (\Throwable) {
            $cacheManager = null;
        }

        return new NoJsStateService(
            new HashService(),
            new PayloadCryptoService(),
            $cacheManager,
        );
    }

    /**
     * @param array<int, mixed> $nodes
     * @return list<mixed>
     */
    private function stripAltchaNodes(array $nodes): array
    {
        $filtered = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            if (($node['$formkit'] ?? null) === 'altcha') {
                continue;
            }
            if (isset($node['children']) && is_array($node['children'])) {
                $node['children'] = $this->stripAltchaNodes($node['children']);
            }
            if (isset($node['then']) && is_array($node['then'])) {
                if (array_is_list($node['then'])) {
                    $node['then'] = $this->stripAltchaNodes($node['then']);
                } elseif (($node['then']['$formkit'] ?? null) === 'altcha') {
                    unset($node['then']);
                } else {
                    $cleanedThen = $this->stripAltchaNodes([$node['then']]);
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
     * @param array<array-key, mixed> $uploadedFiles
     * @return array<string, mixed>
     */
    private function normalizeNoJsUploadedFiles(array $uploadedFiles): array
    {
        $normalized = [];

        foreach (['files', 'data'] as $rootKey) {
            if (isset($uploadedFiles[$rootKey]) && is_array($uploadedFiles[$rootKey])) {
                $this->collectDottedUploadedFiles($uploadedFiles[$rootKey], '', $normalized);
            }
        }

        foreach ($uploadedFiles as $key => $entry) {
            if ($key === 'files' || $key === 'data') {
                continue;
            }
            $this->collectDottedUploadedFiles($entry, (string)$key, $normalized);
        }

        return ['files' => $normalized];
    }

    /**
     * @param array<string, list<UploadedFileInterface>> $target
     */
    private function collectDottedUploadedFiles(mixed $entry, string $prefix, array &$target): void
    {
        if ($entry instanceof UploadedFileInterface) {
            if ($prefix !== '') {
                $target[$prefix][] = $entry;
            }
            return;
        }

        if (!is_array($entry)) {
            return;
        }

        foreach ($entry as $key => $child) {
            if (is_int($key)) {
                $this->collectDottedUploadedFiles($child, $prefix, $target);
                continue;
            }

            $keyStr = (string)$key;
            $nextPath = $prefix !== '' ? $prefix . '.' . $keyStr : $keyStr;
            $this->collectDottedUploadedFiles($child, $nextPath, $target);
        }
    }

    private function getLogger(): ?LoggerInterface
    {
        return $this->logger ?? $this->logManager?->getLogger(__CLASS__);
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function resolveRequestLocale(ServerRequestInterface $request, ?array $body = null): SiteLanguage|string
    {
        $siteLanguage = $request->getAttribute('language');
        if ($siteLanguage instanceof SiteLanguage) {
            return $siteLanguage;
        }

        if ($body !== null && isset($body['locale']) && is_string($body['locale']) && trim($body['locale']) !== '') {
            return trim($body['locale']);
        }

        return 'en';
    }

    private function extractLocaleCode(SiteLanguage|string $locale): string
    {
        return $locale instanceof SiteLanguage ? (string)$locale->getLocale() : $locale;
    }

    private function resolveEndpointBase(ServerRequestInterface $request): string
    {
        $language = $request->getAttribute('language');
        if ($language instanceof SiteLanguage) {
            $basePath = rtrim($language->getBase()->getPath(), '/');
            if ($basePath !== '' && str_starts_with($basePath, '/')) {
                return $basePath;
            }
        }
        return '';
    }

    private function getTranslator(): ValidationTranslator
    {
        return $this->validationTranslator ?? new ValidationTranslator();
    }

    private function getTranslationService(): SchemaTranslationService
    {
        return $this->translationService ?? new SchemaTranslationService(schemaSanitizer: $this->schemaSanitizer);
    }

    /**
     * @return list<int>
     */
    private function resolveFrontendUserGroupIds(ServerRequestInterface $request): array
    {
        $feUser = $request->getAttribute('frontend.user');
        if ($feUser instanceof FrontendUserAuthentication) {
            $ids = array_map('intval', (new UserAspect($feUser))->getGroupIds());
            return $ids !== [] ? array_values(array_unique($ids)) : [0, -1];
        }

        if ($this->context !== null && $this->context->hasAspect('frontend.user')) {
            $groupIds = $this->context->getPropertyFromAspect('frontend.user', 'groupIds', [0, -1]);
            if (is_array($groupIds) && $groupIds !== []) {
                return array_values(array_unique(array_map('intval', $groupIds)));
            }
        }

        return [0, -1];
    }

    /**
     * @param array<int, mixed> $nodes
     */
    private function resolveFieldLabel(array $nodes, string $targetFieldPath, string $pathPrefix = ''): string
    {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }

            $type = isset($node['$formkit']) && is_string($node['$formkit']) ? $node['$formkit'] : '';
            $name = isset($node['name']) && is_string($node['name']) && $node['name'] !== '' ? $node['name'] : '';
            $fieldPath = $name !== ''
                ? ($pathPrefix !== '' ? $pathPrefix . '.' . $name : $name)
                : $pathPrefix;

            if ($fieldPath === $targetFieldPath && isset($node['label']) && is_string($node['label']) && $node['label'] !== '') {
                return $node['label'];
            }

            if (isset($node['children']) && is_array($node['children'])) {
                $nextPrefix = in_array($type, ['group', 'multi-step', 'step', 'repeater'], true) ? $fieldPath : $pathPrefix;
                $found = $this->resolveFieldLabel($node['children'], $targetFieldPath, $nextPrefix);
                if ($found !== $targetFieldPath) {
                    return $found;
                }
            }
        }

        return $targetFieldPath;
    }

    /**
     * Merges trusted page-level finisher overrides (from tt_content.tx_formstudio_overrides)
     * onto matching finishers by type (e.g. {"email": {"recipientAddress": "..."}, "database": {"storagePid": "42"}}
     * or flat keys like {"recipientAddress": "...", "storagePid": "42"}).
     *
     * @param array<int, mixed> $finisherList
     * @param array<string, mixed> $overrides
     * @return array<int, mixed>
     */
    private function applyFinisherOverrides(array $finisherList, array $overrides): array
    {
        $allowedByType = [
            'email' => ['recipientAddress', 'senderAddress', 'senderName', 'replyToAddress', 'ccAddress', 'bccAddress', 'subject', 'attachUploads', 'condition'],
            'database' => ['storagePid', 'retentionDays', 'encryptPayload', 'disableIpLog', 'condition'],
            'redirect' => ['target', 'condition'],
            'webhook' => ['url', 'secret', 'timeout', 'maxRetries', 'customHeaders', 'condition'],
            'download' => ['fileUrl', 'fileName', 'buttonLabel', 'messageHtml', 'autoDownload', 'condition'],
        ];

        $finisherOverrides = isset($overrides['finishers']) && is_array($overrides['finishers'])
            ? $overrides['finishers']
            : $overrides;

        foreach ($finisherList as $index => $finisher) {
            if (!is_array($finisher) || !isset($finisher['type']) || !is_string($finisher['type'])) {
                continue;
            }

            $type = $finisher['type'];
            $allowedKeys = $allowedByType[$type] ?? [];

            // Typed override block: {"email": {"recipientAddress": "..."}}
            if (isset($finisherOverrides[$type]) && is_array($finisherOverrides[$type])) {
                foreach ($finisherOverrides[$type] as $key => $val) {
                    if (is_string($key) && in_array($key, $allowedKeys, true)) {
                        $finisher[$key] = $val;
                    }
                }
            }

            // Flat override keys: {"recipientAddress": "...", "storagePid": "42"}
            foreach ($allowedKeys as $allowedKey) {
                if (array_key_exists($allowedKey, $finisherOverrides) && !is_array($finisherOverrides[$allowedKey])) {
                    $finisher[$allowedKey] = $finisherOverrides[$allowedKey];
                }
            }

            $finisherList[$index] = $finisher;
        }

        return $finisherList;
    }
}
