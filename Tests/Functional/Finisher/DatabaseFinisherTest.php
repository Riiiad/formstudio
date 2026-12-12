<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Functional\Finisher;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;
use Rzt\Formstudio\Domain\Repository\FormRepository;
use Rzt\Formstudio\Finisher\DatabaseFinisher;
use Rzt\Formstudio\Security\PayloadCryptoService;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;

final class DatabaseFinisherTest extends AbstractFinisherTestCase
{
    private const TABLE = 'tx_formstudio_domain_model_submission';

    #[Test]
    public function storesSubmissionAsPlainJsonWithDefaultsAndReportsTheResult(): void
    {
        $result = $this->createFinisher()->execute(
            ['type' => 'database'],
            ['uid' => 5, 'pid' => 3],
            ['name' => 'Ada', 'age' => 36, 'newsletter' => true],
            $this->request()
        );

        self::assertTrue($result['stored']);
        self::assertFalse($result['encrypted']);
        self::assertSame(30, $result['retentionDays']);
        self::assertSame(3, $result['storagePid']);

        $row = $this->fetchRow((int)$result['submissionUid']);
        self::assertSame(5, (int)$row['form']);
        self::assertSame(3, (int)$row['pid']);
        self::assertSame(
            ['name' => 'Ada', 'age' => 36, 'newsletter' => true],
            json_decode((string)$row['payload_json'], true, 512, JSON_THROW_ON_ERROR)
        );
        self::assertFalse($this->get(PayloadCryptoService::class)->isEncrypted((string)$row['payload_json']));
    }

    #[Test]
    public function configuredStoragePidWinsInAllSupportedNotations(): void
    {
        foreach ([[120, 120], ['121', 121], ['t3://page?uid=122', 122], [' 123 ', 123]] as [$configured, $expectedPid]) {
            $result = $this->createFinisher()->execute(
                ['type' => 'database', 'storagePid' => $configured],
                ['uid' => 1, 'pid' => 3, '_submissionPageUid' => 35],
                ['name' => 'Ada'],
                $this->request()
            );
            self::assertSame($expectedPid, $result['storagePid']);
            self::assertSame($expectedPid, (int)$this->fetchRow((int)$result['submissionUid'])['pid']);
        }
    }

    #[Test]
    public function storagePidFallsBackToSubmissionPageThenFormPid(): void
    {
        $withPage = $this->createFinisher()->execute(
            ['type' => 'database', 'storagePid' => 'not-a-pid'],
            ['uid' => 1, 'pid' => 3, '_submissionPageUid' => 35],
            ['name' => 'Ada'],
            $this->request()
        );
        self::assertSame(35, $withPage['storagePid']);

        $withoutPage = $this->createFinisher()->execute(
            ['type' => 'database', 'storagePid' => -5],
            ['uid' => 1, 'pid' => 3],
            ['name' => 'Ada'],
            $this->request()
        );
        self::assertSame(3, $withoutPage['storagePid']);
    }

    #[Test]
    public function encryptedPayloadIsNotStoredInPlaintextAndDecryptsBackToTheOriginal(): void
    {
        $payload = ['name' => 'Ada Lovelace', 'message' => 'Streng geheim: Müller & Söhne', 'wizard' => ['step_1' => ['email' => 'ada@example.org']]];

        $result = $this->createFinisher()->execute(
            ['type' => 'database', 'encryptPayload' => true],
            ['uid' => 1, 'pid' => 3],
            $payload,
            $this->request()
        );

        self::assertTrue($result['encrypted']);
        $stored = (string)$this->fetchRow((int)$result['submissionUid'])['payload_json'];
        $crypto = $this->get(PayloadCryptoService::class);
        self::assertTrue($crypto->isEncrypted($stored));
        self::assertStringStartsWith('fkenc:', $stored);
        self::assertStringNotContainsString('Ada Lovelace', $stored);
        self::assertStringNotContainsString('ada@example.org', $stored);
        self::assertSame($payload, $crypto->decodeStoredPayload($stored));
    }

    #[Test]
    public function encryptedPayloadUsesTheV2EnvelopeWhenAKeyIdIsConfigured(): void
    {
        $crypto = new PayloadCryptoService(null, 'key-2026');
        $finisher = new DatabaseFinisher($this->get(FormRepository::class), $crypto);

        $result = $finisher->execute(
            ['type' => 'database', 'encryptPayload' => true],
            ['uid' => 1, 'pid' => 3],
            ['name' => 'Ada'],
            $this->request()
        );

        $stored = (string)$this->fetchRow((int)$result['submissionUid'])['payload_json'];
        self::assertStringStartsWith('fkenc:v2:key-2026:', $stored);
        self::assertSame('key-2026', $crypto->getEnvelopeKeyId($stored));
        self::assertSame(['name' => 'Ada'], $crypto->decodeStoredPayload($stored));
    }

    #[Test]
    public function encryptedPayloadCannotBeDecryptedWithAnotherKey(): void
    {
        $result = $this->createFinisher()->execute(
            ['type' => 'database', 'encryptPayload' => true],
            ['uid' => 1, 'pid' => 3],
            ['name' => 'Ada'],
            $this->request()
        );
        $stored = (string)$this->fetchRow((int)$result['submissionUid'])['payload_json'];

        // The TYPO3 encryptionKey is always a decryption candidate, so rotate it as well.
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'a-completely-different-key-0123456789';

        $this->expectException(\RuntimeException::class);
        (new PayloadCryptoService('some-other-secret'))->decrypt($stored);
    }

    #[Test]
    public function retentionTtlIsSetFromRetentionDays(): void
    {
        $before = time();
        $result = $this->createFinisher()->execute(
            ['type' => 'database', 'retentionDays' => 14],
            ['uid' => 1, 'pid' => 3],
            ['name' => 'Ada'],
            $this->request()
        );
        $after = time();

        self::assertSame(14, $result['retentionDays']);
        $ttl = (int)$this->fetchRow((int)$result['submissionUid'])['retention_ttl'];
        self::assertGreaterThanOrEqual($before + 14 * 86400, $ttl);
        self::assertLessThanOrEqual($after + 14 * 86400, $ttl);
    }

    #[Test]
    public function defaultRetentionIsThirtyDaysAndZeroMeansKeepForever(): void
    {
        $default = $this->createFinisher()->execute(['type' => 'database'], ['uid' => 1, 'pid' => 3], ['a' => 'b'], $this->request());
        $ttl = (int)$this->fetchRow((int)$default['submissionUid'])['retention_ttl'];
        self::assertEqualsWithDelta(time() + 30 * 86400, $ttl, 5);

        $forever = $this->createFinisher()->execute(['type' => 'database', 'retentionDays' => 0], ['uid' => 1, 'pid' => 3], ['a' => 'b'], $this->request());
        self::assertSame(0, (int)$this->fetchRow((int)$forever['submissionUid'])['retention_ttl']);
    }

    #[Test]
    public function ipIsStoredOnlyAsSaltedHashAndNeverAsRawAddress(): void
    {
        $result = $this->createFinisher()->execute(
            ['type' => 'database'],
            ['uid' => 1, 'pid' => 3],
            ['name' => 'Ada'],
            $this->request('203.0.113.77')
        );

        $row = $this->fetchRow((int)$result['submissionUid']);
        self::assertSame(hash('sha256', '203.0.113.77:' . self::ENCRYPTION_KEY), $row['ip_hash']);
        self::assertStringNotContainsString('203.0.113.77', (string)json_encode($row));
    }

    #[Test]
    public function ipHashFallsBackToServerParamsWithoutNormalizedParamsAndDiffersPerAddress(): void
    {
        $plain = static fn(string $ip): ServerRequestInterface => new ServerRequest('https://example.org/', 'POST', 'php://input', [], ['REMOTE_ADDR' => $ip]);
        $first = $this->createFinisher()->execute(['type' => 'database'], ['uid' => 1, 'pid' => 3], ['a' => 'b'], $plain('198.51.100.1'));
        $second = $this->createFinisher()->execute(['type' => 'database'], ['uid' => 1, 'pid' => 3], ['a' => 'b'], $plain('198.51.100.2'));

        $hash1 = (string)$this->fetchRow((int)$first['submissionUid'])['ip_hash'];
        $hash2 = (string)$this->fetchRow((int)$second['submissionUid'])['ip_hash'];
        self::assertSame(hash('sha256', '198.51.100.1:' . self::ENCRYPTION_KEY), $hash1);
        self::assertNotSame($hash1, $hash2);
    }

    #[Test]
    public function disableIpLogStoresNoIpHashAtAll(): void
    {
        $result = $this->createFinisher()->execute(
            ['type' => 'database', 'disableIpLog' => true],
            ['uid' => 1, 'pid' => 3],
            ['name' => 'Ada'],
            $this->request('203.0.113.77')
        );

        self::assertSame('', $this->fetchRow((int)$result['submissionUid'])['ip_hash']);
    }

    #[Test]
    public function underscorePrefixedKeysAreStrippedRecursivelyAndNullBytesRemoved(): void
    {
        $result = $this->createFinisher()->execute(
            ['type' => 'database'],
            ['uid' => 1, 'pid' => 3],
            [
                'name' => "Ada\0Lovelace",
                '_csrfToken' => 'secret-token',
                '_uploadedFiles' => [['localPath' => '/tmp/x']],
                'group' => ['city' => 'London', '_internal' => 'hidden', 'deep' => ['_x' => 1, 'ok' => 2]],
                'list' => ['a', 'b'],
            ],
            $this->request()
        );

        $stored = json_decode((string)$this->fetchRow((int)$result['submissionUid'])['payload_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(
            ['name' => 'AdaLovelace', 'group' => ['city' => 'London', 'deep' => ['ok' => 2]], 'list' => ['a', 'b']],
            $stored
        );
        self::assertStringNotContainsString('secret-token', (string)json_encode($stored));
    }

    #[Test]
    public function rawUtf8IsStoredWithoutHtmlEntityDoubleEncoding(): void
    {
        $message = "Müller & Söhne <b>fett</b> \"quoted\" 'single' – 日本語 😀";
        $result = $this->createFinisher()->execute(
            ['type' => 'database'],
            ['uid' => 1, 'pid' => 3],
            ['message' => $message],
            $this->request()
        );

        $stored = json_decode((string)$this->fetchRow((int)$result['submissionUid'])['payload_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($message, $stored['message']);
        self::assertStringNotContainsString('&amp;', (string)$stored['message']);
        self::assertStringNotContainsString('&lt;', (string)$stored['message']);
    }

    #[Test]
    public function injectedSecurityAndUnknownKeysNeverReachTheDatabaseViaTheSubmissionPipeline(): void
    {
        $schema = [
            ['$formkit' => 'text', 'name' => 'name', 'label' => 'Name', 'validation' => 'required'],
            ['$formkit' => 'email', 'name' => 'email', 'label' => 'Email'],
        ];
        $formUid = $this->createForm($schema, [['type' => 'database', 'retentionDays' => 7]]);
        $controller = $this->createController($this->createRunner([$this->createFinisher()]));

        $response = $this->submit($controller, $formUid, [
            'name' => 'Ada',
            'email' => 'ada@example.org',
            'altcha' => 'forged-altcha-payload',
            '__confirmation_review' => true,
            '_hp' => 'bot',
            'evil_unknown' => 'x',
        ]);

        self::assertSame(200, $response['status']);
        $row = $this->connection()->select(['*'], self::TABLE, ['form' => $formUid])->fetchAssociative();
        self::assertIsArray($row);
        self::assertSame(
            ['name' => 'Ada', 'email' => 'ada@example.org'],
            json_decode((string)$row['payload_json'], true, 512, JSON_THROW_ON_ERROR)
        );
    }

    #[Test]
    public function failsClosedWithoutEncryptionKeyWhenIpLoggingIsEnabled(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = '';
        $before = $this->countRows();

        try {
            $this->createFinisher()->execute(['type' => 'database'], ['uid' => 1, 'pid' => 3], ['a' => 'b'], $this->request());
            self::fail('Expected a RuntimeException for the missing encryption key.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('encryptionKey', $e->getMessage());
        }

        self::assertSame($before, $this->countRows(), 'Nothing may be stored when the finisher fails closed.');
    }

    #[Test]
    public function failsClosedWithoutEncryptionKeyWhenPayloadEncryptionIsEnabled(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = '';
        $before = $this->countRows();

        try {
            $this->createFinisher()->execute(
                ['type' => 'database', 'disableIpLog' => true, 'encryptPayload' => true],
                ['uid' => 1, 'pid' => 3],
                ['secret' => 'value'],
                $this->request()
            );
            self::fail('Expected a RuntimeException for the missing encryption key.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('encryptionKey', $e->getMessage());
        }

        self::assertSame($before, $this->countRows());
    }

    #[Test]
    public function runnerTurnsMissingKeyIntoAGenericFailureResult(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = '';
        $runner = $this->createRunner([$this->createFinisher()]);

        $results = $runner->run(['uid' => 1, 'pid' => 3], ['a' => 'b'], [['type' => 'database']], $this->request());

        self::assertSame(['failed' => true, 'reason' => 'Finisher execution failed'], $results['database_0']);
        self::assertSame(0, $this->countRows());
    }

    private function createFinisher(): DatabaseFinisher
    {
        return new DatabaseFinisher($this->get(FormRepository::class), $this->get(PayloadCryptoService::class));
    }

    private function request(string $remoteAddress = '198.51.100.42'): ServerRequestInterface
    {
        $request = new ServerRequest('https://example.org/_formstudio/submit', 'POST', 'php://input', [], [
            'REMOTE_ADDR' => $remoteAddress,
            'HTTP_HOST' => 'example.org',
            'HTTPS' => 'on',
        ]);

        return $request->withAttribute('normalizedParams', NormalizedParams::createFromRequest($request));
    }

    private function connection(): Connection
    {
        return $this->get(ConnectionPool::class)->getConnectionForTable(self::TABLE);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchRow(int $uid): array
    {
        $row = $this->connection()->select(['*'], self::TABLE, ['uid' => $uid])->fetchAssociative();
        self::assertIsArray($row, 'Submission #' . $uid . ' must exist.');

        return $row;
    }

    private function countRows(): int
    {
        return (int)$this->connection()->count('*', self::TABLE, []);
    }
}
