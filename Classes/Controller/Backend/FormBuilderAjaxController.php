<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Controller\Backend;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Rzt\Formstudio\Configuration\FormstudioSettingsService;
use Rzt\Formstudio\Domain\Repository\FormRepository;
use Rzt\Formstudio\FormDefinition\FormDefinitionRegistry;
use Rzt\Formstudio\Security\BackendPermissionService;
use Rzt\Formstudio\Security\PayloadCryptoService;
use Rzt\Formstudio\Security\SchemaSanitizer;
use Rzt\Formstudio\Service\SchemaTranslationService;
use Rzt\Formstudio\Service\SubmissionExportService;
use Rzt\Formstudio\Validation\FieldNameUniquenessChecker;
use Rzt\Formstudio\Validation\SchemaValidator;
use Rzt\Formstudio\Validation\ValidationTranslator;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Type\Bitmask\Permission;

#[AsController]
final readonly class FormBuilderAjaxController
{
    private const MAX_IMPORT_BYTES = 1048576;
    private const MAX_USAGE_PAGES = 20;
    private const MAX_BULK_DELETE = 500;
    private const MAX_SEARCH_SCAN_ROWS = 5000;
    private const MAX_PER_PAGE = 200;

    private SchemaSanitizer $schemaSanitizer;
    private BackendPermissionService $permissionService;

    public function __construct(
        private FormRepository $formRepository,
        private SchemaValidator $schemaValidator,
        private PayloadCryptoService $payloadCryptoService,
        ?SchemaSanitizer $schemaSanitizer = null,
        private ?LogManager $logManager = null,
        private ?CacheManager $cacheManager = null,
        private ?FormDefinitionRegistry $formDefinitionRegistry = null,
        private ?ResourceFactory $resourceFactory = null,
        private ?FormstudioSettingsService $settingsService = null,
        private ?LoggerInterface $logger = null,
        ?BackendPermissionService $permissionService = null,
        private ?SubmissionExportService $submissionExportService = null,
        private ?SchemaTranslationService $translationService = null,
    ) {
        $this->schemaSanitizer = $schemaSanitizer ?? new SchemaSanitizer();
        $this->permissionService = $permissionService ?? new BackendPermissionService();
    }

    public function listAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->canReadForms()) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized')], 403);
        }

        $allForms = $this->formDefinitionRegistry !== null
            ? $this->formDefinitionRegistry->findAll()
            : $this->formRepository->findAllForBackend();

        $forms = [];
        /** @var array<int, bool> $pidAccessCache */
        $pidAccessCache = [];
        foreach ($allForms as $form) {
            if (($form['source'] ?? 'database') === 'file') {
                $forms[] = $form;
                continue;
            }
            $formPid = (int)($form['pid'] ?? 0);
            if (!array_key_exists($formPid, $pidAccessCache)) {
                $pidAccessCache[$formPid] = $this->canAccessPid($formPid);
            }
            if ($pidAccessCache[$formPid]) {
                $forms[] = $form;
            }
        }

        return new JsonResponse([
            'forms' => $this->enrichFormsWithUsage($forms),
        ]);
    }

    /**
     * Adds usageCount, contentElementCount, usagePages and submissionCount using aggregated queries.
     *
     * @param list<array<string, mixed>> $forms
     * @return list<array<string, mixed>>
     */
    private function enrichFormsWithUsage(array $forms): array
    {
        if ($forms === []) {
            return [];
        }

        $usageIndex = $this->formRepository->findFormUsageIndex();
        $submissionCounts = $this->formRepository->countSubmissionsByForm();

        /** @var array<int, array<int, int>> $pagesPerForm */
        $pagesPerForm = [];
        $allPageUids = [];
        foreach ($forms as $index => $form) {
            $isFile = ($form['source'] ?? 'database') === 'file';
            $identifier = (string)($form['identifier'] ?? '');
            $byPid = [];
            $sources = [];
            if (!$isFile) {
                $sources[] = $usageIndex['byUid'][(int)($form['uid'] ?? 0)] ?? [];
            }
            if ($identifier !== '') {
                $sources[] = $usageIndex['byIdentifier'][$identifier] ?? [];
            }
            foreach ($sources as $source) {
                foreach ($source as $pid => $count) {
                    $byPid[$pid] = ($byPid[$pid] ?? 0) + $count;
                }
            }
            $pagesPerForm[$index] = $byPid;
            foreach (array_keys($byPid) as $pid) {
                $allPageUids[$pid] = true;
            }
        }

        // Only pages the backend user may read are listed; titles are resolved in one query.
        /** @var array<int, bool> $readable */
        $readable = [];
        foreach (array_keys($allPageUids) as $pid) {
            $readable[$pid] = $this->canAccessPid($pid);
        }
        $titles = $this->formRepository->findPageTitles(array_keys(array_filter($readable)));

        $result = [];
        foreach ($forms as $index => $form) {
            $byPid = $pagesPerForm[$index];
            ksort($byPid);
            $usagePages = [];
            foreach (array_keys($byPid) as $pid) {
                if (count($usagePages) >= self::MAX_USAGE_PAGES) {
                    break;
                }
                if (($readable[$pid] ?? false) && array_key_exists($pid, $titles)) {
                    $usagePages[] = ['uid' => $pid, 'title' => $titles[$pid]];
                }
            }
            $isFile = ($form['source'] ?? 'database') === 'file';
            $form['usageCount'] = count($byPid);
            $form['contentElementCount'] = array_sum($byPid);
            $form['usagePages'] = $usagePages;
            $form['submissionCount'] = $isFile ? 0 : ($submissionCounts[(int)($form['uid'] ?? 0)] ?? 0);
            $result[] = $form;
        }

        return $result;
    }

    public function loadAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->canReadForms()) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized')], 403);
        }

        $queryParams = $request->getQueryParams();
        $uid = isset($queryParams['uid']) ? (int)$queryParams['uid'] : 0;
        $identifier = isset($queryParams['identifier']) && is_string($queryParams['identifier'])
            ? trim($queryParams['identifier'])
            : '';

        if ($uid <= 0 && $identifier === '') {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.invalid_form_uid')], 400);
        }

        $form = $uid > 0
            ? $this->formRepository->findByUidForBackend($uid)
            : $this->formDefinitionRegistry?->findByIdentifier($identifier, 'file');

        if ($form === null) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.form_not_found')], 404);
        }

        $source = is_string($form['source'] ?? null) ? $form['source'] : 'database';
        $isFileForm = $source === 'file';
        if (!$isFileForm && !$this->canAccessPid((int)($form['pid'] ?? 0))) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized')], 403);
        }

        return new JsonResponse(['form' => $this->formToPayload($form)]);
    }

    /**
     * @param array<string, mixed> $form
     * @return array<string, mixed>
     */
    private function formToPayload(array $form): array
    {
        $source = is_string($form['source'] ?? null) ? $form['source'] : 'database';
        $isFileForm = $source === 'file';
        $uid = (int)($form['uid'] ?? 0);

        $recordTranslations = [];
        $fileTranslations = [];
        if ($isFileForm) {
            $fileTranslations = is_array($form['fileTranslations'] ?? null) ? $form['fileTranslations'] : [];
        } elseif ($uid > 0) {
            foreach ($this->formRepository->findTranslationsForForm($uid) as $row) {
                $languageId = (int)($row['sys_language_uid'] ?? 0);
                if ($languageId <= 0 || !$this->canAccessLanguage($languageId)) {
                    continue;
                }
                $recordTranslations[(string)$languageId] = $this->formatTranslationPayload($row);
            }
        }

        return [
            'uid' => $uid,
            'pid' => (int)($form['pid'] ?? 0),
            'title' => (string)($form['title'] ?? ''),
            'identifier' => (string)($form['identifier'] ?? ''),
            'schema' => json_decode((string)($form['schema_json'] ?? '[]'), true) ?: [],
            'finishers' => json_decode((string)($form['finishers_json'] ?? '[]'), true) ?: [],
            'styling' => json_decode((string)($form['styling_json'] ?? ''), true) ?: [],
            'recordTranslations' => $recordTranslations,
            'fileTranslations' => $fileTranslations,
            'source' => $source,
            'readOnly' => (bool)($form['readOnly'] ?? $isFileForm),
            'sourceFile' => is_string($form['sourceFile'] ?? null) ? $form['sourceFile'] : null,
            'hidden' => (bool)($form['hidden'] ?? false),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{uid: int, languageId: int, title: string, hidden: bool, overlay: array<string, mixed>}
     */
    private function formatTranslationPayload(array $row): array
    {
        return [
            'uid' => (int)($row['uid'] ?? 0),
            'languageId' => (int)($row['sys_language_uid'] ?? 0),
            'title' => (string)($row['title'] ?? ''),
            'hidden' => (bool)($row['hidden'] ?? false),
            'overlay' => $this->getTranslationService()->decodeSingleOverlay($row['translation_overlay_json'] ?? null),
        ];
    }

    public function exportAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->canReadForms()) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized')], 403);
        }
        if (!$this->permissionService->hasPermission(BackendPermissionService::PERM_JSON)) {
            return $this->permissionDeniedResponse();
        }

        $queryParams = $request->getQueryParams();
        $uid = isset($queryParams['uid']) ? (int)$queryParams['uid'] : 0;
        $identifier = isset($queryParams['identifier']) && is_string($queryParams['identifier'])
            ? trim($queryParams['identifier'])
            : '';
        $sourceParam = isset($queryParams['source']) && is_string($queryParams['source']) ? $queryParams['source'] : null;

        if ($uid <= 0 && $identifier === '') {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.invalid_form_uid')], 400);
        }

        if ($uid > 0) {
            $form = $this->formRepository->findByUidForBackend($uid);
        } elseif ($sourceParam === 'file') {
            $form = $this->formDefinitionRegistry?->findByIdentifier($identifier, 'file');
        } else {
            $form = $this->formDefinitionRegistry !== null
                ? $this->formDefinitionRegistry->findByIdentifier($identifier, $sourceParam)
                : $this->formRepository->findByIdentifier($identifier);
        }

        if ($form === null) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.form_not_found')], 404);
        }

        $isFileForm = ($form['source'] ?? 'database') === 'file';
        if (!$isFileForm && !$this->canAccessPid((int)($form['pid'] ?? 0))) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized')], 403);
        }

        $payload = $this->formToPayload($form);
        $definition = [
            'title' => $payload['title'],
            'identifier' => $payload['identifier'],
            'schema' => is_array($payload['schema']) ? array_values($payload['schema']) : [],
            'finishers' => is_array($payload['finishers']) ? array_values($payload['finishers']) : [],
        ];
        if ($payload['styling'] !== []) {
            $definition['styling'] = $payload['styling'];
        }
        if (is_array($payload['fileTranslations'] ?? null) && $payload['fileTranslations'] !== []) {
            $definition['translations'] = $payload['fileTranslations'];
        }

        $fileStem = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string)$payload['identifier']) ?? '';
        $fileStem = trim($fileStem, '.-') !== '' ? trim($fileStem, '.-') : 'form';
        $body = json_encode($definition, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return (new Response())
            ->withStatus(200)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Content-Disposition', sprintf('attachment; filename="%s.formstudio.json"', $fileStem))
            ->withBody((new StreamFactory())->createStream($body . "\n"));
    }

    public function importAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->canModifyForms()) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized')], 403);
        }
        if (!$this->permissionService->hasPermission(BackendPermissionService::PERM_JSON)) {
            return $this->permissionDeniedResponse();
        }

        $bodySize = $request->getBody()->getSize();
        $rawBody = (string)$request->getBody();
        if (($bodySize ?? 0) > self::MAX_IMPORT_BYTES || strlen($rawBody) > self::MAX_IMPORT_BYTES) {
            return new JsonResponse([
                'imported' => false,
                'error' => ValidationTranslator::translateBackend('formstudio.error.import_too_large'),
            ], 413);
        }

        $payload = $this->parseJsonRequestPayload($request);
        $pid = isset($payload['pid']) ? (int)$payload['pid'] : 0;
        if (!$this->canAccessPid($pid, true)) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized_pid')], 403);
        }

        $definition = $payload['definition'] ?? null;
        $invalid = static fn(): JsonResponse => new JsonResponse([
            'imported' => false,
            'error' => ValidationTranslator::translateBackend('formstudio.error.import_invalid'),
        ], 400);
        if (!is_array($definition) || ($definition !== [] && array_is_list($definition))) {
            return $invalid();
        }
        $rawSchema = $definition['schema'] ?? null;
        if (!is_array($rawSchema) || !array_is_list($rawSchema)) {
            return $invalid();
        }
        foreach (['finishers', 'styling', 'translations'] as $optionalKey) {
            if (isset($definition[$optionalKey]) && !is_array($definition[$optionalKey])) {
                return $invalid();
            }
        }
        foreach ([$payload['title'] ?? null, $definition['title'] ?? null, $definition['identifier'] ?? null] as $optionalString) {
            if ($optionalString !== null && !is_string($optionalString)) {
                return $invalid();
            }
        }

        $title = trim((string)($payload['title'] ?? ''));
        if ($title === '') {
            $title = trim((string)($definition['title'] ?? ''));
        }
        if ($title === '') {
            $title = ValidationTranslator::translateBackend('formstudio.form.untitled');
        }
        $identifier = trim((string)($definition['identifier'] ?? '')) !== ''
            ? $this->sanitizeIdentifier((string)$definition['identifier'])
            : $this->sanitizeIdentifier($title);
        $identifier = $this->formRepository->generateUniqueIdentifier($identifier);

        $finishers = [];
        foreach (is_array($definition['finishers'] ?? null) ? $definition['finishers'] : [] as $finisher) {
            if (is_array($finisher)) {
                $finishers[] = $finisher;
            }
        }

        $result = $this->validateAndPersistForm(
            'imported',
            0,
            $pid,
            $title,
            $identifier,
            $rawSchema,
            $finishers,
            is_array($definition['styling'] ?? null) ? $definition['styling'] : [],
        );
        if ($result['error'] !== null) {
            return $result['error'];
        }

        return new JsonResponse([
            'imported' => true,
            'uid' => $result['uid'],
            'identifier' => $identifier,
            'title' => $title,
        ]);
    }

    public function saveAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->canModifyForms()) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized')], 403);
        }

        $payload = $this->parseJsonRequestPayload($request);
        if (($payload['source'] ?? null) === 'file' || ($payload['readOnly'] ?? false) === true) {
            return new JsonResponse([
                'saved' => false,
                'error' => ValidationTranslator::translateBackend('formstudio.error.read_only_form'),
            ], 403);
        }

        $uid = isset($payload['uid']) ? (int)$payload['uid'] : 0;
        $pid = isset($payload['pid']) ? (int)$payload['pid'] : 0;

        if (!$this->canAccessPid($pid, true)) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized_pid')], 403);
        }

        $permissions = $this->permissionService->resolvePermissions();

        $title = isset($payload['title']) && is_string($payload['title']) && trim($payload['title']) !== ''
            ? trim($payload['title'])
            : ValidationTranslator::translateBackend('formstudio.form.untitled');
        $identifier = isset($payload['identifier']) && is_string($payload['identifier']) && trim($payload['identifier']) !== ''
            ? $this->sanitizeIdentifier($payload['identifier'])
            : $this->sanitizeIdentifier($title);

        $existingForm = null;
        if ($uid > 0) {
            $existingForm = $this->formRepository->findByUidForBackend($uid);
            if ($existingForm !== null && !$this->canAccessPid((int)($existingForm['pid'] ?? 0), true)) {
                return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized_record')], 403);
            }
        }

        if (empty($permissions[BackendPermissionService::PERM_EXPERT_MODE]) && $existingForm !== null) {
            $identifier = (string)($existingForm['identifier'] ?? $identifier);
        }

        if ($identifier !== '' && $this->formRepository->identifierExists($identifier, $uid)) {
            if (!empty($payload['autoSuffixIdentifier'])) {
                $identifier = $this->formRepository->generateUniqueIdentifier($identifier, $uid);
            } else {
                return new JsonResponse([
                    'saved' => false,
                    'conflict' => true,
                    'error' => ValidationTranslator::translateBackend('formstudio.error.identifier_conflict', [$identifier]),
                ], 409);
            }
        }

        $rawSchema = is_array($payload['schema'] ?? null) ? $payload['schema'] : [];
        $finishers = is_array($payload['finishers'] ?? null) ? $payload['finishers'] : [];
        $rawStyling = is_array($payload['styling'] ?? null) ? $payload['styling'] : [];

        $existingSchema = [];
        $existingFinishers = [];
        $existingStyling = [];
        if ($existingForm !== null) {
            $decodedSchema = json_decode((string)($existingForm['schema_json'] ?? '[]'), true);
            $existingSchema = is_array($decodedSchema) ? $decodedSchema : [];
            $decodedFinishers = json_decode((string)($existingForm['finishers_json'] ?? '[]'), true);
            $existingFinishers = is_array($decodedFinishers) ? $decodedFinishers : [];
            $decodedStyling = json_decode((string)($existingForm['styling_json'] ?? '{}'), true);
            $existingStyling = is_array($decodedStyling) ? $decodedStyling : [];
        }

        if ($this->permissionService->hasUnauthorizedWebhookChange($finishers, $existingFinishers, $permissions)) {
            return $this->permissionDeniedResponse();
        }

        $finishers = $this->permissionService->mergeProtectedFinishers(
            $finishers,
            $existingFinishers,
            $permissions,
            $existingForm !== null
        );
        $rawSchema = $this->permissionService->mergeProtectedSchema(
            $rawSchema,
            $existingSchema,
            $permissions,
            $this->resolveAllowedLayoutClasses($pid)
        );
        $rawStyling = $this->permissionService->mergeProtectedStyling(
            $rawStyling,
            $existingStyling,
            $permissions
        );

        $result = $this->validateAndPersistForm('saved', $uid, $pid, $title, $identifier, $rawSchema, $finishers, $rawStyling);
        if ($result['error'] !== null) {
            return $result['error'];
        }

        return new JsonResponse([
            'saved' => true,
            'uid' => $result['uid'],
            'identifier' => $identifier,
            'accessibilityWarnings' => $result['warnings'],
        ]);
    }

    /**
     * Shared save/import pipeline: disallowed constructs, sanitizing, duplicate names, accessibility
     * guardrails and DataHandler persistence.
     *
     * @param array<int|string, mixed> $rawSchema
     * @param array<int|string, mixed> $finishers
     * @param array<int|string, mixed> $rawStyling
     * @return array{error: ?JsonResponse, uid: int, warnings: list<string>}
     */
    private function validateAndPersistForm(
        string $flag,
        int $uid,
        int $pid,
        string $title,
        string $identifier,
        array $rawSchema,
        array $finishers,
        array $rawStyling,
    ): array {
        $fail = static fn(array $body, int $status): array => [
            'error' => new JsonResponse($body, $status),
            'uid' => 0,
            'warnings' => [],
        ];

        $disallowed = $this->schemaSanitizer->findDisallowedConstructs($rawSchema);
        if ($disallowed !== []) {
            return $fail([
                $flag => false,
                'error' => ValidationTranslator::translateBackend('formstudio.error.disallowed_schema'),
            ], 422);
        }

        $schema = $this->schemaSanitizer->sanitizeSchema($rawSchema);
        $styling = $this->schemaSanitizer->sanitizeStyling($rawStyling);

        $duplicates = (new FieldNameUniquenessChecker())->findDuplicates($schema);
        if ($duplicates !== []) {
            return $fail([
                $flag => false,
                'error' => ValidationTranslator::translateBackend('formstudio.error.duplicate_field_names', [implode(', ', $duplicates)]),
                'duplicateFieldNames' => $duplicates,
            ], 422);
        }

        // Enforce WCAG 2.2 AA / EAA Accessibility Guardrails before saving
        $a11yCheck = $this->schemaValidator->validateAccessibilityGuardrails($schema);
        if (!$a11yCheck['valid']) {
            return $fail([
                $flag => false,
                'accessibilityErrors' => $a11yCheck['errors'],
                'accessibilityWarnings' => $a11yCheck['warnings'],
            ], 422);
        }

        try {
            $saveData = [
                'uid' => $uid,
                'pid' => $pid,
                'title' => $title,
                'identifier' => $identifier,
                'schema_json' => json_encode($schema, JSON_THROW_ON_ERROR),
                'finishers_json' => json_encode($finishers, JSON_THROW_ON_ERROR),
                'styling_json' => json_encode($styling, JSON_THROW_ON_ERROR),
            ];

            $savedUid = $this->formRepository->saveViaDataHandler($saveData);

            $this->cacheManager?->flushCachesByTag('tx_formstudio_form_' . $savedUid);
            if ($uid > 0 && $uid !== $savedUid) {
                $this->cacheManager?->flushCachesByTag('tx_formstudio_form_' . $uid);
            }

            return ['error' => null, 'uid' => $savedUid, 'warnings' => $a11yCheck['warnings']];
        } catch (\Throwable $e) {
            $this->getLogger()?->error('Failed to save form schema', ['exception' => $e]);

            return $fail([
                $flag => false,
                'error' => ValidationTranslator::translateBackend('formstudio.error.save_failed'),
            ], 500);
        }
    }

    public function deleteAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->canModifyForms()) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized')], 403);
        }
        if (!$this->permissionService->hasPermission(BackendPermissionService::PERM_FORMS_DELETE)) {
            return $this->permissionDeniedResponse();
        }

        $payload = $this->parseJsonRequestPayload($request);
        $uid = isset($payload['uid']) ? (int)$payload['uid'] : 0;
        if ($uid <= 0) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.invalid_form_uid')], 400);
        }

        $form = $this->formRepository->findByUidForBackend($uid);
        if ($form === null) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.form_not_found')], 404);
        }

        if (!$this->canAccessPid((int)($form['pid'] ?? 0), true)) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized')], 403);
        }

        $this->formRepository->deleteViaDataHandler($uid);
        $this->cacheManager?->flushCachesByTag('tx_formstudio_form_' . $uid);

        return new JsonResponse(['deleted' => true, 'uid' => $uid]);
    }

    public function cloneAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->canModifyForms()) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized')], 403);
        }

        $payload = $this->parseJsonRequestPayload($request);
        $sourceUid = isset($payload['uid']) ? (int)$payload['uid'] : 0;
        $sourceIdentifier = isset($payload['identifier']) && is_string($payload['identifier'])
            ? trim($payload['identifier'])
            : '';

        if ($sourceUid <= 0 && $sourceIdentifier === '') {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.invalid_form_uid')], 400);
        }

        $sourceForm = null;
        if ($sourceUid > 0) {
            $sourceForm = $this->formRepository->findByUidForBackend($sourceUid);
        } elseif ($sourceIdentifier !== '') {
            $preferredSource = is_string($payload['source'] ?? null) ? $payload['source'] : null;
            $sourceForm = $this->formDefinitionRegistry !== null
                ? $this->formDefinitionRegistry->findByIdentifier($sourceIdentifier, $preferredSource)
                : $this->formRepository->findByIdentifier($sourceIdentifier);
        }

        if ($sourceForm === null) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.form_not_found')], 404);
        }

        $sourceIsFile = ($sourceForm['source'] ?? 'database') === 'file';
        if (!$sourceIsFile && !$this->canAccessPid((int)($sourceForm['pid'] ?? 0))) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized')], 403);
        }

        $targetPid = isset($payload['pid'])
            ? (int)$payload['pid']
            : ($sourceIsFile ? 0 : (int)($sourceForm['pid'] ?? 0));

        if (!$this->canAccessPid($targetPid, true)) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized_pid')], 403);
        }

        $baseIdentifier = is_string($sourceForm['identifier'] ?? null) && trim($sourceForm['identifier']) !== ''
            ? $this->sanitizeIdentifier($sourceForm['identifier'])
            : 'form';
        $newIdentifier = $this->formRepository->generateUniqueIdentifier($baseIdentifier);

        $sourceTitle = is_string($sourceForm['title'] ?? null) && trim($sourceForm['title']) !== ''
            ? trim($sourceForm['title'])
            : ValidationTranslator::translateBackend('formstudio.form.untitled');
        $newTitle = isset($payload['title']) && is_string($payload['title']) && trim($payload['title']) !== ''
            ? trim($payload['title'])
            : ($sourceTitle . ' (Copy)');

        try {
            $newUid = $this->formRepository->saveViaDataHandler([
                'uid' => 0,
                'pid' => $targetPid,
                'title' => $newTitle,
                'identifier' => $newIdentifier,
                'schema_json' => (string)($sourceForm['schema_json'] ?? '[]'),
                'finishers_json' => (string)($sourceForm['finishers_json'] ?? '[]'),
                'styling_json' => (string)($sourceForm['styling_json'] ?? '{}'),
            ]);

            $this->cacheManager?->flushCachesByTag('tx_formstudio_form_' . $newUid);

            $newRecord = $this->formRepository->findByUidForBackend($newUid);

            return new JsonResponse([
                'cloned' => true,
                'uid' => $newUid,
                'identifier' => $newIdentifier,
                'title' => $newTitle,
                'form' => $newRecord !== null ? $this->formToPayload($newRecord) : null,
            ]);
        } catch (\Throwable $e) {
            $this->getLogger()?->error('Failed to clone form schema', ['exception' => $e]);

            return new JsonResponse([
                'cloned' => false,
                'error' => ValidationTranslator::translateBackend('formstudio.error.save_failed'),
            ], 500);
        }
    }

    public function localizeAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->canModifyForms()) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized')], 403);
        }

        $payload = $this->parseJsonRequestPayload($request);
        $uid = isset($payload['uid']) && is_numeric($payload['uid']) ? (int)$payload['uid'] : 0;
        $languageId = isset($payload['languageId']) && is_numeric($payload['languageId']) ? (int)$payload['languageId'] : 0;

        if ($uid <= 0 || $languageId <= 0) {
            return new JsonResponse([
                'localized' => false,
                'error' => ValidationTranslator::translateBackend('formstudio.error.invalid_form_uid'),
            ], 400);
        }

        $form = $this->formRepository->findByUidForBackend($uid);
        if ($form === null || (int)($form['l10n_parent'] ?? 0) > 0) {
            return new JsonResponse([
                'localized' => false,
                'error' => ValidationTranslator::translateBackend('formstudio.error.form_not_found'),
            ], 404);
        }

        if (!$this->canAccessPid((int)($form['pid'] ?? 0), true)) {
            return new JsonResponse([
                'error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized_record'),
            ], 403);
        }

        if (!$this->canAccessLanguage($languageId)) {
            return new JsonResponse([
                'error' => ValidationTranslator::translateBackend('formstudio.error.language_denied'),
            ], 403);
        }

        try {
            $translationUid = $this->formRepository->localizeViaDataHandler($uid, $languageId);
            if ($translationUid <= 0) {
                return new JsonResponse([
                    'localized' => false,
                    'error' => ValidationTranslator::translateBackend('formstudio.error.save_failed'),
                ], 500);
            }

            $translationRow = $this->formRepository->findTranslationForLanguage($uid, $languageId);
            if ($translationRow === null) {
                return new JsonResponse([
                    'localized' => false,
                    'error' => ValidationTranslator::translateBackend('formstudio.error.save_failed'),
                ], 500);
            }

            $this->cacheManager?->flushCachesByTag('tx_formstudio_form_' . $uid);

            return new JsonResponse([
                'localized' => true,
                'translation' => $this->formatTranslationPayload($translationRow),
            ]);
        } catch (\Throwable $e) {
            $this->getLogger()?->error('Failed to localize form record', [
                'uid' => $uid,
                'languageId' => $languageId,
                'exception' => $e,
            ]);

            return new JsonResponse([
                'localized' => false,
                'error' => ValidationTranslator::translateBackend('formstudio.error.save_failed'),
            ], 500);
        }
    }

    public function saveTranslationAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->canModifyForms()) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized')], 403);
        }

        $payload = $this->parseJsonRequestPayload($request);
        $parentUid = isset($payload['parentUid']) && is_numeric($payload['parentUid']) ? (int)$payload['parentUid'] : 0;
        $languageId = isset($payload['languageId']) && is_numeric($payload['languageId']) ? (int)$payload['languageId'] : 0;

        if ($parentUid <= 0 || $languageId <= 0) {
            return new JsonResponse([
                'saved' => false,
                'error' => ValidationTranslator::translateBackend('formstudio.error.invalid_form_uid'),
            ], 400);
        }

        $parent = $this->formRepository->findByUidForBackend($parentUid);
        if ($parent === null || (int)($parent['l10n_parent'] ?? 0) > 0) {
            return new JsonResponse([
                'saved' => false,
                'error' => ValidationTranslator::translateBackend('formstudio.error.form_not_found'),
            ], 404);
        }

        if (!$this->canAccessPid((int)($parent['pid'] ?? 0), true)) {
            return new JsonResponse([
                'error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized_record'),
            ], 403);
        }

        if (!$this->canAccessLanguage($languageId)) {
            return new JsonResponse([
                'error' => ValidationTranslator::translateBackend('formstudio.error.language_denied'),
            ], 403);
        }

        $existingTranslation = $this->formRepository->findTranslationForLanguage($parentUid, $languageId);
        if ($existingTranslation === null) {
            return new JsonResponse([
                'saved' => false,
                'error' => ValidationTranslator::translateBackend('formstudio.error.form_not_found'),
            ], 404);
        }

        $translationUid = (int)($existingTranslation['uid'] ?? 0);
        $rawTitle = isset($payload['title']) && is_string($payload['title']) ? trim($payload['title']) : '';
        $title = $rawTitle !== '' ? $rawTitle : (string)($existingTranslation['title'] ?? $parent['title'] ?? '');
        $rawOverlay = is_array($payload['overlay'] ?? null) ? $payload['overlay'] : [];
        $overlay = $this->schemaSanitizer->sanitizeSingleLanguageOverlay($rawOverlay);
        $hidden = array_key_exists('hidden', $payload) && $payload['hidden'] !== null
            ? (bool)$payload['hidden']
            : null;

        try {
            $this->formRepository->saveTranslationOverlayViaDataHandler($translationUid, $title, $overlay, $hidden);
            $this->cacheManager?->flushCachesByTag('tx_formstudio_form_' . $parentUid);
            $updatedRow = $this->formRepository->findTranslationForLanguage($parentUid, $languageId);

            return new JsonResponse([
                'saved' => true,
                'translation' => $updatedRow !== null
                    ? $this->formatTranslationPayload($updatedRow)
                    : [
                        'uid' => $translationUid,
                        'languageId' => $languageId,
                        'title' => $title,
                        'hidden' => $hidden ?? (bool)($existingTranslation['hidden'] ?? false),
                        'overlay' => $overlay,
                    ],
            ]);
        } catch (\Throwable $e) {
            $this->getLogger()?->error('Failed to save form translation overlay', [
                'parentUid' => $parentUid,
                'translationUid' => $translationUid,
                'languageId' => $languageId,
                'exception' => $e,
            ]);

            return new JsonResponse([
                'saved' => false,
                'error' => ValidationTranslator::translateBackend('formstudio.error.save_failed'),
            ], 500);
        }
    }

    public function listSubmissionsAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->canReadSubmissions()) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized')], 403);
        }

        $queryParams = $request->getQueryParams();
        $formUid = isset($queryParams['formUid']) && (int)$queryParams['formUid'] > 0
            ? (int)$queryParams['formUid']
            : null;
        if ($formUid !== null) {
            $form = $this->formRepository->findByUidForBackend($formUid);
            if ($form !== null && !$this->canAccessPid((int)($form['pid'] ?? 0))) {
                return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized')], 403);
            }
        }

        $search = isset($queryParams['search']) && is_string($queryParams['search'])
            ? trim($queryParams['search'])
            : '';

        $range = $this->parseDateRange($queryParams);
        if ($range === null) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.invalid_date')], 400);
        }
        [$from, $to] = $range;

        $perPageRaw = $queryParams['perPage'] ?? $queryParams['limit'] ?? null;
        $perPage = is_numeric($perPageRaw) && (int)$perPageRaw > 0
            ? min(self::MAX_PER_PAGE, (int)$perPageRaw)
            : 25;
        $page = isset($queryParams['page']) && is_numeric($queryParams['page']) && (int)$queryParams['page'] > 0
            ? (int)$queryParams['page']
            : 1;

        $pids = $this->resolveReadablePids($formUid, $from, $to);
        $formsMap = $this->buildFormTitleMap();
        $truncated = false;

        if ($search === '') {
            $total = $this->formRepository->countSubmissions($formUid, $from, $to, $pids);
            $rows = $this->formRepository->findSubmissions($formUid, $perPage, ($page - 1) * $perPage, $from, $to, $pids);
            $items = $this->decryptSubmissionRows($rows, $formsMap, '');
        } else {
            $rows = $this->formRepository->findSubmissions($formUid, self::MAX_SEARCH_SCAN_ROWS, 0, $from, $to, $pids);
            $truncated = count($rows) >= self::MAX_SEARCH_SCAN_ROWS;
            $filtered = $this->decryptSubmissionRows($rows, $formsMap, $search);
            $total = count($filtered);
            $items = array_slice($filtered, ($page - 1) * $perPage, $perPage);
        }

        return new JsonResponse([
            'submissions' => $items,
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'pages' => max(1, (int)ceil($total / $perPage)),
            'truncated' => $truncated,
        ]);
    }

    /**
     * Parses optional dateFrom/dateTo (YYYY-MM-DD, inclusive whole days in the server timezone).
     *
     * @param array<string, mixed> $queryParams
     * @return array{0: ?int, 1: ?int}|null null when a supplied value is invalid
     */
    private function parseDateRange(array $queryParams): ?array
    {
        $bounds = [];
        foreach (['dateFrom' => '00:00:00', 'dateTo' => '23:59:59'] as $key => $time) {
            $raw = $queryParams[$key] ?? null;
            if ($raw === null || $raw === '') {
                $bounds[] = null;
                continue;
            }
            if (!is_string($raw) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) !== 1) {
                return null;
            }
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw . ' ' . $time);
            if ($date === false || $date->format('Y-m-d') !== $raw) {
                return null;
            }
            $bounds[] = $date->getTimestamp();
        }

        return [$bounds[0], $bounds[1]];
    }

    /**
     * Storage pids the current backend user may read, restricted to pids that hold matching submissions.
     * Returns null for admins (no restriction needed).
     *
     * @return list<int>|null
     */
    private function resolveReadablePids(?int $formUid, ?int $from, ?int $to): ?array
    {
        $beUser = $this->getBackendUser();
        if ($beUser === null || $beUser->isAdmin()) {
            return $beUser === null ? [] : null;
        }

        return array_values(array_filter(
            $this->formRepository->findSubmissionPids($formUid, $from, $to),
            fn(int $pid): bool => $this->canAccessPid($pid)
        ));
    }

    public function deleteSubmissionAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->canModifySubmissions()) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized')], 403);
        }
        if (!$this->permissionService->hasPermission(BackendPermissionService::PERM_SUBMISSIONS_DELETE)) {
            return $this->permissionDeniedResponse();
        }

        $payload = $this->parseJsonRequestPayload($request);

        if (isset($payload['uids'])) {
            return $this->deleteSubmissionsBulk($payload['uids']);
        }

        $uid = isset($payload['uid']) ? (int)$payload['uid'] : 0;
        if ($uid <= 0) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.invalid_submission_uid')], 400);
        }

        $submission = $this->formRepository->findSubmissionByUid($uid);
        if ($submission === null) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.submission_not_found')], 404);
        }

        if (!$this->canAccessPid((int)($submission['pid'] ?? 0), true)) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized')], 403);
        }

        $result = $this->deleteSubmissionRecord($uid);
        $wasDeleted = $result['deletedRows'] > 0;

        return new JsonResponse([
            'deleted' => $wasDeleted,
            'deletedCount' => $wasDeleted ? 1 : 0,
            'uid' => $uid,
            'uids' => $wasDeleted ? [$uid] : [],
            'failed' => $wasDeleted ? [] : [$uid],
            'deletedFiles' => $result['deletedFiles'],
        ]);
    }

    /**
     * @return array{deletedRows: int, deletedFiles: int}
     */
    private function deleteSubmissionRecord(int $uid): array
    {
        $uploadConfig = $this->settingsService?->getUploadConfig();
        $deleteFiles = $uploadConfig !== null ? $uploadConfig['deleteFilesWithSubmission'] : true;

        return $this->formRepository->deleteSubmissionWithFiles(
            $uid,
            $this->payloadCryptoService,
            $this->resourceFactory,
            $deleteFiles
        );
    }

    private function deleteSubmissionsBulk(mixed $rawUids): ResponseInterface
    {
        if (!is_array($rawUids) || !array_is_list($rawUids)) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.invalid_submission_uid')], 400);
        }
        $uids = [];
        foreach ($rawUids as $value) {
            if (is_int($value) || (is_string($value) && ctype_digit($value))) {
                $uid = (int)$value;
                if ($uid > 0) {
                    $uids[$uid] = $uid;
                }
            }
        }
        $uids = array_values($uids);
        if ($uids === [] || count($rawUids) > self::MAX_BULK_DELETE) {
            return new JsonResponse([
                'error' => ValidationTranslator::translateBackend(
                    $uids === [] ? 'formstudio.error.invalid_submission_uid' : 'formstudio.error.too_many_uids',
                    [self::MAX_BULK_DELETE]
                ),
            ], 400);
        }

        $deleted = [];
        $failed = [];
        $deletedFiles = 0;
        /** @var array<int, bool> $pidCache */
        $pidCache = [];
        foreach ($uids as $uid) {
            $submission = $this->formRepository->findSubmissionByUid($uid);
            if ($submission === null) {
                $failed[] = $uid;
                continue;
            }
            $pid = (int)($submission['pid'] ?? 0);
            $pidCache[$pid] ??= $this->canAccessPid($pid, true);
            if (!$pidCache[$pid]) {
                $failed[] = $uid;
                continue;
            }
            $result = $this->deleteSubmissionRecord($uid);
            $deletedFiles += $result['deletedFiles'];
            if ($result['deletedRows'] > 0) {
                $deleted[] = $uid;
            } else {
                $failed[] = $uid;
            }
        }

        return new JsonResponse([
            'deleted' => $deleted !== [],
            'deletedCount' => count($deleted),
            'uids' => $deleted,
            'failed' => $failed,
            'deletedFiles' => $deletedFiles,
        ]);
    }

    public function exportSubmissionsAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->canReadSubmissions()) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized')], 403);
        }
        if (!$this->permissionService->hasPermission(BackendPermissionService::PERM_SUBMISSIONS_EXPORT)) {
            return $this->permissionDeniedResponse();
        }

        $queryParams = $request->getQueryParams();
        $formUid = isset($queryParams['formUid']) && (int)$queryParams['formUid'] > 0
            ? (int)$queryParams['formUid']
            : null;
        if ($formUid !== null) {
            $form = $this->formRepository->findByUidForBackend($formUid);
            if ($form !== null && !$this->canAccessPid((int)($form['pid'] ?? 0))) {
                return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized')], 403);
            }
        }

        $search = isset($queryParams['search']) && is_string($queryParams['search'])
            ? trim($queryParams['search'])
            : '';
        $format = isset($queryParams['format']) && is_string($queryParams['format'])
            ? strtolower(trim($queryParams['format']))
            : 'csv';

        $range = $this->parseDateRange($queryParams);
        if ($range === null) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.invalid_date')], 400);
        }
        [$from, $to] = $range;

        $rows = $this->formRepository->findSubmissions(
            $formUid,
            $search === '' ? 2000 : self::MAX_SEARCH_SCAN_ROWS,
            0,
            $from,
            $to,
            $this->resolveReadablePids($formUid, $from, $to)
        );
        $items = $this->decryptSubmissionRows($rows, $this->buildFormTitleMap(), $search);
        if ($search !== '') {
            $items = array_slice($items, 0, 2000);
        }
        $dateStamp = date('Y-m-d');
        $streamFactory = new StreamFactory();

        if ($format === 'json') {
            $jsonBody = json_encode($items, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            return (new Response())
                ->withStatus(200)
                ->withHeader('Content-Type', 'application/json; charset=utf-8')
                ->withHeader('Content-Disposition', sprintf('attachment; filename="formstudio-submissions-%s.json"', $dateStamp))
                ->withBody($streamFactory->createStream($jsonBody));
        }

        $csvBody = $this->buildCsv($items);
        return (new Response())
            ->withStatus(200)
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', sprintf('attachment; filename="formstudio-submissions-%s.csv"', $dateStamp))
            ->withBody($streamFactory->createStream($csvBody));
    }

    public function downloadSubmissionFileAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->canReadSubmissions()) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized')], 403);
        }
        if (!$this->permissionService->hasPermission(BackendPermissionService::PERM_SUBMISSIONS_FILES)) {
            return $this->permissionDeniedResponse();
        }

        $queryParams = $request->getQueryParams();
        $submissionUid = isset($queryParams['submission']) && is_numeric($queryParams['submission'])
            ? (int)$queryParams['submission']
            : 0;
        $field = isset($queryParams['field']) && is_string($queryParams['field'])
            ? trim($queryParams['field'])
            : '';
        $fileUid = isset($queryParams['file']) && is_numeric($queryParams['file'])
            ? (int)$queryParams['file']
            : 0;

        if ($submissionUid <= 0 || $field === '' || $fileUid <= 0) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.invalid_submission_uid')], 400);
        }

        $submission = $this->formRepository->findSubmissionByUid($submissionUid);
        if ($submission === null) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.submission_not_found')], 404);
        }

        $submissionPid = (int)($submission['pid'] ?? 0);
        if (!$this->canAccessPid($submissionPid)) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized')], 403);
        }

        try {
            $decodedPayload = $this->payloadCryptoService->decodeStoredPayload((string)($submission['payload_json'] ?? '{}'));
        } catch (\Throwable) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.decrypt_failed')], 500);
        }

        $exportService = $this->submissionExportService ?? new SubmissionExportService();
        if ($exportService->findReferencedFile($decodedPayload, $field, $fileUid) === null) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.file_not_found')], 404);
        }

        if ($this->resourceFactory === null) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.file_not_found')], 404);
        }

        try {
            $fileObject = $this->resourceFactory->getFileObject($fileUid);
            if (!$fileObject->exists()) {
                return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.file_not_found')], 404);
            }
        } catch (\Throwable) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.file_not_found')], 404);
        }

        $beUser = $this->getBackendUser();
        $beUser?->writelog(
            4,
            0,
            0,
            null,
            'FormStudio submission #%s file #%s (%s) downloaded from field "%s"',
            [$submissionUid, $fileUid, $fileObject->getName(), $field],
            'tx_formstudio_domain_model_submission',
            $submissionUid,
            null,
            $submissionPid
        );

        $safeFilename = $exportService->sanitizeFilename($fileObject->getName());
        $storage = $fileObject->getStorage();
        $previousEvaluatePermissions = $storage->getEvaluatePermissions();
        $storage->setEvaluatePermissions(false);
        try {
            $response = $storage->streamFile($fileObject, true, $safeFilename);
        } finally {
            $storage->setEvaluatePermissions($previousEvaluatePermissions);
        }

        return $response
            ->withHeader('Content-Disposition', sprintf('attachment; filename="%s"', $safeFilename))
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'no-store');
    }

    public function exportSingleSubmissionAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->canReadSubmissions()) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized')], 403);
        }
        if (!$this->permissionService->hasPermission(BackendPermissionService::PERM_SUBMISSIONS_EXPORT)) {
            return $this->permissionDeniedResponse();
        }

        $queryParams = $request->getQueryParams();
        $uid = isset($queryParams['uid']) && is_numeric($queryParams['uid'])
            ? (int)$queryParams['uid']
            : 0;
        $rawFormat = isset($queryParams['format']) && is_string($queryParams['format'])
            ? strtolower(trim($queryParams['format']))
            : '';
        $format = $rawFormat !== '' ? $rawFormat : 'json';

        if ($uid <= 0) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.invalid_submission_uid')], 400);
        }
        if (!in_array($format, ['json', 'csv', 'zip'], true)) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.invalid_submission_uid')], 400);
        }

        if ($format === 'zip') {
            if (!$this->permissionService->hasPermission(BackendPermissionService::PERM_SUBMISSIONS_FILES)) {
                return $this->permissionDeniedResponse();
            }
            if (!class_exists(\ZipArchive::class)) {
                return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.zip_unavailable')], 501);
            }
        }

        $submission = $this->formRepository->findSubmissionByUid($uid);
        if ($submission === null) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.submission_not_found')], 404);
        }

        if (!$this->canAccessPid((int)($submission['pid'] ?? 0))) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.unauthorized')], 403);
        }

        $formUid = (int)($submission['form'] ?? 0);
        $form = $formUid > 0 ? $this->formRepository->findByUidForBackend($formUid) : null;
        $formTitle = $form !== null && is_string($form['title'] ?? null) && $form['title'] !== ''
            ? $form['title']
            : ('Form #' . $formUid);
        $schema = [];
        if ($form !== null) {
            $decodedSchema = json_decode((string)($form['schema_json'] ?? '[]'), true);
            $schema = is_array($decodedSchema) ? $decodedSchema : [];
        }

        $rawPayload = (string)($submission['payload_json'] ?? '{}');
        $encrypted = $this->payloadCryptoService->isEncrypted($rawPayload);
        try {
            $decodedPayload = $this->payloadCryptoService->decodeStoredPayload($rawPayload);
        } catch (\Throwable) {
            return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.decrypt_failed')], 500);
        }

        $exportService = $this->submissionExportService ?? new SubmissionExportService();
        $exportData = $exportService->buildSingleSubmissionData($submission, $decodedPayload, $schema, $formTitle, $encrypted);
        $streamFactory = new StreamFactory();

        if ($format === 'csv') {
            $csvBody = $exportService->buildSingleSubmissionCsv($exportData);
            return (new Response())
                ->withStatus(200)
                ->withHeader('Content-Type', 'text/csv; charset=utf-8')
                ->withHeader('Content-Disposition', sprintf('attachment; filename="formstudio-submission-%d.csv"', $uid))
                ->withHeader('X-Content-Type-Options', 'nosniff')
                ->withHeader('Cache-Control', 'no-store')
                ->withBody($streamFactory->createStream($csvBody));
        }

        if ($format === 'zip') {
            $zipBytes = $exportService->buildSingleSubmissionZip($exportData, $this->resourceFactory);
            if ($zipBytes === null) {
                return new JsonResponse(['error' => ValidationTranslator::translateBackend('formstudio.error.zip_unavailable')], 501);
            }
            return (new Response())
                ->withStatus(200)
                ->withHeader('Content-Type', 'application/zip')
                ->withHeader('Content-Disposition', sprintf('attachment; filename="formstudio-submission-%d.zip"', $uid))
                ->withHeader('X-Content-Type-Options', 'nosniff')
                ->withHeader('Cache-Control', 'no-store')
                ->withBody($streamFactory->createStream($zipBytes));
        }

        $jsonBody = json_encode($exportData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return (new Response())
            ->withStatus(200)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Content-Disposition', sprintf('attachment; filename="formstudio-submission-%d.json"', $uid))
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'no-store')
            ->withBody($streamFactory->createStream($jsonBody));
    }

    /**
     * @return array<int, string>
     */
    private function buildFormTitleMap(): array
    {
        $formsMap = [];
        foreach ($this->formRepository->findAllForBackend() as $form) {
            $formsMap[(int)$form['uid']] = (string)$form['title'];
        }

        return $formsMap;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<int, string> $formsMap
     * @return list<array{
     *     uid: int,
     *     pid: int,
     *     formUid: int,
     *     formTitle: string,
     *     crdate: int,
     *     retentionTtl: int,
     *     encrypted: bool,
     *     payload: array<string, mixed>,
     *     flatFields: array<string, string>
     * }>
     */
    private function decryptSubmissionRows(array $rows, array $formsMap, string $search): array
    {
        $result = [];
        $searchLower = mb_strtolower($search);

        foreach ($rows as $row) {
            $rawPayload = (string)($row['payload_json'] ?? '{}');
            $encrypted = $this->payloadCryptoService->isEncrypted($rawPayload);
            try {
                $decodedPayload = $this->payloadCryptoService->decodeStoredPayload($rawPayload);
            } catch (\Throwable) {
                $decodedPayload = ['_error' => ValidationTranslator::translateBackend('formstudio.error.decrypt_failed')];
            }

            $flatFields = [];
            $this->flattenPayload($decodedPayload, '', $flatFields);

            $rowFormUid = (int)($row['form'] ?? 0);
            $formTitle = $formsMap[$rowFormUid] ?? ('Form #' . $rowFormUid);

            if ($searchLower !== '') {
                $haystack = mb_strtolower($formTitle . ' ' . implode(' ', array_values($flatFields)));
                if (!str_contains($haystack, $searchLower)) {
                    continue;
                }
            }

            $result[] = [
                'uid' => (int)$row['uid'],
                'pid' => (int)$row['pid'],
                'formUid' => $rowFormUid,
                'formTitle' => $formTitle,
                'crdate' => (int)($row['crdate'] ?? 0),
                'retentionTtl' => (int)($row['retention_ttl'] ?? 0),
                'encrypted' => $encrypted,
                'payload' => $decodedPayload,
                'flatFields' => $flatFields,
            ];
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $flat
     */
    private function flattenPayload(array $payload, string $prefix, array &$flat): void
    {
        foreach ($payload as $key => $value) {
            $keyStr = (string)$key;
            $path = $prefix !== '' ? $prefix . '.' . $keyStr : $keyStr;

            if (is_array($value) && !array_is_list($value)) {
                /** @var array<string, mixed> $value */
                $this->flattenPayload($value, $path, $flat);
                continue;
            }

            if (is_bool($value)) {
                $flat[$path] = $value
                    ? ValidationTranslator::translateBackend('formstudio.common.yes')
                    : ValidationTranslator::translateBackend('formstudio.common.no');
            } elseif (is_scalar($value)) {
                $flat[$path] = (string)$value;
            } elseif (is_array($value)) {
                $parts = [];
                foreach ($value as $item) {
                    if (is_array($item) && isset($item['name']) && is_string($item['name'])) {
                        $parts[] = $item['name'];
                    } elseif (is_scalar($item)) {
                        $parts[] = (string)$item;
                    } else {
                        $parts[] = (string)json_encode($item);
                    }
                }
                $flat[$path] = implode(', ', $parts);
            } else {
                $flat[$path] = '';
            }
        }
    }

    /**
     * Builds an RFC-4180 CSV with UTF-8 BOM and CSV formula-injection protection.
     *
     * @param list<array{
     *     uid: int,
     *     pid: int,
     *     formUid: int,
     *     formTitle: string,
     *     crdate: int,
     *     retentionTtl: int,
     *     encrypted: bool,
     *     payload: array<string, mixed>,
     *     flatFields: array<string, string>
     * }> $items
     */
    private function buildCsv(array $items): string
    {
        $dynamicKeys = [];
        foreach ($items as $item) {
            foreach (array_keys($item['flatFields']) as $fieldKey) {
                $dynamicKeys[$fieldKey] = true;
            }
        }
        $fieldColumns = array_keys($dynamicKeys);

        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return '';
        }

        // UTF-8 BOM for clean Excel compatibility
        fwrite($stream, "\xEF\xBB\xBF");

        $headers = array_merge([
            ValidationTranslator::translateBackend('formstudio.csv.uid'),
            ValidationTranslator::translateBackend('formstudio.csv.form'),
            ValidationTranslator::translateBackend('formstudio.csv.storage_pid'),
            ValidationTranslator::translateBackend('formstudio.csv.submitted_at'),
            ValidationTranslator::translateBackend('formstudio.csv.retention_expires'),
            ValidationTranslator::translateBackend('formstudio.csv.encrypted'),
        ], $fieldColumns);
        fputcsv($stream, $headers, ',', '"', '');

        $noTtlLabel = ValidationTranslator::translateBackend('formstudio.csv.no_ttl');
        $yesLabel = ValidationTranslator::translateBackend('formstudio.common.yes');
        $noLabel = ValidationTranslator::translateBackend('formstudio.common.no');

        foreach ($items as $item) {
            $row = [
                (string)$item['uid'],
                $this->escapeCsvFormula($item['formTitle']),
                (string)$item['pid'],
                $item['crdate'] > 0 ? gmdate('Y-m-d H:i:s', $item['crdate']) : '',
                $item['retentionTtl'] > 0 ? gmdate('Y-m-d H:i:s', $item['retentionTtl']) : $noTtlLabel,
                $item['encrypted'] ? $yesLabel : $noLabel,
            ];
            foreach ($fieldColumns as $col) {
                $row[] = $this->escapeCsvFormula($item['flatFields'][$col] ?? '');
            }
            fputcsv($stream, $row, ',', '"', '');
        }

        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return is_string($csv) ? $csv : '';
    }

    /**
     * Neutralizes spreadsheet formula injection (=, +, -, @, TAB, CR) in CSV exports.
     */
    private function escapeCsvFormula(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }
        return $value;
    }

    private function getBackendUser(): ?BackendUserAuthentication
    {
        $beUser = $GLOBALS['BE_USER'] ?? null;
        return $beUser instanceof BackendUserAuthentication ? $beUser : null;
    }

    private function canReadForms(): bool
    {
        $beUser = $this->getBackendUser();
        if ($beUser === null) {
            return false;
        }
        return $beUser->isAdmin()
            || ($beUser->check('modules', 'web_formstudio') && $beUser->check('tables_select', 'tx_formstudio_domain_model_form'));
    }

    private function canModifyForms(): bool
    {
        $beUser = $this->getBackendUser();
        if ($beUser === null) {
            return false;
        }
        return $beUser->isAdmin()
            || ($beUser->check('modules', 'web_formstudio') && $beUser->check('tables_modify', 'tx_formstudio_domain_model_form'));
    }

    private function canReadSubmissions(): bool
    {
        $beUser = $this->getBackendUser();
        if ($beUser === null) {
            return false;
        }
        return $beUser->isAdmin()
            || ($beUser->check('modules', 'web_formstudio') && $beUser->check('tables_select', 'tx_formstudio_domain_model_submission'));
    }

    private function canModifySubmissions(): bool
    {
        $beUser = $this->getBackendUser();
        if ($beUser === null) {
            return false;
        }
        return $beUser->isAdmin()
            || ($beUser->check('modules', 'web_formstudio') && $beUser->check('tables_modify', 'tx_formstudio_domain_model_submission'));
    }

    private function canAccessPid(int $pid, bool $forModify = false): bool
    {
        $beUser = $this->getBackendUser();
        if ($beUser === null) {
            return false;
        }
        if ($beUser->isAdmin()) {
            return true;
        }
        if ($pid <= 0) {
            return false;
        }

        $perms = $forModify
            ? (Permission::PAGE_SHOW | Permission::CONTENT_EDIT)
            : Permission::PAGE_SHOW;
        $pageRow = BackendUtility::readPageAccess($pid, $beUser->getPagePermsClause($perms));

        return is_array($pageRow);
    }

    /**
     * @return array<string, mixed>
     */
    private function parseJsonRequestPayload(ServerRequestInterface $request): array
    {
        $rawBody = (string)$request->getBody();
        $payload = json_decode($rawBody, true);
        if (is_array($payload)) {
            return $payload;
        }

        $parsedBody = $request->getParsedBody();
        return is_array($parsedBody) ? $parsedBody : [];
    }

    private function canAccessLanguage(int $languageId): bool
    {
        $beUser = $this->getBackendUser();
        if ($beUser === null) {
            return false;
        }
        if ($beUser->isAdmin()) {
            return true;
        }

        return $beUser->checkLanguageAccess($languageId);
    }

    private function getTranslationService(): SchemaTranslationService
    {
        return $this->translationService ?? new SchemaTranslationService(schemaSanitizer: $this->schemaSanitizer);
    }

    private function getLogger(): ?LoggerInterface
    {
        return $this->logger ?? $this->logManager?->getLogger(self::class);
    }

    private function permissionDeniedResponse(): JsonResponse
    {
        return new JsonResponse([
            'error' => ValidationTranslator::translateBackend('formstudio.error.permission_denied'),
        ], 403);
    }

    /**
     * @return list<string>
     */
    private function resolveAllowedLayoutClasses(int $pid): array
    {
        $classes = ['formstudio-col-12', 'formstudio-col-6', 'formstudio-inline-choices'];
        try {
            $tsConfig = BackendUtility::getPagesTSconfig($pid);
            $configured = $tsConfig['mod.']['web_formstudio.']['layoutPresets.'] ?? null;
            if (is_array($configured)) {
                foreach ($configured as $cssClass => $label) {
                    if (is_string($cssClass) && trim($cssClass) !== '') {
                        $classes[] = trim($cssClass);
                    }
                }
            }
        } catch (\Throwable) {
            // Ignore TSconfig resolution errors in non-page contexts
        }

        return array_values(array_unique($classes));
    }

    private function sanitizeIdentifier(string $value): string
    {
        $slug = strtolower(trim($value));
        $slug = preg_replace('/[^a-z0-9-_]+/', '-', $slug) ?? 'form';
        return trim($slug, '-') ?: 'form-' . time();
    }
}
