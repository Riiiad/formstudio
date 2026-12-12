<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Security;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Exception\NoSuchCacheException;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Crypto\HashService;
use TYPO3\CMS\Core\Http\NormalizedParams;

final readonly class SubmissionTokenService
{
    private const HMAC_SCOPE = 'formstudio-submission-v2';
    private const NOJS_HMAC_SCOPE = 'formstudio-nojs-v1';
    private const CACHE_IDENTIFIER = 'formstudio_security';
    private const DEFAULT_TOKEN_TTL_SECONDS = 7200;
    private const DEFAULT_NOJS_TOKEN_TTL_SECONDS = 86400;
    private const MAX_FUTURE_SKEW_SECONDS = 60;

    public function __construct(
        private HashService $hashService,
        private ?CacheManager $cacheManager = null,
    ) {}

    public function generateToken(int $formUid, ?int $now = null): string
    {
        return $this->generateScopedToken($formUid, self::HMAC_SCOPE, $now);
    }

    public function validateToken(
        int $formUid,
        string $token,
        int $ttlSeconds = self::DEFAULT_TOKEN_TTL_SECONDS,
        ?int $now = null,
    ): bool {
        return $this->validateScopedToken($formUid, $token, self::HMAC_SCOPE, $ttlSeconds, $now);
    }

    public function generateNoJsToken(int $formUid, ?int $now = null): string
    {
        return $this->generateScopedToken($formUid, self::NOJS_HMAC_SCOPE, $now);
    }

    public function validateNoJsToken(
        int $formUid,
        string $token,
        int $ttlSeconds = self::DEFAULT_NOJS_TOKEN_TTL_SECONDS,
        ?int $now = null,
    ): bool {
        return $this->validateScopedToken($formUid, $token, self::NOJS_HMAC_SCOPE, $ttlSeconds, $now);
    }

    /**
     * @param non-empty-string $scope
     */
    private function generateScopedToken(int $formUid, string $scope, ?int $now = null): string
    {
        $timestamp = $now ?? time();
        $signature = $this->hashService->hmac($formUid . ':' . $timestamp, $scope);
        return $timestamp . '.' . $signature;
    }

    /**
     * @param non-empty-string $scope
     */
    private function validateScopedToken(
        int $formUid,
        string $token,
        string $scope,
        int $ttlSeconds,
        ?int $now = null,
    ): bool {
        if ($formUid <= 0 || $token === '') {
            return false;
        }

        $parts = explode('.', $token, 2);
        if (count($parts) !== 2 || !ctype_digit($parts[0]) || $parts[1] === '') {
            return false;
        }

        $timestamp = (int)$parts[0];
        $signature = $parts[1];
        $currentTime = $now ?? time();

        if ($timestamp > $currentTime + self::MAX_FUTURE_SKEW_SECONDS) {
            return false;
        }

        if ($ttlSeconds > 0 && ($currentTime - $timestamp) > $ttlSeconds) {
            return false;
        }

        $expectedSignature = $this->hashService->hmac($formUid . ':' . $timestamp, $scope);
        return hash_equals($expectedSignature, $signature);
    }

    public function checkRateLimit(
        ServerRequestInterface $request,
        int $formUid,
        int $maxRequests = 15,
        int $windowSeconds = 60,
    ): bool {
        $ip = $this->resolveClientIp($request);

        $windowBucket = (int)floor(time() / max(1, $windowSeconds));
        $bucketKey = 'rl_' . hash('sha256', $ip . ':' . $formUid . ':' . $windowBucket);

        $cache = $this->getSecurityCache();
        if ($cache !== null) {
            $cached = $cache->get($bucketKey);
            $currentCount = is_int($cached) ? $cached : (is_numeric($cached) ? (int)$cached : 0);
            if ($currentCount >= $maxRequests) {
                return false;
            }
            $cache->set($bucketKey, $currentCount + 1, ['formstudio_ratelimit'], max(1, $windowSeconds));
            return true;
        }

        // Fallback for isolated unit tests without TYPO3 CacheManager
        $rateFile = sys_get_temp_dir() . '/typo3_formstudio_' . $bucketKey;
        $currentCount = is_file($rateFile) ? (int)file_get_contents($rateFile) : 0;
        if ($currentCount >= $maxRequests) {
            return false;
        }

        @file_put_contents($rateFile, (string)($currentCount + 1), LOCK_EX);
        return true;
    }

    private function resolveClientIp(ServerRequestInterface $request): string
    {
        $normalizedParams = $request->getAttribute('normalizedParams');
        if ($normalizedParams instanceof NormalizedParams) {
            $remoteAddress = $normalizedParams->getRemoteAddress();
            if ($remoteAddress !== '') {
                return $remoteAddress;
            }
        }

        $serverParams = $request->getServerParams();
        if (isset($serverParams['REMOTE_ADDR']) && is_string($serverParams['REMOTE_ADDR']) && $serverParams['REMOTE_ADDR'] !== '') {
            return $serverParams['REMOTE_ADDR'];
        }

        return '127.0.0.1';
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
