<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Input;

interface InputMetadataInterface
{
    public function getType(): string;

    /**
     * @return array{
     *     type: string,
     *     title: string,
     *     category: string,
     *     defaultNode: array<string, mixed>
     * }
     */
    public function getMetadata(): array;
}
