<?php

declare(strict_types=1);

/**
 * Dev-only fixture tool for the Playwright E2E specs (Build/ is export-ignored, it never ships).
 *
 *   php ../Build/Scripts/e2eFixture.php import <form.json> [--redirect-page=<pageUid>] -> {"formUid","identifier"}
 *   php ../Build/Scripts/e2eFixture.php export <formUid> <targetFile>   (same format as the backend export)
 *   php ../Build/Scripts/e2eFixture.php place <formUid>           -> {"pageUid","contentUid","url"}
 *   php ../Build/Scripts/e2eFixture.php cleanup <pageUid> [<formUid>]
 *   php ../Build/Scripts/e2eFixture.php purge-form <formUid>     (hard-deletes a form incl. soft-deleted, its submissions, uploads)
 *   php ../Build/Scripts/e2eFixture.php purge-forms-after <uid>  (hard-deletes every form with uid > <uid>, soft-deleted or not; for specs that create forms through the UI)
 *   php ../Build/Scripts/e2eFixture.php add-submissions <formUid> <count> <payload.json>  (plain DB rows; "{n}" in the payload becomes the row number; removed by purge-form/cleanup)
 *   php ../Build/Scripts/e2eFixture.php counts                    -> row counts (incl. deleted rows) to prove nothing leaks
 *
 * "import" creates a form from {title, identifier, schema, finishers, styling}.
 * "place" creates a hidden-from-menu page below the main site root and a formstudio_form content element on it,
 * both through DataHandler as admin. "cleanup" hard-deletes page, content, the form and its submissions so
 * the development database does not accumulate fixture rows.
 *
 * Run from the instance directory inside DDEV: cd /var/www/html && php ../Build/Scripts/e2eFixture.php ...
 */

use Doctrine\DBAL\ParameterType;
use Rzt\Formstudio\Controller\Backend\FormBuilderAjaxController;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Core\Bootstrap;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;

$classLoader = require getcwd() . '/vendor/autoload.php';
SystemEnvironmentBuilder::run(1, SystemEnvironmentBuilder::REQUESTTYPE_CLI);
$container = Bootstrap::init($classLoader);

const ROOT_PAGE_UID = 1;
$baseUrl = rtrim((string)(getenv('DDEV_PRIMARY_URL') ?: 'https://core14-formstudio.ddev.site'), '/');

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

function adminUser(): BackendUserAuthentication
{
    $user = GeneralUtility::makeInstance(BackendUserAuthentication::class);
    $user->user = ['uid' => 1, 'username' => '_e2e_fixture_', 'admin' => 1, 'usergroup' => ''];
    $user->workspace = 0;
    $GLOBALS['BE_USER'] = $user;
    $GLOBALS['LANG'] = GeneralUtility::makeInstance(LanguageServiceFactory::class)->create('default');
    return $user;
}

/**
 * @param array<string, array<string, array<string, mixed>>> $data
 * @return array<string, int>
 */
function runDataHandler(array $data): array
{
    adminUser();
    $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
    $dataHandler->start($data, []);
    $dataHandler->process_datamap();
    if ($dataHandler->errorLog !== []) {
        fail('DataHandler errors: ' . implode('; ', $dataHandler->errorLog));
    }
    $result = [];
    foreach ($data as $table => $records) {
        foreach (array_keys($records) as $key) {
            $result[$table . ':' . $key] = (int)($dataHandler->substNEWwithIDs[$key] ?? 0);
        }
    }
    return $result;
}

/**
 * Removes the FAL files (record + file on disk) a form submission left in formstudio_uploads/<identifier>/.
 */
function purgeUploads(string $identifier): void
{
    $folderIdentifier = '/formstudio_uploads/' . $identifier . '/';
    $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('sys_file');
    $qb->getRestrictions()->removeAll();
    $rows = $qb->select('uid', 'storage')->from('sys_file')
        ->where($qb->expr()->like('identifier', $qb->createNamedParameter($qb->escapeLikeWildcards($folderIdentifier) . '%')))
        ->executeQuery()->fetchAllAssociative();
    $storageRepository = GeneralUtility::makeInstance(StorageRepository::class);
    foreach ($rows as $row) {
        $storage = $storageRepository->findByUid((int)$row['storage']);
        $file = GeneralUtility::makeInstance(ResourceFactory::class)->getFileObject((int)$row['uid']);
        if ($storage !== null && $storage->hasFile($file->getIdentifier())) {
            $storage->deleteFile($file);
        } else {
            $qb2 = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('sys_file');
            $qb2->delete('sys_file')->where($qb2->expr()->eq('uid', $qb2->createNamedParameter((int)$row['uid'], ParameterType::INTEGER)))->executeStatement();
        }
    }
    $dir = getcwd() . '/public/fileadmin' . $folderIdentifier;
    if (is_dir($dir) && count(scandir($dir) ?: []) <= 2) {
        rmdir($dir);
    }
}

/**
 * Hard-deletes a form (also when soft-deleted) together with its submissions and uploaded files.
 */
function purgeForm(int $formUid): void
{
    $pool = GeneralUtility::makeInstance(ConnectionPool::class);
    $formQb = $pool->getQueryBuilderForTable('tx_formstudio_domain_model_form');
    $formQb->getRestrictions()->removeAll();
    $identifier = (string)$formQb->select('identifier')->from('tx_formstudio_domain_model_form')
        ->where($formQb->expr()->eq('uid', $formQb->createNamedParameter($formUid, ParameterType::INTEGER)))
        ->executeQuery()->fetchOne();
    if ($identifier !== '') {
        purgeUploads($identifier);
    }
    foreach ([['tx_formstudio_domain_model_submission', 'form'], ['tx_formstudio_domain_model_form', 'uid']] as [$table, $field]) {
        $qb = $pool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll();
        $qb->delete($table)->where($qb->expr()->eq($field, $qb->createNamedParameter($formUid, ParameterType::INTEGER)))->executeStatement();
    }
}

$command = $argv[1] ?? '';
switch ($command) {
    case 'export':
        $formUid = (int)($argv[2] ?? 0);
        $target = $argv[3] ?? '';
        if ($formUid <= 0 || $target === '') {
            fail('Usage: export <formUid> <targetFile>');
        }
        adminUser();
        $request = (new ServerRequest('https://localhost/', 'GET'))->withQueryParams(['uid' => $formUid]);
        $response = $container->get(FormBuilderAjaxController::class)->exportAction($request);
        if ($response->getStatusCode() !== 200) {
            fail('Export failed: ' . $response->getBody());
        }
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0777, true);
        }
        if (file_put_contents($target, (string)$response->getBody()) === false) {
            fail('Cannot write ' . $target);
        }
        echo json_encode(['exported' => $target]), "\n";
        break;

    case 'import':
        $file = $argv[2] ?? fail('Usage: import <jsonFile> [--redirect-page=<pageUid>]');
        $definition = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $redirectPage = 0;
        foreach (array_slice($argv, 3) as $argument) {
            if (str_starts_with($argument, '--redirect-page=')) {
                $redirectPage = (int)substr($argument, strlen('--redirect-page='));
            }
        }
        if ($redirectPage > 0 && is_array($definition['finishers'] ?? null)) {
            foreach ($definition['finishers'] as &$finisher) {
                if (is_array($finisher) && ($finisher['type'] ?? '') === 'redirect' && is_string($finisher['target'] ?? null)
                    && preg_match('/^t3:\/\/page\?uid=\d+/', $finisher['target']) === 1) {
                    $finisher['target'] = 't3://page?uid=' . $redirectPage;
                }
            }
            unset($finisher);
        }
        adminUser();
        // Same pipeline (size limit, sanitizer, duplicate/a11y checks, unique identifier) as the backend import endpoint.
        $request = (new ServerRequest('https://localhost/', 'POST'))
            ->withBody((new StreamFactory())->createStream(json_encode(['pid' => 0, 'definition' => $definition], JSON_THROW_ON_ERROR)));
        $response = $container->get(FormBuilderAjaxController::class)->importAction($request);
        $body = json_decode((string)$response->getBody(), true);
        if ($response->getStatusCode() !== 200 || !is_array($body) || empty($body['imported'])) {
            fail('Import failed: ' . $response->getBody());
        }
        echo json_encode(['formUid' => (int)$body['uid'], 'identifier' => $body['identifier']], JSON_THROW_ON_ERROR), "\n";
        break;

    case 'place':
        $formUid = (int)($argv[2] ?? 0);
        if ($formUid <= 0) {
            fail('Usage: place <formUid>');
        }
        $slug = '/e2e-' . bin2hex(random_bytes(4));
        $ids = runDataHandler([
            'pages' => [
                'NEWPAGE' => [
                    'pid' => ROOT_PAGE_UID,
                    'title' => 'E2E fixture ' . $slug,
                    'slug' => $slug,
                    'doktype' => 1,
                    'hidden' => 0,
                    'nav_hide' => 1,
                ],
            ],
        ]);
        $pageUid = $ids['pages:NEWPAGE'];
        $ids = runDataHandler([
            'tt_content' => [
                'NEWCE' => [
                    'pid' => $pageUid,
                    'CType' => 'formstudio_form',
                    'header' => 'E2E fixture form',
                    'tx_formstudio_form' => $formUid,
                    'colPos' => 0,
                ],
            ],
        ]);
        echo json_encode([
            'pageUid' => $pageUid,
            'contentUid' => $ids['tt_content:NEWCE'],
            'url' => $baseUrl . $slug,
        ], JSON_THROW_ON_ERROR), "\n";
        break;

    case 'cleanup':
        $pageUid = (int)($argv[2] ?? 0);
        $formUid = (int)($argv[3] ?? 0);
        $pool = GeneralUtility::makeInstance(ConnectionPool::class);
        $delete = static function (string $table, string $field, int $value) use ($pool): void {
            $qb = $pool->getQueryBuilderForTable($table);
            $qb->getRestrictions()->removeAll();
            $qb->delete($table)->where($qb->expr()->eq($field, $qb->createNamedParameter($value, ParameterType::INTEGER)))->executeStatement();
        };
        if ($pageUid > 1) {
            $delete('tt_content', 'pid', $pageUid);
            $delete('pages', 'uid', $pageUid);
            // Rewrite-proof: also drop slug-less leftovers pointing at this page.
            $delete('pages', 'pid', $pageUid);
        }
        if ($formUid > 0) {
            purgeForm($formUid);
        }
        echo json_encode(['cleaned' => true]), "\n";
        break;

    case 'purge-form':
        $formUid = (int)($argv[2] ?? 0);
        if ($formUid <= 0) {
            fail('Usage: purge-form <formUid>');
        }
        purgeForm($formUid);
        echo json_encode(['purged' => true]), "\n";
        break;

    case 'purge-forms-after':
        $afterUid = (int)($argv[2] ?? -1);
        if ($afterUid < 0) {
            fail('Usage: purge-forms-after <uid>');
        }
        $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('tx_formstudio_domain_model_form');
        $qb->getRestrictions()->removeAll();
        $uids = $qb->select('uid')->from('tx_formstudio_domain_model_form')
            ->where($qb->expr()->gt('uid', $qb->createNamedParameter($afterUid, ParameterType::INTEGER)))
            ->executeQuery()->fetchFirstColumn();
        foreach ($uids as $uid) {
            purgeForm((int)$uid);
        }
        echo json_encode(['purged' => count($uids)]), "\n";
        break;

    case 'add-submissions':
        $formUid = (int)($argv[2] ?? 0);
        $count = (int)($argv[3] ?? 0);
        $payloadFile = $argv[4] ?? '';
        if ($formUid <= 0 || $count <= 0 || $payloadFile === '') {
            fail('Usage: add-submissions <formUid> <count> <payload.json>');
        }
        $template = (string)file_get_contents($payloadFile);
        $connection = GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('tx_formstudio_domain_model_submission');
        $formPid = (int)GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable('tx_formstudio_domain_model_form')
            ->select(['pid'], 'tx_formstudio_domain_model_form', ['uid' => $formUid])->fetchOne();
        $now = time();
        $uids = [];
        for ($n = 1; $n <= $count; $n++) {
            $payload = json_encode(json_decode(str_replace('{n}', (string)$n, $template), true, 512, JSON_THROW_ON_ERROR), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $connection->insert('tx_formstudio_domain_model_submission', [
                'pid' => $formPid,
                'tstamp' => $now,
                'crdate' => $now - ($count - $n) * 3600,
                'form' => $formUid,
                'payload_json' => $payload,
                'ip_hash' => '',
                'retention_ttl' => 0,
            ]);
            $uids[] = (int)$connection->lastInsertId();
        }
        echo json_encode(['submissionUids' => $uids], JSON_THROW_ON_ERROR), "\n";
        break;

    case 'counts':
        $pool = GeneralUtility::makeInstance(ConnectionPool::class);
        $counts = [];
        foreach (['pages', 'tt_content', 'tx_formstudio_domain_model_form', 'tx_formstudio_domain_model_submission', 'sys_file'] as $table) {
            $qb = $pool->getQueryBuilderForTable($table);
            $qb->getRestrictions()->removeAll();
            $counts[$table] = (int)$qb->count('uid')->from($table)->executeQuery()->fetchOne();
        }
        $qb = $pool->getQueryBuilderForTable('tx_formstudio_domain_model_form');
        $qb->getRestrictions()->removeAll();
        $counts['maxFormUid'] = (int)$qb->addSelectLiteral('MAX(uid)')->from('tx_formstudio_domain_model_form')->executeQuery()->fetchOne();
        echo json_encode($counts, JSON_THROW_ON_ERROR), "\n";
        break;

    case 'purge-uploads':
        purgeUploads($argv[2] ?? fail('Usage: purge-uploads <formIdentifier>'));
        echo json_encode(['purged' => true]), "\n";
        break;

    default:
        fail('Usage: e2eFixture.php <import|place|cleanup> ...');
}
