<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Functional;

use PHPUnit\Framework\Attributes\Test;
use Rzt\Formstudio\Controller\Backend\FormBuilderAjaxController;
use Rzt\Formstudio\Domain\Repository\FormRepository;
use Rzt\Formstudio\FormDefinition\DatabaseFormProvider;
use Rzt\Formstudio\FormDefinition\FileFormProvider;
use Rzt\Formstudio\FormDefinition\FormDefinitionRegistry;
use Rzt\Formstudio\Security\PayloadCryptoService;
use Rzt\Formstudio\Security\SchemaSanitizer;
use Rzt\Formstudio\Validation\SchemaValidator;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class Phase3EditorUxFunctionalTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'formstudio',
    ];

    private mixed $previousBeUser = null;
    private string $tmpDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousBeUser = $GLOBALS['BE_USER'] ?? null;
        $this->setAdmin();
        $this->tmpDir = sys_get_temp_dir() . '/formkit_p3_func_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $GLOBALS['BE_USER'] = $this->previousBeUser;
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
        parent::tearDown();
    }

    private function setAdmin(): void
    {
        $user = self::createStub(BackendUserAuthentication::class);
        $user->method('isAdmin')->willReturn(true);
        $GLOBALS['BE_USER'] = $user;
    }

    /**
     * Non-admin user with all module/table permissions that may only see pages matching the SQL clause.
     */
    private function setRestrictedUser(string $permsClause): void
    {
        $user = self::createStub(BackendUserAuthentication::class);
        $user->method('isAdmin')->willReturn(false);
        $user->method('check')->willReturn(true);
        $user->method('getPagePermsClause')->willReturn($permsClause);
        $user->method('isInWebMount')->willReturn(true);
        $GLOBALS['BE_USER'] = $user;
    }

    private function setNoModifyUser(): void
    {
        $user = self::createStub(BackendUserAuthentication::class);
        $user->method('isAdmin')->willReturn(false);
        $user->method('check')->willReturnCallback(
            static fn(string $type, string $value): bool => $type !== 'tables_modify'
        );
        $user->method('getPagePermsClause')->willReturn('1=1');
        $GLOBALS['BE_USER'] = $user;
    }

    private function controller(): FormBuilderAjaxController
    {
        $repository = $this->get(FormRepository::class);
        $registry = new FormDefinitionRegistry([
            new DatabaseFormProvider($repository),
            new FileFormProvider(schemaSanitizer: $this->get(SchemaSanitizer::class), extraPaths: [$this->tmpDir]),
        ]);

        return new FormBuilderAjaxController(
            $repository,
            $this->get(SchemaValidator::class),
            $this->get(PayloadCryptoService::class),
            $this->get(SchemaSanitizer::class),
            null,
            $this->get(CacheManager::class),
            $registry,
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(string $action, array $body): \Psr\Http\Message\ResponseInterface
    {
        $request = (new ServerRequest('https://example.org/typo3/ajax/formstudio', 'POST'))
            ->withBody((new StreamFactory())->createStream(json_encode($body, JSON_THROW_ON_ERROR)));

        return $this->controller()->$action($request);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function get_(string $action, array $query = []): \Psr\Http\Message\ResponseInterface
    {
        return $this->controller()->$action(
            (new ServerRequest('https://example.org/typo3/ajax/formstudio', 'GET'))->withQueryParams($query)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function json(\Psr\Http\Message\ResponseInterface $response): array
    {
        return json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function insertPage(int $uid, string $title, bool $deleted = false): void
    {
        $this->get(ConnectionPool::class)->getConnectionForTable('pages')->insert('pages', [
            'uid' => $uid,
            'pid' => 0,
            'title' => $title,
            'deleted' => $deleted ? 1 : 0,
            'doktype' => 1,
        ]);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function insertContent(int $pid, int $formUid, array $extra = []): void
    {
        $this->get(ConnectionPool::class)->getConnectionForTable('tt_content')->insert('tt_content', array_merge([
            'pid' => $pid,
            'CType' => 'formstudio_form',
            'tx_formstudio_form' => $formUid,
            'deleted' => 0,
        ], $extra));
    }

    private function insertSubmission(int $pid, int $formUid, int $crdate, string $payload = '{"name":"x"}'): int
    {
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('tx_formstudio_domain_model_submission');
        $connection->insert('tx_formstudio_domain_model_submission', [
            'pid' => $pid,
            'form' => $formUid,
            'payload_json' => $payload,
            'ip_hash' => '',
            'retention_ttl' => 0,
            'crdate' => $crdate,
            'tstamp' => $crdate,
        ]);

        return (int)$connection->lastInsertId();
    }

    private function createForm(string $title, string $identifier, int $pid = 1): int
    {
        $response = $this->post('saveAction', [
            'uid' => 0,
            'pid' => $pid,
            'title' => $title,
            'identifier' => $identifier,
            'schema' => [['$formkit' => 'text', 'name' => 'name', 'label' => 'Name']],
            'finishers' => [],
        ]);
        self::assertSame(200, $response->getStatusCode());

        return (int)$this->json($response)['uid'];
    }

    #[Test]
    public function listReportsUsageCountsPagesAndSubmissionCounts(): void
    {
        $this->insertPage(1, 'Storage');
        $this->insertPage(10, 'Contact page');
        $this->insertPage(11, 'Second page');
        $this->insertPage(12, 'Deleted page', true);

        $formA = $this->createForm('Contact', 'contact');
        $formB = $this->createForm('Unused', 'unused');

        $this->insertContent(10, $formA);
        $this->insertContent(10, $formA);
        $this->insertContent(11, $formA);
        $this->insertContent(10, $formA, ['deleted' => 1]);
        // Identifier-based reference via legacy JSON overrides
        $this->insertContent(11, 0, ['tx_formstudio_overrides' => '{"formIdentifier":"contact"}']);
        $this->insertContent(11, 0, ['tx_formstudio_overrides' => '{"formIdentifier":"other"}']);

        $this->insertSubmission(1, $formA, 1000);
        $this->insertSubmission(1, $formA, 2000);

        $forms = $this->json($this->get_('listAction'))['forms'];
        $byId = array_column($forms, null, 'identifier');

        self::assertSame(2, $byId['contact']['usageCount']);
        self::assertSame(4, $byId['contact']['contentElementCount']);
        self::assertSame([['uid' => 10, 'title' => 'Contact page'], ['uid' => 11, 'title' => 'Second page']], $byId['contact']['usagePages']);
        self::assertSame(2, $byId['contact']['submissionCount']);
        self::assertSame(0, $byId['unused']['usageCount']);
        self::assertSame(0, $byId['unused']['contentElementCount']);
        self::assertSame([], $byId['unused']['usagePages']);
        self::assertSame(0, $byId['unused']['submissionCount']);
        self::assertNotSame($formB, 0);
    }

    #[Test]
    public function fileFormUsageIsResolvedViaFlexFormIdentifier(): void
    {
        $this->insertPage(1, 'Storage');
        $this->insertPage(20, 'Newsletter page');
        file_put_contents($this->tmpDir . '/news.formstudio.json', json_encode([
            'title' => 'News',
            'identifier' => 'news-file',
            'schema' => [['$formkit' => 'email', 'name' => 'mail', 'label' => 'Mail']],
        ], JSON_THROW_ON_ERROR));

        $flex = '<?xml version="1.0" encoding="utf-8" standalone="yes" ?><T3FlexForms><data><sheet index="sGeneral"><language index="lDEF">'
            . '<field index="settings.general.formIdentifier"><value index="vDEF">news-file</value></field>'
            . '</language></sheet></data></T3FlexForms>';
        $this->insertContent(20, 0, ['tx_formstudio_overrides' => $flex]);

        $forms = $this->json($this->get_('listAction'))['forms'];
        $byId = array_column($forms, null, 'identifier');
        self::assertSame(1, $byId['news-file']['usageCount']);
        self::assertSame(1, $byId['news-file']['contentElementCount']);
        self::assertSame(0, $byId['news-file']['submissionCount']);
        self::assertSame([['uid' => 20, 'title' => 'Newsletter page']], $byId['news-file']['usagePages']);
    }

    #[Test]
    public function usagePagesHideTitlesOfPagesTheUserMayNotRead(): void
    {
        $this->insertPage(1, 'Storage');
        $this->insertPage(10, 'Visible page');
        $this->insertPage(11, 'Secret page');
        $formUid = $this->createForm('Contact', 'contact');
        $this->insertContent(10, $formUid);
        $this->insertContent(11, $formUid);

        $this->setRestrictedUser('pages.uid IN (1, 10)');
        $forms = $this->json($this->get_('listAction'))['forms'];
        $entry = array_column($forms, null, 'identifier')['contact'];

        self::assertSame(2, $entry['usageCount']);
        self::assertSame([['uid' => 10, 'title' => 'Visible page']], $entry['usagePages']);
        self::assertStringNotContainsString('Secret page', json_encode($entry, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function exportImportRoundTripAndIdentifierAutoSuffix(): void
    {
        $uid = $this->createForm('Round Trip', 'round-trip');

        $export = $this->get_('exportAction', ['uid' => (string)$uid]);
        self::assertSame(200, $export->getStatusCode());
        self::assertSame('application/json; charset=utf-8', $export->getHeaderLine('Content-Type'));
        self::assertSame('attachment; filename="round-trip.formstudio.json"', $export->getHeaderLine('Content-Disposition'));
        $definition = json_decode((string)$export->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Round Trip', $definition['title']);
        self::assertSame('round-trip', $definition['identifier']);
        self::assertArrayNotHasKey('uid', $definition);
        self::assertArrayNotHasKey('pid', $definition);
        self::assertSame('name', $definition['schema'][0]['name']);

        $first = $this->post('importAction', ['pid' => 1, 'definition' => $definition]);
        self::assertSame(200, $first->getStatusCode());
        $firstBody = $this->json($first);
        self::assertTrue($firstBody['imported']);
        self::assertSame('round-trip-2', $firstBody['identifier']);

        $second = $this->json($this->post('importAction', ['pid' => 1, 'definition' => $definition, 'title' => 'Renamed']));
        self::assertSame('round-trip-3', $second['identifier']);
        self::assertSame('Renamed', $second['title']);

        $loaded = $this->json($this->get_('loadAction', ['uid' => (string)$firstBody['uid']]))['form'];
        self::assertSame($definition['schema'], $loaded['schema']);
    }

    #[Test]
    public function exportOfFileFormWorksAndMissingFormIs404(): void
    {
        file_put_contents($this->tmpDir . '/x.formstudio.json', json_encode([
            'title' => 'Ünïcode / Slash',
            'identifier' => 'file-x',
            'schema' => [['$formkit' => 'text', 'name' => 'a', 'label' => 'a/b']],
        ], JSON_THROW_ON_ERROR));

        $export = $this->get_('exportAction', ['identifier' => 'file-x', 'source' => 'file']);
        self::assertSame(200, $export->getStatusCode());
        self::assertStringContainsString('filename="file-x.formstudio.json"', $export->getHeaderLine('Content-Disposition'));
        $body = (string)$export->getBody();
        self::assertStringContainsString('Ünïcode / Slash', $body);
        self::assertStringContainsString("\n", $body);

        self::assertSame(404, $this->get_('exportAction', ['uid' => '99999'])->getStatusCode());
        self::assertSame(400, $this->get_('exportAction')->getStatusCode());
    }

    #[Test]
    public function importRejectsMaliciousAndInvalidDefinitions(): void
    {
        $script = $this->post('importAction', ['pid' => 1, 'definition' => [
            'title' => 'Evil',
            'schema' => [['$el' => 'script', 'children' => 'alert(1)']],
        ]]);
        self::assertSame(422, $script->getStatusCode());
        self::assertFalse($this->json($script)['imported']);

        $handler = $this->post('importAction', ['pid' => 1, 'definition' => [
            'title' => 'Evil 2',
            'schema' => [['$formkit' => 'text', 'name' => 'a', 'label' => 'A', 'onclick' => 'alert(1)']],
        ]]);
        self::assertContains($handler->getStatusCode(), [200, 422]);
        if ($handler->getStatusCode() === 200) {
            $loaded = $this->json($this->get_('loadAction', ['uid' => (string)$this->json($handler)['uid']]))['form'];
            self::assertStringNotContainsString('onclick', json_encode($loaded['schema'], JSON_THROW_ON_ERROR));
        }

        self::assertSame(400, $this->post('importAction', ['pid' => 1, 'definition' => 'nope'])->getStatusCode());
        self::assertSame(400, $this->post('importAction', ['pid' => 1, 'definition' => ['title' => 'x', 'schema' => ['a' => 1]]])->getStatusCode());
        self::assertSame(400, $this->post('importAction', ['pid' => 1, 'definition' => ['title' => 'x']])->getStatusCode());

        $dup = $this->post('importAction', ['pid' => 1, 'definition' => [
            'title' => 'Dup',
            'schema' => [
                ['$formkit' => 'text', 'name' => 'a', 'label' => 'A'],
                ['$formkit' => 'text', 'name' => 'a', 'label' => 'B'],
            ],
        ]]);
        self::assertSame(422, $dup->getStatusCode());
        self::assertSame(['a'], $this->json($dup)['duplicateFieldNames']);

        $huge = $this->post('importAction', ['pid' => 1, 'definition' => [
            'title' => 'Huge',
            'schema' => [['$formkit' => 'text', 'name' => 'a', 'label' => str_repeat('x', 1100000)]],
        ]]);
        self::assertSame(413, $huge->getStatusCode());
    }

    #[Test]
    public function importIsDeniedWithoutModifyPermissionOrPageAccess(): void
    {
        $definition = ['title' => 'T', 'schema' => [['$formkit' => 'text', 'name' => 'a', 'label' => 'A']]];

        $this->setNoModifyUser();
        self::assertSame(403, $this->post('importAction', ['pid' => 1, 'definition' => $definition])->getStatusCode());

        $this->setRestrictedUser('1=0');
        self::assertSame(403, $this->post('importAction', ['pid' => 1, 'definition' => $definition])->getStatusCode());
    }

    #[Test]
    public function saveRejectsDuplicateFieldNamesWith422(): void
    {
        $response = $this->post('saveAction', [
            'uid' => 0,
            'pid' => 1,
            'title' => 'Dup',
            'identifier' => 'dup',
            'schema' => [
                ['$formkit' => 'text', 'name' => 'email', 'label' => 'A'],
                ['$formkit' => 'group', 'name' => 'g', 'children' => [
                    ['$formkit' => 'text', 'name' => 'email', 'label' => 'B'],
                ]],
                ['$formkit' => 'text', 'name' => 'email', 'label' => 'C'],
            ],
        ]);
        self::assertSame(422, $response->getStatusCode());
        $body = $this->json($response);
        self::assertFalse($body['saved']);
        self::assertSame(['email'], $body['duplicateFieldNames']);
        self::assertNotSame('', $body['error']);
    }

    #[Test]
    public function cloneResponseIncludesNewForm(): void
    {
        $uid = $this->createForm('Original', 'original');
        $body = $this->json($this->post('cloneAction', ['uid' => $uid]));
        self::assertTrue($body['cloned']);
        self::assertSame($body['uid'], $body['form']['uid']);
        self::assertSame('original-2', $body['form']['identifier']);
        self::assertSame('Original (Copy)', $body['form']['title']);
        self::assertSame('name', $body['form']['schema'][0]['name']);
    }

    #[Test]
    public function submissionsListPaginatesAndFiltersByDateRange(): void
    {
        $formUid = $this->createForm('Contact', 'contact');
        $day = static fn(string $date, string $time = '12:00:00'): int => (new \DateTimeImmutable($date . ' ' . $time))->getTimestamp();
        $this->insertSubmission(1, $formUid, $day('2026-01-10'), '{"name":"alpha"}');
        $this->insertSubmission(1, $formUid, $day('2026-01-11', '00:00:00'), '{"name":"bravo"}');
        $this->insertSubmission(1, $formUid, $day('2026-01-11', '23:59:59'), '{"name":"charlie"}');
        $this->insertSubmission(1, $formUid, $day('2026-01-12'), '{"name":"delta"}');
        $this->insertSubmission(1, $formUid, $day('2026-01-13'), '{"name":"echo"}');

        $page1 = $this->json($this->get_('listSubmissionsAction', ['perPage' => '2']));
        self::assertSame(5, $page1['total']);
        self::assertSame(1, $page1['page']);
        self::assertSame(2, $page1['perPage']);
        self::assertSame(3, $page1['pages']);
        self::assertFalse($page1['truncated']);
        self::assertSame(['echo', 'delta'], array_map(static fn(array $s): string => $s['flatFields']['name'], $page1['submissions']));

        $page3 = $this->json($this->get_('listSubmissionsAction', ['perPage' => '2', 'page' => '3']));
        self::assertSame(['alpha'], array_map(static fn(array $s): string => $s['flatFields']['name'], $page3['submissions']));

        $range = $this->json($this->get_('listSubmissionsAction', ['dateFrom' => '2026-01-11', 'dateTo' => '2026-01-12']));
        self::assertSame(3, $range['total']);
        self::assertSame(['delta', 'charlie', 'bravo'], array_map(static fn(array $s): string => $s['flatFields']['name'], $range['submissions']));

        $legacy = $this->json($this->get_('listSubmissionsAction', ['limit' => '1']));
        self::assertSame(1, $legacy['perPage']);
        self::assertSame(200, $this->json($this->get_('listSubmissionsAction', ['perPage' => '9999']))['perPage']);

        $search = $this->json($this->get_('listSubmissionsAction', ['search' => 'e', 'perPage' => '2', 'dateFrom' => '2026-01-11']));
        self::assertSame(3, $search['total']); // charlie, delta, echo ("bravo" and the form title "Contact" contain no "e")
        self::assertFalse($search['truncated']);
        self::assertCount(2, $search['submissions']);

        self::assertSame(400, $this->get_('listSubmissionsAction', ['dateFrom' => '2026-02-30'])->getStatusCode());
        self::assertSame(400, $this->get_('listSubmissionsAction', ['dateTo' => 'yesterday'])->getStatusCode());

        $export = $this->get_('exportSubmissionsAction', ['format' => 'json', 'dateFrom' => '2026-01-13']);
        self::assertSame(200, $export->getStatusCode());
        self::assertCount(1, json_decode((string)$export->getBody(), true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(400, $this->get_('exportSubmissionsAction', ['dateFrom' => 'bad'])->getStatusCode());
    }

    #[Test]
    public function submissionsListOnlyCountsReadablePagesForRestrictedUsers(): void
    {
        $this->insertPage(1, 'Open');
        $this->insertPage(2, 'Closed');
        $formUid = $this->createForm('Contact', 'contact');
        $this->insertSubmission(1, $formUid, 1000);
        $this->insertSubmission(2, $formUid, 2000);

        $this->setRestrictedUser('pages.uid = 1');
        $body = $this->json($this->get_('listSubmissionsAction'));
        self::assertSame(1, $body['total']);
        self::assertSame(1, $body['submissions'][0]['pid']);
    }

    #[Test]
    public function bulkDeleteHandlesMixOfAllowedForbiddenAndMissingUids(): void
    {
        $this->insertPage(1, 'Open');
        $this->insertPage(2, 'Closed');
        $formUid = $this->createForm('Contact', 'contact');
        $allowedA = $this->insertSubmission(1, $formUid, 1000);
        $allowedB = $this->insertSubmission(1, $formUid, 2000);
        $forbidden = $this->insertSubmission(2, $formUid, 3000);

        $this->setRestrictedUser('pages.uid = 1');
        $body = $this->json($this->post('deleteSubmissionAction', ['uids' => [$allowedA, $allowedB, $forbidden, 99999]]));

        self::assertTrue($body['deleted']);
        self::assertSame(2, $body['deletedCount']);
        self::assertSame([$allowedA, $allowedB], $body['uids']);
        self::assertSame([$forbidden, 99999], $body['failed']);
        self::assertSame(0, $body['deletedFiles']);

        $repository = $this->get(FormRepository::class);
        self::assertNull($repository->findSubmissionByUid($allowedA));
        self::assertNotNull($repository->findSubmissionByUid($forbidden));

        $none = $this->json($this->post('deleteSubmissionAction', ['uids' => [$forbidden]]));
        self::assertFalse($none['deleted']);
        self::assertSame(0, $none['deletedCount']);

        self::assertSame(400, $this->post('deleteSubmissionAction', ['uids' => range(1, 501)])->getStatusCode());
        self::assertSame(400, $this->post('deleteSubmissionAction', ['uids' => []])->getStatusCode());
    }

    #[Test]
    public function singleDeleteKeepsLegacyContract(): void
    {
        $formUid = $this->createForm('Contact', 'contact');
        $uid = $this->insertSubmission(1, $formUid, 1000);

        $body = $this->json($this->post('deleteSubmissionAction', ['uid' => $uid]));
        self::assertTrue($body['deleted']);
        self::assertSame($uid, $body['uid']);
        self::assertSame(1, $body['deletedCount']);
        self::assertSame([$uid], $body['uids']);
        self::assertSame([], $body['failed']);
        self::assertArrayHasKey('deletedFiles', $body);

        self::assertSame(404, $this->post('deleteSubmissionAction', ['uid' => $uid])->getStatusCode());
    }
}
