import type { FormKitSchemaNode } from '../stores/schemaStore';

/** Node types that open a new naming scope for their (named) children (mirrors the server). */
const SCOPE_TYPES = new Set(['group', 'multi-step', 'step', 'repeater']);
/** Purely presentational nodes that are ignored by the duplicate check (mirrors the server). */
const NON_DATA_TYPES = new Set(['submit', 'reset', 'html', 'contentElement', 'formkit_summary']);

/**
 * Finds nodes sharing a field name within the same naming scope.
 * Returns nodeId -> name for every node involved in a duplicate.
 * Nodes without an id are keyed by a path-based fallback ("path:0.1").
 *
 * Scope rules mirror Classes/Validation/FieldNameUniquenessChecker.php: only NAMED
 * group/multi-step/step/repeater nodes open a new scope; unnamed ones and all other
 * containers share the parent scope.
 */
export function findDuplicateFieldNames(schema: FormKitSchemaNode[]): Map<string, string> {
  const result = new Map<string, string>();

  const checkScope = (nodes: FormKitSchemaNode[], path: string): void => {
    const byName = new Map<string, string[]>();
    collect(nodes, path, byName);
    for (const [name, keys] of byName) {
      if (keys.length > 1) {
        keys.forEach((k) => result.set(k, name));
      }
    }
  };

  const collect = (list: FormKitSchemaNode[], path: string, byName: Map<string, string[]>): void => {
    list.forEach((node, index) => {
      if (!node || typeof node !== 'object') return;
      const type = typeof node.$formkit === 'string' ? node.$formkit : '';
      const name = typeof node.name === 'string' ? node.name : '';
      const nodePath = `${path}${index}.`;
      if (name !== '' && !NON_DATA_TYPES.has(type)) {
        const key = node.id ?? `path:${path}${index}`;
        const keys = byName.get(name) ?? [];
        keys.push(key);
        byName.set(name, keys);
      }
      if (!Array.isArray(node.children) || node.children.length === 0) return;
      if (name !== '' && SCOPE_TYPES.has(type)) {
        checkScope(node.children, nodePath);
      } else {
        collect(node.children, nodePath, byName);
      }
    });
  };

  checkScope(schema, '');
  return result;
}
