<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Service;

use Psr\Http\Message\ServerRequestInterface;
use Rzt\Formstudio\Security\SchemaSanitizer;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\CMS\Frontend\Typolink\LinkFactory;

/**
 * Translates FormStudio form titles, schemas, styling labels, and finishers using
 * native TYPO3 record overlays (`translation_overlay_json`), file-based form
 * translations, optional `translationFile` XLF conventions, and `LLL:` label
 * references, and resolves `t3://` TypoLinks server-side.
 */
final readonly class SchemaTranslationService
{
    public function __construct(
        private ?LanguageServiceFactory $languageServiceFactory = null,
        private ?SiteFinder $siteFinder = null,
        private ?ResourceFactory $resourceFactory = null,
        private ?LinkFactory $linkFactory = null,
        private ?SchemaSanitizer $schemaSanitizer = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function decodeTranslations(mixed $raw): array
    {
        return $this->decodeJsonArray($raw);
    }

    /**
     * Decodes a single-language translation overlay (`translation_overlay_json`).
     *
     * @return array<string, mixed>
     */
    public function decodeSingleOverlay(mixed $raw): array
    {
        return $this->decodeJsonArray($raw);
    }

    /**
     * Builds a locale-keyed overlay map compatible with translateTitle/Schema/Styling/Finishers()
     * for both native DB translated records and file-based form definitions.
     *
     * @param array<string, mixed> $formRecord
     * @return array<string, mixed>
     */
    public function buildOverlayMapForLocale(array $formRecord, SiteLanguage|string $locale): array
    {
        if (($formRecord['source'] ?? '') === 'file' && isset($formRecord['fileTranslations'])) {
            return $this->decodeTranslations($formRecord['fileTranslations']);
        }

        $singleOverlay = $this->decodeSingleOverlay($formRecord['translation_overlay_json'] ?? null);
        if ($singleOverlay === []) {
            return [];
        }

        $localeCode = $locale instanceof SiteLanguage
            ? (string)$locale->getLocale()
            : $locale;
        $normalizedLocale = strtolower(trim($localeCode));
        if ($normalizedLocale === '' || $normalizedLocale === 'default') {
            $normalizedLocale = 'en';
        }

        return [$normalizedLocale => $singleOverlay];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonArray(mixed $raw): array
    {
        if (is_string($raw)) {
            if (trim($raw) === '') {
                return [];
            }
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $this->normalizeStringKeyedArray($decoded) : [];
        }

        if (is_array($raw)) {
            return $this->normalizeStringKeyedArray($raw);
        }

        return [];
    }

    /**
     * @param array<string, mixed> $translations
     */
    public function translateTitle(
        string $baseTitle,
        array $translations,
        SiteLanguage|string $locale = 'en',
        ?string $translationFile = null,
    ): string {
        $overlay = $this->resolveLocaleOverlay($translations, $locale);
        $overlayTitle = isset($overlay['title']) && is_string($overlay['title']) ? $overlay['title'] : null;
        $effectiveFile = $this->resolveEffectiveTranslationFile($translations, $translationFile);

        return $this->resolveTranslatedString($baseTitle, $overlayTitle, 'form.title', $locale, $effectiveFile);
    }

    /**
     * @param array<string, mixed> $styling
     * @param array<string, mixed> $translations
     * @return array<string, mixed>
     */
    public function translateStyling(
        array $styling,
        array $translations,
        SiteLanguage|string $locale = 'en',
        ?string $translationFile = null,
    ): array {
        $overlay = $this->resolveLocaleOverlay($translations, $locale);
        $overlaySubmitLabel = isset($overlay['submitLabel']) && is_string($overlay['submitLabel']) ? $overlay['submitLabel'] : null;
        $effectiveFile = $this->resolveEffectiveTranslationFile($translations, $translationFile);
        $baseSubmitLabel = isset($styling['submitLabel']) && is_string($styling['submitLabel']) ? $styling['submitLabel'] : '';

        $translatedSubmitLabel = $this->resolveTranslatedString(
            $baseSubmitLabel,
            $overlaySubmitLabel,
            'form.submitLabel',
            $locale,
            $effectiveFile
        );

        if ($translatedSubmitLabel !== '' || array_key_exists('submitLabel', $styling)) {
            $styling['submitLabel'] = $translatedSubmitLabel;
        }

        return $styling;
    }

    /**
     * @param array<int, mixed> $schema
     * @param array<string, mixed> $translations
     * @return array<int, mixed>
     */
    public function translateSchema(
        array $schema,
        array $translations,
        SiteLanguage|string $locale = 'en',
        ?string $translationFile = null,
    ): array {
        $overlay = $this->resolveLocaleOverlay($translations, $locale);
        $effectiveFile = $this->resolveEffectiveTranslationFile($translations, $translationFile);

        return $this->translateSchemaNodes($schema, $overlay, $locale, $effectiveFile, '');
    }

    /**
     * @param array<int, mixed> $finishers
     * @param array<string, mixed> $translations
     * @return array<int, mixed>
     */
    public function translateFinishers(
        array $finishers,
        array $translations,
        SiteLanguage|string $locale = 'en',
        ?string $translationFile = null,
    ): array {
        $overlay = $this->resolveLocaleOverlay($translations, $locale);
        $finisherOverlays = isset($overlay['finishers']) && is_array($overlay['finishers']) ? $overlay['finishers'] : [];
        $effectiveFile = $this->resolveEffectiveTranslationFile($translations, $translationFile);
        $sanitizer = $this->getSanitizer();

        foreach ($finishers as $index => $finisher) {
            if (!is_array($finisher)) {
                continue;
            }

            $finisherOverlay = $this->lookupFinisherOverlay($finisherOverlays, $index);

            foreach (['subject', 'buttonLabel', 'messageHtml'] as $prop) {
                $baseVal = isset($finisher[$prop]) && is_string($finisher[$prop]) ? $finisher[$prop] : '';
                $overlayVal = isset($finisherOverlay[$prop]) && is_string($finisherOverlay[$prop]) ? $finisherOverlay[$prop] : null;
                $resolved = $this->resolveTranslatedString(
                    $baseVal,
                    $overlayVal,
                    'finisher.' . (string)$index . '.' . $prop,
                    $locale,
                    $effectiveFile
                );

                if ($resolved !== '' || array_key_exists($prop, $finisher)) {
                    if ($prop === 'messageHtml' && $resolved !== $baseVal) {
                        $resolved = $sanitizer->sanitizeBlockHtml($resolved);
                    }
                    $finisher[$prop] = $resolved;
                }
            }

            $finishers[$index] = $finisher;
        }

        return $finishers;
    }

    /**
     * @param array<int, mixed> $schema
     * @return array<int, mixed>
     */
    public function resolveTypoLinksInSchema(
        array $schema,
        ServerRequestInterface $request,
        ?ContentObjectRenderer $cObj = null,
    ): array {
        $sanitizer = $this->getSanitizer();

        foreach ($schema as $index => $node) {
            if (!is_array($node)) {
                continue;
            }

            if (isset($node['help']) && is_string($node['help']) && str_contains($node['help'], 't3://')) {
                $node['help'] = $this->resolveTypoLinksInText($node['help'], $request, $cObj);
            }

            if (isset($node['labelHtml']) && is_string($node['labelHtml'])) {
                $labelHtml = str_contains($node['labelHtml'], 't3://')
                    ? $this->resolveTypoLinksInHtml($node['labelHtml'], $request, $cObj)
                    : $node['labelHtml'];
                $node['labelHtml'] = $sanitizer->sanitizeInlineHtml($labelHtml);
            }

            if (isset($node['innerHtml']) && is_string($node['innerHtml'])) {
                $innerHtml = str_contains($node['innerHtml'], 't3://')
                    ? $this->resolveTypoLinksInHtml($node['innerHtml'], $request, $cObj)
                    : $node['innerHtml'];
                $node['innerHtml'] = $sanitizer->sanitizeBlockHtml($innerHtml);
            }

            if (isset($node['children']) && is_array($node['children'])) {
                $node['children'] = $this->resolveTypoLinksInSchema($node['children'], $request, $cObj);
            }

            if (isset($node['then']) && is_array($node['then'])) {
                if (array_is_list($node['then'])) {
                    $node['then'] = $this->resolveTypoLinksInSchema($node['then'], $request, $cObj);
                } else {
                    $resolvedThen = $this->resolveTypoLinksInSchema([$node['then']], $request, $cObj);
                    if ($resolvedThen !== []) {
                        $node['then'] = $resolvedThen[0];
                    }
                }
            }

            $schema[$index] = $node;
        }

        return $schema;
    }

    public function resolveTypoLinksInHtml(
        string $html,
        ServerRequestInterface $request,
        ?ContentObjectRenderer $cObj = null,
    ): string {
        if ($html === '' || !str_contains($html, 't3://')) {
            return $html;
        }

        $result = preg_replace_callback(
            '/(\s*)\bhref\s*=\s*(["\'])(t3:\/\/[^"\']+)\2/i',
            function (array $matches) use ($request, $cObj): string {
                $leadingSpace = $matches[1];
                $quote = $matches[2];
                $urn = html_entity_decode($matches[3], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $resolvedUrl = $this->resolveTypoLinkUrl($urn, $request, $cObj);
                if ($resolvedUrl === null || $resolvedUrl === '') {
                    return '';
                }
                return $leadingSpace . 'href=' . $quote . htmlspecialchars($resolvedUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . $quote;
            },
            $html
        );

        return is_string($result) ? $result : $html;
    }

    public function resolveTypoLinksInText(
        string $text,
        ServerRequestInterface $request,
        ?ContentObjectRenderer $cObj = null,
    ): string {
        if ($text === '' || !str_contains($text, 't3://')) {
            return $text;
        }

        $result = preg_replace_callback(
            '/t3:\/\/(?:page|file)\?[a-zA-Z0-9_=&%.-]*[a-zA-Z0-9_=&%-](?:#[a-zA-Z0-9_.-]*[a-zA-Z0-9_-])?/i',
            function (array $matches) use ($request, $cObj): string {
                $resolved = $this->resolveTypoLinkUrl($matches[0], $request, $cObj);
                return $resolved !== null && $resolved !== '' ? $resolved : $matches[0];
            },
            $text
        );

        return is_string($result) ? $result : $text;
    }

    public function resolveTypoLinkUrl(
        string $urn,
        ServerRequestInterface $request,
        ?ContentObjectRenderer $cObj = null,
    ): ?string {
        $trimmed = trim($urn);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            return null;
        }

        if (preg_match('/^t3:\/\/(?:page|file)\?[a-zA-Z0-9_=&%.-]+(?:#[a-zA-Z0-9_.-]+)?$/i', $trimmed) !== 1) {
            return null;
        }

        if ($cObj !== null) {
            try {
                $url = $cObj->typoLink_URL(['parameter' => $trimmed]);
                if (trim($url) !== '' && $this->isSafeResolvedUrl($url)) {
                    return $url;
                }
            } catch (\Throwable) {
                // Fall through to LinkFactory / router fallback
            }

            if ($this->linkFactory !== null) {
                try {
                    $url = $this->linkFactory->createUri($trimmed, $cObj)->getUrl();
                    if (trim($url) !== '' && $this->isSafeResolvedUrl($url)) {
                        return $url;
                    }
                } catch (\Throwable) {
                    // Fall through to router / FAL fallback
                }
            }
        }

        if (str_starts_with(strtolower($trimmed), 't3://page')) {
            return $this->resolvePageTypoLinkFallback($trimmed, $request);
        }

        if (str_starts_with(strtolower($trimmed), 't3://file')) {
            return $this->resolveFileTypoLinkFallback($trimmed);
        }

        return null;
    }

    /**
     * @param array<int, mixed> $nodes
     * @param array<string, mixed> $overlay
     * @return array<int, mixed>
     */
    private function translateSchemaNodes(
        array $nodes,
        array $overlay,
        SiteLanguage|string $locale,
        ?string $translationFile,
        string $pathPrefix,
    ): array {
        $fieldOverlays = isset($overlay['fields']) && is_array($overlay['fields']) ? $overlay['fields'] : [];
        $sanitizer = $this->getSanitizer();

        foreach ($nodes as $index => $node) {
            if (!is_array($node)) {
                continue;
            }

            $type = isset($node['$formkit']) && is_string($node['$formkit']) ? $node['$formkit'] : '';
            $name = isset($node['name']) && is_string($node['name']) && $node['name'] !== '' ? $node['name'] : '';
            $id = isset($node['id']) && is_string($node['id']) && $node['id'] !== '' ? $node['id'] : '';
            $fieldPath = $name !== ''
                ? ($pathPrefix !== '' ? $pathPrefix . '.' . $name : $name)
                : $pathPrefix;

            $candidateKeys = $this->buildFieldCandidateKeys($fieldPath, $name, $id);

            foreach (['label', 'labelHtml', 'placeholder', 'help', 'innerHtml', 'nextLabel', 'prevLabel'] as $prop) {
                $baseVal = isset($node[$prop]) && is_string($node[$prop]) ? $node[$prop] : '';
                $overlayVal = $this->lookupFieldPropertyOverlay($fieldOverlays, $candidateKeys, $prop);
                $conventionKeys = array_map(
                    static fn(string $key): string => 'field.' . $key . '.' . $prop,
                    $candidateKeys
                );

                $resolved = $this->resolveTranslatedStringMultipleKeys(
                    $baseVal,
                    $overlayVal,
                    $conventionKeys,
                    $locale,
                    $translationFile
                );

                if ($resolved !== '' || array_key_exists($prop, $node)) {
                    if ($prop === 'labelHtml' && $resolved !== $baseVal) {
                        $resolved = $sanitizer->sanitizeInlineHtml($resolved);
                    } elseif ($prop === 'innerHtml' && $resolved !== $baseVal) {
                        $resolved = $sanitizer->sanitizeBlockHtml($resolved);
                    }
                    $node[$prop] = $resolved;
                }
            }

            if (isset($node['attrs']) && is_array($node['attrs']) && isset($node['attrs']['placeholder']) && is_string($node['attrs']['placeholder'])) {
                $baseAttrPlaceholder = $node['attrs']['placeholder'];
                $overlayVal = $this->lookupFieldPropertyOverlay($fieldOverlays, $candidateKeys, 'placeholder');
                $conventionKeys = array_map(
                    static fn(string $key): string => 'field.' . $key . '.placeholder',
                    $candidateKeys
                );
                $node['attrs']['placeholder'] = $this->resolveTranslatedStringMultipleKeys(
                    $baseAttrPlaceholder,
                    $overlayVal,
                    $conventionKeys,
                    $locale,
                    $translationFile
                );
            }

            if (isset($node['options']) && is_array($node['options'])) {
                $node['options'] = $this->translateNodeOptions(
                    $node['options'],
                    $fieldOverlays,
                    $candidateKeys,
                    $locale,
                    $translationFile
                );
            }

            if (isset($node['children']) && is_array($node['children'])) {
                $nextPrefix = in_array($type, ['group', 'repeater', 'multi-step', 'step'], true)
                    ? $fieldPath
                    : $pathPrefix;
                $node['children'] = $this->translateSchemaNodes(
                    $node['children'],
                    $overlay,
                    $locale,
                    $translationFile,
                    $nextPrefix
                );
            }

            if (isset($node['then']) && is_array($node['then'])) {
                if (array_is_list($node['then'])) {
                    $node['then'] = $this->translateSchemaNodes(
                        $node['then'],
                        $overlay,
                        $locale,
                        $translationFile,
                        $pathPrefix
                    );
                } else {
                    $translatedThen = $this->translateSchemaNodes(
                        [$node['then']],
                        $overlay,
                        $locale,
                        $translationFile,
                        $pathPrefix
                    );
                    if ($translatedThen !== []) {
                        $node['then'] = $translatedThen[0];
                    }
                }
            }

            $nodes[$index] = $node;
        }

        return $nodes;
    }

    /**
     * @param array<mixed, mixed> $options
     * @param array<mixed, mixed> $fieldOverlays
     * @param list<string> $candidateKeys
     * @return array<mixed, mixed>
     */
    private function translateNodeOptions(
        array $options,
        array $fieldOverlays,
        array $candidateKeys,
        SiteLanguage|string $locale,
        ?string $translationFile,
    ): array {
        foreach ($options as $optKey => $opt) {
            if (is_array($opt)) {
                $optVal = isset($opt['value']) && is_scalar($opt['value']) ? (string)$opt['value'] : '';
                $baseLabel = isset($opt['label']) && is_scalar($opt['label']) ? (string)$opt['label'] : $optVal;
                $lookupVal = $optVal !== '' ? $optVal : $baseLabel;

                $overlayLabel = $lookupVal !== '' ? $this->lookupFieldOptionOverlay($fieldOverlays, $candidateKeys, $lookupVal) : null;
                $conventionKeys = $lookupVal !== ''
                    ? array_map(static fn(string $key): string => 'field.' . $key . '.options.' . $lookupVal, $candidateKeys)
                    : [];

                $translatedLabel = $this->resolveTranslatedStringMultipleKeys(
                    $baseLabel,
                    $overlayLabel,
                    $conventionKeys,
                    $locale,
                    $translationFile
                );
                $opt['label'] = $translatedLabel;
                $options[$optKey] = $opt;
            } elseif (is_string($opt)) {
                $lookupVal = is_string($optKey) ? $optKey : $opt;
                $overlayLabel = $lookupVal !== '' ? $this->lookupFieldOptionOverlay($fieldOverlays, $candidateKeys, $lookupVal) : null;
                $conventionKeys = $lookupVal !== ''
                    ? array_map(static fn(string $key): string => 'field.' . $key . '.options.' . $lookupVal, $candidateKeys)
                    : [];

                $translatedLabel = $this->resolveTranslatedStringMultipleKeys(
                    $opt,
                    $overlayLabel,
                    $conventionKeys,
                    $locale,
                    $translationFile
                );

                if (is_string($optKey)) {
                    $options[$optKey] = $translatedLabel;
                } elseif ($translatedLabel !== $opt) {
                    $options[$optKey] = [
                        'label' => $translatedLabel,
                        'value' => $opt,
                    ];
                }
            }
        }

        return $options;
    }

    /**
     * @return list<string>
     */
    private function buildFieldCandidateKeys(string $fieldPath, string $name, string $id): array
    {
        $candidates = [];
        foreach ([$fieldPath, $name, $id] as $candidate) {
            if ($candidate !== '' && !in_array($candidate, $candidates, true)) {
                $candidates[] = $candidate;
            }
        }
        return $candidates;
    }

    /**
     * @param array<mixed, mixed> $fieldOverlays
     * @param list<string> $candidateKeys
     */
    private function lookupFieldPropertyOverlay(array $fieldOverlays, array $candidateKeys, string $prop): ?string
    {
        foreach ($candidateKeys as $key) {
            $entry = $fieldOverlays[$key] ?? null;
            if (is_array($entry) && isset($entry[$prop]) && is_string($entry[$prop]) && $entry[$prop] !== '') {
                return $entry[$prop];
            }
        }
        return null;
    }

    /**
     * @param array<mixed, mixed> $fieldOverlays
     * @param list<string> $candidateKeys
     */
    private function lookupFieldOptionOverlay(array $fieldOverlays, array $candidateKeys, string $optionValue): ?string
    {
        foreach ($candidateKeys as $key) {
            $entry = $fieldOverlays[$key] ?? null;
            if (
                is_array($entry)
                && isset($entry['options'])
                && is_array($entry['options'])
                && isset($entry['options'][$optionValue])
                && is_string($entry['options'][$optionValue])
                && $entry['options'][$optionValue] !== ''
            ) {
                return $entry['options'][$optionValue];
            }
        }
        return null;
    }

    /**
     * @param array<mixed, mixed> $finisherOverlays
     * @return array<string, mixed>
     */
    private function lookupFinisherOverlay(array $finisherOverlays, int|string $index): array
    {
        $strKey = (string)$index;
        if (isset($finisherOverlays[$strKey]) && is_array($finisherOverlays[$strKey])) {
            return $this->normalizeStringKeyedArray($finisherOverlays[$strKey]);
        }
        if (is_int($index) && isset($finisherOverlays[$index]) && is_array($finisherOverlays[$index])) {
            return $this->normalizeStringKeyedArray($finisherOverlays[$index]);
        }
        return [];
    }

    private function resolveTranslatedString(
        string $baseValue,
        ?string $overlayValue,
        string $conventionKey,
        SiteLanguage|string $locale,
        ?string $translationFile,
    ): string {
        return $this->resolveTranslatedStringMultipleKeys(
            $baseValue,
            $overlayValue,
            [$conventionKey],
            $locale,
            $translationFile
        );
    }

    /**
     * @param list<string> $conventionKeys
     */
    private function resolveTranslatedStringMultipleKeys(
        string $baseValue,
        ?string $overlayValue,
        array $conventionKeys,
        SiteLanguage|string $locale,
        ?string $translationFile,
    ): string {
        if ($overlayValue !== null && $overlayValue !== '') {
            return str_starts_with($overlayValue, 'LLL:')
                ? $this->resolveLllReference($overlayValue, $locale)
                : $overlayValue;
        }

        if ($translationFile !== null && $conventionKeys !== []) {
            $languageService = $this->getLanguageService($locale);
            if ($languageService !== null) {
                foreach ($conventionKeys as $conventionKey) {
                    $resolved = $languageService->sL('LLL:' . $translationFile . ':' . $conventionKey);
                    if ($resolved !== '') {
                        return $resolved;
                    }
                }
            }
        }

        if (str_starts_with($baseValue, 'LLL:')) {
            return $this->resolveLllReference($baseValue, $locale);
        }

        return $baseValue;
    }

    private function resolveLllReference(string $reference, SiteLanguage|string $locale): string
    {
        $languageService = $this->getLanguageService($locale);
        if ($languageService === null) {
            return $reference;
        }

        $resolved = $languageService->sL($reference);
        return $resolved !== '' ? $resolved : $reference;
    }

    /**
     * @param array<string, mixed> $translations
     * @return array<string, mixed>
     */
    private function resolveLocaleOverlay(array $translations, SiteLanguage|string $locale): array
    {
        $lowercaseMap = [];
        foreach ($translations as $key => $value) {
            if ($key === '_translationFile' || !is_array($value)) {
                continue;
            }
            $lowercaseMap[strtolower($key)] = $value;
        }

        if ($lowercaseMap === []) {
            return [];
        }

        foreach ($this->buildLocaleCandidates($locale) as $candidate) {
            if (isset($lowercaseMap[$candidate])) {
                return $this->normalizeStringKeyedArray($lowercaseMap[$candidate]);
            }
        }

        return [];
    }

    /**
     * @return list<string>
     */
    private function buildLocaleCandidates(SiteLanguage|string $locale): array
    {
        $rawTags = [];
        if ($locale instanceof SiteLanguage) {
            $rawTags[] = (string)$locale->getLocale();
            $rawTags[] = $locale->getTypo3Language();
            $rawTags[] = $locale->getLocale()->getLanguageCode();
        } else {
            $rawTags[] = $locale;
        }

        $candidates = [];
        foreach ($rawTags as $tag) {
            $lower = strtolower(trim($tag));
            if ($lower === '' || $lower === 'default') {
                continue;
            }
            if (!in_array($lower, $candidates, true)) {
                $candidates[] = $lower;
            }
            $withHyphen = str_replace('_', '-', $lower);
            if (!in_array($withHyphen, $candidates, true)) {
                $candidates[] = $withHyphen;
            }
            $withUnderscore = str_replace('-', '_', $lower);
            if (!in_array($withUnderscore, $candidates, true)) {
                $candidates[] = $withUnderscore;
            }
        }

        foreach ($rawTags as $tag) {
            $lower = strtolower(trim($tag));
            if ($lower === '' || $lower === 'default') {
                continue;
            }
            $parts = preg_split('/[_-]/', $lower);
            $prefix = is_array($parts) && isset($parts[0]) ? $parts[0] : '';
            if ($prefix !== '' && !in_array($prefix, $candidates, true)) {
                $candidates[] = $prefix;
            }
        }

        return $candidates;
    }

    /**
     * @param array<string, mixed> $translations
     */
    private function resolveEffectiveTranslationFile(array $translations, ?string $translationFile): ?string
    {
        $validatedOverride = $this->normalizeValidTranslationFile($translationFile);
        if ($validatedOverride !== null) {
            return $validatedOverride;
        }

        $fromTranslations = isset($translations['_translationFile']) && is_string($translations['_translationFile'])
            ? $translations['_translationFile']
            : null;

        return $this->normalizeValidTranslationFile($fromTranslations);
    }

    private function normalizeValidTranslationFile(?string $file): ?string
    {
        if ($file === null) {
            return null;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $file) === 1) {
            return null;
        }

        $trimmed = trim($file);
        if ($trimmed === '' || str_contains($trimmed, '..')) {
            return null;
        }

        if (str_starts_with($trimmed, 'LLL:EXT:')) {
            $trimmed = substr($trimmed, 4);
        }

        if (!str_starts_with($trimmed, 'EXT:')) {
            return null;
        }

        return $trimmed;
    }

    private function getLanguageService(SiteLanguage|string $locale): ?LanguageService
    {
        if ($this->languageServiceFactory === null) {
            return null;
        }

        try {
            if ($locale instanceof SiteLanguage) {
                return $this->languageServiceFactory->createFromSiteLanguage($locale);
            }

            $normalized = trim($locale);
            return $this->languageServiceFactory->create($normalized !== '' ? $normalized : 'en');
        } catch (\Throwable) {
            return null;
        }
    }

    private function resolvePageTypoLinkFallback(string $urn, ServerRequestInterface $request): ?string
    {
        $query = parse_url($urn, PHP_URL_QUERY);
        $fragment = parse_url($urn, PHP_URL_FRAGMENT);
        $params = [];
        if (is_string($query)) {
            parse_str($query, $params);
        }

        $uid = isset($params['uid']) && is_scalar($params['uid']) ? (int)$params['uid'] : 0;
        if ($uid <= 0) {
            return null;
        }
        unset($params['uid']);

        $routeParams = [];
        foreach ($params as $key => $val) {
            $routeParams[(string)$key] = $val;
        }

        $language = $request->getAttribute('language');
        if ($language instanceof SiteLanguage && !isset($routeParams['_language'])) {
            $routeParams['_language'] = $language;
        }

        $fragmentStr = is_string($fragment) ? $fragment : '';
        $site = $this->resolveSiteForPage($uid, $request);
        if ($site instanceof Site) {
            try {
                $uri = (string)$site->getRouter()->generateUri((string)$uid, $routeParams, $fragmentStr);
                if ($uri !== '' && $this->isSafeResolvedUrl($uri)) {
                    return $uri;
                }
            } catch (\Throwable) {
                // Fall back to query-string URL below
            }
        }

        $fallback = '/?id=' . $uid . ($fragmentStr !== '' ? '#' . $fragmentStr : '');
        return $this->isSafeResolvedUrl($fallback) ? $fallback : null;
    }

    private function resolveFileTypoLinkFallback(string $urn): ?string
    {
        if (preg_match('/^t3:\/\/file\?uid=(\d+)/i', $urn, $matches) !== 1) {
            return null;
        }

        $fileUid = (int)$matches[1];
        if ($fileUid <= 0 || $this->resourceFactory === null) {
            return null;
        }

        try {
            $file = $this->resourceFactory->getFileObject($fileUid);
            if (!$file->exists() || !$file->getStorage()->isPublic()) {
                return null;
            }
            $publicUrl = $file->getPublicUrl();
            if (!is_string($publicUrl) || trim($publicUrl) === '') {
                return null;
            }
            $normalized = str_starts_with($publicUrl, '/')
                || str_starts_with($publicUrl, 'http://')
                || str_starts_with($publicUrl, 'https://')
                ? $publicUrl
                : '/' . ltrim($publicUrl, '/');

            return $this->isSafeResolvedUrl($normalized) ? $normalized : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function resolveSiteForPage(int $pageUid, ServerRequestInterface $request): ?Site
    {
        if ($this->siteFinder !== null) {
            try {
                return $this->siteFinder->getSiteByPageId($pageUid);
            } catch (\Throwable) {
                // Fall back to request site attribute
            }
        }

        $site = $request->getAttribute('site');
        return $site instanceof Site ? $site : null;
    }

    private function isSafeResolvedUrl(string $url): bool
    {
        if ($url === '' || preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return false;
        }

        $trimmed = trim($url);
        if ($trimmed === '') {
            return false;
        }

        if (str_starts_with($trimmed, '//') || str_starts_with($trimmed, '/\\') || str_starts_with($trimmed, '\\')) {
            return false;
        }

        if (preg_match('/^(?:javascript|data|vbscript):/i', $trimmed) === 1) {
            return false;
        }

        if (preg_match('/^([a-z][a-z0-9+.-]*):/i', $trimmed, $schemeMatch) === 1) {
            return in_array(strtolower($schemeMatch[1]), ['http', 'https'], true);
        }

        return true;
    }

    private function getSanitizer(): SchemaSanitizer
    {
        return $this->schemaSanitizer ?? new SchemaSanitizer();
    }

    /**
     * @param array<mixed, mixed> $input
     * @return array<string, mixed>
     */
    private function normalizeStringKeyedArray(array $input): array
    {
        $normalized = [];
        foreach ($input as $key => $value) {
            $normalized[(string)$key] = $value;
        }
        return $normalized;
    }
}
