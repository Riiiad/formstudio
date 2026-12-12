<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Template;

interface FormTemplateProviderInterface
{
    /**
     * @return list<array{
     *     id: string,
     *     name: string,
     *     description: string,
     *     badge?: string,
     *     schema: list<array<string, mixed>>,
     *     finishers: list<array<string, mixed>>,
     *     styling?: array<string, mixed>
     * }>
     */
    public function getTemplates(): array;
}
