<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Finisher;

/**
 * Optional interface that custom FinisherInterface implementations can implement
 * so the Backend Finishers UI automatically discovers and renders their configuration
 * fields without modifying or rebuilding core Vue assets.
 */
interface FinisherMetadataInterface
{
    /**
     * @return array{
     *     type: string,
     *     label: string,
     *     description?: string,
     *     fields?: list<array{
     *         name: string,
     *         label: string,
     *         type: 'text'|'url'|'number'|'checkbox',
     *         placeholder?: string,
     *         default?: string|int|bool
     *     }>
     * }
     */
    public function getMetadata(): array;
}
