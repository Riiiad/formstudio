/**
 * Turns a stored submission payload into a flat, ordered list of display entries
 * (group headings, scalar values, uploaded files) with readable labels taken from the form schema.
 */
import { t } from './i18n';

export interface SubmissionFile {
  name: string;
  mime: string;
  size: number;
  publicUrl: string;
  fileUid?: number;
  identifier?: string;
}

export interface SubmissionEntry {
  kind: 'group' | 'field' | 'files';
  /** Dotted payload path, e.g. `wizard.person.full_name`. */
  path: string;
  /** Last path segment (the field name). */
  key: string;
  /** Readable label from the schema, or null when the schema has none. */
  label: string | null;
  depth: number;
  value?: string;
  files?: SubmissionFile[];
}

type SchemaNode = Record<string, unknown>;

function isRecord(value: unknown): value is Record<string, unknown> {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

/**
 * Maps payload paths (and, as fallback, bare field names) to schema labels. Named containers
 * (multi-step, step, group, repeater) prefix the paths of their children like the submit payload does.
 */
export function buildLabelMap(schema: unknown): Record<string, string> {
  const labels: Record<string, string> = {};
  const walk = (nodes: unknown, prefix: string): void => {
    if (!Array.isArray(nodes)) return;
    for (const raw of nodes) {
      if (!isRecord(raw)) continue;
      const node = raw as SchemaNode;
      const name = typeof node.name === 'string' ? node.name.trim() : '';
      const label = typeof node.label === 'string' ? node.label.trim() : '';
      const path = name !== '' ? (prefix !== '' ? `${prefix}.${name}` : name) : prefix;
      if (name !== '' && label !== '') {
        labels[path] = label;
        labels[`#${name}`] ??= label;
      }
      walk(node.children, path);
    }
  };
  walk(schema, '');
  return labels;
}

/** Parses the schema of a form record (`schema` array or `schema_json` string). */
export function schemaOfForm(form: Record<string, unknown> | undefined): unknown {
  if (!form) return [];
  const raw = form.schema ?? form.schema_json;
  if (typeof raw === 'string') {
    try {
      return JSON.parse(raw);
    } catch {
      return [];
    }
  }
  return raw ?? [];
}

function lookupLabel(labels: Record<string, string>, path: string, key: string): string | null {
  return labels[path] ?? labels[`#${key}`] ?? null;
}

function asFile(item: unknown): SubmissionFile | null {
  if (!isRecord(item) || typeof item.name !== 'string') return null;
  if (!('fileUid' in item) && !('identifier' in item) && !('publicUrl' in item)) return null;
  return {
    name: item.name,
    mime: typeof item.mime === 'string' ? item.mime : '',
    size: Number(item.size ?? 0) || 0,
    publicUrl: typeof item.publicUrl === 'string' ? item.publicUrl : '',
    fileUid: typeof item.fileUid === 'number' ? item.fileUid : Number(item.fileUid ?? 0) || 0,
    identifier: typeof item.identifier === 'string' ? item.identifier : '',
  };
}

function scalarToString(value: unknown): string {
  if (value === null || value === undefined) return '';
  if (typeof value === 'boolean') return value ? t('common.yes', 'Yes') : t('common.no', 'No');
  if (typeof value === 'object') return JSON.stringify(value);
  return String(value);
}

export function buildSubmissionEntries(
  payload: Record<string, unknown>,
  flatFields: Record<string, string>,
  labels: Record<string, string>,
): SubmissionEntry[] {
  const entries: SubmissionEntry[] = [];

  const walk = (value: Record<string, unknown>, prefix: string, depth: number): void => {
    for (const [key, child] of Object.entries(value)) {
      const path = prefix !== '' ? `${prefix}.${key}` : key;
      const label = lookupLabel(labels, path, key);
      if (isRecord(child)) {
        entries.push({ kind: 'group', path, key, label, depth });
        walk(child, path, depth + 1);
        continue;
      }
      if (Array.isArray(child)) {
        const files = child.map(asFile);
        if (child.length > 0 && files.every((f) => f !== null)) {
          entries.push({ kind: 'files', path, key, label, depth, files: files as SubmissionFile[] });
          continue;
        }
        if (child.some((item) => isRecord(item))) {
          // Repeater rows: one numbered group per row.
          entries.push({ kind: 'group', path, key, label, depth });
          child.forEach((row, index) => {
            const rowPath = `${path}.${index}`;
            const rowKey = String(index + 1);
            if (isRecord(row)) {
              entries.push({ kind: 'group', path: rowPath, key: rowKey, label: `#${rowKey}`, depth: depth + 1 });
              walk(row, rowPath, depth + 2);
            } else {
              entries.push({ kind: 'field', path: rowPath, key: rowKey, label: `#${rowKey}`, depth: depth + 1, value: scalarToString(row) });
            }
          });
          continue;
        }
      }
      entries.push({
        kind: 'field',
        path,
        key,
        label,
        depth,
        value: flatFields[path] ?? (Array.isArray(child) ? child.map(scalarToString).join(', ') : scalarToString(child)),
      });
    }
  };

  walk(payload, '', 0);
  return entries;
}

export function formatFileSize(bytes: number): string {
  if (!bytes || bytes <= 0) return '';
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
  return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
}

/** Fills the `__PAGE_ID__` placeholder of the module URL template from the builder config; '' when unavailable. */
export function pageModuleUrl(template: string, pageUid: number): string {
  if (template === '' || pageUid <= 0) return '';
  return template.replace('__PAGE_ID__', String(pageUid));
}

/**
 * Safely appends query parameters to a TYPO3 AJAX URL (which may be relative like
 * `/typo3/ajax/...?token=abc`), returning '' when `baseUrl` is empty.
 */
export function appendQueryParams(baseUrl: string, params: Record<string, string | number>): string {
  if (!baseUrl) return '';
  const query = Object.entries(params)
    .map(([key, value]) => `${encodeURIComponent(key)}=${encodeURIComponent(String(value))}`)
    .join('&');
  if (query === '') return baseUrl;
  const separator = baseUrl.includes('?') ? (baseUrl.endsWith('?') || baseUrl.endsWith('&') ? '' : '&') : '?';
  return `${baseUrl}${separator}${query}`;
}
