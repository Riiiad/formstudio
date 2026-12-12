<?php

declare(strict_types=1);

namespace Rzt\Formstudio\Validation;

/**
 * Detects duplicate field names inside the same naming scope of a FormKit schema.
 *
 * Scopes mirror {@see SchemaValidator} payload nesting: named `group`, `multi-step`, `step`
 * and `repeater` nodes open a new scope for their children (the node's own name is checked in
 * the parent scope). Unnamed group-like nodes and every other container share the parent scope.
 * Nodes without a name and purely presentational nodes (submit, reset, html, contentElement,
 * formkit_summary) are ignored.
 */
final class FieldNameUniquenessChecker
{
    private const SCOPE_TYPES = ['group', 'multi-step', 'step', 'repeater'];
    private const NON_DATA_TYPES = ['submit', 'reset', 'html', 'contentElement', 'formkit_summary'];

    /**
     * @param array<int|string, mixed> $schema
     * @return list<string> Duplicated names; names inside nested scopes are prefixed with their scope path (e.g. "address.street")
     */
    public function findDuplicates(array $schema): array
    {
        $duplicates = [];
        $this->checkScope($schema, '', $duplicates);

        return array_keys($duplicates);
    }

    /**
     * @param array<int|string, mixed> $nodes
     * @param array<string, true> $duplicates
     */
    private function checkScope(array $nodes, string $pathPrefix, array &$duplicates): void
    {
        $seen = [];
        $this->collect($nodes, $pathPrefix, $seen, $duplicates);
    }

    /**
     * @param array<int|string, mixed> $nodes
     * @param array<string, true> $seen
     * @param array<string, true> $duplicates
     */
    private function collect(array $nodes, string $pathPrefix, array &$seen, array &$duplicates): void
    {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }

            $type = isset($node['$formkit']) && is_string($node['$formkit']) ? $node['$formkit'] : null;
            $name = isset($node['name']) && is_string($node['name']) && $node['name'] !== '' ? $node['name'] : null;
            $children = isset($node['children']) && is_array($node['children']) ? $node['children'] : [];

            if ($name !== null && !in_array($type, self::NON_DATA_TYPES, true)) {
                if (isset($seen[$name])) {
                    $duplicates[$pathPrefix !== '' ? $pathPrefix . '.' . $name : $name] = true;
                }
                $seen[$name] = true;
            }

            if ($children === []) {
                continue;
            }

            if ($name !== null && in_array($type, self::SCOPE_TYPES, true)) {
                $this->checkScope($children, $pathPrefix !== '' ? $pathPrefix . '.' . $name : $name, $duplicates);
            } else {
                $this->collect($children, $pathPrefix, $seen, $duplicates);
            }
        }
    }
}
