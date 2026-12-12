<?php

declare(strict_types=1);

namespace Rzt\Formstudio\FormDefinition;

use Rzt\Formstudio\Configuration\FormstudioSettingsService;
use Rzt\Formstudio\Security\SchemaSanitizer;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\PathUtility;

final class FileFormProvider implements FormDefinitionProviderInterface
{
    private const FILE_EXTENSION = '.formstudio.json';

    /**
     * @param list<string> $extraPaths
     */
    public function __construct(
        private readonly ?FormstudioSettingsService $settingsService = null,
        private readonly ?SchemaSanitizer $schemaSanitizer = null,
        private readonly array $extraPaths = [],
    ) {}

    public function getSource(): string
    {
        return 'file';
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findAll(): array
    {
        $sanitizer = $this->schemaSanitizer ?? new SchemaSanitizer();
        $records = [];
        $seenRealDirs = [];

        foreach ($this->collectConfiguredPaths() as $rawDir) {
            $resolvedDir = $this->resolveDirectoryPath($rawDir);
            if ($resolvedDir === null || !is_dir($resolvedDir)) {
                continue;
            }

            $realDir = realpath($resolvedDir);
            $dirKey = $realDir !== false ? $realDir : $resolvedDir;
            if (isset($seenRealDirs[$dirKey])) {
                continue;
            }
            $seenRealDirs[$dirKey] = true;

            $files = glob(rtrim($resolvedDir, '/') . '/*' . self::FILE_EXTENSION);
            if (!is_array($files)) {
                continue;
            }
            sort($files);

            foreach ($files as $filePath) {
                $record = $this->loadFileRecord($filePath, $rawDir, $sanitizer);
                if ($record !== null) {
                    $records[] = $record;
                }
            }
        }

        return $records;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByUid(int $uid): ?array
    {
        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByIdentifier(string $identifier): ?array
    {
        $trimmed = trim($identifier);
        if ($trimmed === '') {
            return null;
        }

        foreach ($this->findAll() as $record) {
            if (($record['identifier'] ?? '') === $trimmed) {
                return $record;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function collectConfiguredPaths(): array
    {
        $paths = [];

        foreach ($this->extraPaths as $path) {
            $trimmed = trim($path);
            if ($trimmed !== '') {
                $paths[] = $trimmed;
            }
        }

        if ($this->settingsService !== null) {
            foreach ($this->settingsService->getSchemaConfig()['fileDefinitionPaths'] as $path) {
                $trimmed = trim($path);
                if ($trimmed !== '') {
                    $paths[] = $trimmed;
                }
            }
        }

        $extPaths = $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['formstudio']['schema']['fileDefinitionPaths'] ?? null;
        if (is_array($extPaths)) {
            foreach ($extPaths as $path) {
                if (is_string($path) && trim($path) !== '') {
                    $paths[] = trim($path);
                }
            }
        } elseif (is_string($extPaths) && trim($extPaths) !== '') {
            foreach (explode(',', $extPaths) as $path) {
                $trimmed = trim($path);
                if ($trimmed !== '') {
                    $paths[] = $trimmed;
                }
            }
        }

        return array_values(array_unique($paths));
    }

    private function resolveDirectoryPath(string $rawPath): ?string
    {
        $trimmed = trim($rawPath);
        if (
            $trimmed === ''
            || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1
            || str_contains($trimmed, '..')
        ) {
            return null;
        }

        if (str_starts_with($trimmed, 'EXT:')) {
            $resolved = GeneralUtility::getFileAbsFileName($trimmed);
            return $resolved !== '' ? rtrim($resolved, '/') : null;
        }

        if (PathUtility::isAbsolutePath($trimmed) || str_starts_with($trimmed, '/')) {
            return rtrim($trimmed, '/');
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadFileRecord(string $filePath, string $rawDir, SchemaSanitizer $sanitizer): ?array
    {
        if (str_contains($filePath, '..') || !is_file($filePath) || !is_readable($filePath)) {
            return null;
        }

        $content = file_get_contents($filePath);
        if (!is_string($content) || trim($content) === '') {
            return null;
        }

        $decoded = json_decode($content, true);
        if (!is_array($decoded)) {
            return null;
        }

        $fileName = basename($filePath);
        $stem = basename($filePath, self::FILE_EXTENSION);
        $identifier = isset($decoded['identifier']) && is_string($decoded['identifier']) && trim($decoded['identifier']) !== ''
            ? trim($decoded['identifier'])
            : $stem;
        if ($identifier === '') {
            return null;
        }

        $title = isset($decoded['title']) && is_string($decoded['title']) && trim($decoded['title']) !== ''
            ? trim($decoded['title'])
            : $identifier;

        $rawSchema = is_array($decoded['schema'] ?? null) ? $decoded['schema'] : [];
        $schema = $sanitizer->sanitizeSchema($rawSchema);

        $finishers = [];
        if (is_array($decoded['finishers'] ?? null)) {
            foreach ($decoded['finishers'] as $finisher) {
                if (is_array($finisher)) {
                    $finishers[] = $finisher;
                }
            }
        }

        $rawStyling = is_array($decoded['styling'] ?? null) ? $decoded['styling'] : [];
        $styling = $sanitizer->sanitizeStyling($rawStyling);

        $rawTranslations = is_array($decoded['translations'] ?? null) ? $decoded['translations'] : [];
        $translations = $sanitizer->sanitizeTranslations($rawTranslations);

        $rawDirClean = rtrim(trim($rawDir), '/');
        $sourceFile = $rawDirClean !== '' ? $rawDirClean . '/' . $fileName : $filePath;

        return [
            'uid' => 0,
            'pid' => 0,
            'title' => $title,
            'identifier' => $identifier,
            'schema_json' => json_encode($schema, JSON_THROW_ON_ERROR),
            'finishers_json' => json_encode($finishers, JSON_THROW_ON_ERROR),
            'styling_json' => json_encode($styling, JSON_THROW_ON_ERROR),
            'fileTranslations' => $translations,
            'hidden' => false,
            'source' => 'file',
            'readOnly' => true,
            'sourceFile' => $sourceFile,
        ];
    }
}
