<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Validation\Rules;

use Rzt\Formstudio\Validation\ValidationTranslator;

final readonly class FileMimeRule implements ValidationRuleInterface
{
    private const DEFAULT_ALLOWED_MIMES = [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/webp',
        'text/plain',
    ];

    public function supports(string $ruleName): bool
    {
        return in_array($ruleName, ['mime', 'file_mime'], true);
    }

    public function validate(string $fieldName, mixed $value, array $arguments, array $node = [], array $fullPayload = []): ?string
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        $label = isset($node['label']) && is_string($node['label']) && $node['label'] !== ''
            ? $node['label']
            : $fieldName;
        $locale = $node['_locale'] ?? 'en';

        $allowedMimes = $arguments !== [] ? $arguments : self::DEFAULT_ALLOWED_MIMES;
        $maxSize = isset($node['maxSize']) && is_numeric($node['maxSize']) && (int)$node['maxSize'] > 0
            ? (int)$node['maxSize']
            : null;

        $files = is_array($value) && (isset($value['mime']) || isset($value['type']) || isset($value['tmp_name']))
            ? [$value]
            : (is_array($value) ? $value : []);

        foreach ($files as $file) {
            if (is_array($file)) {
                $mime = '';
                // Only inspect local temp files staged by FileUploadService inside sys_get_temp_dir()
                if (array_key_exists('tmp_name', $file)) {
                    $rawTmp = $file['tmp_name'];
                    $realSysTmp = realpath(sys_get_temp_dir());
                    $realTmp = is_string($rawTmp) && $rawTmp !== '' && str_starts_with(basename($rawTmp), 'tx_formstudio_up_')
                        ? realpath($rawTmp)
                        : false;

                    if (
                        empty($file['_staged'])
                        || !is_string($realTmp)
                        || !is_string($realSysTmp)
                        || !str_starts_with($realTmp, $realSysTmp . DIRECTORY_SEPARATOR)
                        || !str_starts_with(basename($realTmp), 'tx_formstudio_up_')
                        || !is_file($realTmp)
                        || !is_readable($realTmp)
                    ) {
                        return ValidationTranslator::translate('file_invalid', [$label], $locale);
                    }

                    $finfo = new \finfo(FILEINFO_MIME_TYPE);
                    $detected = $finfo->file($realTmp);
                    if (is_string($detected) && $detected !== '') {
                        $mime = trim($detected);
                    }
                }
                if ($mime === '') {
                    $mime = isset($file['mime']) && is_string($file['mime'])
                        ? $file['mime']
                        : (isset($file['type']) && is_string($file['type']) ? $file['type'] : '');
                }

                if ($mime === '' || !in_array($mime, $allowedMimes, true)) {
                    return ValidationTranslator::translate(
                        'file_mime',
                        [$label, implode(', ', $allowedMimes)],
                        $locale
                    );
                }

                if ($maxSize !== null && isset($file['size']) && is_numeric($file['size']) && (int)$file['size'] > $maxSize) {
                    return ValidationTranslator::translate(
                        'file_size_bytes',
                        [$label, $maxSize],
                        $locale
                    );
                }
            } elseif (is_string($file)) {
                if (!in_array($file, $allowedMimes, true)) {
                    return ValidationTranslator::translate(
                        'file_mime',
                        [$label, implode(', ', $allowedMimes)],
                        $locale
                    );
                }
            }
        }

        return null;
    }
}
