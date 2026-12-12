<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Security;

use TYPO3\CMS\Core\Crypto\HashService;

final readonly class SignedDownloadService
{
    public const HMAC_SCOPE = 'formkit-signed-download-v1';
    public const DEFAULT_TTL_SECONDS = 900;

    public function __construct(
        private HashService $hashService,
    ) {}

    public function createSignedDownloadUrl(
        int $fileUid,
        string $endpointBase = '',
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
        ?int $now = null,
    ): string {
        $expires = ($now ?? time()) + max(60, $ttlSeconds);
        $signature = $this->hashService->hmac($fileUid . ':' . $expires, self::HMAC_SCOPE);

        return rtrim($endpointBase, '/')
            . '/_formstudio/download?file=' . $fileUid
            . '&exp=' . $expires
            . '&sig=' . rawurlencode($signature);
    }

    public function validateDownloadSignature(
        int $fileUid,
        int $expires,
        string $signature,
        ?int $now = null,
    ): bool {
        if ($fileUid <= 0 || $expires < ($now ?? time()) || $signature === '') {
            return false;
        }

        $expected = $this->hashService->hmac($fileUid . ':' . $expires, self::HMAC_SCOPE);
        return hash_equals($expected, $signature);
    }
}
