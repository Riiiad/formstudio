<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Event;

use Psr\Http\Message\ServerRequestInterface;

final class BeforeFinisherExecutionEvent
{
    /**
     * @param array<string, mixed> $formRecord
     * @param array<string, mixed> $payload
     * @param array<int, array<string, mixed>> $finishers
     */
    public function __construct(
        private readonly array $formRecord,
        private array $payload,
        private array $finishers,
        private readonly ServerRequestInterface $request,
        private bool $aborted = false,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function getFormRecord(): array
    {
        return $this->formRecord;
    }

    /**
     * @return array<string, mixed>
     */
    public function getPayload(): array
    {
        return $this->payload;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function setPayload(array $payload): void
    {
        $this->payload = $payload;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getFinishers(): array
    {
        return $this->finishers;
    }

    /**
     * @param array<int, array<string, mixed>> $finishers
     */
    public function setFinishers(array $finishers): void
    {
        $this->finishers = $finishers;
    }

    public function getRequest(): ServerRequestInterface
    {
        return $this->request;
    }

    public function isAborted(): bool
    {
        return $this->aborted;
    }

    public function setAborted(bool $aborted): void
    {
        $this->aborted = $aborted;
    }
}
