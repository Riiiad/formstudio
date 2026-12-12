<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Security;

use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;

/**
 * Resolves opt-in FormStudio backend editor permissions (`customPermOptions`) and enforces
 * server-side protection for technical schema properties, CSS classes, and finishers.
 */
final readonly class BackendPermissionService
{
    public const PERM_EXPERT_MODE = 'expert_mode';
    public const PERM_JSON = 'json';
    public const PERM_STYLING_CSS = 'styling_css';
    public const PERM_FINISHERS = 'finishers';
    public const PERM_FINISHERS_WEBHOOK = 'finishers_webhook';
    public const PERM_FORMS_DELETE = 'forms_delete';
    public const PERM_SUBMISSIONS_DELETE = 'submissions_delete';
    public const PERM_SUBMISSIONS_EXPORT = 'submissions_export';
    public const PERM_SUBMISSIONS_FILES = 'submissions_files';

    /**
     * @var list<string>
     */
    public const ALL_PERMISSIONS = [
        self::PERM_EXPERT_MODE,
        self::PERM_JSON,
        self::PERM_STYLING_CSS,
        self::PERM_FINISHERS,
        self::PERM_FINISHERS_WEBHOOK,
        self::PERM_FORMS_DELETE,
        self::PERM_SUBMISSIONS_DELETE,
        self::PERM_SUBMISSIONS_EXPORT,
        self::PERM_SUBMISSIONS_FILES,
    ];

    private const SCOPE_TYPES = ['group', 'multi-step', 'step', 'repeater'];
    private const NON_DATA_TYPES = ['submit', 'reset', 'html', 'contentElement', 'formkit_summary'];

    /**
     * Returns the TYPO3 `customPermOptions` registration array for `$GLOBALS['TYPO3_CONF_VARS']['BE']['customPermOptions']['formstudio']`.
     *
     * @return array{
     *     header: string,
     *     items: array<string, array{0: string, 1: string, 2: string}>
     * }
     */
    public static function getCustomPermOptionsConfig(): array
    {
        return [
            'header' => 'LLL:EXT:formstudio/Resources/Private/Language/locallang_mod.xlf:permissions.header',
            'items' => [
                self::PERM_EXPERT_MODE => [
                    'LLL:EXT:formstudio/Resources/Private/Language/locallang_mod.xlf:permissions.expert_mode.label',
                    'actions-window-cog',
                    'LLL:EXT:formstudio/Resources/Private/Language/locallang_mod.xlf:permissions.expert_mode.description',
                ],
                self::PERM_JSON => [
                    'LLL:EXT:formstudio/Resources/Private/Language/locallang_mod.xlf:permissions.json.label',
                    'actions-code',
                    'LLL:EXT:formstudio/Resources/Private/Language/locallang_mod.xlf:permissions.json.description',
                ],
                self::PERM_STYLING_CSS => [
                    'LLL:EXT:formstudio/Resources/Private/Language/locallang_mod.xlf:permissions.styling_css.label',
                    'actions-palette',
                    'LLL:EXT:formstudio/Resources/Private/Language/locallang_mod.xlf:permissions.styling_css.description',
                ],
                self::PERM_FINISHERS => [
                    'LLL:EXT:formstudio/Resources/Private/Language/locallang_mod.xlf:permissions.finishers.label',
                    'actions-cog',
                    'LLL:EXT:formstudio/Resources/Private/Language/locallang_mod.xlf:permissions.finishers.description',
                ],
                self::PERM_FINISHERS_WEBHOOK => [
                    'LLL:EXT:formstudio/Resources/Private/Language/locallang_mod.xlf:permissions.finishers_webhook.label',
                    'actions-webhook',
                    'LLL:EXT:formstudio/Resources/Private/Language/locallang_mod.xlf:permissions.finishers_webhook.description',
                ],
                self::PERM_FORMS_DELETE => [
                    'LLL:EXT:formstudio/Resources/Private/Language/locallang_mod.xlf:permissions.forms_delete.label',
                    'actions-delete',
                    'LLL:EXT:formstudio/Resources/Private/Language/locallang_mod.xlf:permissions.forms_delete.description',
                ],
                self::PERM_SUBMISSIONS_DELETE => [
                    'LLL:EXT:formstudio/Resources/Private/Language/locallang_mod.xlf:permissions.submissions_delete.label',
                    'actions-delete',
                    'LLL:EXT:formstudio/Resources/Private/Language/locallang_mod.xlf:permissions.submissions_delete.description',
                ],
                self::PERM_SUBMISSIONS_EXPORT => [
                    'LLL:EXT:formstudio/Resources/Private/Language/locallang_mod.xlf:permissions.submissions_export.label',
                    'actions-file-csv-download',
                    'LLL:EXT:formstudio/Resources/Private/Language/locallang_mod.xlf:permissions.submissions_export.description',
                ],
                self::PERM_SUBMISSIONS_FILES => [
                    'LLL:EXT:formstudio/Resources/Private/Language/locallang_mod.xlf:permissions.submissions_files.label',
                    'actions-download',
                    'LLL:EXT:formstudio/Resources/Private/Language/locallang_mod.xlf:permissions.submissions_files.description',
                ],
            ],
        ];
    }

    public function hasPermission(string $permission, ?BackendUserAuthentication $beUser = null): bool
    {
        $user = $this->resolveBackendUser($beUser);
        if ($user === null) {
            return false;
        }
        if ($user->isAdmin()) {
            return true;
        }

        return $user->check('custom_options', 'formstudio:' . $permission);
    }

    /**
     * @return array<string, bool>
     */
    public function resolvePermissions(?BackendUserAuthentication $beUser = null): array
    {
        $permissions = [];
        foreach (self::ALL_PERMISSIONS as $permission) {
            $permissions[$permission] = $this->hasPermission($permission, $beUser);
        }

        return $permissions;
    }

    public function resolveDefaultMode(?BackendUserAuthentication $beUser = null): string
    {
        $user = $this->resolveBackendUser($beUser);
        if (!$this->hasPermission(self::PERM_EXPERT_MODE, $user) || $user === null) {
            return 'simple';
        }

        try {
            $tsConfig = $user->getTSConfig();
        } catch (\Throwable) {
            return 'expert';
        }

        $formkitOptions = $tsConfig['options.']['formstudio.'] ?? null;
        if (!is_array($formkitOptions)) {
            return 'expert';
        }

        $mode = $formkitOptions['defaultMode'] ?? '';
        if (is_string($mode) && strtolower(trim($mode)) === 'simple') {
            return 'simple';
        }

        return 'expert';
    }

    /**
     * Preserves protected styling properties (`customFormClass`) when the user lacks `styling_css`.
     *
     * @param array<int|string, mixed> $incomingStyling
     * @param array<int|string, mixed> $existingStyling
     * @param array<string, bool> $permissions
     * @return array<int|string, mixed>
     */
    public function mergeProtectedStyling(array $incomingStyling, array $existingStyling, array $permissions): array
    {
        if (empty($permissions[self::PERM_STYLING_CSS])) {
            $incomingStyling['customFormClass'] = isset($existingStyling['customFormClass']) && is_string($existingStyling['customFormClass'])
                ? $existingStyling['customFormClass']
                : '';
        }

        return $incomingStyling;
    }

    /**
     * Preserves protected schema properties (`name`, `attrs`, `outerClass`) from `$existingSchema`
     * when the user lacks `expert_mode` and/or `styling_css`, and auto-generates unique `snake_case`
     * field names for newly added interactive fields when `expert_mode` is missing.
     *
     * @param array<int|string, mixed> $incomingSchema
     * @param array<int|string, mixed> $existingSchema
     * @param array<string, bool> $permissions
     * @param list<string> $allowedLayoutClasses
     * @return array<int|string, mixed>
     */
    public function mergeProtectedSchema(
        array $incomingSchema,
        array $existingSchema,
        array $permissions,
        array $allowedLayoutClasses = [],
    ): array {
        $allowExpert = !empty($permissions[self::PERM_EXPERT_MODE]);
        $allowStylingCss = !empty($permissions[self::PERM_STYLING_CSS]);

        if ($allowExpert && $allowStylingCss) {
            return $incomingSchema;
        }

        /** @var array<string, array<string, mixed>> $existingById */
        $existingById = [];
        $this->indexNodesById($existingSchema, $existingById);

        $usedNames = [];

        return $this->processSchemaScope(
            $incomingSchema,
            $existingById,
            $allowExpert,
            $allowStylingCss,
            $allowedLayoutClasses,
            $usedNames,
            true
        );
    }

    /**
     * Preserves finishers when the user lacks `finishers` permission.
     *
     * @param array<int|string, mixed> $incomingFinishers
     * @param array<int|string, mixed> $existingFinishers
     * @param array<string, bool> $permissions
     * @return array<int|string, mixed>
     */
    public function mergeProtectedFinishers(
        array $incomingFinishers,
        array $existingFinishers,
        array $permissions,
        bool $isUpdate = false,
    ): array {
        if (empty($permissions[self::PERM_FINISHERS])) {
            if ($isUpdate || $existingFinishers !== []) {
                return $existingFinishers;
            }

            return [['type' => 'database', 'retentionDays' => 30]];
        }

        return $incomingFinishers;
    }

    /**
     * Returns true when a user with `finishers` but without `finishers_webhook` adds, removes,
     * or modifies any `webhook` finisher entry compared to the existing form.
     *
     * @param array<int|string, mixed> $incomingFinishers
     * @param array<int|string, mixed> $existingFinishers
     * @param array<string, bool> $permissions
     */
    public function hasUnauthorizedWebhookChange(
        array $incomingFinishers,
        array $existingFinishers,
        array $permissions,
    ): bool {
        if (empty($permissions[self::PERM_FINISHERS]) || !empty($permissions[self::PERM_FINISHERS_WEBHOOK])) {
            return false;
        }

        $incomingWebhooks = $this->extractNormalizedWebhooks($incomingFinishers);
        $existingWebhooks = $this->extractNormalizedWebhooks($existingFinishers);

        return json_encode($incomingWebhooks, JSON_THROW_ON_ERROR) !== json_encode($existingWebhooks, JSON_THROW_ON_ERROR);
    }

    private function resolveBackendUser(?BackendUserAuthentication $beUser): ?BackendUserAuthentication
    {
        if ($beUser !== null) {
            return $beUser;
        }

        $globalUser = $GLOBALS['BE_USER'] ?? null;

        return $globalUser instanceof BackendUserAuthentication ? $globalUser : null;
    }

    /**
     * @param array<int|string, mixed> $nodes
     * @param array<string, array<string, mixed>> $byId
     */
    private function indexNodesById(array $nodes, array &$byId): void
    {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $id = $node['id'] ?? null;
            if (is_string($id) && $id !== '') {
                /** @var array<string, mixed> $node */
                $byId[$id] = $node;
            }
            if (isset($node['children']) && is_array($node['children'])) {
                $this->indexNodesById($node['children'], $byId);
            }
            if (isset($node['then']) && is_array($node['then'])) {
                $thenNodes = array_is_list($node['then']) ? $node['then'] : [$node['then']];
                $this->indexNodesById($thenNodes, $byId);
            }
        }
    }

    /**
     * @param array<int|string, mixed> $nodes
     * @param array<string, array<string, mixed>> $existingById
     * @param list<string> $allowedLayoutClasses
     * @param array<string, true> $usedNames
     * @return array<int|string, mixed>
     */
    private function processSchemaScope(
        array $nodes,
        array $existingById,
        bool $allowExpert,
        bool $allowStylingCss,
        array $allowedLayoutClasses,
        array &$usedNames,
        bool $isNewScope,
    ): array {
        if (!$allowExpert && $isNewScope) {
            // Reserve names of existing nodes in this scope first so new fields placed before them cannot collide.
            $this->reserveExistingNamesInScope($nodes, $existingById, $usedNames);
        }

        $counter = 0;
        $result = [];

        foreach ($nodes as $key => $node) {
            if (!is_array($node)) {
                $result[$key] = $node;
                continue;
            }

            $counter++;
            $id = isset($node['id']) && is_string($node['id']) ? $node['id'] : '';
            $existingNode = $id !== '' && isset($existingById[$id]) ? $existingById[$id] : null;
            $type = isset($node['$formkit']) && is_string($node['$formkit']) ? $node['$formkit'] : '';

            if (!$allowExpert) {
                if ($existingNode !== null) {
                    if (array_key_exists('name', $existingNode)) {
                        $node['name'] = $existingNode['name'];
                    } else {
                        unset($node['name']);
                    }

                    if (isset($existingNode['attrs']) && is_array($existingNode['attrs'])) {
                        $node['attrs'] = $existingNode['attrs'];
                    } else {
                        unset($node['attrs']);
                    }

                    if (
                        isset($node['name'])
                        && is_string($node['name'])
                        && $node['name'] !== ''
                        && !in_array($type, self::NON_DATA_TYPES, true)
                    ) {
                        $usedNames[$node['name']] = true;
                    }
                } else {
                    unset($node['attrs']);

                    if (!in_array($type, self::NON_DATA_TYPES, true)) {
                        $incomingName = isset($node['name']) && is_string($node['name']) ? trim($node['name']) : '';
                        if ($incomingName === '' || isset($usedNames[$incomingName])) {
                            $label = isset($node['label']) && is_string($node['label']) ? $node['label'] : '';
                            $fallback = ($type !== '' ? $type : 'field') . '_' . $counter;
                            $candidate = $this->slugifyName($label, $fallback);
                            $base = $candidate;
                            $suffix = 2;
                            while (isset($usedNames[$candidate])) {
                                $candidate = $base . '_' . $suffix++;
                            }
                            $node['name'] = $candidate;
                        } else {
                            $node['name'] = $incomingName;
                        }
                        $usedNames[$node['name']] = true;
                    }
                }
            }

            if (!$allowStylingCss && array_key_exists('outerClass', $node)) {
                $incomingOuterClass = is_string($node['outerClass']) ? trim($node['outerClass']) : null;
                $existingOuterClass = $existingNode !== null && isset($existingNode['outerClass']) && is_string($existingNode['outerClass'])
                    ? $existingNode['outerClass']
                    : null;

                $isAllowed = $incomingOuterClass === ''
                    || ($incomingOuterClass !== null && in_array($incomingOuterClass, $allowedLayoutClasses, true))
                    || ($incomingOuterClass !== null && $existingOuterClass !== null && $incomingOuterClass === trim($existingOuterClass));

                if (!$isAllowed) {
                    if ($existingOuterClass !== null) {
                        $node['outerClass'] = $existingOuterClass;
                    } else {
                        unset($node['outerClass']);
                    }
                }
            }

            $nodeName = isset($node['name']) && is_string($node['name']) && $node['name'] !== '' ? $node['name'] : null;
            $opensScope = $nodeName !== null && in_array($type, self::SCOPE_TYPES, true);

            if (isset($node['children']) && is_array($node['children'])) {
                if ($opensScope) {
                    $childUsedNames = [];
                    $node['children'] = $this->processSchemaScope(
                        $node['children'],
                        $existingById,
                        $allowExpert,
                        $allowStylingCss,
                        $allowedLayoutClasses,
                        $childUsedNames,
                        true
                    );
                } else {
                    $node['children'] = $this->processSchemaScope(
                        $node['children'],
                        $existingById,
                        $allowExpert,
                        $allowStylingCss,
                        $allowedLayoutClasses,
                        $usedNames,
                        false
                    );
                }
            }

            if (isset($node['then']) && is_array($node['then'])) {
                if (array_is_list($node['then'])) {
                    $node['then'] = $this->processSchemaScope(
                        $node['then'],
                        $existingById,
                        $allowExpert,
                        $allowStylingCss,
                        $allowedLayoutClasses,
                        $usedNames,
                        false
                    );
                } else {
                    $processedThen = $this->processSchemaScope(
                        [$node['then']],
                        $existingById,
                        $allowExpert,
                        $allowStylingCss,
                        $allowedLayoutClasses,
                        $usedNames,
                        false
                    );
                    if (isset($processedThen[0])) {
                        $node['then'] = $processedThen[0];
                    }
                }
            }

            $result[$key] = $node;
        }

        return $result;
    }

    /**
     * @param array<int|string, mixed> $nodes
     * @param array<string, array<string, mixed>> $existingById
     * @param array<string, true> $usedNames
     */
    private function reserveExistingNamesInScope(array $nodes, array $existingById, array &$usedNames): void
    {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $id = isset($node['id']) && is_string($node['id']) ? $node['id'] : '';
            $type = isset($node['$formkit']) && is_string($node['$formkit']) ? $node['$formkit'] : '';
            $existingNode = $id !== '' && isset($existingById[$id]) ? $existingById[$id] : null;

            $effectiveName = null;
            if ($existingNode !== null) {
                $effectiveName = isset($existingNode['name']) && is_string($existingNode['name']) && $existingNode['name'] !== ''
                    ? $existingNode['name']
                    : null;
                if ($effectiveName !== null && !in_array($type, self::NON_DATA_TYPES, true)) {
                    $usedNames[$effectiveName] = true;
                }
            } else {
                $effectiveName = isset($node['name']) && is_string($node['name']) && $node['name'] !== ''
                    ? $node['name']
                    : null;
            }

            $opensScope = $effectiveName !== null && in_array($type, self::SCOPE_TYPES, true);
            if ($opensScope) {
                continue;
            }

            if (isset($node['children']) && is_array($node['children'])) {
                $this->reserveExistingNamesInScope($node['children'], $existingById, $usedNames);
            }
            if (isset($node['then']) && is_array($node['then'])) {
                $thenNodes = array_is_list($node['then']) ? $node['then'] : [$node['then']];
                $this->reserveExistingNamesInScope($thenNodes, $existingById, $usedNames);
            }
        }
    }

    private function slugifyName(string $label, string $fallback): string
    {
        $ascii = strtr(mb_strtolower(trim($label)), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $ascii) ?: $ascii;
        $slug = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($ascii)) ?? '', '_');
        if ($slug === '') {
            $slug = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($fallback)) ?? '', '_');
        }
        if ($slug === '') {
            $slug = 'field';
        }
        if (preg_match('/^[a-z]/', $slug) !== 1) {
            $slug = 'f_' . $slug;
        }

        return substr($slug, 0, 48);
    }

    /**
     * @param array<int|string, mixed> $finishers
     * @return list<mixed>
     */
    private function extractNormalizedWebhooks(array $finishers): array
    {
        $webhooks = [];
        foreach ($finishers as $finisher) {
            if (!is_array($finisher) || ($finisher['type'] ?? null) !== 'webhook') {
                continue;
            }
            $webhooks[] = $this->normalizeRecursive($finisher);
        }

        return $webhooks;
    }

    private function normalizeRecursive(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map($this->normalizeRecursive(...), $value);
        }

        $normalized = [];
        foreach ($value as $k => $v) {
            $normalized[$k] = $this->normalizeRecursive($v);
        }
        ksort($normalized);

        return $normalized;
    }
}
