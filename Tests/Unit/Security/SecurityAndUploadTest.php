<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Unit\Security;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rzt\Formstudio\Security\AltchaService;
use Rzt\Formstudio\Security\PayloadCryptoService;
use Rzt\Formstudio\Security\SubmissionTokenService;
use Rzt\Formstudio\Service\FileUploadService;
use Rzt\Formstudio\Validation\Rules\AltchaRule;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Crypto\HashService;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Http\UploadedFile;

final class SecurityAndUploadTest extends TestCase
{
    #[Test]
    public function submissionTokenServiceEnforcesTimeBoundHmacAndCacheRateLimit(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'unit-test-encryption-key-for-time-bound-tokens-1234567890';

        // In-memory stub cache implementing FrontendInterface
        /** @var array<string, mixed> $cacheStore */
        $cacheStore = [];
        $cacheFrontend = self::createStub(FrontendInterface::class);
        $cacheFrontend->method('get')->willReturnCallback(static function (string $key) use (&$cacheStore): mixed {
            return $cacheStore[$key] ?? false;
        });
        $cacheFrontend->method('set')->willReturnCallback(static function (string $key, mixed $value) use (&$cacheStore): void {
            $cacheStore[$key] = $value;
        });

        $cacheManager = self::createStub(CacheManager::class);
        $cacheManager->method('getCache')->willReturn($cacheFrontend);

        $service = new SubmissionTokenService(new HashService(), $cacheManager);
        $baseTime = 1795000000;

        $token = $service->generateToken(7, $baseTime);
        self::assertStringStartsWith($baseTime . '.', $token);

        // Valid within TTL
        self::assertTrue($service->validateToken(7, $token, 7200, $baseTime + 120));
        // Wrong formUid
        self::assertFalse($service->validateToken(8, $token, 7200, $baseTime + 120));
        // Expired beyond TTL
        self::assertFalse($service->validateToken(7, $token, 7200, $baseTime + 7201));
        // Future skewed timestamp beyond 60s
        self::assertFalse($service->validateToken(7, $token, 7200, $baseTime - 120));
        // Forged / malformed
        self::assertFalse($service->validateToken(7, 'not-a-valid-token', 7200, $baseTime));

        // Persistent CacheManager-backed rate limiting
        $request = new ServerRequest('https://example.com/_formstudio/submit', 'POST', 'php://input', [], ['REMOTE_ADDR' => '203.0.113.10']);
        self::assertTrue($service->checkRateLimit($request, 7, 2, 60));
        self::assertTrue($service->checkRateLimit($request, 7, 2, 60));
        self::assertFalse($service->checkRateLimit($request, 7, 2, 60));
    }

    #[Test]
    public function altchaServiceAndRuleVerifyProofOfWorkAndBlockReplayAndExpiry(): void
    {
        $service = new AltchaService(null, 'altcha-unit-test-secret');
        $rule = new AltchaRule($service);
        $baseTime = 1795000000;

        self::assertTrue($rule->supports('altcha'));
        self::assertFalse($rule->supports('required'));

        $challenge = $service->createChallenge(2000, 300, $baseTime);
        self::assertSame('SHA-256', $challenge['algorithm']);
        self::assertStringContainsString('?expires=' . ($baseTime + 300), $challenge['salt']);

        $solved = $service->solveChallenge($challenge);

        // First verification succeeds
        self::assertTrue($service->verifyPayload($solved, $baseTime + 10));
        // Replay of the exact same solved challenge MUST fail
        self::assertFalse($service->verifyPayload($solved, $baseTime + 11));

        // Expired challenge MUST fail
        $expiredChallenge = $service->createChallenge(2000, 300, $baseTime);
        $solvedExpired = $service->solveChallenge($expiredChallenge);
        self::assertFalse($service->verifyPayload($solvedExpired, $baseTime + 301));

        // Tampered payload MUST fail
        $freshChallenge = $service->createChallenge(2000, 300, $baseTime);
        $tampered = base64_encode((string)json_encode([
            'algorithm' => 'SHA-256',
            'challenge' => $freshChallenge['challenge'],
            'number' => 9999999,
            'salt' => $freshChallenge['salt'],
            'signature' => $freshChallenge['signature'],
        ], JSON_THROW_ON_ERROR));
        self::assertFalse($service->verifyPayload($tampered, $baseTime + 10));

        // AltchaRule integration check
        $validForRule = $service->solveChallenge($service->createChallenge(1000, 300));
        self::assertNull($rule->validate('security_check', $validForRule, [], ['label' => 'Bot Check']));
        self::assertNotNull($rule->validate('security_check', $validForRule, [], ['label' => 'Bot Check'])); // replay blocked
        self::assertNotNull($rule->validate('security_check', '', [], ['label' => 'Bot Check']));
    }

    #[Test]
    public function fileUploadServiceInspectsBinaryMimeEnforcesMaxSizeAndCleansUp(): void
    {
        $service = new FileUploadService(null);
        $streamFactory = new StreamFactory();

        $schema = [
            [
                '$formkit' => 'file',
                'name' => 'documents',
                'label' => 'Supporting Document',
                'validation' => 'mime:application/pdf,image/png',
                'maxSize' => 2048,
            ],
        ];

        // 1. Spoofed shell script disguised as PDF must be rejected via finfo binary inspection
        $spoofedStream = $streamFactory->createStream("#!/bin/sh\necho hacked\n");
        $spoofedFile = new UploadedFile($spoofedStream, $spoofedStream->getSize() ?? 0, UPLOAD_ERR_OK, 'invoice.pdf', 'application/pdf');

        $spoofResult = $service->prepareUploadedFiles($schema, [], ['files' => ['documents' => [$spoofedFile]]]);
        self::assertArrayHasKey('documents', $spoofResult['errors']);
        self::assertStringContainsString('invalid MIME type', $spoofResult['errors']['documents'][0]);
        self::assertSame([], $spoofResult['staged']);

        // 2. Oversized PDF (> 2048 bytes) must be rejected
        $bigPdfContent = "%PDF-1.4\n" . str_repeat('A', 3000) . "\n%%EOF";
        $bigStream = $streamFactory->createStream($bigPdfContent);
        $bigFile = new UploadedFile($bigStream, $bigStream->getSize() ?? 0, UPLOAD_ERR_OK, 'large.pdf', 'application/pdf');

        $bigResult = $service->prepareUploadedFiles($schema, [], ['files' => ['documents' => [$bigFile]]]);
        self::assertArrayHasKey('documents', $bigResult['errors']);
        self::assertStringContainsString('exceeds the maximum allowed size', $bigResult['errors']['documents'][0]);

        // 3. Valid PDF passes finfo inspection, stages cleanly, and cleans up on demand
        $validPdf = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF\n";
        $validStream = $streamFactory->createStream($validPdf);
        $validFile = new UploadedFile($validStream, $validStream->getSize() ?? 0, UPLOAD_ERR_OK, '../safe report.pdf', 'application/octet-stream');

        $validResult = $service->prepareUploadedFiles($schema, [], ['files' => ['documents' => [$validFile]]]);
        self::assertSame([], $validResult['errors']);
        self::assertCount(1, $validResult['staged']);
        self::assertSame('safe_report.pdf', $validResult['staged'][0]['name']);
        self::assertSame('application/pdf', $validResult['staged'][0]['mime']);
        $tmpPath = $validResult['staged'][0]['tmpPath'];
        self::assertFileExists($tmpPath);

        $service->cleanupStagedFiles($validResult['staged']);
        self::assertFileDoesNotExist($tmpPath);
    }

    #[Test]
    public function payloadCryptoServiceEncryptsDecryptsAndDetectsTampering(): void
    {
        $crypto = new PayloadCryptoService('test-master-secret-key-aes-256-gcm');

        // Legacy plaintext JSON passes through transparently
        $legacy = '{"name":"Legacy User"}';
        self::assertFalse($crypto->isEncrypted($legacy));
        self::assertSame(['name' => 'Legacy User'], $crypto->decodeStoredPayload($legacy));

        // Authenticated AES-256-GCM encryption round-trip
        $plaintext = '{"full_name":"Ada Lovelace","email":"ada@example.org"}';
        $encrypted = $crypto->encrypt($plaintext);

        self::assertTrue($crypto->isEncrypted($encrypted));
        self::assertStringStartsWith('fkenc:v1:', $encrypted);
        self::assertStringNotContainsString('Ada Lovelace', $encrypted);
        self::assertSame($plaintext, $crypto->decrypt($encrypted));
        self::assertSame(
            ['full_name' => 'Ada Lovelace', 'email' => 'ada@example.org'],
            $crypto->decodeStoredPayload($encrypted)
        );

        // Tampering with ciphertext must fail GCM authentication
        $tampered = substr($encrypted, 0, -4) . 'AAAA';
        $this->expectException(\RuntimeException::class);
        $crypto->decrypt($tampered);
    }
}
