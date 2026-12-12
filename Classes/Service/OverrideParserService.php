<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Service;

use TYPO3\CMS\Core\Configuration\FlexForm\FlexFormTools;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class OverrideParserService
{
    public function __construct(
        private readonly ?FlexFormTools $flexFormTools = null,
    ) {}

    /**
     * Parses content-element overrides from an array, legacy JSON string, or TYPO3 FlexForm XML.
     *
     * @return array<string, mixed>
     */
    public function parse(mixed $rawOverrides): array
    {
        if (is_array($rawOverrides)) {
            return $rawOverrides;
        }

        if (!is_string($rawOverrides)) {
            return [];
        }

        $trimmed = trim($rawOverrides);
        if ($trimmed === '') {
            return [];
        }

        if (str_starts_with($trimmed, '{')) {
            $decoded = json_decode($trimmed, true);
            return is_array($decoded) ? $decoded : [];
        }

        if (str_starts_with($trimmed, '<')) {
            $flexData = $this->convertFlexFormXml($trimmed);
            return $this->mapFlexFormArrayToOverrides($flexData);
        }

        return [];
    }

    /**
     * @return array<string, mixed>
     */
    private function convertFlexFormXml(string $xml): array
    {
        if ($this->flexFormTools !== null) {
            $converted = $this->invokeFlexFormConverter($this->flexFormTools, $xml);
            if ($converted !== null) {
                return $converted;
            }
        }

        $flexFormServiceClass = 'TYPO3\\CMS\\Core\\Service\\FlexFormService';
        if (class_exists($flexFormServiceClass)) {
            try {
                /** @var object $flexFormService */
                $flexFormService = GeneralUtility::makeInstance($flexFormServiceClass);
                $converted = $this->invokeFlexFormConverter($flexFormService, $xml);
                if ($converted !== null) {
                    return $converted;
                }
            } catch (\Throwable) {
                // Fall back to xml2array when DI container is unavailable
            }
        }

        return $this->parseXmlFallback($xml);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function invokeFlexFormConverter(object $service, string $xml): ?array
    {
        $callable = [$service, 'convertFlexFormContentToArray'];
        if (!is_callable($callable)) {
            return null;
        }

        $result = call_user_func($callable, $xml);
        if (!is_array($result)) {
            return [];
        }

        /** @var array<string, mixed> $result */
        return $result;
    }

    /**
     * Dependency-free, XXE-safe FlexForm XML fallback for isolated CLI/unit contexts.
     *
     * @return array<string, mixed>
     */
    private function parseXmlFallback(string $xml): array
    {
        $previousErrors = libxml_use_internal_errors(true);
        try {
            $root = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
            if (!$root instanceof \SimpleXMLElement || !isset($root->data)) {
                return [];
            }

            /** @var array<string, mixed> $settings */
            $settings = [];
            foreach ($root->data->sheet as $sheet) {
                foreach ($sheet->language as $language) {
                    if ((string)$language['index'] !== 'lDEF') {
                        continue;
                    }
                    foreach ($language->field as $field) {
                        $valueKey = (string)$field['index'];
                        if ($valueKey === '') {
                            continue;
                        }
                        $resolvedValue = '';
                        foreach ($field->value as $valNode) {
                            if ((string)$valNode['index'] === 'vDEF') {
                                $resolvedValue = (string)$valNode;
                                break;
                            }
                        }

                        $settings = $this->setNestedValue($settings, explode('.', $valueKey), $resolvedValue);
                    }
                }
            }

            return $settings;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
        }
    }

    /**
     * @param array<string, mixed> $target
     * @param list<string> $segments
     * @return array<string, mixed>
     */
    private function setNestedValue(array $target, array $segments, string $value): array
    {
        if ($segments === []) {
            return $target;
        }

        $head = $segments[0];
        $rest = array_slice($segments, 1);
        if ($rest === []) {
            $target[$head] = $value;
            return $target;
        }

        $child = isset($target[$head]) && is_array($target[$head]) ? $target[$head] : [];
        /** @var array<string, mixed> $child */
        $target[$head] = $this->setNestedValue($child, $rest, $value);
        return $target;
    }

    /**
     * @param array<string, mixed> $flexData
     * @return array<string, mixed>
     */
    private function mapFlexFormArrayToOverrides(array $flexData): array
    {
        $settings = is_array($flexData['settings'] ?? null) ? $flexData['settings'] : [];
        if ($settings === []) {
            return [];
        }

        $overrides = [];

        $general = is_array($settings['general'] ?? null) ? $settings['general'] : [];
        $thankYouHtml = $this->extractNonEmptyString($general['thankYouHtml'] ?? null);
        if ($thankYouHtml !== null) {
            $overrides['thankYouHtml'] = $thankYouHtml;
        }

        $floatingLabels = $this->extractOptionalBool($general['floatingLabels'] ?? null);
        if ($floatingLabels !== null) {
            $overrides['floatingLabels'] = $floatingLabels;
        }

        $translationFile = $this->extractNonEmptyString($general['translationFile'] ?? null);
        if ($translationFile !== null) {
            $overrides['translationFile'] = $translationFile;
        }

        $formIdentifier = $this->extractNonEmptyString($general['formIdentifier'] ?? null);
        if ($formIdentifier !== null) {
            $overrides['formIdentifier'] = $formIdentifier;
        }

        $emailSettings = is_array($settings['email'] ?? null) ? $settings['email'] : [];
        $email = [];
        $recipientAddress = $this->extractNonEmptyString($emailSettings['recipientAddress'] ?? null);
        if ($recipientAddress !== null) {
            $email['recipientAddress'] = $recipientAddress;
        }
        $subject = $this->extractNonEmptyString($emailSettings['subject'] ?? null);
        if ($subject !== null) {
            $email['subject'] = $subject;
        }
        if ($email !== []) {
            $overrides['email'] = $email;
        }

        $databaseSettings = is_array($settings['database'] ?? null) ? $settings['database'] : [];
        $database = [];
        $storagePid = $this->extractStoragePid($databaseSettings['storagePid'] ?? null);
        if ($storagePid !== null) {
            $database['storagePid'] = $storagePid;
        }
        if ($database !== []) {
            $overrides['database'] = $database;
        }

        $redirectSettings = is_array($settings['redirect'] ?? null) ? $settings['redirect'] : [];
        $redirect = [];
        $target = $this->extractNonEmptyString($redirectSettings['target'] ?? null);
        if ($target !== null) {
            $redirect['target'] = $target;
        }
        if ($redirect !== []) {
            $overrides['redirect'] = $redirect;
        }

        $downloadSettings = is_array($settings['download'] ?? null) ? $settings['download'] : [];
        $download = [];
        $fileUrl = $this->extractNonEmptyString($downloadSettings['fileUrl'] ?? null);
        if ($fileUrl !== null) {
            $download['fileUrl'] = $fileUrl;
        }
        $buttonLabel = $this->extractNonEmptyString($downloadSettings['buttonLabel'] ?? null);
        if ($buttonLabel !== null) {
            $download['buttonLabel'] = $buttonLabel;
        }
        if ($download !== []) {
            $overrides['download'] = $download;
        }

        return $overrides;
    }

    private function extractNonEmptyString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        return $trimmed !== '' ? $trimmed : null;
    }

    private function extractOptionalBool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value === 1 || $value === '1') {
            return true;
        }

        if ($value === 0 || $value === '0') {
            return false;
        }

        return null;
    }

    private function extractStoragePid(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        if (ctype_digit($trimmed)) {
            $pid = (int)$trimmed;
            return $pid > 0 ? $pid : null;
        }

        if (preg_match('/^(?:pages_)?(\d+)/', $trimmed, $matches) === 1) {
            $pid = (int)$matches[1];
            return $pid > 0 ? $pid : null;
        }

        return null;
    }
}
