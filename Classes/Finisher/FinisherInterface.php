<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Finisher;

use Psr\Http\Message\ServerRequestInterface;

interface FinisherInterface
{
    public function supports(string $type): bool;

    /**
     * @param array<string, mixed> $finisherConfig
     * @param array<string, mixed> $formRecord
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function execute(
        array $finisherConfig,
        array $formRecord,
        array $payload,
        ServerRequestInterface $request,
    ): array;
}
