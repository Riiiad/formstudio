<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Unit\Security;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rzt\Formstudio\Security\AltchaService;
use Rzt\Formstudio\Security\PayloadCryptoService;
use Rzt\Formstudio\Security\SchemaSanitizer;
use Rzt\Formstudio\Security\SubmissionTokenService;
use Rzt\Formstudio\Service\FileUploadService;
use Rzt\Formstudio\Validation\Rules\FileMimeRule;
use Rzt\Formstudio\Validation\SchemaValidator;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Crypto\HashService;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Http\UploadedFile;

final class Phase0SecurityTest extends TestCase
{
    #[Test]
    public function schemaSanitizerBlocksXssConstructsWhilePreservingSafeNoticeHtml(): void
    {
        $sanitizer = new SchemaSanitizer();

        $malicious = [
            ['$el' => 'script', 'children' => 'alert(1)'],
            ['$cmp' => 'EvilComponent'],
            [
                '$formkit' => 'text',
                'name' => 'full_name',
                'label' => 'Full Name',
                'sectionsSchema' => ['label' => ['attrs' => ['innerHTML' => '<img src=x onerror=alert(1)>']]],
                'sections-schema' => ['outer' => ['attrs' => ['onclick' => 'alert(1)']]],
                'innerHTML' => '<script>alert(1)</script>',
                'onclick' => 'alert(1)',
                'onValue' => 'yes',
                'attrs' => [
                    'aria-label' => 'Your Name',
                    'onclick' => 'alert(2)',
                    'style' => 'background:url(javascript:alert(3))',
                    'data-track' => 'ok',
                ],
            ],
            [
                '$formkit' => 'html',
                'name' => 'notice',
                'innerHtml' => '<p>Read <a href="/privacy" target="_blank">Privacy</a> & <a href="javascript:alert(1)">Bad</a> & <a href="//evil.com">ProtoRel</a></p><script>alert(9)</script>',
            ],
            [
                '$formkit' => 'checkbox',
                'name' => 'consent',
                'label' => 'Consent',
                'labelHtml' => 'Accept <a href="https://example.org/terms">Terms</a><img src=x onerror=alert(1)>',
            ],
        ];

        $issues = $sanitizer->findDisallowedConstructs($malicious);
        self::assertNotEmpty($issues);

        $cleaned = $sanitizer->sanitizeSchema($malicious);
        self::assertCount(3, $cleaned);

        // Text node stripped of forbidden keys and dangerous attrs, keeping safe aria/data/onValue
        self::assertSame('text', $cleaned[0]['$formkit']);
        self::assertArrayNotHasKey('sectionsSchema', $cleaned[0]);
        self::assertArrayNotHasKey('sections-schema', $cleaned[0]);
        self::assertArrayNotHasKey('innerHTML', $cleaned[0]);
        self::assertArrayNotHasKey('onclick', $cleaned[0]);
        self::assertSame('yes', $cleaned[0]['onValue']);
        self::assertSame(['aria-label' => 'Your Name', 'data-track' => 'ok'], $cleaned[0]['attrs']);

        // Notice HTML block preserves innerHtml while stripping <script>, javascript:, and //evil.com
        self::assertSame('html', $cleaned[1]['$formkit']);
        self::assertArrayHasKey('innerHtml', $cleaned[1]);
        self::assertStringContainsString('href="/privacy"', $cleaned[1]['innerHtml']);
        self::assertStringNotContainsString('<script>', $cleaned[1]['innerHtml']);
        self::assertStringNotContainsString('javascript:', $cleaned[1]['innerHtml']);
        self::assertStringNotContainsString('//evil.com', $cleaned[1]['innerHtml']);

        // Valid notice block with innerHtml MUST NOT be flagged by findDisallowedConstructs
        self::assertSame([], $sanitizer->findDisallowedConstructs([$cleaned[1]]));

        // Checkbox inline HTML strips <img> while preserving https link
        self::assertStringContainsString('href="https://example.org/terms"', $cleaned[2]['labelHtml']);
        self::assertStringNotContainsString('<img', $cleaned[2]['labelHtml']);
        self::assertStringNotContainsString('onerror', $cleaned[2]['labelHtml']);

        // Redirect URL validator
        self::assertTrue($sanitizer->isSafeRedirectUrl('/thank-you'));
        self::assertTrue($sanitizer->isSafeRedirectUrl('t3://page?uid=12'));
        self::assertTrue($sanitizer->isSafeRedirectUrl('https://example.org/done'));
        self::assertFalse($sanitizer->isSafeRedirectUrl('javascript:alert(1)'));
        self::assertFalse($sanitizer->isSafeRedirectUrl('data:text/html,xss'));
        self::assertFalse($sanitizer->isSafeRedirectUrl('//evil.com/phish'));
        self::assertFalse($sanitizer->isSafeRedirectUrl('/\\evil.com/phish'));
        self::assertFalse($sanitizer->isSafeRedirectUrl("/ok\r\nLocation: https://evil.com"));
    }

    #[Test]
    public function altchaAndPayloadCryptoFailClosedWhenEncryptionKeyIsMissing(): void
    {
        $previous = $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? null;
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = '';

        try {
            $altcha = new AltchaService();
            try {
                $altcha->createChallenge();
                self::fail('Expected AltchaService to fail closed when encryptionKey is empty.');
            } catch (\RuntimeException $e) {
                self::assertSame(1793200002, $e->getCode());
            }

            $crypto = new PayloadCryptoService();
            try {
                $crypto->encrypt('{"secret":"data"}');
                self::fail('Expected PayloadCryptoService to fail closed when encryptionKey is empty.');
            } catch (\RuntimeException $e) {
                self::assertSame(1793210004, $e->getCode());
            }
        } finally {
            $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = $previous;
        }
    }

    #[Test]
    public function altchaSupportsNonConsumingVerificationBeforeAtomicConsumption(): void
    {
        $service = new AltchaService(null, 'two-phase-altcha-secret');
        $solved = $service->solveChallenge($service->createChallenge(1000, 300));

        // Non-consuming verification can be called repeatedly (e.g. while another field fails 422)
        self::assertTrue($service->verifyPayload($solved, null, false));
        self::assertTrue($service->verifyPayload($solved, null, false));

        // Atomic consumption succeeds once, then blocks both verify and consume replays
        self::assertTrue($service->consumePayload($solved));
        self::assertFalse($service->verifyPayload($solved, null, false));
        self::assertFalse($service->consumePayload($solved));
    }

    #[Test]
    public function submissionTokenServiceUsesNormalizedParamsClientIpForRateLimiting(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'unit-test-rate-limit-proxy-key-1234567890';

        /** @var array<string, mixed> $store */
        $store = [];
        $cache = self::createStub(FrontendInterface::class);
        $cache->method('get')->willReturnCallback(static function (string $k) use (&$store): mixed {
            return $store[$k] ?? false;
        });
        $cache->method('set')->willReturnCallback(static function (string $k, mixed $v) use (&$store): void {
            $store[$k] = $v;
        });
        $cacheManager = self::createStub(CacheManager::class);
        $cacheManager->method('getCache')->willReturn($cache);

        $service = new SubmissionTokenService(new HashService(), $cacheManager);

        $npUserA = self::createStub(NormalizedParams::class);
        $npUserA->method('getRemoteAddress')->willReturn('198.51.100.1');
        $npUserB = self::createStub(NormalizedParams::class);
        $npUserB->method('getRemoteAddress')->willReturn('198.51.100.2');

        // Same proxy REMOTE_ADDR, different NormalizedParams client IPs must get separate buckets
        $reqA = (new ServerRequest('https://example.org/_formstudio/submit', 'POST', 'php://input', [], ['REMOTE_ADDR' => '10.0.0.1']))
            ->withAttribute('normalizedParams', $npUserA);
        $reqB = (new ServerRequest('https://example.org/_formstudio/submit', 'POST', 'php://input', [], ['REMOTE_ADDR' => '10.0.0.1']))
            ->withAttribute('normalizedParams', $npUserB);

        self::assertTrue($service->checkRateLimit($reqA, 1, 1, 60));
        self::assertFalse($service->checkRateLimit($reqA, 1, 1, 60));
        self::assertTrue($service->checkRateLimit($reqB, 1, 1, 60));
    }

    #[Test]
    public function fileMimeRuleAndUploadServiceBlockForgedPathsDeniedMimesPolyglotExtensionsAndFileFlood(): void
    {
        // 1. FileMimeRule rejects arbitrary local tmp_name oracle attempts
        $mimeRule = new FileMimeRule();
        $oracleErr = $mimeRule->validate('resume', [['tmp_name' => '/etc/passwd', 'mime' => 'text/plain']], ['text/plain'], ['label' => 'Resume']);
        self::assertNotNull($oracleErr);

        // 2. FileUploadService strips forged JSON file payload, blocks denied MIMEs/extensions & file count floods
        $uploadService = new FileUploadService(null);
        $streamFactory = new StreamFactory();
        $schema = [
            [
                '$formkit' => 'file',
                'name' => 'attachment',
                'label' => 'Attachment',
                // Even if an editor erroneously allows image/svg+xml, server hard denylist must block it
                'validation' => 'mime:application/pdf,image/svg+xml',
                'maxSize' => 4096,
            ],
        ];

        // Forged JSON payload without real upload is stripped completely
        $stripped = $uploadService->prepareUploadedFiles(
            $schema,
            ['attachment' => [['tmp_name' => '/etc/passwd', 'name' => 'pwn.pdf', 'mime' => 'application/pdf']]],
            []
        );
        self::assertArrayNotHasKey('attachment', $stripped['payload']);

        // Polyglot PDF bytes with .php extension must be rejected by extension denylist
        $polyglotStream = $streamFactory->createStream("%PDF-1.4\n<?php echo 1; ?>\n%%EOF\n");
        $polyglotFile = new UploadedFile($polyglotStream, $polyglotStream->getSize() ?? 0, UPLOAD_ERR_OK, 'shell.php', 'application/pdf');
        $polyglotRes = $uploadService->prepareUploadedFiles($schema, [], ['files' => ['attachment' => [$polyglotFile]]]);
        self::assertArrayHasKey('attachment', $polyglotRes['errors']);
        self::assertSame([], $polyglotRes['staged']);

        // SVG upload must be rejected by hard MIME denylist even though schema listed image/svg+xml
        $svgStream = $streamFactory->createStream('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $svgFile = new UploadedFile($svgStream, $svgStream->getSize() ?? 0, UPLOAD_ERR_OK, 'icon.svg', 'image/svg+xml');
        $svgRes = $uploadService->prepareUploadedFiles($schema, [], ['files' => ['attachment' => [$svgFile]]]);
        self::assertArrayHasKey('attachment', $svgRes['errors']);
        self::assertSame([], $svgRes['staged']);

        // Uploading more than MAX_FILES_PER_FIELD files must be rejected
        $manyFiles = [];
        for ($i = 0; $i < FileUploadService::MAX_FILES_PER_FIELD + 1; $i++) {
            $s = $streamFactory->createStream("%PDF-1.4\n%%EOF\n");
            $manyFiles[] = new UploadedFile($s, $s->getSize() ?? 0, UPLOAD_ERR_OK, 'doc_' . $i . '.pdf', 'application/pdf');
        }
        $floodRes = $uploadService->prepareUploadedFiles($schema, [], ['files' => ['attachment' => $manyFiles]]);
        self::assertArrayHasKey('attachment', $floodRes['errors']);
        self::assertStringContainsString('Too many files', $floodRes['errors']['attachment'][0]);
    }

    #[Test]
    public function schemaValidatorSupportsMultiStepRegexCommasAlternationAndPayloadFiltering(): void
    {
        $validator = new SchemaValidator();

        $schema = [
            [
                '$formkit' => 'multi-step',
                'name' => 'wizard',
                'children' => [
                    [
                        '$formkit' => 'step',
                        'name' => 'step_1',
                        'children' => [
                            [
                                '$formkit' => 'text',
                                'name' => 'phone',
                                'label' => 'Phone',
                                'validation' => 'required|matches:/^[0-9+\-\s()]{6,20}$/',
                            ],
                            [
                                '$formkit' => 'text',
                                'name' => 'code',
                                'label' => 'Code',
                                'validation' => 'matches:/^(EU|US)-[0-9]{2,4}$/|required',
                            ],
                        ],
                    ],
                    [
                        '$formkit' => 'step',
                        'name' => 'step_2',
                        'children' => [
                            [
                                '$formkit' => 'email',
                                'name' => 'email',
                                'label' => 'Email',
                                'validation' => 'required|email',
                            ],
                            [
                                '$formkit' => 'text',
                                'name' => 'secret_note',
                                'label' => 'Secret Note',
                                'if' => "\$value.wizard.step_1.code === 'EU-99'",
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $validPayload = [
            'wizard' => [
                'step_1' => [
                    'phone' => '+49 170 1234567',
                    'code' => 'US-42',
                ],
                'step_2' => [
                    'email' => 'ada@example.org',
                    'secret_note' => 'should be stripped because condition is false',
                    'injected_nested' => 'evil',
                ],
                '__confirmation_review' => ['__summary_view' => null],
            ],
            'injected_root' => 'evil',
        ];

        $validResult = $validator->validate($schema, $validPayload);
        self::assertTrue($validResult->isValid(), 'Errors: ' . json_encode($validResult->getErrors()));

        // Invalid multi-step fields report exact nested dot paths
        $invalidResult = $validator->validate($schema, [
            'wizard' => [
                'step_1' => [
                    'phone' => '123',
                    'code' => 'INVALID',
                ],
                'step_2' => [
                    'email' => 'not-an-email',
                ],
            ],
        ]);
        self::assertFalse($invalidResult->isValid());
        self::assertArrayHasKey('wizard.step_1.phone', $invalidResult->getErrors());
        self::assertArrayHasKey('wizard.step_1.code', $invalidResult->getErrors());
        self::assertArrayHasKey('wizard.step_2.email', $invalidResult->getErrors());

        // Payload filtering strips injected keys, __confirmation_review, and inactive conditional fields
        $filtered = $validator->filterPayloadToSchema($schema, $validPayload);
        self::assertSame([
            'wizard' => [
                'step_1' => [
                    'phone' => '+49 170 1234567',
                    'code' => 'US-42',
                ],
                'step_2' => [
                    'email' => 'ada@example.org',
                ],
            ],
        ], $filtered);

        // Condition fail-closed vs strict ===
        self::assertFalse($validator->evaluateCondition('$value.items.includes("x")', [], [], true));
        self::assertFalse($validator->evaluateCondition('$value.count === 0', ['count' => '0'], [], true));
        self::assertTrue($validator->evaluateCondition('$value.count == 0', ['count' => '0'], [], true));
    }
}
