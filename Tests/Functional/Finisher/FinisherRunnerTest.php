<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Tests\Functional\Finisher;

use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\AbstractLogger;
use Rzt\Formstudio\Event\AfterFormSubmissionEvent;
use Rzt\Formstudio\Event\BeforeFinisherExecutionEvent;
use Rzt\Formstudio\Finisher\FinisherInterface;
use Rzt\Formstudio\Finisher\FinisherMetadataInterface;
use Rzt\Formstudio\Finisher\FinisherRunner;
use Rzt\Formstudio\Tests\Functional\Fixtures\Finisher\ExampleCustomFinisher;
use Rzt\Formstudio\Validation\SchemaValidator;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class FinisherRunnerTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'formstudio',
        __DIR__ . '/../Fixtures/Extensions/formstudio_test_finisher',
    ];

    #[Test]
    public function finishersRunInConfiguredOrderAndResultsAreKeyedByTypeAndIndex(): void
    {
        $calls = [];
        $runner = $this->createRunner([
            $this->recordingFinisher('first', $calls),
            $this->recordingFinisher('second', $calls),
            $this->recordingFinisher('third', $calls),
        ]);

        $results = $runner->run(
            ['uid' => 1],
            ['name' => 'Ada'],
            [
                ['type' => 'third'],
                ['type' => 'first'],
                ['type' => 'second'],
                ['type' => 'first'],
            ],
            $this->request()
        );

        self::assertSame(['third', 'first', 'second', 'first'], $calls);
        self::assertSame(['third_0', 'first_1', 'second_2', 'first_3'], array_keys($results));
    }

    #[Test]
    public function configsWithoutTypeOrWithUnknownTypeAreIgnored(): void
    {
        $calls = [];
        $runner = $this->createRunner([$this->recordingFinisher('known', $calls)]);

        $results = $runner->run(
            ['uid' => 1],
            [],
            [['foo' => 'bar'], ['type' => ''], ['type' => 'does_not_exist'], ['type' => 'known']],
            $this->request()
        );

        self::assertSame(['known'], $calls);
        self::assertSame(['known_3'], array_keys($results));
    }

    #[Test]
    public function conditionalFinisherIsExecutedWhenConditionMatchesAndSkippedOtherwise(): void
    {
        $calls = [];
        $runner = $this->createRunner([$this->recordingFinisher('a', $calls), $this->recordingFinisher('b', $calls)]);
        $configs = [
            ['type' => 'a', 'condition' => "\$value.product_area == 'trockenfutter'"],
            ['type' => 'b', 'condition' => "\$value.product_area == 'snacks'"],
            ['type' => 'a', 'condition' => '   '],
        ];

        $results = $runner->run(['uid' => 1], ['product_area' => 'trockenfutter'], $configs, $this->request());

        self::assertSame(['a', 'a'], $calls);
        self::assertTrue($results['a_0']['ran']);
        self::assertSame(['skipped' => true, 'reason' => 'Condition not met'], $results['b_1']);
        self::assertTrue($results['a_2']['ran'], 'A blank condition means unconditional execution.');
    }

    #[Test]
    public function conditionCanCombineClausesAndReadNestedMultiStepValues(): void
    {
        $calls = [];
        $runner = $this->createRunner([$this->recordingFinisher('a', $calls)]);

        $results = $runner->run(
            ['uid' => 1],
            ['wizard' => ['step_1' => ['plan' => 'pro']], 'newsletter' => true],
            [
                ['type' => 'a', 'condition' => "\$value.wizard.step_1.plan == 'pro' && \$value.newsletter == true"],
                ['type' => 'a', 'condition' => "\$value.wizard.step_1.plan == 'free' || \$value.newsletter == false"],
            ],
            $this->request()
        );

        self::assertTrue($results['a_0']['ran'] ?? false);
        self::assertTrue($results['a_1']['skipped'] ?? false);
    }

    #[Test]
    public function malformedConditionsFailClosedSoTheFinisherIsSkipped(): void
    {
        $calls = [];
        $runner = $this->createRunner([$this->recordingFinisher('a', $calls)]);

        $malformed = [
            '$value.items.includes("vip")',
            'this is not an expression',
            '$value.role ==',
            '== guest',
            '((',
            '$value.role === ',
        ];
        $configs = array_map(static fn(string $c): array => ['type' => 'a', 'condition' => $c], $malformed);

        $results = $runner->run(['uid' => 1], ['role' => 'guest', 'items' => ['vip']], $configs, $this->request());

        self::assertSame([], $calls, 'No finisher may run for an unparsable condition.');
        foreach (array_keys($malformed) as $index) {
            self::assertTrue($results['a_' . $index]['skipped'] ?? false, 'Condition #' . $index . ' must fail closed.');
        }
    }

    #[Test]
    public function nonStringConditionIsTreatedAsUnconditional(): void
    {
        $calls = [];
        $runner = $this->createRunner([$this->recordingFinisher('a', $calls)]);

        $results = $runner->run(['uid' => 1], [], [['type' => 'a', 'condition' => ['x']]], $this->request());

        self::assertSame(['a'], $calls);
        self::assertTrue($results['a_0']['ran']);
    }

    #[Test]
    public function throwingFinisherIsLoggedWithoutLeakingDetailsAndDoesNotStopTheChain(): void
    {
        $calls = [];
        $logs = [];
        $logger = new class ($logs) extends AbstractLogger {
            /** @param list<array{string, string}> $logs */
            public function __construct(private array &$logs) {}

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->logs[] = [(string)$level, (string)$message];
            }
        };
        $boom = new class implements FinisherInterface {
            public function supports(string $type): bool
            {
                return $type === 'boom';
            }

            public function execute(array $finisherConfig, array $formRecord, array $payload, ServerRequestInterface $request): array
            {
                throw new \RuntimeException('secret-internal-detail');
            }
        };
        $runner = new FinisherRunner(
            [$boom, $this->recordingFinisher('after', $calls)],
            $this->passthroughDispatcher(),
            $this->get(SchemaValidator::class),
            null,
            $logger
        );

        $results = $runner->run(['uid' => 1], [], [['type' => 'boom'], ['type' => 'after']], $this->request());

        self::assertSame(['failed' => true, 'reason' => 'Finisher execution failed'], $results['boom_0']);
        self::assertStringNotContainsString('secret-internal-detail', (string)json_encode($results));
        self::assertSame(['after'], $calls);
        self::assertSame([['error', 'Finisher execution failed']], $logs);
    }

    #[Test]
    public function beforeEventCanAbortAllFinishers(): void
    {
        $calls = [];
        $dispatcher = $this->dispatcher(static function (object $event): void {
            if ($event instanceof BeforeFinisherExecutionEvent) {
                $event->setAborted(true);
            }
        });
        $runner = $this->createRunner([$this->recordingFinisher('a', $calls)], $dispatcher);

        $results = $runner->run(['uid' => 1], [], [['type' => 'a']], $this->request());

        self::assertSame(['aborted' => true], $results);
        self::assertSame([], $calls);
    }

    #[Test]
    public function beforeEventCanAlterFinishersAndPayload(): void
    {
        $calls = [];
        $seenPayloads = [];
        $dispatcher = $this->dispatcher(static function (object $event): void {
            if ($event instanceof BeforeFinisherExecutionEvent) {
                $event->setFinishers([['type' => 'b'], ['type' => 'a']]);
                $event->setPayload(['name' => 'Altered']);
            }
        });
        $a = $this->recordingFinisher('a', $calls, $seenPayloads);
        $b = $this->recordingFinisher('b', $calls, $seenPayloads);
        $runner = $this->createRunner([$a, $b], $dispatcher);

        $results = $runner->run(['uid' => 1], ['name' => 'Original'], [['type' => 'a']], $this->request());

        self::assertSame(['b', 'a'], $calls);
        self::assertSame(['b_0', 'a_1'], array_keys($results));
        self::assertSame([['name' => 'Altered'], ['name' => 'Altered']], $seenPayloads);
    }

    #[Test]
    public function alteredPayloadIsUsedForConditionEvaluation(): void
    {
        $calls = [];
        $dispatcher = $this->dispatcher(static function (object $event): void {
            if ($event instanceof BeforeFinisherExecutionEvent) {
                $event->setPayload(['role' => 'admin']);
            }
        });
        $runner = $this->createRunner([$this->recordingFinisher('a', $calls)], $dispatcher);

        $results = $runner->run(['uid' => 1], ['role' => 'guest'], [['type' => 'a', 'condition' => "\$value.role == 'admin'"]], $this->request());

        self::assertTrue($results['a_0']['ran']);
    }

    #[Test]
    public function afterEventIsDispatchedWithResultsAndCanReplaceThem(): void
    {
        $calls = [];
        $afterEvents = [];
        $dispatcher = $this->dispatcher(static function (object $event) use (&$afterEvents): void {
            if ($event instanceof AfterFormSubmissionEvent) {
                $afterEvents[] = [
                    'form' => $event->getFormRecord(),
                    'payload' => $event->getPayload(),
                    'results' => $event->getFinisherResults(),
                ];
                $event->setFinisherResults(['replaced' => true]);
            }
        });
        $runner = $this->createRunner([$this->recordingFinisher('a', $calls)], $dispatcher);

        $results = $runner->run(['uid' => 7], ['name' => 'Ada'], [['type' => 'a']], $this->request());

        self::assertCount(1, $afterEvents);
        self::assertSame(7, $afterEvents[0]['form']['uid']);
        self::assertSame(['name' => 'Ada'], $afterEvents[0]['payload']);
        self::assertTrue($afterEvents[0]['results']['a_0']['ran']);
        self::assertSame(['replaced' => true], $results);
    }

    #[Test]
    public function afterEventIsNotDispatchedWhenExecutionWasAborted(): void
    {
        $classes = [];
        $dispatcher = $this->dispatcher(static function (object $event) use (&$classes): void {
            $classes[] = $event::class;
            if ($event instanceof BeforeFinisherExecutionEvent) {
                $event->setAborted(true);
            }
        });
        $runner = $this->createRunner([], $dispatcher);

        $runner->run(['uid' => 1], [], [['type' => 'a']], $this->request());

        self::assertSame([BeforeFinisherExecutionEvent::class], $classes);
    }

    #[Test]
    public function customFinisherRegisteredViaDependencyInjectionIsExecuted(): void
    {
        $runner = $this->get(FinisherRunner::class);

        $results = $runner->run(
            ['uid' => 1],
            ['name' => 'Grace'],
            [
                ['type' => 'example_custom', 'option' => 'x'],
                ['type' => 'example_custom', 'condition' => "\$value.name == 'Nobody'"],
            ],
            $this->request()
        );

        self::assertSame(
            ['custom' => true, 'greeting' => 'Hello Grace', 'option' => 'x'],
            $results['example_custom_0']
        );
        self::assertTrue($results['example_custom_1']['skipped'] ?? false);
    }

    #[Test]
    public function customFinisherFixtureExposesBackendMetadata(): void
    {
        $finisher = $this->get(ExampleCustomFinisher::class);

        self::assertInstanceOf(FinisherMetadataInterface::class, $finisher);
        $metadata = $finisher->getMetadata();
        self::assertSame('example_custom', $metadata['type']);
        self::assertSame('option', $metadata['fields'][0]['name'] ?? null);
    }

    #[Test]
    public function builtInFinishersAreAlsoRegisteredInTheRunner(): void
    {
        $results = $this->get(FinisherRunner::class)->run(
            ['uid' => 1],
            [],
            [['type' => 'redirect', 'target' => '/thanks']],
            $this->request()
        );

        self::assertSame('/thanks', $results['redirect_0']['redirectUrl']);
    }

    private function request(): ServerRequestInterface
    {
        return new ServerRequest('https://example.org/_formstudio/submit', 'POST');
    }

    /**
     * @param list<FinisherInterface> $finishers
     */
    private function createRunner(array $finishers, ?EventDispatcherInterface $dispatcher = null): FinisherRunner
    {
        return new FinisherRunner(
            $finishers,
            $dispatcher ?? $this->passthroughDispatcher(),
            $this->get(SchemaValidator::class)
        );
    }

    private function passthroughDispatcher(): EventDispatcherInterface
    {
        return $this->dispatcher(static function (object $event): void {});
    }

    private function dispatcher(\Closure $listener): EventDispatcherInterface
    {
        return new class ($listener) implements EventDispatcherInterface {
            public function __construct(private readonly \Closure $listener) {}

            public function dispatch(object $event): object
            {
                ($this->listener)($event);
                return $event;
            }
        };
    }

    /**
     * @param list<string> $calls
     * @param list<array<string, mixed>>|null $seenPayloads
     */
    private function recordingFinisher(string $type, array &$calls, ?array &$seenPayloads = null): FinisherInterface
    {
        $dummy = [];
        $seen = &$seenPayloads;
        if ($seen === null) {
            $seen = &$dummy;
        }

        return new class ($type, $calls, $seen) implements FinisherInterface {
            /**
             * @param list<string> $calls
             * @param list<array<string, mixed>> $seen
             */
            public function __construct(private readonly string $type, private array &$calls, private array &$seen) {}

            public function supports(string $type): bool
            {
                return $type === $this->type;
            }

            public function execute(array $finisherConfig, array $formRecord, array $payload, ServerRequestInterface $request): array
            {
                $this->calls[] = $this->type;
                $this->seen[] = $payload;
                return ['ran' => true];
            }
        };
    }
}
