<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Service;

use Rzt\Formstudio\Validation\ValidationTranslator;
use TYPO3\CMS\Core\Resource\ResourceFactory;

/**
 * Resolves schema labels, validates submission file ownership, and builds
 * per-submission GDPR exports (JSON data structure, RFC-4180 CSV, and ZIP bundle).
 */
final readonly class SubmissionExportService
{
    /**
     * Maps dotted payload paths (and `#<name>` fallbacks) to human-readable schema labels.
     *
     * @param array<int|string, mixed> $schema
     * @return array<string, string>
     */
    public function buildLabelMap(array $schema): array
    {
        $labels = [];
        $this->walkSchemaForLabels($schema, '', $labels);

        return $labels;
    }

    /**
     * Verifies that `$fileUid` is explicitly referenced under `$fieldPath` in the decoded payload.
     *
     * @param array<string, mixed> $payload
     * @return array{field: string, fileUid: int, name: string, mime: string, size: int, identifier: string}|null
     */
    public function findReferencedFile(array $payload, string $fieldPath, int $fileUid): ?array
    {
        $trimmedPath = trim($fieldPath);
        if ($trimmedPath === '' || $fileUid <= 0) {
            return null;
        }

        $current = $payload;
        foreach (explode('.', $trimmedPath) as $segment) {
            if (!is_array($current)) {
                return null;
            }
            if (array_key_exists($segment, $current)) {
                $current = $current[$segment];
            } elseif (ctype_digit($segment) && array_key_exists((int)$segment, $current)) {
                $current = $current[(int)$segment];
            } else {
                return null;
            }
        }

        if (!is_array($current)) {
            return null;
        }

        foreach ($current as $item) {
            if (is_array($item) && (int)($item['fileUid'] ?? 0) === $fileUid) {
                return [
                    'field' => $trimmedPath,
                    'fileUid' => $fileUid,
                    'name' => is_string($item['name'] ?? null) ? $item['name'] : '',
                    'mime' => is_string($item['mime'] ?? null) ? $item['mime'] : '',
                    'size' => is_numeric($item['size'] ?? null) ? (int)$item['size'] : 0,
                    'identifier' => is_string($item['identifier'] ?? null) ? $item['identifier'] : '',
                ];
            }
        }

        return null;
    }

    /**
     * Recursively collects all uploaded file descriptors with `fileUid > 0` and non-empty `name`.
     *
     * @param array<string, mixed> $payload
     * @return list<array{field: string, fileUid: int, name: string, mime: string, size: int, identifier: string}>
     */
    public function collectSubmissionFiles(array $payload): array
    {
        $files = [];
        $this->walkPayloadForFiles($payload, '', $files);

        return $files;
    }

    /**
     * Builds the structured single-submission GDPR export array.
     *
     * @param array<string, mixed> $submissionRow
     * @param array<string, mixed> $decodedPayload
     * @param array<int|string, mixed> $schema
     * @return array{
     *     meta: array{
     *         uid: int,
     *         pid: int,
     *         formUid: int,
     *         formTitle: string,
     *         crdate: int,
     *         submittedAt: string,
     *         retentionTtl: int,
     *         retentionExpiresAt: ?string,
     *         encrypted: bool
     *     },
     *     fields: list<array{path: string, label: string, value: string}>,
     *     files: list<array{field: string, fileUid: int, name: string, mime: string, size: int, identifier: string}>
     * }
     */
    public function buildSingleSubmissionData(
        array $submissionRow,
        array $decodedPayload,
        array $schema,
        string $formTitle,
        bool $encrypted,
    ): array {
        $crdate = is_numeric($submissionRow['crdate'] ?? null) ? (int)$submissionRow['crdate'] : 0;
        $ttl = is_numeric($submissionRow['retention_ttl'] ?? null) ? (int)$submissionRow['retention_ttl'] : 0;
        $labels = $this->buildLabelMap($schema);

        $fields = [];
        $this->walkPayloadForFields($decodedPayload, '', $labels, $fields);

        return [
            'meta' => [
                'uid' => is_numeric($submissionRow['uid'] ?? null) ? (int)$submissionRow['uid'] : 0,
                'pid' => is_numeric($submissionRow['pid'] ?? null) ? (int)$submissionRow['pid'] : 0,
                'formUid' => is_numeric($submissionRow['form'] ?? null) ? (int)$submissionRow['form'] : 0,
                'formTitle' => $formTitle,
                'crdate' => $crdate,
                'submittedAt' => $crdate > 0 ? gmdate('c', $crdate) : '',
                'retentionTtl' => $ttl,
                'retentionExpiresAt' => $ttl > 0 ? gmdate('c', $ttl) : null,
                'encrypted' => $encrypted,
            ],
            'fields' => $fields,
            'files' => $this->collectSubmissionFiles($decodedPayload),
        ];
    }

    /**
     * Builds an RFC-4180 CSV with UTF-8 BOM and spreadsheet formula-injection escaping.
     *
     * @param array{
     *     meta: array{
     *         uid: int,
     *         pid: int,
     *         formUid: int,
     *         formTitle: string,
     *         crdate: int,
     *         submittedAt: string,
     *         retentionTtl: int,
     *         retentionExpiresAt: ?string,
     *         encrypted: bool
     *     },
     *     fields: list<array{path: string, label: string, value: string}>,
     *     files: list<array{field: string, fileUid: int, name: string, mime: string, size: int, identifier: string}>
     * } $exportData
     */
    public function buildSingleSubmissionCsv(array $exportData): string
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return '';
        }

        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, ['Section', 'Field', 'Path', 'Value'], ',', '"', '');

        $meta = $exportData['meta'];
        $metaRows = [
            ['Submission UID', 'meta.uid', (string)$meta['uid']],
            ['Page ID', 'meta.pid', (string)$meta['pid']],
            ['Form UID', 'meta.formUid', (string)$meta['formUid']],
            ['Form Title', 'meta.formTitle', $meta['formTitle']],
            ['Submitted At', 'meta.submittedAt', $meta['submittedAt']],
            ['Retention Expires At', 'meta.retentionExpiresAt', (string)($meta['retentionExpiresAt'] ?? '')],
            ['Encrypted', 'meta.encrypted', $meta['encrypted'] ? 'Yes' : 'No'],
        ];

        foreach ($metaRows as [$label, $path, $value]) {
            fputcsv($stream, ['Metadata', $label, $path, $this->escapeCsvFormula($value)], ',', '"', '');
        }

        foreach ($exportData['fields'] as $field) {
            fputcsv($stream, [
                'Field',
                $this->escapeCsvFormula($field['label']),
                $this->escapeCsvFormula($field['path']),
                $this->escapeCsvFormula($field['value']),
            ], ',', '"', '');
        }

        foreach ($exportData['files'] as $file) {
            $summary = sprintf(
                'fileUid=%d, mime=%s, size=%d, identifier=%s',
                $file['fileUid'],
                $file['mime'],
                $file['size'],
                $file['identifier']
            );
            fputcsv($stream, [
                'File',
                $this->escapeCsvFormula($file['name']),
                $this->escapeCsvFormula($file['field']),
                $this->escapeCsvFormula($summary),
            ], ',', '"', '');
        }

        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return is_string($csv) ? $csv : '';
    }

    /**
     * Packages JSON, CSV, and referenced FAL files into an in-memory ZIP archive.
     *
     * @param array{
     *     meta: array{
     *         uid: int,
     *         pid: int,
     *         formUid: int,
     *         formTitle: string,
     *         crdate: int,
     *         submittedAt: string,
     *         retentionTtl: int,
     *         retentionExpiresAt: ?string,
     *         encrypted: bool
     *     },
     *     fields: list<array{path: string, label: string, value: string}>,
     *     files: list<array{field: string, fileUid: int, name: string, mime: string, size: int, identifier: string}>
     * } $exportData
     */
    public function buildSingleSubmissionZip(array $exportData, ?ResourceFactory $resourceFactory): ?string
    {
        if (!class_exists(\ZipArchive::class)) {
            return null;
        }

        $tmpPath = tempnam(sys_get_temp_dir(), 'tx_formstudio_zip_');
        if ($tmpPath === false) {
            return null;
        }

        $uid = $exportData['meta']['uid'];
        try {
            $zip = new \ZipArchive();
            if ($zip->open($tmpPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                return null;
            }

            $json = json_encode($exportData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $zip->addFromString(sprintf('submission-%d.json', $uid), $json);
            $zip->addFromString(sprintf('submission-%d.csv', $uid), $this->buildSingleSubmissionCsv($exportData));

            if ($resourceFactory !== null) {
                foreach ($exportData['files'] as $fileDescriptor) {
                    $fileUid = $fileDescriptor['fileUid'];
                    if ($fileUid <= 0) {
                        continue;
                    }
                    try {
                        $falFile = $resourceFactory->getFileObject($fileUid);
                        if (!$falFile->exists()) {
                            continue;
                        }
                        $storage = $falFile->getStorage();
                        $previousEvaluatePermissions = $storage->getEvaluatePermissions();
                        $storage->setEvaluatePermissions(false);
                        try {
                            $contents = $falFile->getContents();
                        } finally {
                            $storage->setEvaluatePermissions($previousEvaluatePermissions);
                        }
                        $safeName = $this->sanitizeFilename($falFile->getName(), 'file');
                        $zip->addFromString(sprintf('files/%d_%s', $fileUid, $safeName), $contents);
                    } catch (\Throwable) {
                        // Skip missing or deleted FAL files so the remaining GDPR bundle still succeeds
                    }
                }
            }

            if (!$zip->close()) {
                return null;
            }

            $bytes = file_get_contents($tmpPath);
            return is_string($bytes) ? $bytes : null;
        } finally {
            @unlink($tmpPath);
        }
    }

    /**
     * Produces a safe ASCII filename without directory traversal or header-injection characters.
     */
    public function sanitizeFilename(string $filename, string $fallback = 'download'): string
    {
        $base = basename(str_replace('\\', '/', $filename));
        $sanitized = preg_replace('/[^A-Za-z0-9._-]+/', '_', $base);
        if (!is_string($sanitized)) {
            return $fallback;
        }

        return trim($sanitized, '._-') !== '' ? $sanitized : $fallback;
    }

    /**
     * @param array<int|string, mixed> $nodes
     * @param array<string, string> $labels
     */
    private function walkSchemaForLabels(array $nodes, string $prefix, array &$labels): void
    {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $name = is_string($node['name'] ?? null) ? trim($node['name']) : '';
            $label = is_string($node['label'] ?? null) ? trim($node['label']) : '';
            $path = $name !== '' ? ($prefix !== '' ? $prefix . '.' . $name : $name) : $prefix;
            if ($name !== '' && $label !== '') {
                $labels[$path] = $label;
                $labels['#' . $name] ??= $label;
            }
            if (is_array($node['children'] ?? null)) {
                $this->walkSchemaForLabels($node['children'], $path, $labels);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $node
     * @param list<array{field: string, fileUid: int, name: string, mime: string, size: int, identifier: string}> $files
     */
    private function walkPayloadForFiles(array $node, string $prefix, array &$files): void
    {
        foreach ($node as $key => $value) {
            if (!is_array($value)) {
                continue;
            }
            $path = $prefix !== '' ? $prefix . '.' . (string)$key : (string)$key;

            if (array_is_list($value)) {
                foreach ($value as $index => $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $fileUid = is_numeric($item['fileUid'] ?? null) ? (int)$item['fileUid'] : 0;
                    $fileName = is_string($item['name'] ?? null) ? $item['name'] : '';
                    if ($fileUid > 0 && $fileName !== '') {
                        $files[] = [
                            'field' => $path,
                            'fileUid' => $fileUid,
                            'name' => $fileName,
                            'mime' => is_string($item['mime'] ?? null) ? $item['mime'] : '',
                            'size' => is_numeric($item['size'] ?? null) ? (int)$item['size'] : 0,
                            'identifier' => is_string($item['identifier'] ?? null) ? $item['identifier'] : '',
                        ];
                    } else {
                        $this->walkPayloadForFiles($item, $path . '.' . (string)$index, $files);
                    }
                }
                continue;
            }

            $this->walkPayloadForFiles($value, $path, $files);
        }
    }

    /**
     * @param array<array-key, mixed> $payload
     * @param array<string, string> $labels
     * @param list<array{path: string, label: string, value: string}> $fields
     */
    private function walkPayloadForFields(array $payload, string $prefix, array $labels, array &$fields): void
    {
        foreach ($payload as $key => $value) {
            $keyStr = (string)$key;
            $path = $prefix !== '' ? $prefix . '.' . $keyStr : $keyStr;
            $label = $labels[$path] ?? $labels['#' . $keyStr] ?? $keyStr;

            if (is_array($value) && !array_is_list($value)) {
                $this->walkPayloadForFields($value, $path, $labels, $fields);
                continue;
            }

            if (is_array($value) && $this->isRepeaterRows($value)) {
                foreach ($value as $index => $row) {
                    $rowPath = $path . '.' . (string)$index;
                    if (is_array($row)) {
                        $this->walkPayloadForFields($row, $rowPath, $labels, $fields);
                    } else {
                        $fields[] = [
                            'path' => $rowPath,
                            'label' => $label . ' #' . ((int)$index + 1),
                            'value' => $this->formatScalarOrListValue($row),
                        ];
                    }
                }
                continue;
            }

            $fields[] = [
                'path' => $path,
                'label' => $label,
                'value' => $this->formatScalarOrListValue($value),
            ];
        }
    }

    /**
     * Distinguishes repeater row arrays from lists of file descriptors or scalar values.
     *
     * @param array<int, mixed> $items
     */
    private function isRepeaterRows(array $items): bool
    {
        if ($items === []) {
            return false;
        }
        $allFiles = true;
        $hasArray = false;
        foreach ($items as $item) {
            if (!is_array($item)) {
                $allFiles = false;
                continue;
            }
            $hasArray = true;
            $isFile = is_string($item['name'] ?? null)
                && (array_key_exists('fileUid', $item) || array_key_exists('identifier', $item) || array_key_exists('publicUrl', $item));
            if (!$isFile) {
                $allFiles = false;
            }
        }

        return $hasArray && !$allFiles;
    }

    private function formatScalarOrListValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value
                ? ValidationTranslator::translateBackend('formstudio.common.yes')
                : ValidationTranslator::translateBackend('formstudio.common.no');
        }
        if (is_scalar($value)) {
            return (string)$value;
        }
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $item) {
                if (is_array($item) && is_string($item['name'] ?? null)) {
                    $parts[] = $item['name'];
                } elseif (is_scalar($item)) {
                    $parts[] = (string)$item;
                } else {
                    $encoded = json_encode($item);
                    $parts[] = is_string($encoded) ? $encoded : '';
                }
            }
            return implode(', ', $parts);
        }

        return '';
    }

    private function escapeCsvFormula(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }

        return $value;
    }
}
