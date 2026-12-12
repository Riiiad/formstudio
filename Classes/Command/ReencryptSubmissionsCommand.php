<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Command;

use Doctrine\DBAL\ParameterType;
use Psr\Log\LoggerInterface;
use Rzt\Formstudio\Security\PayloadCryptoService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TYPO3\CMS\Core\Database\ConnectionPool;

#[AsCommand(
    name: 'formstudio:submissions:reencrypt',
    description: 'Re-encrypts stored FormStudio submission payloads with the active encryption key (key rotation).'
)]
final class ReencryptSubmissionsCommand extends Command
{
    private const TABLE = 'tx_formstudio_domain_model_submission';

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly ?PayloadCryptoService $payloadCryptoService = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only report what would be re-encrypted; do not write anything.')
            ->addOption('batch-size', 'b', InputOption::VALUE_REQUIRED, 'Number of submissions loaded per batch.', '200')
            ->addOption(
                'include-plaintext',
                null,
                InputOption::VALUE_NONE,
                'Also encrypt payloads that are currently stored as plaintext JSON (otherwise they are skipped).'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool)$input->getOption('dry-run');
        $includePlaintext = (bool)$input->getOption('include-plaintext');
        $batchSize = (int)$input->getOption('batch-size');
        if ($batchSize < 1) {
            $io->error('--batch-size must be a positive integer.');
            return Command::INVALID;
        }

        $crypto = $this->payloadCryptoService ?? new PayloadCryptoService();
        $activeKeyId = $crypto->getActiveKeyIdentifier();

        $scanned = 0;
        $reencrypted = 0;
        $skipped = 0;
        $failed = 0;
        $lastUid = 0;

        do {
            $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
            // Soft-deleted rows still hold payloads and must be rotated as well
            $queryBuilder->getRestrictions()->removeAll();
            $rows = $queryBuilder
                ->select('uid', 'payload_json')
                ->from(self::TABLE)
                ->where($queryBuilder->expr()->gt('uid', $queryBuilder->createNamedParameter($lastUid, ParameterType::INTEGER)))
                ->orderBy('uid', 'ASC')
                ->setMaxResults($batchSize)
                ->executeQuery()
                ->fetchAllAssociative();

            foreach ($rows as $row) {
                $uid = (int)$row['uid'];
                $lastUid = max($lastUid, $uid);
                $scanned++;

                $stored = $row['payload_json'];
                if (!is_string($stored) || $stored === '') {
                    $skipped++;
                    continue;
                }

                $isEncrypted = $crypto->isEncrypted($stored);
                if ($isEncrypted ? !$crypto->needsReencryption($stored) : !$includePlaintext) {
                    $skipped++;
                    continue;
                }

                if ($dryRun) {
                    $reencrypted++;
                    continue;
                }

                try {
                    $updated = $crypto->reencrypt($stored);
                    $update = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
                    $update->getRestrictions()->removeAll();
                    $update
                        ->update(self::TABLE)
                        ->set('payload_json', $updated)
                        ->where($update->expr()->eq('uid', $update->createNamedParameter($uid, ParameterType::INTEGER)))
                        ->executeStatement();
                    $reencrypted++;
                } catch (\Throwable $e) {
                    // Never log or print payload content; the uid and exception class are enough for triage
                    $failed++;
                    $this->logger?->warning('Submission payload re-encryption failed', [
                        'submissionUid' => $uid,
                        'exception' => $e::class,
                    ]);
                    $io->warning(sprintf('Submission #%d could not be re-encrypted (%s).', $uid, $e::class));
                }
            }
        } while (count($rows) === $batchSize);

        $io->table(
            ['Scanned', $dryRun ? 'Would re-encrypt' : 'Re-encrypted', 'Skipped', 'Failed'],
            [[$scanned, $reencrypted, $skipped, $failed]]
        );
        $io->writeln(sprintf('Active key id: %s', $activeKeyId ?? '(none, legacy v1 envelope)'));

        $this->logger?->info('Submission payload re-encryption executed', [
            'dryRun' => $dryRun,
            'scanned' => $scanned,
            'reencrypted' => $reencrypted,
            'skipped' => $skipped,
            'failed' => $failed,
        ]);

        if ($failed > 0) {
            $io->error(sprintf('%d submission(s) failed.', $failed));
            return Command::FAILURE;
        }
        $io->success($dryRun ? 'Dry run complete, nothing was written.' : 'Re-encryption complete.');

        return Command::SUCCESS;
    }
}
