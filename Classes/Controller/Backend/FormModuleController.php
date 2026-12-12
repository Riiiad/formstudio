<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Controller\Backend;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Rzt\Formstudio\Configuration\FormstudioSettingsService;
use Rzt\Formstudio\Domain\Repository\FormRepository;
use Rzt\Formstudio\Finisher\FinisherInterface;
use Rzt\Formstudio\Finisher\FinisherMetadataInterface;
use Rzt\Formstudio\FormDefinition\FormDefinitionRegistry;
use Rzt\Formstudio\Input\InputMetadataInterface;
use Rzt\Formstudio\Security\BackendPermissionService;
use Rzt\Formstudio\Service\UploadMimePolicy;
use Rzt\Formstudio\Template\FormTemplateProviderInterface;
use Rzt\Formstudio\Validation\ValidationTranslator;
use Rzt\Formstudio\Workspace\BackendWorkspaceProviderInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\Components\ButtonBar;
use TYPO3\CMS\Backend\Template\Components\Buttons\LinkButton;
use TYPO3\CMS\Backend\Template\ModuleTemplate;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Imaging\IconSize;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

#[AsController]
final readonly class FormModuleController
{
    private BackendPermissionService $permissionService;

    /**
     * @param iterable<FinisherInterface> $finishers
     * @param iterable<InputMetadataInterface> $customInputs
     * @param iterable<FormTemplateProviderInterface> $templateProviders
     * @param iterable<BackendWorkspaceProviderInterface> $workspaceProviders
     */
    public function __construct(
        private ModuleTemplateFactory $moduleTemplateFactory,
        private PageRenderer $pageRenderer,
        private UriBuilder $uriBuilder,
        private FormRepository $formRepository,
        private IconFactory $iconFactory,
        #[AutowireIterator('formstudio.finisher')]
        private iterable $finishers = [],
        private ?SiteFinder $siteFinder = null,
        private ?ValidationTranslator $validationTranslator = null,
        private ?FormDefinitionRegistry $formDefinitionRegistry = null,
        #[AutowireIterator('formstudio.input_metadata')]
        private iterable $customInputs = [],
        #[AutowireIterator('formstudio.template_provider')]
        private iterable $templateProviders = [],
        private ?FormstudioSettingsService $settingsService = null,
        ?BackendPermissionService $permissionService = null,
        #[AutowireIterator('formstudio.backend_workspace')]
        private iterable $workspaceProviders = [],
    ) {
        $this->permissionService = $permissionService ?? new BackendPermissionService();
    }

    public function handleRequest(ServerRequestInterface $request): ResponseInterface
    {
        $moduleTemplate = $this->moduleTemplateFactory->create($request);
        $moduleTemplate->setTitle($this->translateBackendLabel('formstudio.module.title'));

        $permissions = $this->permissionService->resolvePermissions();
        $defaultMode = $this->permissionService->resolveDefaultMode();
        $canUseFinishers = !empty($permissions[BackendPermissionService::PERM_FINISHERS]);

        $extraWorkspaces = $this->collectExtraWorkspaces($request);

        $queryParams = $request->getQueryParams();
        $pageId = isset($queryParams['id']) ? (int)$queryParams['id'] : 0;
        $requestedMode = isset($queryParams['mode']) && is_string($queryParams['mode']) ? $queryParams['mode'] : 'builder';
        $allowedModes = ['overview', 'builder', 'styling', 'submissions'];
        if ($canUseFinishers) {
            $allowedModes[] = 'finishers';
        }
        foreach ($extraWorkspaces as $workspace) {
            $allowedModes[] = $workspace['id'];
        }
        $activeMode = in_array($requestedMode, $allowedModes, true) ? $requestedMode : 'builder';

        $this->registerDocHeaderButtons($moduleTemplate, $activeMode, $canUseFinishers, $extraWorkspaces);

        $this->pageRenderer->addInlineLanguageLabelFile('EXT:formstudio/Resources/Private/Language/locallang_builder.xlf');
        $this->pageRenderer->loadJavaScriptModule('@rzt/formstudio/backend-builder.js');
        $this->pageRenderer->addCssFile('EXT:formstudio/Resources/Public/Css/frontend-form.css');
        $this->pageRenderer->addCssFile('EXT:formstudio/Resources/Public/Css/backend-builder.css');

        foreach ($extraWorkspaces as $workspace) {
            foreach ($workspace['languageFiles'] as $xlfFile) {
                $this->pageRenderer->addInlineLanguageLabelFile($xlfFile);
            }
            foreach ($workspace['cssFiles'] as $cssFile) {
                $this->pageRenderer->addCssFile($cssFile);
            }
            foreach ($workspace['jsModules'] as $jsModule) {
                $this->pageRenderer->loadJavaScriptModule($jsModule);
            }
        }

        $publicExtraWorkspaces = array_map(
            static fn(array $ws): array => [
                'id' => $ws['id'],
                'title' => $ws['title'],
                'icon' => $ws['icon'],
                'config' => $ws['config'],
            ],
            $extraWorkspaces
        );

        $ajaxEndpoints = [
            'list' => (string)$this->uriBuilder->buildUriFromRoute('ajax_formstudio_schema_list'),
            'load' => (string)$this->uriBuilder->buildUriFromRoute('ajax_formstudio_schema_load'),
            'save' => (string)$this->uriBuilder->buildUriFromRoute('ajax_formstudio_schema_save'),
            'delete' => (string)$this->uriBuilder->buildUriFromRoute('ajax_formstudio_schema_delete'),
            'clone' => (string)$this->uriBuilder->buildUriFromRoute('ajax_formstudio_schema_clone'),
            'export' => (string)$this->uriBuilder->buildUriFromRoute('ajax_formstudio_schema_export'),
            'import' => (string)$this->uriBuilder->buildUriFromRoute('ajax_formstudio_schema_import'),
            'localize' => (string)$this->uriBuilder->buildUriFromRoute('ajax_formstudio_schema_localize'),
            'saveTranslation' => (string)$this->uriBuilder->buildUriFromRoute('ajax_formstudio_schema_save_translation'),
            'submissionsList' => (string)$this->uriBuilder->buildUriFromRoute('ajax_formstudio_submissions_list'),
            'submissionsDelete' => (string)$this->uriBuilder->buildUriFromRoute('ajax_formstudio_submissions_delete'),
            'submissionsExport' => (string)$this->uriBuilder->buildUriFromRoute('ajax_formstudio_submissions_export'),
            'submissionFile' => (string)$this->uriBuilder->buildUriFromRoute('ajax_formstudio_submission_file'),
            'submissionExport' => (string)$this->uriBuilder->buildUriFromRoute('ajax_formstudio_submission_export'),
        ];

        $layoutPresets = $this->resolveLayoutPresets($pageId);
        $customFinishers = $this->collectCustomFinisherMetadata();
        $customInputs = $this->collectCustomInputMetadata();
        $customTemplates = $this->collectCustomTemplates();
        $builderConfig = $this->resolveBuilderConfig($pageId, $request, $permissions, $defaultMode);
        $siteLanguages = $this->collectSiteLanguages();
        $forms = $this->formDefinitionRegistry !== null
            ? $this->formDefinitionRegistry->findAll()
            : $this->formRepository->findAllForBackend();

        $moduleTemplate->assignMultiple([
            'pageId' => $pageId,
            'initialMode' => $activeMode,
            'forms' => $forms,
            'ajaxEndpointsJson' => json_encode($ajaxEndpoints, JSON_THROW_ON_ERROR),
            'layoutPresetsJson' => json_encode($layoutPresets, JSON_THROW_ON_ERROR),
            'customFinishersJson' => json_encode($customFinishers, JSON_THROW_ON_ERROR),
            'customInputsJson' => json_encode($customInputs, JSON_THROW_ON_ERROR),
            'customTemplatesJson' => json_encode($customTemplates, JSON_THROW_ON_ERROR),
            'builderConfigJson' => json_encode($builderConfig, JSON_THROW_ON_ERROR),
            'extraWorkspacesJson' => json_encode($publicExtraWorkspaces, JSON_THROW_ON_ERROR),
            'siteLanguagesJson' => json_encode($siteLanguages, JSON_THROW_ON_ERROR),
        ]);

        return $moduleTemplate->renderResponse('Backend/FormModule');
    }

    /**
     * Discovers custom finishers tagged with `formstudio.finisher` that also implement
     * FinisherMetadataInterface so third-party/project finishers appear in the Backend UI.
     *
     * @return list<array<string, mixed>>
     */
    private function collectCustomFinisherMetadata(): array
    {
        $metadata = [];
        foreach ($this->finishers as $finisher) {
            if ($finisher instanceof FinisherMetadataInterface) {
                $info = $finisher->getMetadata();
                if ($info['type'] !== '' && $info['label'] !== '') {
                    $metadata[] = $info;
                }
            }
        }
        return $metadata;
    }

    /**
     * Discovers custom input types tagged with `formstudio.input_metadata`.
     *
     * @return list<array<string, mixed>>
     */
    private function collectCustomInputMetadata(): array
    {
        $metadata = [];
        foreach ($this->customInputs as $input) {
            if ($input instanceof InputMetadataInterface) {
                $info = $input->getMetadata();
                if ($info['type'] === '') {
                    $info['type'] = $input->getType();
                }
                if ($info['type'] !== '') {
                    $metadata[] = $info;
                }
            }
        }
        return $metadata;
    }

    /**
     * Discovers custom starter templates tagged with `formstudio.template_provider`.
     *
     * @return list<array<string, mixed>>
     */
    private function collectCustomTemplates(): array
    {
        $templates = [];
        foreach ($this->templateProviders as $provider) {
            if ($provider instanceof FormTemplateProviderInterface) {
                foreach ($provider->getTemplates() as $template) {
                    $templates[] = $template;
                }
            }
        }
        return $templates;
    }

    /**
     * Reads optional Page TSconfig builder customization settings under `mod.web_formstudio.*`.
     *
     * @param array<string, bool>|null $permissions
     * @return array<string, mixed>
     */
    private function resolveBuilderConfig(
        int $pageId,
        ?ServerRequestInterface $request = null,
        ?array $permissions = null,
        ?string $defaultMode = null,
    ): array {
        $tsConfig = BackendUtility::getPagesTSconfig($pageId);
        $webFormkit = is_array($tsConfig['mod.']['web_formstudio.'] ?? null)
            ? $tsConfig['mod.']['web_formstudio.']
            : [];

        $config = [];

        // Page module URL with the placeholder __PAGE_ID__; the drawers link usage pages through it (no hardcoded paths).
        $pageModuleUrlTemplate = $this->buildPageModuleUrlTemplate();
        if ($pageModuleUrlTemplate !== '') {
            $config['pageModuleUrlTemplate'] = $pageModuleUrlTemplate;
        }

        if (is_array($webFormkit['validationPresets.'] ?? null)) {
            $config['validationPresets'] = $this->normalizeTsConfigEntries($webFormkit['validationPresets.']);
        }

        if (is_array($webFormkit['mimePresets.'] ?? null)) {
            $config['mimePresets'] = $this->normalizeTsConfigEntries($webFormkit['mimePresets.']);
        }

        if (is_array($webFormkit['customFormClasses.'] ?? null)) {
            $classes = [];
            foreach ($webFormkit['customFormClasses.'] as $cssClass => $label) {
                if (is_string($cssClass) && is_string($label) && trim($cssClass) !== '' && trim($label) !== '') {
                    $classes[] = [
                        'value' => trim($cssClass),
                        'label' => trim($label),
                    ];
                }
            }
            if ($classes !== []) {
                $config['customFormClasses'] = $classes;
            }
        }

        if (isset($webFormkit['allowedNodeTypes']) && is_string($webFormkit['allowedNodeTypes']) && trim($webFormkit['allowedNodeTypes']) !== '') {
            $config['allowedNodeTypes'] = GeneralUtility::trimExplode(',', $webFormkit['allowedNodeTypes'], true);
        } elseif (is_array($webFormkit['allowedNodeTypes.'] ?? null)) {
            $allowed = [];
            foreach ($webFormkit['allowedNodeTypes.'] as $type) {
                if (is_string($type) && trim($type) !== '') {
                    $allowed[] = trim($type);
                }
            }
            if ($allowed !== []) {
                $config['allowedNodeTypes'] = $allowed;
            }
        }

        $siteAllowed = $this->resolveSiteAllowedNodeTypes($pageId, $request);
        if ($siteAllowed !== []) {
            $merged = self::mergeAllowedNodeTypes(
                is_array($config['allowedNodeTypes'] ?? null) ? array_values(array_filter($config['allowedNodeTypes'], is_string(...))) : [],
                $siteAllowed
            );
            // The builder treats an empty list as "unrestricted"; a disjoint intersection must allow nothing.
            $config['allowedNodeTypes'] = $merged !== [] ? $merged : ['__none__'];
        }

        // Site setting `formstudio.uploads.allowedMimes` is the upload ceiling; the builder only offers types within it
        $siteAllowedMimes = $this->resolveSiteAllowedMimes($pageId, $request);
        if ($siteAllowedMimes !== null) {
            $config['allowedUploadMimes'] = $siteAllowedMimes;
        }

        if (is_array($webFormkit['stylingDefaults.'] ?? null)) {
            $config['stylingDefaults'] = $this->normalizeTsConfigEntries($webFormkit['stylingDefaults.']);
        }

        $config['permissions'] = $permissions ?? $this->permissionService->resolvePermissions();
        $config['defaultMode'] = $defaultMode ?? $this->permissionService->resolveDefaultMode();
        $config['zipExportAvailable'] = class_exists(\ZipArchive::class);

        return $config;
    }

    private function buildPageModuleUrlTemplate(): string
    {
        try {
            $url = (string)$this->uriBuilder->buildUriFromRoute('web_layout', ['id' => '__PAGE_ID__']);
        } catch (\Throwable) {
            return '';
        }

        return str_contains($url, '__PAGE_ID__') ? $url : '';
    }

    /**
     * Combines the TSconfig and Site Setting allow lists: both set means intersection,
     * only one set means that list, none set means no restriction (empty list).
     *
     * @param list<string> $tsConfigTypes
     * @param list<string> $siteTypes
     * @return list<string>
     */
    public static function mergeAllowedNodeTypes(array $tsConfigTypes, array $siteTypes): array
    {
        if ($tsConfigTypes === []) {
            return array_values(array_unique($siteTypes));
        }
        if ($siteTypes === []) {
            return array_values(array_unique($tsConfigTypes));
        }

        return array_values(array_intersect(array_unique($tsConfigTypes), $siteTypes));
    }

    /**
     * @return list<string>
     */
    private function resolveSiteAllowedNodeTypes(int $pageId, ?ServerRequestInterface $request): array
    {
        if ($this->siteFinder === null || $this->settingsService === null || $pageId <= 0) {
            return [];
        }
        try {
            $site = $this->siteFinder->getSiteByPageId($pageId);
        } catch (\Throwable) {
            return [];
        }
        $siteRequest = ($request ?? new ServerRequest())->withAttribute('site', $site);

        return $this->settingsService->getSchemaConfig($siteRequest)['allowedNodeTypes'];
    }

    /**
     * @return list<string>|null null when the site cannot be resolved (builder then does not restrict upload types)
     */
    private function resolveSiteAllowedMimes(int $pageId, ?ServerRequestInterface $request): ?array
    {
        if ($this->siteFinder === null || $this->settingsService === null || $pageId <= 0) {
            return null;
        }
        try {
            $site = $this->siteFinder->getSiteByPageId($pageId);
        } catch (\Throwable) {
            return null;
        }
        $siteRequest = ($request ?? new ServerRequest())->withAttribute('site', $site);
        $mimes = UploadMimePolicy::normalizeSiteList($this->settingsService->getUploadConfig($siteRequest)['allowedMimes']);

        return $mimes !== [] ? $mimes : UploadMimePolicy::DEFAULT_ALLOWED_MIMES;
    }

    /**
     * @param array<mixed, mixed> $raw
     * @return array<string, mixed>
     */
    private function normalizeTsConfigEntries(array $raw): array
    {
        $normalized = [];
        foreach ($raw as $key => $value) {
            $keyStr = rtrim((string)$key, '.');
            if ($keyStr === '') {
                continue;
            }
            if (is_array($value)) {
                $normalized[$keyStr] = $this->normalizeTsConfigEntries($value);
            } elseif (is_scalar($value)) {
                $normalized[$keyStr] = is_string($value) ? trim($value) : $value;
            }
        }
        return $normalized;
    }

    /**
     * Reads optional Page TSconfig `mod.web_formstudio.layoutPresets.` so themes can
     * register CSS layout presets (e.g. layout1..layout6) without coupling core to any CSS framework.
     *
     * @return list<array{label: string, value: string}>
     */
    private function resolveLayoutPresets(int $pageId): array
    {
        $tsConfig = BackendUtility::getPagesTSconfig($pageId);
        $configured = $tsConfig['mod.']['web_formstudio.']['layoutPresets.'] ?? null;

        $presets = [];
        if (is_array($configured)) {
            foreach ($configured as $cssClass => $label) {
                if (is_string($cssClass) && is_string($label) && trim($cssClass) !== '' && trim($label) !== '') {
                    $presets[] = [
                        'value' => trim($cssClass),
                        'label' => trim($label),
                    ];
                }
            }
        }

        if ($presets !== []) {
            return $presets;
        }

        return [
            ['value' => 'formstudio-col-12', 'label' => $this->translateBackendLabel('formstudio.layout.col12')],
            ['value' => 'formstudio-col-6', 'label' => $this->translateBackendLabel('formstudio.layout.col6')],
            ['value' => 'formstudio-inline-choices', 'label' => $this->translateBackendLabel('formstudio.layout.inline')],
        ];
    }

    /**
     * @param list<string|int|float> $args
     */
    private function translateBackendLabel(string $key, array $args = []): string
    {
        if ($this->validationTranslator !== null) {
            return $this->validationTranslator::translateBackend($key, $args);
        }

        return ValidationTranslator::translateBackend($key, $args);
    }

    /**
     * Collects configured TYPO3 site languages deduplicated by language UID and filtered by backend user language access.
     *
     * @return list<array{id: int, code: string, locale: string, title: string, flag: string}>
     */
    private function collectSiteLanguages(): array
    {
        if ($this->siteFinder === null) {
            return [];
        }

        $beUser = $GLOBALS['BE_USER'] ?? null;
        $languages = [];
        $seenIds = [];
        foreach ($this->siteFinder->getAllSites() as $site) {
            foreach ($site->getAllLanguages() as $siteLanguage) {
                $languageId = $siteLanguage->getLanguageId();
                if (isset($seenIds[$languageId])) {
                    continue;
                }
                if (
                    $beUser instanceof BackendUserAuthentication
                    && !$beUser->isAdmin()
                    && !$beUser->checkLanguageAccess($languageId)
                ) {
                    continue;
                }

                $localeObj = $siteLanguage->getLocale();
                $code = strtolower($localeObj->getLanguageCode());
                if ($code === '') {
                    continue;
                }
                $seenIds[$languageId] = true;

                $flagIdentifier = $siteLanguage->getFlagIdentifier();
                if ($flagIdentifier !== '' && !str_starts_with($flagIdentifier, 'flags-')) {
                    $flagIdentifier = 'flags-' . $flagIdentifier;
                }

                $languages[] = [
                    'id' => $languageId,
                    'code' => $code,
                    'locale' => $localeObj->getName(),
                    'title' => $siteLanguage->getTitle(),
                    'flag' => $flagIdentifier,
                ];
            }
        }

        return $languages;
    }

    /**
     * Discovers enabled companion workspaces registered via `formstudio.backend_workspace`.
     *
     * @return list<array{
     *     id: string,
     *     title: string,
     *     icon: string,
     *     priority: int,
     *     jsModules: list<string>,
     *     cssFiles: list<string>,
     *     languageFiles: list<string>,
     *     config: array<string, mixed>
     * }>
     */
    private function collectExtraWorkspaces(ServerRequestInterface $request): array
    {
        $workspaces = [];
        $reserved = ['overview', 'builder', 'styling', 'finishers', 'submissions'];
        $seen = [];

        foreach ($this->workspaceProviders as $provider) {
            if (!$provider instanceof BackendWorkspaceProviderInterface) {
                continue;
            }
            $id = strtolower(trim($provider->getIdentifier()));
            if ($id === '' || in_array($id, $reserved, true) || isset($seen[$id])) {
                continue;
            }
            if (!$provider->isEnabled($request, $this->permissionService)) {
                continue;
            }
            $seen[$id] = true;
            $workspaces[] = [
                'id' => $id,
                'title' => $provider->getTitle(),
                'icon' => $provider->getIconIdentifier() ?: 'actions-puzzle',
                'priority' => $provider->getPriority(),
                'jsModules' => $provider->getJavaScriptModules(),
                'cssFiles' => $provider->getCssFiles(),
                'languageFiles' => $provider->getLanguageFiles(),
                'config' => $provider->getConfig($request, $this->uriBuilder),
            ];
        }

        usort($workspaces, static fn(array $a, array $b): int => $a['priority'] <=> $b['priority']);

        return $workspaces;
    }

    /**
     * @param list<array{id: string, title: string, icon: string, priority: int, jsModules: list<string>, cssFiles: list<string>, languageFiles: list<string>, config: array<string, mixed>}> $extraWorkspaces
     */
    private function registerDocHeaderButtons(
        ModuleTemplate $moduleTemplate,
        string $activeMode,
        bool $finishersEnabled = true,
        array $extraWorkspaces = [],
    ): void {
        $buttonBar = $moduleTemplate->getDocHeaderComponent()->getButtonBar();

        $modes = [
            'overview' => [
                'title' => $this->translateBackendLabel('formstudio.mode.overview'),
                'icon' => 'actions-viewmode-tiles',
            ],
            'builder' => [
                'title' => $this->translateBackendLabel('formstudio.mode.builder'),
                'icon' => 'actions-file-edit',
            ],
            'styling' => [
                'title' => $this->translateBackendLabel('formstudio.mode.styling'),
                'icon' => 'actions-palette',
            ],
        ];

        if ($finishersEnabled) {
            $modes['finishers'] = [
                'title' => $this->translateBackendLabel('formstudio.mode.finishers'),
                'icon' => 'actions-cog',
            ];
        }

        $modes['submissions'] = [
            'title' => $this->translateBackendLabel('formstudio.mode.submissions'),
            'icon' => 'actions-list',
        ];

        foreach ($extraWorkspaces as $workspace) {
            $modes[$workspace['id']] = [
                'title' => $workspace['title'],
                'icon' => $workspace['icon'],
            ];
        }

        foreach ($modes as $mode => $config) {
            $isActive = $mode === $activeMode;
            $button = GeneralUtility::makeInstance(LinkButton::class)
                ->setHref('#' . $mode)
                ->setTitle($config['title'])
                ->setIcon($this->iconFactory->getIcon($config['icon'], IconSize::SMALL))
                ->setShowLabelText(true)
                ->setClasses('t3js-formstudio-mode-btn' . ($isActive ? ' active' : ''))
                ->setDataAttributes([
                    'formstudio-workspace-mode' => $mode,
                ]);

            $buttonBar->addButton($button, ButtonBar::BUTTON_POSITION_LEFT, 1);
        }
    }
}
