<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Finisher;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Rzt\Formstudio\Event\AfterFormSubmissionEvent;
use Rzt\Formstudio\Event\BeforeFinisherExecutionEvent;
use Rzt\Formstudio\Validation\SchemaValidator;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use TYPO3\CMS\Core\Log\LogManager;

final readonly class FinisherRunner
{
    /**
     * @var list<FinisherInterface>
     */
    private array $finishers;

    private SchemaValidator $schemaValidator;

    /**
     * @param iterable<FinisherInterface> $finishers
     */
    public function __construct(
        #[AutowireIterator('formstudio.finisher')]
        iterable $finishers,
        private EventDispatcherInterface $eventDispatcher,
        ?SchemaValidator $schemaValidator = null,
        private ?LogManager $logManager = null,
        private ?LoggerInterface $logger = null,
    ) {
        $this->finishers = iterator_to_array($finishers, false);
        $this->schemaValidator = $schemaValidator ?? new SchemaValidator();
    }

    /**
     * @param array<string, mixed> $formRecord
     * @param array<string, mixed> $payload
     * @param array<int, array<string, mixed>> $finisherConfigs
     * @return array<string, mixed>
     */
    public function run(
        array $formRecord,
        array $payload,
        array $finisherConfigs,
        ServerRequestInterface $request,
    ): array {
        $beforeEvent = new BeforeFinisherExecutionEvent($formRecord, $payload, $finisherConfigs, $request);
        /** @var BeforeFinisherExecutionEvent $beforeEvent */
        $beforeEvent = $this->eventDispatcher->dispatch($beforeEvent);

        if ($beforeEvent->isAborted()) {
            return ['aborted' => true];
        }

        $activePayload = $beforeEvent->getPayload();
        $activeConfigs = $beforeEvent->getFinishers();
        $results = [];

        foreach ($activeConfigs as $index => $finisherConfig) {
            $type = isset($finisherConfig['type']) && is_string($finisherConfig['type'])
                ? $finisherConfig['type']
                : '';

            if ($type === '') {
                continue;
            }

            $condition = isset($finisherConfig['condition']) && is_string($finisherConfig['condition'])
                ? trim($finisherConfig['condition'])
                : '';
            if ($condition !== '' && !$this->schemaValidator->evaluateCondition($condition, $activePayload, $activePayload, true)) {
                $results[$type . '_' . $index] = [
                    'skipped' => true,
                    'reason' => 'Condition not met',
                ];
                continue;
            }

            foreach ($this->finishers as $finisher) {
                if ($finisher->supports($type)) {
                    try {
                        $results[$type . '_' . $index] = $finisher->execute(
                            $finisherConfig,
                            $formRecord,
                            $activePayload,
                            $request
                        );
                    } catch (\Throwable $e) {
                        ($this->logger ?? $this->logManager?->getLogger(__CLASS__))?->error('Finisher execution failed', [
                            'type' => $type,
                            'index' => $index,
                            'exception' => $e,
                        ]);
                        $results[$type . '_' . $index] = [
                            'failed' => true,
                            'reason' => 'Finisher execution failed',
                        ];
                    }
                    break;
                }
            }
        }

        $afterEvent = new AfterFormSubmissionEvent($formRecord, $activePayload, $results, $request);
        /** @var AfterFormSubmissionEvent $afterEvent */
        $afterEvent = $this->eventDispatcher->dispatch($afterEvent);

        return $afterEvent->getFinisherResults();
    }
}
