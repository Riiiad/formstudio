<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Security;

use Psr\Http\Message\UploadedFileInterface;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Exception\NoSuchCacheException;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Crypto\HashService;

/**
 * Stores short-lived encrypted validation state and signed submission results
 * for progressive-enhancement (no-JS) form submissions across 303 redirects.
 */
final readonly class NoJsStateService
{
    public const STATE_TTL_SECONDS = 900;
    public const RESULT_TTL_SECONDS = 300;

    private const CACHE_IDENTIFIER = 'formstudio_security';
    private const RESULT_HMAC_SCOPE = 'formstudio-nojs-result-v1';

    public function __construct(
        private HashService $hashService,
        private PayloadCryptoService $payloadCryptoService,
        private ?CacheManager $cacheManager = null,
    ) {}

    /**
     * @param array<string, mixed> $values
     * @param array<string, list<string>> $errors
     */
    public function storeValidationState(
        int $formUid,
        int $contentElementUid,
        array $values,
        array $errors,
        string $formError = '',
    ): string {
        $id = bin2hex(random_bytes(16));
        $sanitizedValues = $this->stripFilesRecursive($values);

        $payload = [
            'formUid' => $formUid,
            'contentElementUid' => $contentElementUid,
            'values' => $sanitizedValues,
            'errors' => $errors,
            'formError' => $formError,
        ];

        $encrypted = $this->payloadCryptoService->encrypt(json_encode($payload, JSON_THROW_ON_ERROR));
        $this->storeEntry('nojs_state_' . $id, $encrypted, self::STATE_TTL_SECONDS, 'typo3_formstudio_nojs_state_' . $id);

        return $id;
    }

    /**
     * @return array{values: array<string, mixed>, errors: array<string, list<string>>, formError: string}|null
     */
    public function loadValidationState(string $stateId, int $formUid, int $contentElementUid): ?array
    {
        if (preg_match('/^[a-f0-9]{32}$/', $stateId) !== 1) {
            return null;
        }

        $raw = $this->loadEntry('nojs_state_' . $stateId, 'typo3_formstudio_nojs_state_' . $stateId, self::STATE_TTL_SECONDS);
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        try {
            $decoded = $this->payloadCryptoService->decodeStoredPayload($raw);
        } catch (\Throwable) {
            return null;
        }

        if (
            ($decoded['formUid'] ?? null) !== $formUid
            || ($decoded['contentElementUid'] ?? null) !== $contentElementUid
        ) {
            return null;
        }

        $values = [];
        if (isset($decoded['values']) && is_array($decoded['values'])) {
            foreach ($decoded['values'] as $key => $value) {
                $values[(string)$key] = $value;
            }
        }

        $errors = [];
        if (isset($decoded['errors']) && is_array($decoded['errors'])) {
            foreach ($decoded['errors'] as $fieldPath => $fieldErrors) {
                if (!is_array($fieldErrors)) {
                    continue;
                }
                $messages = [];
                foreach ($fieldErrors as $message) {
                    if (is_string($message) && $message !== '') {
                        $messages[] = $message;
                    }
                }
                if ($messages !== []) {
                    $errors[(string)$fieldPath] = $messages;
                }
            }
        }

        $formError = isset($decoded['formError']) && is_string($decoded['formError'])
            ? $decoded['formError']
            : '';

        return [
            'values' => $values,
            'errors' => $errors,
            'formError' => $formError,
        ];
    }

    /**
     * @param list<array<string, mixed>> $downloads
     */
    public function storeResult(
        int $formUid,
        int $contentElementUid,
        string $thankYouHtml,
        array $downloads = [],
    ): string {
        $id = bin2hex(random_bytes(16));
        $payloadJson = json_encode([
            'thankYouHtml' => $thankYouHtml,
            'downloads' => array_values($downloads),
        ], JSON_THROW_ON_ERROR);

        $this->storeEntry('nojs_result_' . $id, $payloadJson, self::RESULT_TTL_SECONDS, 'typo3_formstudio_nojs_result_' . $id);

        $signature = $this->hashService->hmac($id . ':' . $formUid . ':' . $contentElementUid, self::RESULT_HMAC_SCOPE);
        return $id . '.' . $signature;
    }

    /**
     * @return array{thankYouHtml: string, downloads: list<array<string, mixed>>}|null
     */
    public function loadResult(string $signedToken, int $formUid, int $contentElementUid): ?array
    {
        $parts = explode('.', $signedToken, 2);
        if (count($parts) !== 2) {
            return null;
        }

        [$id, $signature] = $parts;
        if (preg_match('/^[a-f0-9]{32}$/', $id) !== 1 || $signature === '') {
            return null;
        }

        $expectedSignature = $this->hashService->hmac($id . ':' . $formUid . ':' . $contentElementUid, self::RESULT_HMAC_SCOPE);
        if (!hash_equals($expectedSignature, $signature)) {
            return null;
        }

        $raw = $this->loadEntry('nojs_result_' . $id, 'typo3_formstudio_nojs_result_' . $id, self::RESULT_TTL_SECONDS);
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }

        $thankYouHtml = isset($decoded['thankYouHtml']) && is_string($decoded['thankYouHtml'])
            ? $decoded['thankYouHtml']
            : '';

        $downloads = [];
        if (isset($decoded['downloads']) && is_array($decoded['downloads'])) {
            foreach ($decoded['downloads'] as $item) {
                if (is_array($item)) {
                    $normalizedItem = [];
                    foreach ($item as $k => $v) {
                        $normalizedItem[(string)$k] = $v;
                    }
                    $downloads[] = $normalizedItem;
                }
            }
        }

        return [
            'thankYouHtml' => $thankYouHtml,
            'downloads' => $downloads,
        ];
    }

    /**
     * Recursively removes uploaded file instances and file descriptor arrays so uploaded files are never persisted in state.
     *
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    private function stripFilesRecursive(array $values): array
    {
        $cleaned = [];
        $isList = array_is_list($values);

        foreach ($values as $key => $value) {
            if ($value instanceof UploadedFileInterface) {
                continue;
            }

            if (is_array($value)) {
                if ($this->isFileDescriptor($value)) {
                    continue;
                }

                $nested = $this->stripFilesRecursive($value);
                if ($nested === [] && $this->containsFileEntry($value)) {
                    continue;
                }

                if ($isList) {
                    $cleaned[] = $nested;
                } else {
                    $cleaned[$key] = $nested;
                }
                continue;
            }

            if (is_object($value)) {
                continue;
            }

            if ($isList) {
                $cleaned[] = $value;
            } else {
                $cleaned[$key] = $value;
            }
        }

        return $cleaned;
    }

    /**
     * @param array<array-key, mixed> $candidate
     */
    private function isFileDescriptor(array $candidate): bool
    {
        if (array_key_exists('_staged', $candidate)) {
            return true;
        }
        if (array_key_exists('tmp_name', $candidate) || array_key_exists('tmpPath', $candidate)) {
            return true;
        }
        if (array_key_exists('fileUid', $candidate) && array_key_exists('storageUid', $candidate)) {
            return true;
        }
        if (
            array_key_exists('name', $candidate)
            && array_key_exists('size', $candidate)
            && (array_key_exists('mime', $candidate) || array_key_exists('type', $candidate) || array_key_exists('error', $candidate))
        ) {
            return true;
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $entries
     */
    private function containsFileEntry(array $entries): bool
    {
        foreach ($entries as $entry) {
            if ($entry instanceof UploadedFileInterface) {
                return true;
            }
            if (is_array($entry) && ($this->isFileDescriptor($entry) || $this->containsFileEntry($entry))) {
                return true;
            }
        }

        return false;
    }

    private function storeEntry(string $cacheKey, string $value, int $ttlSeconds, string $fallbackBasename): void
    {
        $cache = $this->getSecurityCache();
        if ($cache !== null) {
            $cache->set($cacheKey, $value, ['formstudio_nojs'], $ttlSeconds);
            return;
        }

        $fallbackFile = sys_get_temp_dir() . '/' . $fallbackBasename;
        @file_put_contents($fallbackFile, $value, LOCK_EX);
    }

    private function loadEntry(string $cacheKey, string $fallbackBasename, int $ttlSeconds): ?string
    {
        $cache = $this->getSecurityCache();
        if ($cache !== null) {
            $cached = $cache->get($cacheKey);
            return is_string($cached) ? $cached : null;
        }

        $fallbackFile = sys_get_temp_dir() . '/' . $fallbackBasename;
        if (!is_file($fallbackFile)) {
            return null;
        }

        $mtime = @filemtime($fallbackFile);
        if ($mtime !== false && ($mtime + $ttlSeconds) < time()) {
            @unlink($fallbackFile);
            return null;
        }

        $content = @file_get_contents($fallbackFile);
        return is_string($content) ? $content : null;
    }

    private function getSecurityCache(): ?FrontendInterface
    {
        if ($this->cacheManager === null) {
            return null;
        }

        try {
            return $this->cacheManager->getCache(self::CACHE_IDENTIFIER);
        } catch (NoSuchCacheException) {
            return null;
        }
    }
}
