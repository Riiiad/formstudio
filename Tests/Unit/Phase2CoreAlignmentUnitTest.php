<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rzt\Formstudio\Configuration\FormstudioSettingsService;
use Rzt\Formstudio\Finisher\DownloadFinisher;
use Rzt\Formstudio\Finisher\WebhookFinisher;
use Rzt\Formstudio\FormDefinition\FileFormProvider;
use Rzt\Formstudio\FormDefinition\FormDefinitionRegistry;
use Rzt\Formstudio\Security\PayloadCryptoService;
use Rzt\Formstudio\Security\SchemaSanitizer;
use Rzt\Formstudio\Security\SignedDownloadService;
use Rzt\Formstudio\Service\OverrideParserService;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Crypto\HashService;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Site\Entity\SiteSettings;

final class Phase2CoreAlignmentUnitTest extends TestCase
{
    #[Test]
    public function payloadCryptoServiceSupportsV2KeyRotationAndLegacyV1Decryption(): void
    {
        $oldKey = 'legacy-secret-key-2025-abcdef123456';
        $newKey = 'rotated-secret-key-2026-xyz987654321';

        // 1. Legacy v1 payload created with old unnamed key
        $legacyCrypto = new PayloadCryptoService($oldKey);
        $v1Cipher = $legacyCrypto->encrypt('{"email":"legacy@example.org"}');
        self::assertStringStartsWith('fkenc:v1:', $v1Cipher);
        self::assertTrue($legacyCrypto->isEncrypted($v1Cipher));

        // 2. Previous v2 payload created with keyId k2025
        $k2025Crypto = new PayloadCryptoService($oldKey, 'k2025');
        $v2OldCipher = $k2025Crypto->encrypt('{"email":"oldv2@example.org"}');
        self::assertStringStartsWith('fkenc:v2:k2025:', $v2OldCipher);

        // 3. New rotated key k2026 with previousKeys map decrypts v1, old v2, and new v2 + reencrypts cleanly
        $rotatedCrypto = new PayloadCryptoService($newKey, 'k2026', ['k2025' => $oldKey]);
        $v2NewCipher = $rotatedCrypto->encrypt('{"email":"new@example.org"}');
        self::assertStringStartsWith('fkenc:v2:k2026:', $v2NewCipher);
        self::assertTrue($rotatedCrypto->isEncrypted($v2NewCipher));

        self::assertSame('{"email":"legacy@example.org"}', $rotatedCrypto->decrypt($v1Cipher));
        self::assertSame('{"email":"oldv2@example.org"}', $rotatedCrypto->decrypt($v2OldCipher));
        self::assertSame('{"email":"new@example.org"}', $rotatedCrypto->decrypt($v2NewCipher));

        $reencrypted = $rotatedCrypto->reencrypt($v1Cipher);
        self::assertStringStartsWith('fkenc:v2:k2026:', $reencrypted);
        self::assertSame('{"email":"legacy@example.org"}', $rotatedCrypto->decrypt($reencrypted));
    }

    #[Test]
    public function signedDownloadServiceAndDownloadFinisherGatePrivateFalFiles(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'phase2-signed-download-test-key-1234567890';
        $signedService = new SignedDownloadService(new HashService());

        $now = 1700000000;
        $url = $signedService->createSignedDownloadUrl(42, '/de', 600, $now);
        self::assertStringStartsWith('/de/_formstudio/download?file=42&exp=1700000600&sig=', $url);

        parse_str((string)parse_url($url, PHP_URL_QUERY), $params);
        $sig = is_string($params['sig'] ?? null) ? $params['sig'] : '';

        // Valid before expiry
        self::assertTrue($signedService->validateDownloadSignature(42, 1700000600, $sig, $now + 100));
        // Rejected when expired
        self::assertFalse($signedService->validateDownloadSignature(42, 1700000600, $sig, $now + 601));
        // Rejected when file UID is tampered
        self::assertFalse($signedService->validateDownloadSignature(43, 1700000600, $sig, $now + 100));
        // Rejected when signature is tampered
        self::assertFalse($signedService->validateDownloadSignature(42, 1700000600, $sig . 'x', $now + 100));

        // DownloadFinisher serves private FAL file via signed URL (not raw public URL)
        $privateStorage = self::createStub(ResourceStorage::class);
        $privateStorage->method('isPublic')->willReturn(false);

        $privateFile = self::createStub(File::class);
        $privateFile->method('exists')->willReturn(true);
        $privateFile->method('getStorage')->willReturn($privateStorage);
        $privateFile->method('getName')->willReturn('whitepaper-gated.pdf');

        $resourceFactory = self::createStub(ResourceFactory::class);
        $resourceFactory->method('getFileObject')->willReturn($privateFile);

        $finisher = new DownloadFinisher(
            resourceFactory: $resourceFactory,
            schemaSanitizer: new SchemaSanitizer(),
            signedDownloadService: $signedService,
        );

        $deLanguage = new SiteLanguage(1, 'de-DE', new Uri('/de/'), ['title' => 'Deutsch']);
        $request = (new ServerRequest('https://example.org/de/_formstudio/submit', 'POST'))
            ->withAttribute('language', $deLanguage);

        $result = $finisher->execute(
            ['type' => 'download', 'fileUrl' => 't3://file?uid=42'],
            ['title' => 'Whitepaper', '_locale' => 'de'],
            [],
            $request
        );

        self::assertTrue($result['ready']);
        self::assertStringStartsWith('/de/_formstudio/download?file=42&exp=', $result['download']['url']);
        self::assertSame('whitepaper-gated.pdf', $result['download']['fileName']);

        // Without SignedDownloadService, private FAL file fails closed
        $finisherWithoutSigner = new DownloadFinisher(resourceFactory: $resourceFactory);
        $denied = $finisherWithoutSigner->execute(
            ['type' => 'download', 'fileUrl' => 't3://file?uid=42'],
            ['title' => 'Whitepaper'],
            [],
            $request
        );
        self::assertFalse($denied['ready']);
    }

    #[Test]
    public function overrideParserParsesBothFlexFormXmlAndLegacyJson(): void
    {
        $parser = new OverrideParserService();

        // 1. Legacy JSON overrides remain backward-compatible
        $jsonResult = $parser->parse('{"email":{"recipientAddress":"sales@example.org"},"floatingLabels":true}');
        self::assertSame('sales@example.org', $jsonResult['email']['recipientAddress']);
        self::assertTrue($jsonResult['floatingLabels']);

        // 2. Structured TYPO3 FlexForm XML overrides
        $flexXml = <<<'XML'
<?xml version="1.0" encoding="utf-8" standalone="yes" ?>
<T3FlexForms>
    <data>
        <sheet index="sGeneral">
            <language index="lDEF">
                <field index="settings.general.thankYouHtml">
                    <value index="vDEF">&lt;p&gt;Thank you!&lt;/p&gt;</value>
                </field>
                <field index="settings.general.floatingLabels">
                    <value index="vDEF">1</value>
                </field>
                <field index="settings.general.translationFile">
                    <value index="vDEF">EXT:site/Resources/Private/Language/form.xlf</value>
                </field>
                <field index="settings.general.formIdentifier">
                    <value index="vDEF">newsletter-signup</value>
                </field>
            </language>
        </sheet>
        <sheet index="sEmail">
            <language index="lDEF">
                <field index="settings.email.recipientAddress">
                    <value index="vDEF">support@example.org</value>
                </field>
                <field index="settings.email.subject">
                    <value index="vDEF">Custom Subject</value>
                </field>
            </language>
        </sheet>
        <sheet index="sDatabase">
            <language index="lDEF">
                <field index="settings.database.storagePid">
                    <value index="vDEF">pages_42</value>
                </field>
            </language>
        </sheet>
        <sheet index="sRedirect">
            <language index="lDEF">
                <field index="settings.redirect.target">
                    <value index="vDEF">t3://page?uid=99</value>
                </field>
            </language>
        </sheet>
        <sheet index="sDownload">
            <language index="lDEF">
                <field index="settings.download.fileUrl">
                    <value index="vDEF">t3://file?uid=7</value>
                </field>
                <field index="settings.download.buttonLabel">
                    <value index="vDEF">Get PDF</value>
                </field>
            </language>
        </sheet>
    </data>
</T3FlexForms>
XML;

        $flexResult = $parser->parse($flexXml);
        self::assertSame('<p>Thank you!</p>', $flexResult['thankYouHtml']);
        self::assertTrue($flexResult['floatingLabels']);
        self::assertSame('EXT:site/Resources/Private/Language/form.xlf', $flexResult['translationFile']);
        self::assertSame('newsletter-signup', $flexResult['formIdentifier']);
        self::assertSame('support@example.org', $flexResult['email']['recipientAddress']);
        self::assertSame('Custom Subject', $flexResult['email']['subject']);
        self::assertSame(42, $flexResult['database']['storagePid']);
        self::assertSame('t3://page?uid=99', $flexResult['redirect']['target']);
        self::assertSame('t3://file?uid=7', $flexResult['download']['fileUrl']);
        self::assertSame('Get PDF', $flexResult['download']['buttonLabel']);
    }

    #[Test]
    public function fileFormProviderLoadsAndSanitizesGitOpsFormsAndPublishesValidJsonSchemaContract(): void
    {
        // Verify formal JSON Schema Draft 2020-12 file exists and is valid JSON
        $schemaContractPath = dirname(__DIR__, 2) . '/Resources/Private/Schema/formstudio-form.schema.json';
        self::assertFileExists($schemaContractPath);
        $contract = json_decode((string)file_get_contents($schemaContractPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('https://json-schema.org/draft/2020-12/schema', $contract['$schema']);
        self::assertArrayHasKey('schema', $contract['properties']);
        self::assertArrayHasKey('finishers', $contract['properties']);
        self::assertArrayHasKey('styling', $contract['properties']);
        self::assertArrayHasKey('translations', $contract['properties']);
        self::assertArrayHasKey('overrides', $contract['properties']);

        // Create temporary .formstudio.json directory
        $tmpDir = sys_get_temp_dir() . '/formkit_file_provider_' . bin2hex(random_bytes(4));
        mkdir($tmpDir, 0775, true);
        $formFile = $tmpDir . '/contact.formstudio.json';
        file_put_contents($formFile, json_encode([
            'title' => 'GitOps Contact',
            'identifier' => 'gitops-contact',
            'schema' => [
                ['$el' => 'script', 'children' => 'alert(1)'],
                ['$formkit' => 'email', 'name' => 'email', 'label' => 'Email', 'validation' => 'required|email'],
            ],
            'finishers' => [
                ['type' => 'database', 'retentionDays' => 30],
            ],
            'styling' => ['submitLabel' => 'Send Now'],
        ], JSON_THROW_ON_ERROR));

        try {
            $provider = new FileFormProvider(
                schemaSanitizer: new SchemaSanitizer(),
                extraPaths: [$tmpDir, $tmpDir . '/../escape'],
            );
            $registry = new FormDefinitionRegistry([$provider]);

            $all = $registry->findAll();
            self::assertCount(1, $all);
            self::assertSame('file', $all[0]['source']);
            self::assertTrue($all[0]['readOnly']);
            self::assertSame('gitops-contact', $all[0]['identifier']);
            self::assertSame('GitOps Contact', $all[0]['title']);

            // Malicious $el script node was stripped by SchemaSanitizer
            $decodedSchema = json_decode((string)$all[0]['schema_json'], true, 512, JSON_THROW_ON_ERROR);
            self::assertCount(1, $decodedSchema);
            self::assertSame('email', $decodedSchema[0]['$formkit']);

            $found = $registry->findByIdentifier('gitops-contact');
            self::assertNotNull($found);
            self::assertSame('GitOps Contact', $found['title']);
        } finally {
            @unlink($formFile);
            @rmdir($tmpDir);
        }
    }

    #[Test]
    public function settingsServiceResolvesSiteSettingsOverExtensionConfigAndWebhookEnforcesAllowedHosts(): void
    {
        $extConf = self::createStub(ExtensionConfiguration::class);
        $extConf->method('get')->willReturn([
            'security' => [
                'rateLimitMax' => 25,
                'webhookAllowedHosts' => ['hooks.example.org'],
            ],
        ]);
        $settingsService = new FormstudioSettingsService($extConf);

        // Without request, reads ExtensionConfiguration
        self::assertSame(25, $settingsService->getSecurityConfig()['rateLimitMax']);
        self::assertSame(['hooks.example.org'], $settingsService->getSecurityConfig()['webhookAllowedHosts']);

        // With Site Settings on request, Site Settings win over ExtensionConfiguration
        $siteSettings = SiteSettings::createFromSettingsTree([
            'formstudio' => [
                'security' => [
                    'rateLimitMax' => 50,
                    'webhookAllowedHosts' => ['trusted.partner.org'],
                ],
            ],
        ]);
        $site = self::createStub(Site::class);
        $site->method('getSettings')->willReturn($siteSettings);
        $request = (new ServerRequest('https://example.org/_formstudio/submit', 'POST'))
            ->withAttribute('site', $site);

        self::assertSame(50, $settingsService->getSecurityConfig($request)['rateLimitMax']);
        self::assertSame(['trusted.partner.org'], $settingsService->getSecurityConfig($request)['webhookAllowedHosts']);

        // WebhookFinisher enforces Site Settings webhookAllowedHosts allowlist
        $requestFactory = self::createStub(RequestFactory::class);
        $requestFactory->method('request')->willReturn(new Response('php://temp', 200));
        $webhook = new WebhookFinisher(
            requestFactory: $requestFactory,
            dnsResolver: static fn(string $host): array => ['93.184.216.34'],
            settingsService: $settingsService,
        );

        $blocked = $webhook->execute(
            ['type' => 'webhook', 'url' => 'https://untrusted.other.org/hook'],
            ['uid' => 1, 'identifier' => 'test'],
            ['name' => 'Ada'],
            $request
        );
        self::assertFalse($blocked['dispatched']);
        self::assertStringContainsString('allowlist', (string)($blocked['reason'] ?? ''));

        $allowed = $webhook->execute(
            ['type' => 'webhook', 'url' => 'https://api.trusted.partner.org/hook'],
            ['uid' => 1, 'identifier' => 'test'],
            ['name' => 'Ada'],
            $request
        );
        self::assertTrue($allowed['dispatched']);
    }
}
