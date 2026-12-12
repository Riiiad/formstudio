<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Regression guard: every LLL:EXT:formstudio reference used in configuration, PHP code,
 * Fluid templates or ext_*.php must resolve to an existing trans-unit, and every
 * de./fr. XLIFF file must carry the same trans-unit ids as its EN base file.
 */
final class LanguageLabelReferencesTest extends TestCase
{
    private const LANGUAGE_PREFIX = 'Resources/Private/Language/';
    private const REFERENCE_PATTERN = '#LLL:EXT:formstudio/Resources/Private/Language/([A-Za-z0-9_./-]+\.xlf):([A-Za-z0-9_.-]+)#';
    private const XLIFF_NS = 'urn:oasis:names:tc:xliff:document:1.2';

    private string $extensionRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->extensionRoot = dirname(__DIR__, 2);
    }

    #[Test]
    public function everyLabelReferenceResolvesToAnExistingTransUnit(): void
    {
        $references = $this->collectReferences();
        self::assertNotSame([], $references, 'Expected to find LLL:EXT:formstudio references in the extension.');

        $missing = [];
        foreach ($references as [$file, $key, $source]) {
            $ids = $this->transUnitIds($file);
            if ($ids === null) {
                $missing[] = sprintf('%s: file %s does not exist or is not valid XLIFF', $source, $file);
                continue;
            }
            if (!isset($ids[$key])) {
                $missing[] = sprintf('%s: key "%s" not found in %s', $source, $key, $file);
            }
        }

        self::assertSame([], $missing, "Broken LLL:EXT:formstudio label references:\n" . implode("\n", $missing));
    }

    #[Test]
    public function translatedXliffFilesContainTheSameIdsAsTheirEnglishBase(): void
    {
        $languageDirectory = $this->extensionRoot . '/' . self::LANGUAGE_PREFIX;
        $baseFiles = glob($languageDirectory . '*.xlf') ?: [];
        self::assertNotSame([], $baseFiles, 'No XLIFF files found in ' . self::LANGUAGE_PREFIX);

        $mismatches = [];
        foreach ($baseFiles as $baseFile) {
            $name = basename($baseFile);
            if (str_starts_with($name, 'de.') || str_starts_with($name, 'fr.')) {
                continue;
            }

            $baseIds = $this->transUnitIds($name);
            self::assertNotNull($baseIds, 'Base file is not valid XLIFF: ' . $name);

            foreach (['de', 'fr'] as $locale) {
                $localeFile = $locale . '.' . $name;
                $localeIds = $this->transUnitIds($localeFile);
                if ($localeIds === null) {
                    $mismatches[] = sprintf('%s is missing or not valid XLIFF', $localeFile);
                    continue;
                }

                $onlyInBase = array_keys(array_diff_key($baseIds, $localeIds));
                $onlyInLocale = array_keys(array_diff_key($localeIds, $baseIds));
                if ($onlyInBase !== [] || $onlyInLocale !== []) {
                    $mismatches[] = sprintf(
                        '%s: missing [%s], unexpected [%s]',
                        $localeFile,
                        implode(', ', $onlyInBase),
                        implode(', ', $onlyInLocale),
                    );
                }
            }
        }

        self::assertSame([], $mismatches, "Translated XLIFF files differ from their EN base:\n" . implode("\n", $mismatches));
    }

    /**
     * @return list<array{0: string, 1: string, 2: string}> [language file path relative to Language dir, key, source location]
     */
    private function collectReferences(): array
    {
        $references = [];
        foreach ($this->scanFiles() as $path) {
            $contents = file_get_contents($path);
            if ($contents === false || preg_match_all(self::REFERENCE_PATTERN, $contents, $matches, PREG_SET_ORDER) === false) {
                continue;
            }
            foreach ($matches as $match) {
                $references[] = [$match[1], $match[2], $this->relativePath($path)];
            }
        }
        return $references;
    }

    /**
     * @return list<string> absolute paths of files in the scanned locations
     */
    private function scanFiles(): array
    {
        $files = [];
        foreach (['Configuration', 'Classes', 'Resources/Private/Templates'] as $directory) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(
                    $this->extensionRoot . '/' . $directory,
                    \FilesystemIterator::SKIP_DOTS,
                ),
            );
            foreach ($iterator as $fileInfo) {
                if ($fileInfo instanceof \SplFileInfo && $fileInfo->isFile()) {
                    $files[] = $fileInfo->getPathname();
                }
            }
        }
        foreach (glob($this->extensionRoot . '/ext_*.php') ?: [] as $path) {
            $files[] = $path;
        }
        sort($files);
        return $files;
    }

    /**
     * @param string $fileName XLIFF file name inside Resources/Private/Language (e.g. de.locallang.xlf)
     * @return array<string, true>|null trans-unit ids keyed by id, or null if the file is missing or not valid XLIFF
     */
    private function transUnitIds(string $fileName): ?array
    {
        $path = $this->extensionRoot . '/' . self::LANGUAGE_PREFIX . $fileName;
        if (!is_file($path)) {
            return null;
        }
        $xml = simplexml_load_file($path);
        if ($xml === false) {
            return null;
        }
        $xml->registerXPathNamespace('x', self::XLIFF_NS);
        $ids = [];
        foreach ($xml->xpath('//x:trans-unit') ?: [] as $unit) {
            $ids[(string)$unit['id']] = true;
        }
        return $ids;
    }

    private function relativePath(string $absolutePath): string
    {
        return ltrim(str_replace($this->extensionRoot, '', $absolutePath), '/');
    }
}
