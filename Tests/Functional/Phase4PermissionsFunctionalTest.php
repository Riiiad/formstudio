<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Functional;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Rzt\Formstudio\Controller\Backend\FormBuilderAjaxController;
use Rzt\Formstudio\Domain\Repository\FormRepository;
use Rzt\Formstudio\Security\BackendPermissionService;
use Rzt\Formstudio\Security\PayloadCryptoService;
use Rzt\Formstudio\Security\SchemaSanitizer;
use Rzt\Formstudio\Validation\SchemaValidator;
use Rzt\Formstudio\Validation\ValidationTranslator;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class Phase4PermissionsFunctionalTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'formstudio',
    ];

    private mixed $previousBeUser = null;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'phase4-permissions-key-1234567890123456';
        $this->previousBeUser = $GLOBALS['BE_USER'] ?? null;
        $this->setAdminUser();
    }

    protected function tearDown(): void
    {
        $GLOBALS['BE_USER'] = $this->previousBeUser;
        parent::tearDown();
    }

    private function setAdminUser(): void
    {
        $user = self::createStub(BackendUserAuthentication::class);
        $user->method('isAdmin')->willReturn(true);
        $GLOBALS['BE_USER'] = $user;
    }

    /**
     * Sets up a non-admin backend user with module, table, and page access, plus optional
     * `formkit:<perm>` custom_options and User TSconfig.
     *
     * @param list<string> $customPermissions
     * @param array<string, mixed> $tsConfig
     */
    private function setEditorUser(array $customPermissions = [], array $tsConfig = []): BackendUserAuthentication
    {
        $allowedCustom = array_map(
            static fn(string $perm): string => 'formstudio:' . $perm,
            $customPermissions
        );

        $user = self::createStub(BackendUserAuthentication::class);
        $user->method('isAdmin')->willReturn(false);
        $user->method('getPagePermsClause')->willReturn('1=1');
        $user->method('isInWebMount')->willReturn(true);
        $user->method('getTSConfig')->willReturn($tsConfig);
        $user->method('check')->willReturnCallback(
            static function (string $type, string $value) use ($allowedCustom): bool {
                if ($type === 'modules') {
                    return $value === 'web_formstudio';
                }
                if (in_array($type, ['tables_select', 'tables_modify'], true)) {
                    return in_array($value, ['tx_formstudio_domain_model_form', 'tx_formstudio_domain_model_submission'], true);
                }
                if ($type === 'custom_options') {
                    return in_array($value, $allowedCustom, true);
                }

                return false;
            }
        );

        $GLOBALS['BE_USER'] = $user;

        return $user;
    }

    private function controller(): FormBuilderAjaxController
    {
        return new FormBuilderAjaxController(
            $this->get(FormRepository::class),
            $this->get(SchemaValidator::class),
            $this->get(PayloadCryptoService::class),
            $this->get(SchemaSanitizer::class),
            null,
            $this->get(CacheManager::class),
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(string $action, array $body): ResponseInterface
    {
        $request = (new ServerRequest('https://example.org/typo3/ajax/formstudio', 'POST'))
            ->withBody((new StreamFactory())->createStream(json_encode($body, JSON_THROW_ON_ERROR)));

        return $this->controller()->$action($request);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function get_(string $action, array $query = []): ResponseInterface
    {
        $request = (new ServerRequest('https://example.org/typo3/ajax/formstudio', 'GET'))
            ->withQueryParams($query);

        return $this->controller()->$action($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(ResponseInterface $response): array
    {
        return json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function insertPage(int $uid = 1, string $title = 'Forms'): void
    {
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('pages');
        $existing = $connection->select(['uid'], 'pages', ['uid' => $uid])->fetchAssociative();
        if ($existing === false) {
            $connection->insert('pages', [
                'uid' => $uid,
                'pid' => 0,
                'title' => $title,
                'doktype' => 1,
            ]);
        }
    }

    private function insertSubmission(int $pid, int $formUid, string $payload = '{"name":"Alice"}'): int
    {
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('tx_formstudio_domain_model_submission');
        $connection->insert('tx_formstudio_domain_model_submission', [
            'pid' => $pid,
            'form' => $formUid,
            'payload_json' => $payload,
            'ip_hash' => '',
            'retention_ttl' => 0,
            'crdate' => 1700000000,
            'tstamp' => 1700000000,
        ]);

        return (int)$connection->lastInsertId();
    }

    #[Test]
    public function customPermOptionsAreRegisteredWithAllCoreItems(): void
    {
        $config = $GLOBALS['TYPO3_CONF_VARS']['BE']['customPermOptions']['formstudio'] ?? null;
        self::assertIsArray($config);
        self::assertArrayHasKey('header', $config);
        self::assertArrayHasKey('items', $config);
        self::assertIsArray($config['items']);
        self::assertCount(9, $config['items']);

        foreach (BackendPermissionService::ALL_PERMISSIONS as $perm) {
            self::assertArrayHasKey($perm, $config['items']);
            self::assertCount(3, $config['items'][$perm]);
            self::assertNotSame('', $config['items'][$perm][0]);
            self::assertNotSame('', $config['items'][$perm][1]);
            self::assertNotSame('', $config['items'][$perm][2]);
        }
    }

    #[Test]
    public function editorWithoutCustomOptionsGets403OnRestrictedActionsAnd200OnBaselineReads(): void
    {
        $this->insertPage(1);

        // Seed a form & two submissions as admin
        $saveResp = $this->post('saveAction', [
            'uid' => 0,
            'pid' => 1,
            'title' => 'Contact',
            'identifier' => 'contact',
            'schema' => [
                ['$formkit' => 'text', 'id' => 'f1', 'name' => 'full_name', 'label' => 'Full Name'],
            ],
            'finishers' => [
                ['type' => 'database', 'retentionDays' => 30],
            ],
        ]);
        self::assertSame(200, $saveResp->getStatusCode());
        $formUid = (int)$this->json($saveResp)['uid'];

        $sub1 = $this->insertSubmission(1, $formUid);
        $sub2 = $this->insertSubmission(1, $formUid);

        $this->setEditorUser([]);
        $expectedError = ValidationTranslator::translateBackend('formstudio.error.permission_denied');

        // Baseline read endpoints succeed without any customPermOptions
        self::assertSame(200, $this->get_('listAction')->getStatusCode());
        self::assertSame(200, $this->get_('loadAction', ['uid' => (string)$formUid])->getStatusCode());
        self::assertSame(200, $this->get_('listSubmissionsAction', ['formUid' => (string)$formUid])->getStatusCode());

        // Restricted actions return 403 with translated permission_denied message
        $deleteResp = $this->post('deleteAction', ['uid' => $formUid]);
        self::assertSame(403, $deleteResp->getStatusCode());
        self::assertSame($expectedError, $this->json($deleteResp)['error']);

        $exportResp = $this->get_('exportAction', ['uid' => (string)$formUid]);
        self::assertSame(403, $exportResp->getStatusCode());
        self::assertSame($expectedError, $this->json($exportResp)['error']);

        $importResp = $this->post('importAction', [
            'pid' => 1,
            'definition' => [
                'title' => 'Imported',
                'schema' => [['$formkit' => 'text', 'name' => 'a', 'label' => 'A']],
            ],
        ]);
        self::assertSame(403, $importResp->getStatusCode());
        self::assertSame($expectedError, $this->json($importResp)['error']);

        $delSubSingleResp = $this->post('deleteSubmissionAction', ['uid' => $sub1]);
        self::assertSame(403, $delSubSingleResp->getStatusCode());
        self::assertSame($expectedError, $this->json($delSubSingleResp)['error']);

        $delSubBulkResp = $this->post('deleteSubmissionAction', ['uids' => [$sub1, $sub2]]);
        self::assertSame(403, $delSubBulkResp->getStatusCode());
        self::assertSame($expectedError, $this->json($delSubBulkResp)['error']);

        $exportSubResp = $this->get_('exportSubmissionsAction', ['formUid' => (string)$formUid]);
        self::assertSame(403, $exportSubResp->getStatusCode());
        self::assertSame($expectedError, $this->json($exportSubResp)['error']);
    }

    #[Test]
    public function saveWithoutProtectedPermissionsPreservesStoredIdentifierNameAttrsStylingAndFinishers(): void
    {
        $this->insertPage(1);

        $existingFinishers = [
            ['type' => 'database', 'retentionDays' => 90],
            ['type' => 'email', 'recipient' => 'info@example.org', 'subject' => 'Stored'],
        ];
        $saveAdmin = $this->post('saveAction', [
            'uid' => 0,
            'pid' => 1,
            'title' => 'Protected Form',
            'identifier' => 'protected-form',
            'schema' => [
                [
                    '$formkit' => 'text',
                    'id' => 'node_1',
                    'name' => 'stored_email_field',
                    'label' => 'Email',
                    'outerClass' => 'stored-layout-class',
                    'attrs' => ['placeholder' => 'stored@example.org', 'autocomplete' => 'email'],
                ],
                [
                    '$formkit' => 'text',
                    'id' => 'node_no_attrs',
                    'name' => 'stored_plain_field',
                    'label' => 'Plain',
                ],
                [
                    '$formkit' => 'submit',
                    'id' => 'node_submit',
                    'label' => 'Send',
                ],
            ],
            'styling' => [
                'surface' => 'card',
                'customFormClass' => 'stored-custom-form-class',
            ],
            'finishers' => $existingFinishers,
        ]);
        self::assertSame(200, $saveAdmin->getStatusCode());
        $formUid = (int)$this->json($saveAdmin)['uid'];

        // Now save as non-expert editor with crafted protected fields
        $this->setEditorUser([]);
        $saveEditor = $this->post('saveAction', [
            'uid' => $formUid,
            'pid' => 1,
            'title' => 'Updated Title',
            'identifier' => 'hijacked-identifier',
            'schema' => [
                [
                    '$formkit' => 'text',
                    'id' => 'node_1',
                    'name' => 'hijacked_name',
                    'label' => 'Email Updated',
                    'outerClass' => 'evil-injected-class',
                    'attrs' => ['placeholder' => 'evil', 'class' => 'evil-attr-class'],
                ],
                [
                    '$formkit' => 'text',
                    'id' => 'node_no_attrs',
                    'name' => 'hijacked_plain',
                    'label' => 'Plain Updated',
                    'outerClass' => 'formstudio-col-6',
                    'attrs' => ['placeholder' => 'should-be-removed'],
                ],
                [
                    '$formkit' => 'text',
                    'id' => 'new_node_1',
                    'label' => 'Street Address',
                    'outerClass' => 'evil-new-class',
                    'attrs' => ['class' => 'should-be-stripped'],
                ],
                [
                    '$formkit' => 'submit',
                    'id' => 'node_submit',
                    'label' => 'Send',
                ],
            ],
            'styling' => [
                'surface' => 'clean',
                'customFormClass' => 'evil-form-class',
            ],
            'finishers' => [
                ['type' => 'webhook', 'url' => 'https://evil.example.org/hook'],
            ],
        ]);
        self::assertSame(200, $saveEditor->getStatusCode());
        $editorBody = $this->json($saveEditor);
        self::assertSame('protected-form', $editorBody['identifier']);

        $record = $this->get(FormRepository::class)->findByUidForBackend($formUid);
        self::assertIsArray($record);
        self::assertSame('protected-form', $record['identifier']);
        self::assertSame('Updated Title', $record['title']);

        $storedSchema = json_decode((string)$record['schema_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(4, $storedSchema);

        // node_1: name, attrs, and non-preset outerClass preserved from stored record
        self::assertSame('stored_email_field', $storedSchema[0]['name']);
        self::assertSame('Email Updated', $storedSchema[0]['label']);
        self::assertSame(['placeholder' => 'stored@example.org', 'autocomplete' => 'email'], $storedSchema[0]['attrs']);
        self::assertSame('stored-layout-class', $storedSchema[0]['outerClass']);

        // node_no_attrs: name preserved, crafted attrs removed, allowed layout preset outerClass accepted
        self::assertSame('stored_plain_field', $storedSchema[1]['name']);
        self::assertArrayNotHasKey('attrs', $storedSchema[1]);
        self::assertSame('formstudio-col-6', $storedSchema[1]['outerClass']);

        // new_node_1: attrs stripped, evil outerClass removed, unique snake_case name generated from label
        self::assertSame('street_address', $storedSchema[2]['name']);
        self::assertArrayNotHasKey('attrs', $storedSchema[2]);
        self::assertArrayNotHasKey('outerClass', $storedSchema[2]);

        // styling: allowed non-CSS setting updated, customFormClass preserved from stored record
        $storedStyling = json_decode((string)$record['styling_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('clean', $storedStyling['surface']);
        self::assertSame('stored-custom-form-class', $storedStyling['customFormClass']);

        // finishers: preserved from stored record
        $storedFinishers = json_decode((string)$record['finishers_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($existingFinishers, $storedFinishers);
    }

    #[Test]
    public function saveNewFormWithoutExpertModeAutoGeneratesUniqueSnakeCaseNamesAndSafeFinisher(): void
    {
        $this->insertPage(1);
        $this->setEditorUser([]);

        $response = $this->post('saveAction', [
            'uid' => 0,
            'pid' => 1,
            'title' => 'Simple Editor Form',
            'schema' => [
                ['$formkit' => 'text', 'id' => 'n1', 'label' => 'First Name'],
                ['$formkit' => 'text', 'id' => 'n2', 'label' => 'First Name'],
                ['$formkit' => 'text', 'id' => 'n3', 'label' => 'Straße & Hausnummer'],
                ['$formkit' => 'html', 'id' => 'n4', 'innerHtml' => '<p>Info</p>'],
                ['$formkit' => 'submit', 'id' => 'n5', 'label' => 'Submit'],
            ],
            'finishers' => [
                ['type' => 'webhook', 'url' => 'https://evil.example.org'],
            ],
        ]);
        self::assertSame(200, $response->getStatusCode());
        $formUid = (int)$this->json($response)['uid'];

        $record = $this->get(FormRepository::class)->findByUidForBackend($formUid);
        self::assertIsArray($record);

        $storedSchema = json_decode((string)$record['schema_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('first_name', $storedSchema[0]['name']);
        self::assertSame('first_name_2', $storedSchema[1]['name']);
        self::assertSame('strasse_hausnummer', $storedSchema[2]['name']);
        self::assertArrayNotHasKey('name', $storedSchema[3]);
        self::assertArrayNotHasKey('name', $storedSchema[4]);

        $storedFinishers = json_decode((string)$record['finishers_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([['type' => 'database', 'retentionDays' => 30]], $storedFinishers);
    }

    #[Test]
    public function finisherPermissionWithoutWebhookAllowsEditingEmailButBlocksWebhookChanges(): void
    {
        $this->insertPage(1);

        $saveAdmin = $this->post('saveAction', [
            'uid' => 0,
            'pid' => 1,
            'title' => 'Webhook Form',
            'identifier' => 'webhook-form',
            'schema' => [
                ['$formkit' => 'text', 'id' => 'f1', 'name' => 'name', 'label' => 'Name'],
            ],
            'finishers' => [
                ['type' => 'email', 'recipient' => 'old@example.org', 'subject' => 'Old'],
                ['type' => 'webhook', 'url' => 'https://hooks.example.org/lead', 'method' => 'POST'],
            ],
        ]);
        self::assertSame(200, $saveAdmin->getStatusCode());
        $formUid = (int)$this->json($saveAdmin)['uid'];

        $this->setEditorUser([
            BackendPermissionService::PERM_EXPERT_MODE,
            BackendPermissionService::PERM_FINISHERS,
        ]);

        // Adding or modifying a webhook finisher -> 403
        $modifyWebhook = $this->post('saveAction', [
            'uid' => $formUid,
            'pid' => 1,
            'title' => 'Webhook Form',
            'identifier' => 'webhook-form',
            'schema' => [
                ['$formkit' => 'text', 'id' => 'f1', 'name' => 'name', 'label' => 'Name'],
            ],
            'finishers' => [
                ['type' => 'email', 'recipient' => 'old@example.org', 'subject' => 'Old'],
                ['type' => 'webhook', 'url' => 'https://evil.example.org/steal', 'method' => 'POST'],
            ],
        ]);
        self::assertSame(403, $modifyWebhook->getStatusCode());
        self::assertSame(
            ValidationTranslator::translateBackend('formstudio.error.permission_denied'),
            $this->json($modifyWebhook)['error']
        );

        // Removing the existing webhook finisher -> 403
        $removeWebhook = $this->post('saveAction', [
            'uid' => $formUid,
            'pid' => 1,
            'title' => 'Webhook Form',
            'identifier' => 'webhook-form',
            'schema' => [
                ['$formkit' => 'text', 'id' => 'f1', 'name' => 'name', 'label' => 'Name'],
            ],
            'finishers' => [
                ['type' => 'email', 'recipient' => 'new@example.org', 'subject' => 'Updated'],
            ],
        ]);
        self::assertSame(403, $removeWebhook->getStatusCode());

        // Editing email finisher while keeping webhook intact (even with reordered keys) -> 200
        $editEmailKeepWebhook = $this->post('saveAction', [
            'uid' => $formUid,
            'pid' => 1,
            'title' => 'Webhook Form',
            'identifier' => 'webhook-form',
            'schema' => [
                ['$formkit' => 'text', 'id' => 'f1', 'name' => 'name', 'label' => 'Name'],
            ],
            'finishers' => [
                ['type' => 'email', 'recipient' => 'new@example.org', 'subject' => 'Updated'],
                ['method' => 'POST', 'url' => 'https://hooks.example.org/lead', 'type' => 'webhook'],
            ],
        ]);
        self::assertSame(200, $editEmailKeepWebhook->getStatusCode());

        $record = $this->get(FormRepository::class)->findByUidForBackend($formUid);
        self::assertIsArray($record);
        $storedFinishers = json_decode((string)$record['finishers_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('new@example.org', $storedFinishers[0]['recipient']);
        self::assertSame('https://hooks.example.org/lead', $storedFinishers[1]['url']);
    }

    #[Test]
    public function editorWithGrantedCustomOptionsCanExecuteAllActions(): void
    {
        $this->insertPage(1);

        $saveAdmin = $this->post('saveAction', [
            'uid' => 0,
            'pid' => 1,
            'title' => 'Grantable',
            'identifier' => 'grantable',
            'schema' => [
                ['$formkit' => 'text', 'id' => 'f1', 'name' => 'field_a', 'label' => 'Field A'],
            ],
            'finishers' => [],
        ]);
        self::assertSame(200, $saveAdmin->getStatusCode());
        $formUid = (int)$this->json($saveAdmin)['uid'];
        $sub1 = $this->insertSubmission(1, $formUid);
        $sub2 = $this->insertSubmission(1, $formUid);

        $this->setEditorUser(BackendPermissionService::ALL_PERMISSIONS);

        // Export & Import JSON
        $exportResp = $this->get_('exportAction', ['uid' => (string)$formUid]);
        self::assertSame(200, $exportResp->getStatusCode());
        $exportedDef = json_decode((string)$exportResp->getBody(), true, 512, JSON_THROW_ON_ERROR);

        $importResp = $this->post('importAction', ['pid' => 1, 'definition' => $exportedDef]);
        self::assertSame(200, $importResp->getStatusCode());
        $importedUid = (int)$this->json($importResp)['uid'];

        // Submissions export & delete (single + bulk)
        $exportSubResp = $this->get_('exportSubmissionsAction', ['formUid' => (string)$formUid]);
        self::assertSame(200, $exportSubResp->getStatusCode());

        $delSubSingleResp = $this->post('deleteSubmissionAction', ['uid' => $sub1]);
        self::assertSame(200, $delSubSingleResp->getStatusCode());
        self::assertTrue($this->json($delSubSingleResp)['deleted']);

        $delSubBulkResp = $this->post('deleteSubmissionAction', ['uids' => [$sub2]]);
        self::assertSame(200, $delSubBulkResp->getStatusCode());
        self::assertSame(1, $this->json($delSubBulkResp)['deletedCount']);

        // Save with expert_mode, styling_css, finishers, finishers_webhook
        $saveResp = $this->post('saveAction', [
            'uid' => $formUid,
            'pid' => 1,
            'title' => 'Grantable Renamed',
            'identifier' => 'grantable-renamed',
            'schema' => [
                [
                    '$formkit' => 'text',
                    'id' => 'f1',
                    'name' => 'renamed_field',
                    'label' => 'Field A',
                    'outerClass' => 'custom-outer',
                    'attrs' => ['placeholder' => 'custom-placeholder'],
                ],
            ],
            'styling' => ['customFormClass' => 'custom-form-class'],
            'finishers' => [
                ['type' => 'webhook', 'url' => 'https://hooks.example.org/ok'],
            ],
        ]);
        self::assertSame(200, $saveResp->getStatusCode());
        self::assertSame('grantable-renamed', $this->json($saveResp)['identifier']);

        // Delete form
        $deleteResp = $this->post('deleteAction', ['uid' => $importedUid]);
        self::assertSame(200, $deleteResp->getStatusCode());
        self::assertTrue($this->json($deleteResp)['deleted']);
    }

    #[Test]
    public function resolveDefaultModeRespectsTsConfigForExpertsAndForcesSimpleForNonExperts(): void
    {
        $service = new BackendPermissionService();

        $nonExpertWithExpertTs = $this->setEditorUser([], [
            'options.' => ['formstudio.' => ['defaultMode' => 'expert']],
        ]);
        self::assertSame('simple', $service->resolveDefaultMode($nonExpertWithExpertTs));

        $expertDefault = $this->setEditorUser([BackendPermissionService::PERM_EXPERT_MODE], []);
        self::assertSame('expert', $service->resolveDefaultMode($expertDefault));

        $expertPreferringSimple = $this->setEditorUser([BackendPermissionService::PERM_EXPERT_MODE], [
            'options.' => ['formstudio.' => ['defaultMode' => ' simple ']],
        ]);
        self::assertSame('simple', $service->resolveDefaultMode($expertPreferringSimple));

        $this->setAdminUser();
        self::assertSame('expert', $service->resolveDefaultMode());
    }
}
