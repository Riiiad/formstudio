import type { FormKitSchemaNode } from '../stores/schemaStore';
import { findDuplicateFieldNames } from './fieldNames';

export interface SchemaJsonError {
  path: string;
  message: string;
}

export interface SchemaJsonValidationResult {
  valid: boolean;
  errors: SchemaJsonError[];
  schema?: FormKitSchemaNode[];
}

const NAME_PATTERN = /^[A-Za-z_][A-Za-z0-9_-]*$/;
const FORBIDDEN_KEYS = new Set([
  '$el',
  '$cmp',
  'slots',
  'plugins',
  'sectionsschema',
  'sections-schema',
  'section-schema',
  'innerhtml',
  'outerhtml',
  'v-html',
  '__proto__',
  'constructor',
  'prototype',
]);
const ALLOWED_ON_KEYS = new Set(['onvalue', 'on-value']);

function isPlainObject(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function positionToLineColumn(text: string, position: number): string {
  const before = text.slice(0, position);
  const line = before.split('\n').length;
  const column = position - before.lastIndexOf('\n');
  return `${line}:${column}`;
}

function describeParseError(text: string, error: unknown): string {
  const message = error instanceof Error ? error.message : String(error);
  const posMatch = /position (\d+)/.exec(message);
  if (posMatch) {
    return `${message} (line:column ${positionToLineColumn(text, Number(posMatch[1]))})`;
  }
  // V8 reports no position for some errors but quotes a snippet around it.
  const snippetMatch = /Unexpected token '(.)', ("?)(\.\.\.)?([\s\S]*?)(\.\.\.)?"? is not valid JSON/.exec(message);
  if (snippetMatch) {
    const [, token, , lead, snippet] = snippetMatch;
    const start = text.indexOf(snippet);
    if (start >= 0) {
      const offset = lead ? Math.min(10, snippet.length - 1) : Math.max(0, snippet.indexOf(token));
      return `${message} (line:column ${positionToLineColumn(text, start + offset)})`;
    }
  }
  const lineMatch = /line (\d+) column (\d+)/.exec(message);
  if (lineMatch) {
    return `${message} (line:column ${lineMatch[1]}:${lineMatch[2]})`;
  }
  return message;
}

function scanForbiddenKeys(value: unknown, path: string, errors: SchemaJsonError[]): void {
  if (Array.isArray(value)) {
    value.forEach((item, i) => scanForbiddenKeys(item, `${path}[${i}]`, errors));
    return;
  }
  if (!isPlainObject(value)) return;
  for (const [key, child] of Object.entries(value)) {
    const lower = key.toLowerCase();
    if (
      FORBIDDEN_KEYS.has(lower) ||
      (lower.startsWith('on') && !ALLOWED_ON_KEYS.has(lower))
    ) {
      errors.push({ path: `${path}.${key}`, message: `Key "${key}" is not allowed.` });
    }
    scanForbiddenKeys(child, `${path}.${key}`, errors);
  }
}

function validateNodes(
  nodes: unknown[],
  path: string,
  allowed: Set<string> | null,
  errors: SchemaJsonError[],
): void {
  nodes.forEach((node, index) => {
    const nodePath = `${path}[${index}]`;
    if (!isPlainObject(node)) {
      errors.push({ path: nodePath, message: 'Node must be an object.' });
      return;
    }
    const type = node.$formkit;
    if (typeof type !== 'string' || type.trim() === '') {
      errors.push({
        path: nodePath,
        message: 'Node needs a non-empty "$formkit" string ($el / $cmp nodes are not allowed).',
      });
    } else if (allowed && !allowed.has(type)) {
      errors.push({ path: `${nodePath}.$formkit`, message: `Unknown node type "${type}".` });
    }
    if ('name' in node && node.name !== undefined) {
      if (typeof node.name !== 'string' || !NAME_PATTERN.test(node.name)) {
        errors.push({
          path: `${nodePath}.name`,
          message: 'Name must start with a letter or underscore and contain only letters, digits, "_" or "-".',
        });
      }
    }
    if ('children' in node && node.children !== undefined) {
      if (!Array.isArray(node.children)) {
        errors.push({ path: `${nodePath}.children`, message: '"children" must be an array.' });
      } else {
        validateNodes(node.children, `${nodePath}.children`, allowed, errors);
      }
    }
  });
}

export function validateSchemaJson(
  text: string,
  options: { allowedNodeTypes?: string[] } = {},
): SchemaJsonValidationResult {
  let parsed: unknown;
  try {
    parsed = JSON.parse(text);
  } catch (error) {
    return { valid: false, errors: [{ path: '$', message: describeParseError(text, error) }] };
  }
  if (!Array.isArray(parsed)) {
    return { valid: false, errors: [{ path: '$', message: 'Root must be an array of nodes.' }] };
  }

  const errors: SchemaJsonError[] = [];
  const allowed = options.allowedNodeTypes ? new Set(options.allowedNodeTypes) : null;
  validateNodes(parsed, '$', allowed, errors);
  scanForbiddenKeys(parsed, '$', errors);

  if (errors.length === 0) {
    const duplicates = findDuplicateFieldNames(parsed as FormKitSchemaNode[]);
    for (const name of new Set(duplicates.values())) {
      errors.push({ path: '$', message: `Field name "${name}" is used more than once in the same section.` });
    }
  }

  if (errors.length > 0) {
    return { valid: false, errors };
  }
  return { valid: true, errors: [], schema: parsed as FormKitSchemaNode[] };
}
