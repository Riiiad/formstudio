<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Service;

/**
 * Single source of truth for which MIME types a file field may accept.
 *
 * The integrator-owned site setting `formstudio.uploads.allowedMimes` is the ceiling; a field's `mime:` /
 * `file_mime:` validation rule can only narrow it (intersection). `DENIED_MIMES` is never allowed,
 * whatever the site setting or a field rule says. The same policy drives the server-side upload check,
 * the `accept` attribute of the rendered file picker and the builder warnings.
 */
final class UploadMimePolicy
{
    public const DEFAULT_ALLOWED_MIMES = [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/webp',
        'text/plain',
    ];

    public const DENIED_MIMES = [
        'application/x-php',
        'text/x-php',
        'application/x-httpd-php',
        'text/html',
        'application/xhtml+xml',
        'image/svg+xml',
        'application/javascript',
        'text/javascript',
        'application/x-sh',
        'application/x-shellscript',
        'application/x-executable',
        'application/x-msdownload',
    ];

    /**
     * MIME type => common file extensions (without dot), used to build a meaningful `accept` attribute.
     *
     * @var array<string, list<string>>
     */
    public const MIME_EXTENSIONS = [
        'application/pdf' => ['pdf'],
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
        'image/webp' => ['webp'],
        'image/gif' => ['gif'],
        'text/plain' => ['txt'],
        'text/csv' => ['csv'],
        'application/zip' => ['zip'],
        'application/msword' => ['doc'],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx'],
        'application/vnd.ms-excel' => ['xls'],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['xlsx'],
        'application/vnd.ms-powerpoint' => ['ppt'],
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => ['pptx'],
        'application/vnd.oasis.opendocument.text' => ['odt'],
        'application/vnd.oasis.opendocument.spreadsheet' => ['ods'],
        'application/rtf' => ['rtf'],
    ];

    /**
     * Removes empty and always-denied entries and duplicates.
     *
     * @param array<array-key, mixed> $mimes
     * @return list<string>
     */
    public static function normalizeSiteList(array $mimes): array
    {
        $result = [];
        foreach ($mimes as $mime) {
            if (!is_string($mime)) {
                continue;
            }
            $trimmed = trim($mime);
            if ($trimmed !== '' && !in_array($trimmed, self::DENIED_MIMES, true)) {
                $result[] = $trimmed;
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * Reads the MIME list of the first `mime:` / `file_mime:` rule of a validation definition (pipe string or
     * array notation). Returns null when the field has no (usable) rule. Denied types are dropped, so a rule that
     * only names denied types yields an empty list (not null).
     *
     * @return list<string>|null
     */
    public static function extractRuleMimes(mixed $validation): ?array
    {
        $rawLists = [];
        if (is_string($validation)) {
            foreach (explode('|', $validation) as $segment) {
                $segment = ltrim(trim($segment), '+?*');
                $segment = preg_replace('/^\(\d+\)/', '', $segment) ?? $segment;
                $parts = explode(':', $segment, 2);
                if (in_array(strtolower(trim($parts[0])), ['mime', 'file_mime'], true) && isset($parts[1])) {
                    $rawLists[] = array_map('trim', explode(',', $parts[1]));
                }
            }
        } elseif (is_array($validation)) {
            foreach ($validation as $ruleEntry) {
                if (is_array($ruleEntry) && isset($ruleEntry[0]) && in_array(strtolower((string)$ruleEntry[0]), ['mime', 'file_mime'], true)) {
                    $args = [];
                    foreach (array_slice($ruleEntry, 1) as $arg) {
                        if (is_scalar($arg)) {
                            $args[] = trim((string)$arg);
                        }
                    }
                    $rawLists[] = $args;
                }
            }
        }

        foreach ($rawLists as $raw) {
            $raw = array_values(array_filter($raw, static fn(string $v): bool => $v !== ''));
            if ($raw !== []) {
                return self::normalizeSiteList($raw);
            }
        }

        return null;
    }

    /**
     * Effective list: the field rule narrowed by the site ceiling; without a rule the site list.
     *
     * @param list<string> $siteAllowed
     * @return list<string>
     */
    public static function effectiveMimes(mixed $validation, array $siteAllowed): array
    {
        $site = self::normalizeSiteList($siteAllowed);
        $rule = self::extractRuleMimes($validation);
        if ($rule === null) {
            return $site;
        }

        return array_values(array_filter($rule, static fn(string $m): bool => in_array($m, $site, true)));
    }

    /**
     * Types a field rule asks for that the site ceiling does not allow.
     *
     * @param list<string> $siteAllowed
     * @return list<string>
     */
    public static function ruleMimesOutsideSite(mixed $validation, array $siteAllowed): array
    {
        $site = self::normalizeSiteList($siteAllowed);

        return array_values(array_filter(
            self::extractRuleMimes($validation) ?? [],
            static fn(string $m): bool => !in_array($m, $site, true)
        ));
    }

    /**
     * Derives the `accept` attribute for a file node. Without an existing `accept` this is every effective MIME type
     * plus its common extensions. An existing `accept` is kept only as far as its entries match the effective list
     * (extension entries by their MIME type, MIME entries exactly, `type/*` wildcards when an effective type matches).
     * Returns an empty string when nothing is acceptable (the picker then offers nothing useful and the server
     * rejects every upload anyway).
     *
     * @param list<string> $effective
     */
    public static function deriveAccept(?string $existingAccept, array $effective): string
    {
        if ($effective === []) {
            return '';
        }

        $extensionToMime = [];
        foreach (self::MIME_EXTENSIONS as $mime => $extensions) {
            foreach ($extensions as $extension) {
                $extensionToMime[$extension] = $mime;
            }
        }

        $entries = [];
        $existing = $existingAccept !== null ? trim($existingAccept) : '';
        if ($existing === '') {
            foreach ($effective as $mime) {
                foreach (self::MIME_EXTENSIONS[$mime] ?? [] as $extension) {
                    $entries[] = '.' . $extension;
                }
                $entries[] = $mime;
            }
        } else {
            foreach (array_map('trim', explode(',', $existing)) as $entry) {
                if ($entry === '') {
                    continue;
                }
                if (str_starts_with($entry, '.')) {
                    $mime = $extensionToMime[strtolower(substr($entry, 1))] ?? null;
                    if ($mime !== null && in_array($mime, $effective, true)) {
                        $entries[] = strtolower($entry);
                    }
                } elseif (str_ends_with($entry, '/*')) {
                    $prefix = substr($entry, 0, -1);
                    foreach ($effective as $mime) {
                        if (str_starts_with($mime, $prefix)) {
                            $entries[] = $entry;
                            break;
                        }
                    }
                } elseif (in_array($entry, $effective, true)) {
                    $entries[] = $entry;
                }
            }
        }

        return implode(',', array_values(array_unique($entries)));
    }

    /**
     * Applies the effective-list policy to every file node of a schema (recursive over children / then branches).
     *
     * @param array<int|string, mixed> $nodes
     * @param list<string> $siteAllowed
     * @return array<int|string, mixed>
     */
    public static function applyAcceptToSchema(array $nodes, array $siteAllowed): array
    {
        foreach ($nodes as $index => $node) {
            if (!is_array($node)) {
                continue;
            }
            if (($node['$formkit'] ?? null) === 'file') {
                $existing = isset($node['accept']) && is_string($node['accept']) ? $node['accept'] : null;
                $accept = self::deriveAccept($existing, self::effectiveMimes($node['validation'] ?? null, $siteAllowed));
                if ($accept !== '') {
                    $node['accept'] = $accept;
                } else {
                    unset($node['accept']);
                }
            }
            foreach (['children', 'then', 'else'] as $key) {
                if (!isset($node[$key]) || !is_array($node[$key])) {
                    continue;
                }
                $node[$key] = array_is_list($node[$key])
                    ? self::applyAcceptToSchema($node[$key], $siteAllowed)
                    : (self::applyAcceptToSchema([$node[$key]], $siteAllowed)[0] ?? $node[$key]);
            }
            $nodes[$index] = $node;
        }

        return $nodes;
    }
}
