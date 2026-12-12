<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Configuration;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Site\Entity\Site;

final class FormstudioSettingsService
{
    public function __construct(
        private readonly ?ExtensionConfiguration $extensionConfiguration = null,
    ) {}

    public function get(string $key, mixed $default = null, ?ServerRequestInterface $request = null): mixed
    {
        $site = $request?->getAttribute('site');
        if ($site instanceof Site) {
            try {
                $siteSettings = $site->getSettings();
                $siteValue = $siteSettings->get('formstudio.' . $key);
                if ($siteValue !== null) {
                    return $siteValue;
                }
                $treeValue = $this->resolveNestedPath($siteSettings->getAll(), 'formstudio.' . $key);
                if ($treeValue !== null) {
                    return $treeValue;
                }
            } catch (\Throwable) {
                // Ignore partial/stubbed Site instances without initialized SiteSettings
            }
        }

        if ($this->extensionConfiguration !== null) {
            try {
                $extConfig = $this->extensionConfiguration->get('formstudio');
                if (is_array($extConfig)) {
                    $resolved = $this->resolveNestedPath($extConfig, $key);
                    if ($resolved !== null) {
                        return $resolved;
                    }
                }
            } catch (\Throwable) {
                // Ignore missing extension configuration keys and fall back to default
            }
        }

        return $default;
    }

    public function getString(string $key, string $default = '', ?ServerRequestInterface $request = null): string
    {
        $value = $this->get($key, null, $request);
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string)$value;
        }

        return $default;
    }

    public function getInt(string $key, int $default = 0, ?ServerRequestInterface $request = null): int
    {
        $value = $this->get($key, null, $request);
        if (is_int($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int)$value;
        }

        return $default;
    }

    public function getBool(string $key, bool $default = false, ?ServerRequestInterface $request = null): bool
    {
        $value = $this->get($key, null, $request);
        if ($value === null) {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        return $parsed ?? $default;
    }

    /**
     * @param list<string> $default
     * @return list<string>
     */
    public function getStringList(string $key, array $default = [], ?ServerRequestInterface $request = null): array
    {
        $value = $this->get($key, null, $request);
        if ($value === null) {
            return $this->normalizeStringList($default);
        }

        if (is_array($value)) {
            return $this->normalizeStringList($value);
        }

        if (is_string($value)) {
            if (trim($value) === '') {
                return [];
            }
            return $this->normalizeStringList(explode(',', $value));
        }

        return $this->normalizeStringList($default);
    }

    /**
     * @return array{
     *     storageUid: int,
     *     folderPath: string,
     *     maxSizeBytes: int,
     *     maxFilesPerField: int,
     *     allowedMimes: list<string>,
     *     deleteFilesWithSubmission: bool
     * }
     */
    public function getUploadConfig(?ServerRequestInterface $request = null): array
    {
        return [
            'storageUid' => $this->getInt('uploads.storageUid', 1, $request),
            'folderPath' => $this->getString('uploads.folderPath', 'formstudio_uploads', $request),
            'maxSizeBytes' => $this->getInt('uploads.maxSizeBytes', 10485760, $request),
            'maxFilesPerField' => $this->getInt('uploads.maxFilesPerField', 10, $request),
            'allowedMimes' => $this->getStringList(
                'uploads.allowedMimes',
                ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'text/plain'],
                $request
            ),
            'deleteFilesWithSubmission' => $this->getBool('uploads.deleteFilesWithSubmission', true, $request),
        ];
    }

    /**
     * @return array{
     *     rateLimitMax: int,
     *     rateLimitWindow: int,
     *     altchaMaxNumber: int,
     *     altchaTtl: int,
     *     webhookRequireHttps: bool,
     *     webhookAllowedHosts: list<string>
     * }
     */
    public function getSecurityConfig(?ServerRequestInterface $request = null): array
    {
        return [
            'rateLimitMax' => $this->getInt('security.rateLimitMax', 15, $request),
            'rateLimitWindow' => $this->getInt('security.rateLimitWindow', 60, $request),
            'altchaMaxNumber' => $this->getInt('security.altchaMaxNumber', 25000, $request),
            'altchaTtl' => $this->getInt('security.altchaTtl', 300, $request),
            'webhookRequireHttps' => $this->getBool('security.webhookRequireHttps', true, $request),
            'webhookAllowedHosts' => $this->getStringList('security.webhookAllowedHosts', [], $request),
        ];
    }

    /**
     * @return array{
     *     fileDefinitionPaths: list<string>,
     *     allowedNodeTypes: list<string>,
     *     allowRawHtmlNodes: bool
     * }
     */
    public function getSchemaConfig(?ServerRequestInterface $request = null): array
    {
        return [
            'fileDefinitionPaths' => $this->getStringList('schema.fileDefinitionPaths', [], $request),
            'allowedNodeTypes' => $this->getStringList('schema.allowedNodeTypes', [], $request),
            'allowRawHtmlNodes' => $this->getBool('schema.allowRawHtmlNodes', true, $request),
        ];
    }

    /**
     * @return array{
     *     spamProtection: 'honeypot'|'off',
     *     tokenTtl: int
     * }
     */
    public function getNoJsConfig(?ServerRequestInterface $request = null): array
    {
        $rawMode = strtolower(trim($this->getString('noJs.spamProtection', 'honeypot', $request)));
        $mode = $rawMode === 'off' ? 'off' : 'honeypot';
        $ttl = max(60, $this->getInt('noJs.tokenTtl', 86400, $request));

        return [
            'spamProtection' => $mode,
            'tokenTtl' => $ttl,
        ];
    }

    /**
     * @param array<mixed, mixed> $config
     */
    private function resolveNestedPath(array $config, string $key): mixed
    {
        if (array_key_exists($key, $config)) {
            return $config[$key];
        }

        $segments = explode('.', $key);
        $current = $config;
        foreach ($segments as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return null;
            }
            $current = $current[$segment];
        }

        return $current;
    }

    /**
     * @param array<mixed, mixed> $items
     * @return list<string>
     */
    private function normalizeStringList(array $items): array
    {
        $result = [];
        foreach ($items as $item) {
            if (!is_string($item) && !is_int($item) && !is_float($item)) {
                continue;
            }
            $trimmed = trim((string)$item);
            if ($trimmed !== '') {
                $result[] = $trimmed;
            }
        }

        return $result;
    }
}
