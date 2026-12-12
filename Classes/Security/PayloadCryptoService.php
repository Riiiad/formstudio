<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Security;

use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final readonly class PayloadCryptoService
{
    private const CIPHER = 'aes-256-gcm';
    private const PREFIX_V1 = 'fkenc:v1:';
    private const PREFIX_V2 = 'fkenc:v2:';
    private const IV_LENGTH = 12;
    private const TAG_LENGTH = 16;

    /**
     * @param array<string, string> $previousKeys
     */
    public function __construct(
        private ?string $keyOverride = null,
        private ?string $keyId = null,
        private array $previousKeys = [],
        private ?ExtensionConfiguration $extensionConfiguration = null,
    ) {}

    public function isEncrypted(string $storedPayload): bool
    {
        return str_starts_with($storedPayload, self::PREFIX_V1)
            || str_starts_with($storedPayload, self::PREFIX_V2);
    }

    /**
     * Encrypts a JSON payload string using authenticated AES-256-GCM.
     */
    public function encrypt(string $plaintextJson): string
    {
        $activeSecret = $this->resolveActiveKeySecret();
        $activeKeyId = $this->resolveActiveKeyId();

        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintextJson,
            self::CIPHER,
            $this->deriveKeyFromSecret($activeSecret),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::TAG_LENGTH
        );

        if ($ciphertext === false || strlen($tag) !== self::TAG_LENGTH) {
            throw new \RuntimeException('Failed to encrypt form submission payload.', 1793210001);
        }

        $encodedPayload = base64_encode($iv . $tag . $ciphertext);
        if ($activeKeyId !== null) {
            return self::PREFIX_V2 . $activeKeyId . ':' . $encodedPayload;
        }

        return self::PREFIX_V1 . $encodedPayload;
    }

    /**
     * Transparently decrypts an AES-256-GCM payload string, or returns plaintext unchanged
     * for unencrypted legacy submissions.
     */
    public function decrypt(string $storedPayload): string
    {
        if (!$this->isEncrypted($storedPayload)) {
            return $storedPayload;
        }

        $payloadKeyId = null;
        if (str_starts_with($storedPayload, self::PREFIX_V2)) {
            $rest = substr($storedPayload, strlen(self::PREFIX_V2));
            $colonPos = strpos($rest, ':');
            if ($colonPos === false || $colonPos === 0) {
                throw new \RuntimeException('Malformed encrypted submission payload.', 1793210002);
            }
            $payloadKeyId = substr($rest, 0, $colonPos);
            $encoded = substr($rest, $colonPos + 1);
        } else {
            $encoded = substr($storedPayload, strlen(self::PREFIX_V1));
        }

        $binary = base64_decode($encoded, true);
        if (!is_string($binary) || strlen($binary) <= self::IV_LENGTH + self::TAG_LENGTH) {
            throw new \RuntimeException('Malformed encrypted submission payload.', 1793210002);
        }

        $iv = substr($binary, 0, self::IV_LENGTH);
        $tag = substr($binary, self::IV_LENGTH, self::TAG_LENGTH);
        $ciphertext = substr($binary, self::IV_LENGTH + self::TAG_LENGTH);

        $candidateSecrets = $this->resolveCandidateSecrets($payloadKeyId);
        foreach ($candidateSecrets as $secret) {
            $plaintext = openssl_decrypt(
                $ciphertext,
                self::CIPHER,
                $this->deriveKeyFromSecret($secret),
                OPENSSL_RAW_DATA,
                $iv,
                $tag
            );
            if ($plaintext !== false) {
                return $plaintext;
            }
        }

        throw new \RuntimeException('Failed to decrypt or authenticate submission payload.', 1793210003);
    }

    /**
     * Decrypts a stored payload (including plaintext or old-key ciphertexts) and re-encrypts
     * it using the currently active key and version format.
     */
    public function reencrypt(string $storedPayload): string
    {
        return $this->encrypt($this->decrypt($storedPayload));
    }

    /**
     * Key id written into new envelopes (null when no key id is configured, i.e. legacy v1 format).
     */
    public function getActiveKeyIdentifier(): ?string
    {
        return $this->resolveActiveKeyId();
    }

    /**
     * Returns the key id of a stored v2 envelope, or null for plaintext and v1 envelopes.
     */
    public function getEnvelopeKeyId(string $storedPayload): ?string
    {
        if (!str_starts_with($storedPayload, self::PREFIX_V2)) {
            return null;
        }
        $rest = substr($storedPayload, strlen(self::PREFIX_V2));
        $colonPos = strpos($rest, ':');
        if ($colonPos === false || $colonPos === 0) {
            return null;
        }

        return substr($rest, 0, $colonPos);
    }

    /**
     * True for encrypted payloads whose envelope key id differs from the currently active key id
     * (including v1 envelopes when a key id is active, and v2 envelopes when none is).
     */
    public function needsReencryption(string $storedPayload): bool
    {
        return $this->isEncrypted($storedPayload)
            && $this->getEnvelopeKeyId($storedPayload) !== $this->resolveActiveKeyId();
    }

    /**
     * Decodes a stored submission payload (encrypted or plaintext JSON) into an associative array.
     *
     * @return array<string, mixed>
     */
    public function decodeStoredPayload(string $storedPayload): array
    {
        $json = $this->decrypt($storedPayload);
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function deriveKeyFromSecret(string $secret): string
    {
        return hash('sha256', $secret . ':formkit-payload-aes256gcm-v1', true);
    }

    private function resolveActiveKeySecret(): string
    {
        if ($this->keyOverride !== null && $this->keyOverride !== '') {
            return $this->keyOverride;
        }

        $envKey = getenv('FORMSTUDIO_ENCRYPTION_KEY');
        if (is_string($envKey) && $envKey !== '') {
            return $envKey;
        }

        $extConfig = $this->readExtensionEncryptionConfig();
        if (isset($extConfig['key']) && is_string($extConfig['key']) && $extConfig['key'] !== '') {
            return $extConfig['key'];
        }

        $typo3Key = $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? '';
        if (is_string($typo3Key) && $typo3Key !== '') {
            return $typo3Key;
        }

        throw new \RuntimeException('TYPO3 encryptionKey must be configured for payload encryption.', 1793210004);
    }

    private function resolveActiveKeyId(): ?string
    {
        $candidate = null;
        if ($this->keyId !== null && trim($this->keyId) !== '') {
            $candidate = trim($this->keyId);
        } elseif ($this->keyOverride === null || $this->keyOverride === '') {
            $envKeyId = getenv('FORMSTUDIO_ENCRYPTION_KEY_ID');
            if (is_string($envKeyId) && trim($envKeyId) !== '') {
                $candidate = trim($envKeyId);
            } else {
                $extConfig = $this->readExtensionEncryptionConfig();
                if (isset($extConfig['keyId']) && is_string($extConfig['keyId']) && trim($extConfig['keyId']) !== '') {
                    $candidate = trim($extConfig['keyId']);
                }
            }
        }

        if ($candidate === null) {
            return null;
        }

        $sanitized = str_replace(':', '-', $candidate);
        return $sanitized !== '' ? $sanitized : null;
    }

    /**
     * @return list<string>
     */
    private function resolveCandidateSecrets(?string $payloadKeyId): array
    {
        $activeSecret = $this->resolveActiveKeySecret();
        $activeKeyId = $this->resolveActiveKeyId();
        $previousKeys = $this->resolvePreviousKeys();

        $candidates = [];

        if ($payloadKeyId !== null) {
            if ($activeKeyId !== null && $payloadKeyId === $activeKeyId) {
                $candidates[] = $activeSecret;
            }
            if (isset($previousKeys[$payloadKeyId])) {
                $candidates[] = $previousKeys[$payloadKeyId];
            }
        }

        $candidates[] = $activeSecret;

        $typo3Key = $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? '';
        if (is_string($typo3Key) && $typo3Key !== '') {
            $candidates[] = $typo3Key;
        }

        foreach ($previousKeys as $secret) {
            $candidates[] = $secret;
        }

        return array_values(array_unique($candidates));
    }

    /**
     * @return array<string, string>
     */
    private function resolvePreviousKeys(): array
    {
        $resolved = [];

        $extConfig = $this->readExtensionEncryptionConfig();
        $this->mergeKeyMap($resolved, $extConfig['previousKeys'] ?? null);

        $envPrev = getenv('FORMSTUDIO_ENCRYPTION_PREVIOUS_KEYS');
        if (is_string($envPrev) && trim($envPrev) !== '') {
            $this->mergeKeyMap($resolved, $envPrev);
        }

        $this->mergeKeyMap($resolved, $this->previousKeys);

        return $resolved;
    }

    /**
     * @param array<string, string> $target
     */
    private function mergeKeyMap(array &$target, mixed $source): void
    {
        if (is_string($source) && trim($source) !== '') {
            $decoded = json_decode($source, true);
            $source = is_array($decoded) ? $decoded : [];
        }

        if (!is_array($source)) {
            return;
        }

        foreach ($source as $id => $secret) {
            if (is_string($id) && trim($id) !== '' && is_string($secret) && $secret !== '') {
                $target[str_replace(':', '-', trim($id))] = $secret;
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readExtensionEncryptionConfig(): array
    {
        $extConfig = $this->extensionConfiguration;
        if ($extConfig === null) {
            try {
                $extConfig = GeneralUtility::makeInstance(ExtensionConfiguration::class);
            } catch (\Throwable) {
                return [];
            }
        }

        try {
            $config = $extConfig->get('formstudio');
            if (is_array($config) && is_array($config['encryption'] ?? null)) {
                return $config['encryption'];
            }
        } catch (\Throwable) {
            // Extension configuration may be uninitialized in isolated unit tests
        }

        return [];
    }
}
