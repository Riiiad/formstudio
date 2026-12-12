<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Command;

use Psr\Log\LoggerInterface;
use Rzt\Formstudio\Configuration\FormstudioSettingsService;
use Rzt\Formstudio\Domain\Repository\FormRepository;
use Rzt\Formstudio\Security\PayloadCryptoService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TYPO3\CMS\Core\Resource\ResourceFactory;

#[AsCommand(
    name: 'formstudio:cleanup:submissions',
    description: 'Purges expired FormStudio submission records according to GDPR retention TTL.'
)]
final class CleanupSubmissionsCommand extends Command
{
    public function __construct(
        private readonly FormRepository $formRepository,
        private readonly ?PayloadCryptoService $payloadCryptoService = null,
        private readonly ?ResourceFactory $resourceFactory = null,
        private readonly ?FormstudioSettingsService $settingsService = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'timestamp',
                't',
                InputOption::VALUE_OPTIONAL,
                'Reference UNIX timestamp for expiration check (defaults to current time).'
            )
            ->addOption(
                'keep-files',
                null,
                InputOption::VALUE_NONE,
                'Keep referenced FAL upload files when purging expired submissions.'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $timestampOpt = $input->getOption('timestamp');
        $referenceTime = is_numeric($timestampOpt) ? (int)$timestampOpt : time();

        $keepFiles = (bool)$input->getOption('keep-files');
        $deleteFiles = !$keepFiles && ($this->settingsService?->getUploadConfig()['deleteFilesWithSubmission'] ?? true);

        $deletedCount = $this->formRepository->purgeExpiredSubmissions(
            $referenceTime,
            $this->payloadCryptoService,
            $this->resourceFactory,
            $deleteFiles,
        );

        $this->logger?->info('GDPR submission cleanup executed', [
            'referenceTime' => $referenceTime,
            'deletedCount' => $deletedCount,
            'deleteFiles' => $deleteFiles,
        ]);

        $io->success(sprintf('GDPR cleanup complete: purged %d expired FormStudio submission record(s).', $deletedCount));

        return Command::SUCCESS;
    }
}
