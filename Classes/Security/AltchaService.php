<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Security;

use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Exception\NoSuchCacheException;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;

final class AltchaService
{
    private const ALGORITHM = 'SHA-256';
    private const CACHE_IDENTIFIER = 'formstudio_security';
    private const DEFAULT_MAX_NUMBER = 25000;
    private const DEFAULT_TTL_SECONDS = 300;

    /**
     * In-memory replay guard fallback when CacheManager is unavailable (e.g. unit tests).
     *
     * @var array<string, true>
     */
    private array $usedChallengesFallback = [];

    public function __construct(
        private readonly ?CacheManager $cacheManager = null,
        private readonly ?string $hmacKeyOverride = null,
    ) {}

    /**
     * Generates an ALTCHA v1 Proof-of-Work challenge payload.
     *
     * @return array{algorithm: string, challenge: string, maxnumber: int, salt: string, signature: string}
     */
    public function createChallenge(
        int $maxNumber = self::DEFAULT_MAX_NUMBER,
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
        ?int $now = null,
    ): array {
        $currentTime = $now ?? time();
        $expiresAt = $currentTime + max(30, $ttlSeconds);
        $boundMax = max(100, $maxNumber);
        $secretNumber = random_int(100, $boundMax);
        $salt = bin2hex(random_bytes(12)) . '?expires=' . $expiresAt;
        $challenge = hash('sha256', $salt . $secretNumber);
        $signature = hash_hmac('sha256', $challenge, $this->getHmacKey());

        return [
            'algorithm' => self::ALGORITHM,
            'challenge' => $challenge,
            'maxnumber' => $boundMax,
            'salt' => $salt,
            'signature' => $signature,
        ];
    }

    /**
     * Verifies a base64-encoded ALTCHA JSON solution payload, checking HMAC signature,
     * SHA-256 Proof-of-Work solution, expiration timestamp, and single-use replay guard.
     *
     * When $consume is false, checks whether the challenge has already been used without
     * consuming it yet (for two-phase validation + atomic consumption).
     */
    public function verifyPayload(string $encodedPayload, ?int $now = null, bool $consume = true): bool
    {
        $trimmed = trim($encodedPayload);
        if ($trimmed === '') {
            return false;
        }

        $decodedJson = base64_decode($trimmed, true);
        if (!is_string($decodedJson) || $decodedJson === '') {
            return false;
        }

        $data = json_decode($decodedJson, true);
        if (!is_array($data)) {
            return false;
        }

        $algorithm = isset($data['algorithm']) && is_string($data['algorithm']) ? $data['algorithm'] : '';
        $challenge = isset($data['challenge']) && is_string($data['challenge']) ? $data['challenge'] : '';
        $salt = isset($data['salt']) && is_string($data['salt']) ? $data['salt'] : '';
        $signature = isset($data['signature']) && is_string($data['signature']) ? $data['signature'] : '';
        $number = $data['number'] ?? null;

        if (
            $algorithm !== self::ALGORITHM
            || $challenge === ''
            || $salt === ''
            || $signature === ''
            || !is_int($number)
            || $number < 0
        ) {
            return false;
        }

        // Verify expiration embedded in salt (?expires=<timestamp>)
        $expiresAt = $this->extractExpiration($salt);
        $currentTime = $now ?? time();
        if ($expiresAt === null || $expiresAt < $currentTime) {
            return false;
        }

        // Verify HMAC signature issued by this TYPO3 instance
        $expectedSignature = hash_hmac('sha256', $challenge, $this->getHmacKey());
        if (!hash_equals($expectedSignature, $signature)) {
            return false;
        }

        // Verify SHA-256 Proof-of-Work solution
        $computedChallenge = hash('sha256', $salt . $number);
        if (!hash_equals($computedChallenge, $challenge)) {
            return false;
        }

        // Enforce single-use replay protection
        $replayKey = 'altcha_used_' . hash('sha256', $challenge);
        if (!$consume) {
            return !$this->isChallengeAlreadyUsed($replayKey);
        }

        $remainingTtl = max(60, $expiresAt - $currentTime + 30);
        if (!$this->markChallengeAsUsed($replayKey, $remainingTtl)) {
            return false;
        }

        return true;
    }

    /**
     * Verifies and atomically consumes a solved ALTCHA payload so it cannot be replayed.
     */
    public function consumePayload(string $encodedPayload, ?int $now = null): bool
    {
        return $this->verifyPayload($encodedPayload, $now, true);
    }

    /**
     * Solves a generated challenge (primarily for automated tests).
     *
     * @param array{algorithm: string, challenge: string, maxnumber: int, salt: string, signature: string} $challengeData
     */
    public function solveChallenge(array $challengeData): string
    {
        $salt = $challengeData['salt'];
        $target = $challengeData['challenge'];
        $max = $challengeData['maxnumber'];

        for ($n = 0; $n <= $max; $n++) {
            if (hash_equals(hash('sha256', $salt . $n), $target)) {
                return base64_encode((string)json_encode([
                    'algorithm' => $challengeData['algorithm'],
                    'challenge' => $target,
                    'number' => $n,
                    'salt' => $salt,
                    'signature' => $challengeData['signature'],
                ], JSON_THROW_ON_ERROR));
            }
        }

        throw new \RuntimeException('Unable to solve ALTCHA challenge within maxnumber bound.', 1793200001);
    }

    private function extractExpiration(string $salt): ?int
    {
        if (preg_match('/[?&]expires=(\d+)/', $salt, $matches) !== 1) {
            return null;
        }
        return (int)$matches[1];
    }

    private function isChallengeAlreadyUsed(string $replayKey): bool
    {
        $cache = $this->getSecurityCache();
        if ($cache !== null) {
            return $cache->has($replayKey);
        }

        return isset($this->usedChallengesFallback[$replayKey]);
    }

    private function markChallengeAsUsed(string $replayKey, int $ttlSeconds): bool
    {
        $cache = $this->getSecurityCache();
        if ($cache !== null) {
            if ($cache->has($replayKey)) {
                return false;
            }
            $cache->set($replayKey, true, ['formkit_altcha'], $ttlSeconds);
            return true;
        }

        if (isset($this->usedChallengesFallback[$replayKey])) {
            return false;
        }
        $this->usedChallengesFallback[$replayKey] = true;
        return true;
    }

    private function getHmacKey(): string
    {
        if ($this->hmacKeyOverride !== null && $this->hmacKeyOverride !== '') {
            return $this->hmacKeyOverride;
        }
        $encryptionKey = $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? '';
        if (!is_string($encryptionKey) || $encryptionKey === '') {
            throw new \RuntimeException('TYPO3 encryptionKey must be configured for ALTCHA HMAC signing.', 1793200002);
        }

        return hash('sha256', $encryptionKey . ':formkit-altcha-v1');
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
