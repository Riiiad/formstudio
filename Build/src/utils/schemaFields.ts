import type { FormKitSchemaNode } from '../stores/schemaStore';

export interface SelectableOption {
  label: string;
  value: string;
}

export interface SelectableField {
  id: string;
  name: string;
  path: string;
  label: string;
  type: string;
  groupLabel: string;
  options: SelectableOption[];
}

export interface ParsedValidationRule {
  name: string;
  args: string[];
}

export type ConditionOperator =
  | 'equals'
  | 'not_equals'
  | 'is_checked'
  | 'is_not_checked'
  | 'is_not_empty'
  | 'is_empty'
  | 'gt'
  | 'gte'
  | 'lt'
  | 'lte';

export interface ConditionRuleRow {
  field: string;
  operator: ConditionOperator;
  value: string;
}

export interface ParsedConditionGroup {
  enabled: boolean;
  combinator: 'and' | 'or';
  rules: ConditionRuleRow[];
  isCustom: boolean;
}

const CONTAINER_TYPES = new Set(['group', 'multi-step', 'step']);
const SKIP_CONDITION_SOURCE_TYPES = new Set(['hidden', 'submit', 'altcha', 'file', 'group', 'repeater', 'multi-step', 'step']);

export function normalizeNodeOptions(options: FormKitSchemaNode['options']): SelectableOption[] {
  if (!Array.isArray(options)) return [];
  return options.map((opt, idx) => {
    if (typeof opt === 'string') {
      return { label: opt, value: opt };
    }
    return {
      label: typeof opt?.label === 'string' ? opt.label : `Option ${idx + 1}`,
      value: typeof opt?.value === 'string' ? opt.value : `option_${idx + 1}`,
    };
  });
}

/**
 * Recursively collects all interactive fields in the schema so editors can pick them
 * by human-readable label in Condition and Confirm-Field dropdowns.
 */
export function collectAvailableFields(
  nodes: FormKitSchemaNode[],
  excludeNodeId?: string | null,
  parentPath = '',
  parentGroupLabel = ''
): SelectableField[] {
  const result: SelectableField[] = [];

  for (const node of nodes) {
    const type = node.$formkit ?? '';
    const name = (node.name ?? '').trim();
    const label = (node.label ?? name ?? type).trim() || 'Unnamed Field';
    const currentPath = name ? (parentPath ? `${parentPath}.${name}` : name) : parentPath;

    if (
      type &&
      !SKIP_CONDITION_SOURCE_TYPES.has(type) &&
      name &&
      node.id !== excludeNodeId
    ) {
      result.push({
        id: node.id ?? currentPath,
        name,
        path: currentPath,
        label,
        type,
        groupLabel: parentGroupLabel,
        options: normalizeNodeOptions(node.options),
      });
    }

    if (Array.isArray(node.children) && node.children.length > 0) {
      const nextPath = CONTAINER_TYPES.has(type) && name ? currentPath : parentPath;
      const nextGroupLabel = CONTAINER_TYPES.has(type)
        ? (parentGroupLabel ? `${parentGroupLabel} › ${label}` : label)
        : parentGroupLabel;
      result.push(...collectAvailableFields(node.children, excludeNodeId, nextPath, nextGroupLabel));
    }
  }

  return result;
}

/**
 * Parses a FormKit pipe-separated validation string into structured rules.
 * Handles commas inside arguments like "length:5,120" and "mime:application/pdf,image/png".
 */
export function parseValidationString(validation?: string | null): ParsedValidationRule[] {
  if (!validation || typeof validation !== 'string') return [];
  const trimmed = validation.trim();
  if (!trimmed) return [];

  const rules: ParsedValidationRule[] = [];
  for (const rawSegment of trimmed.split('|')) {
    const segment = rawSegment.trim();
    if (!segment) continue;
    const cleaned = segment.replace(/^[+?*]+/, '').replace(/^\(\d+\)/, '');
    const colonIdx = cleaned.indexOf(':');
    if (colonIdx === -1) {
      const name = cleaned.trim();
      if (name) rules.push({ name, args: [] });
    } else {
      const name = cleaned.slice(0, colonIdx).trim();
      const rawArgs = cleaned.slice(colonIdx + 1);
      // Keep regex pattern intact if it starts with /
      if ((name === 'matches' || name === 'regex') && rawArgs.trim().startsWith('/')) {
        rules.push({ name, args: [rawArgs.trim()] });
      } else {
        const args = rawArgs
          .split(',')
          .map((a) => a.trim())
          .filter((a) => a.length > 0);
        rules.push({ name, args });
      }
    }
  }
  return rules;
}

/**
 * Serializes structured validation rules back to a FormKit pipe-separated string.
 */
export function serializeValidationRules(rules: ParsedValidationRule[]): string {
  return rules
    .filter((r) => r.name.trim() !== '')
    .map((r) => {
      const cleanArgs = r.args.map((a) => a.trim()).filter((a) => a !== '');
      return cleanArgs.length > 0 ? `${r.name}:${cleanArgs.join(',')}` : r.name;
    })
    .join('|');
}

export function countValidationRules(validation?: string | null): number {
  return parseValidationString(validation).length;
}

export function isNodeRequired(node: FormKitSchemaNode): boolean {
  const rules = parseValidationString(node.validation);
  return rules.some((r) => r.name === 'required' || r.name === 'accepted');
}

function splitClausesOutsideQuotes(expr: string, delimiter: '&&' | '||'): string[] {
  const parts: string[] = [];
  let current = '';
  let inSingle = false;
  let inDouble = false;
  let depth = 0;

  for (let i = 0; i < expr.length; i++) {
    const ch = expr[i];
    if (ch === "'" && !inDouble && expr[i - 1] !== '\\') {
      inSingle = !inSingle;
    } else if (ch === '"' && !inSingle && expr[i - 1] !== '\\') {
      inDouble = !inDouble;
    } else if (!inSingle && !inDouble) {
      if (ch === '(') depth++;
      else if (ch === ')' && depth > 0) depth--;
      else if (depth === 0 && expr.slice(i, i + delimiter.length) === delimiter) {
        parts.push(current.trim());
        current = '';
        i += delimiter.length - 1;
        continue;
      }
    }
    current += ch;
  }
  if (current.trim()) parts.push(current.trim());
  return parts;
}

function parseSingleClause(clause: string): ConditionRuleRow | null {
  const trimmed = clause.trim();
  if (!trimmed) return null;

  // Negated truthy: !$value.foo or !$get(foo).value
  const negMatch = trimmed.match(
    /^!\s*\$?(?:value\.([a-zA-Z0-9_.-]+)|get\(([a-zA-Z0-9_.-]+)\)\.value)$/
  );
  if (negMatch) {
    return {
      field: negMatch[1] || negMatch[2] || '',
      operator: 'is_empty',
      value: '',
    };
  }

  // Standard comparison or truthy
  const match = trimmed.match(
    /^\$?(?:value\.([a-zA-Z0-9_.-]+)|get\(([a-zA-Z0-9_.-]+)\)\.value)\s*(?:(===|!==|==|!=|>=|<=|>|<)\s*(.+))?$/
  );
  if (!match) return null;

  const field = match[1] || match[2] || '';
  const op = match[3] || '';
  const rawVal = (match[4] || '').trim();

  if (!op) {
    return { field, operator: 'is_not_empty', value: '' };
  }

  if ((op === '==' || op === '===') && rawVal === 'true') {
    return { field, operator: 'is_checked', value: 'true' };
  }
  if (((op === '!=' || op === '!==') && rawVal === 'true') || ((op === '==' || op === '===') && rawVal === 'false')) {
    return { field, operator: 'is_not_checked', value: 'false' };
  }

  const unquoted = rawVal.replace(/^['"]|['"]$/g, '').replace(/\\'/g, "'");

  if ((op === '!=' || op === '!==') && unquoted === '') {
    return { field, operator: 'is_not_empty', value: '' };
  }
  if ((op === '==' || op === '===') && unquoted === '') {
    return { field, operator: 'is_empty', value: '' };
  }

  const operatorMap: Record<string, ConditionOperator> = {
    '==': 'equals',
    '===': 'equals',
    '!=': 'not_equals',
    '!==': 'not_equals',
    '>': 'gt',
    '>=': 'gte',
    '<': 'lt',
    '<=': 'lte',
  };

  return {
    field,
    operator: operatorMap[op] ?? 'equals',
    value: unquoted,
  };
}

/**
 * Parses a FormKit `if` expression into visual condition builder state.
 */
export function parseConditionExpression(expr?: string | null): ParsedConditionGroup {
  const trimmed = (expr ?? '').trim();
  if (!trimmed) {
    return { enabled: false, combinator: 'and', rules: [], isCustom: false };
  }

  const orParts = splitClausesOutsideQuotes(trimmed, '||');
  const andParts = splitClausesOutsideQuotes(trimmed, '&&');

  // Mixed && and || at top level -> preserve in advanced custom mode
  if (orParts.length > 1 && andParts.length > 1) {
    return { enabled: true, combinator: 'and', rules: [], isCustom: true };
  }

  const combinator: 'and' | 'or' = orParts.length > 1 ? 'or' : 'and';
  const rawClauses = orParts.length > 1 ? orParts : andParts;
  const parsedRules: ConditionRuleRow[] = [];

  for (const clause of rawClauses) {
    const parsed = parseSingleClause(clause);
    if (!parsed) {
      return { enabled: true, combinator: 'and', rules: [], isCustom: true };
    }
    parsedRules.push(parsed);
  }

  return {
    enabled: true,
    combinator,
    rules: parsedRules,
    isCustom: false,
  };
}

function escapeJsSingleQuoted(val: string): string {
  return val.replace(/\\/g, '\\\\').replace(/'/g, "\\'");
}

/**
 * Serializes visual condition rows into a FormKit + PHP SchemaValidator expression using `$value.<path>`.
 */
export function serializeConditionGroup(
  combinator: 'and' | 'or',
  rules: ConditionRuleRow[],
  fieldsByPath: Map<string, SelectableField>
): string {
  const clauses: string[] = [];

  for (const rule of rules) {
    const fieldPath = rule.field.trim();
    if (!fieldPath) continue;
    const fieldMeta = fieldsByPath.get(fieldPath);
    const refExpr = `$value.${fieldPath}`;

    switch (rule.operator) {
      case 'is_checked':
        clauses.push(`${refExpr} == true`);
        break;
      case 'is_not_checked':
        clauses.push(`${refExpr} != true`);
        break;
      case 'is_not_empty':
        clauses.push(`${refExpr}`);
        break;
      case 'is_empty':
        clauses.push(`!${refExpr}`);
        break;
      case 'gt':
      case 'gte':
      case 'lt':
      case 'lte': {
        const sym = rule.operator === 'gt' ? '>' : rule.operator === 'gte' ? '>=' : rule.operator === 'lt' ? '<' : '<=';
        const num = rule.value.trim();
        if (num !== '' && !Number.isNaN(Number(num))) {
          clauses.push(`${refExpr} ${sym} ${num}`);
        } else {
          clauses.push(`${refExpr} ${sym} '${escapeJsSingleQuoted(rule.value)}'`);
        }
        break;
      }
      case 'equals':
      case 'not_equals': {
        const sym = rule.operator === 'equals' ? '==' : '!=';
        if (fieldMeta?.type === 'number' && rule.value.trim() !== '' && !Number.isNaN(Number(rule.value.trim()))) {
          clauses.push(`${refExpr} ${sym} ${rule.value.trim()}`);
        } else {
          clauses.push(`${refExpr} ${sym} '${escapeJsSingleQuoted(rule.value)}'`);
        }
        break;
      }
    }
  }

  const glue = combinator === 'or' ? ' || ' : ' && ';
  return clauses.join(glue);
}

/**
 * Generates a clean machine-safe field name slug from a human-readable label.
 */
export function slugifyFieldName(label: string): string {
  return label
    .toLowerCase()
    .replace(/ä/g, 'ae')
    .replace(/ö/g, 'oe')
    .replace(/ü/g, 'ue')
    .replace(/ß/g, 'ss')
    .replace(/[^a-z0-9]+/g, '_')
    .replace(/^_+|_+$/g, '')
    .slice(0, 48);
}
