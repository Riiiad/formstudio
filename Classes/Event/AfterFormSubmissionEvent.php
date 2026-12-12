<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Event;

use Psr\Http\Message\ServerRequestInterface;

final class AfterFormSubmissionEvent
{
    /**
     * @param array<string, mixed> $formRecord
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $finisherResults
     */
    public function __construct(
        private readonly array $formRecord,
        private readonly array $payload,
        private array $finisherResults,
        private readonly ServerRequestInterface $request,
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
     * @return array<string, mixed>
     */
    public function getFinisherResults(): array
    {
        return $this->finisherResults;
    }

    /**
     * @param array<string, mixed> $finisherResults
     */
    public function setFinisherResults(array $finisherResults): void
    {
        $this->finisherResults = $finisherResults;
    }

    public function getRequest(): ServerRequestInterface
    {
        return $this->request;
    }
}
