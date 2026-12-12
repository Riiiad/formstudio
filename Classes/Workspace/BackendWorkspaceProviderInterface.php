<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Workspace;

use Psr\Http\Message\ServerRequestInterface;
use Rzt\Formstudio\Security\BackendPermissionService;
use TYPO3\CMS\Backend\Routing\UriBuilder;

/**
 * Extension point allowing companion extensions (e.g. `formstudio_ai`, `formstudio_pro`,
 * or project sitepackages) to register additional workspaces/tabs inside the Backend Module.
 *
 * Implementations are automatically discovered via Symfony DI tag `formstudio.backend_workspace`.
 */
interface BackendWorkspaceProviderInterface
{
    /**
     * Unique lowercase mode identifier (e.g. `ai`, `analytics`).
     */
    public function getIdentifier(): string;

    /**
     * Human-readable localized label shown on the DocHeader tab button.
     */
    public function getTitle(): string;

    /**
     * TYPO3 IconRegistry identifier (e.g. `actions-bolt`).
     */
    public function getIconIdentifier(): string;

    /**
     * Sorting priority in the DocHeader button bar (higher = further right).
     */
    public function getPriority(): int;

    /**
     * Whether this workspace should be visible and accessible for the current request/user.
     */
    public function isEnabled(ServerRequestInterface $request, BackendPermissionService $permissionService): bool;

    /**
     * ES module specifiers loaded via `PageRenderer::loadJavaScriptModule()` when enabled.
     *
     * @return list<string>
     */
    public function getJavaScriptModules(): array;

    /**
     * Optional CSS file paths (`EXT:...`) loaded via `PageRenderer::addCssFile()`.
     *
     * @return list<string>
     */
    public function getCssFiles(): array;

    /**
     * Optional XLIFF file paths (`EXT:...`) loaded via `PageRenderer::addInlineLanguageLabelFile()`.
     *
     * @return list<string>
     */
    public function getLanguageFiles(): array;

    /**
     * Public configuration array serialized and passed to the mounted JS workspace.
     *
     * @return array<string, mixed>
     */
    public function getConfig(ServerRequestInterface $request, UriBuilder $uriBuilder): array;
}
