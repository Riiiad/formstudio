import type { InjectionKey } from 'vue';

/**
 * Page TSconfig (`mod.web_formstudio.*`) values handed to the builder by the backend module.
 * Provided once in `backend-builder.ts` and injected by the components that consume them.
 */
export const BUILDER_CONFIG_KEY: InjectionKey<Record<string, unknown>> = Symbol('formstudioBuilderConfig');

export interface ValidationPreset {
  id: string;
  label: string;
  pattern: string;
}

export interface MimePreset {
  id: string;
  label: string;
  mimes: string[];
}

export interface FormClassOption {
  value: string;
  label: string;
}

function asRecord(value: unknown): Record<string, unknown> | null {
  return value && typeof value === 'object' && !Array.isArray(value)
    ? (value as Record<string, unknown>)
    : null;
}

function nonEmptyString(value: unknown): string {
  return typeof value === 'string' ? value.trim() : '';
}

/**
 * `mod.web_formstudio.validationPresets.<id>.label` + `.pattern`, or the shorthand
 * `validationPresets.<id> = /pattern/` (the id is then used as label).
 */
export function parseValidationPresets(raw: unknown): ValidationPreset[] {
  const record = asRecord(raw);
  if (!record) return [];
  const presets: ValidationPreset[] = [];
  for (const [id, entry] of Object.entries(record)) {
    if (typeof entry === 'string') {
      const pattern = entry.trim();
      if (pattern !== '') presets.push({ id, label: id, pattern });
      continue;
    }
    const obj = asRecord(entry);
    const pattern = nonEmptyString(obj?.pattern);
    if (pattern !== '') {
      presets.push({ id, label: nonEmptyString(obj?.label) || id, pattern });
    }
  }
  return presets;
}

/**
 * `mod.web_formstudio.mimePresets.<id>.label` + `.mimes` (comma separated string or numbered list),
 * or the shorthand `mimePresets.<id> = application/pdf, image/png`.
 */
export function parseMimePresets(raw: unknown): MimePreset[] {
  const record = asRecord(raw);
  if (!record) return [];
  const toList = (value: unknown): string[] => {
    const items: unknown[] = Array.isArray(value)
      ? value
      : asRecord(value)
        ? Object.values(value as Record<string, unknown>)
        : typeof value === 'string'
          ? value.split(',')
          : [];
    return items
      .map((item) => nonEmptyString(item))
      .filter((item) => /^[a-z0-9][a-z0-9!#$&^_.+-]*\/[a-z0-9*][a-z0-9!#$&^_.+*-]*$/i.test(item));
  };

  const presets: MimePreset[] = [];
  for (const [id, entry] of Object.entries(record)) {
    const obj = asRecord(entry);
    const mimes = toList(obj ? obj.mimes : entry);
    if (mimes.length > 0) {
      presets.push({ id, label: (obj ? nonEmptyString(obj.label) : '') || id, mimes });
    }
  }
  return presets;
}

export function parseFormClassOptions(raw: unknown): FormClassOption[] {
  if (!Array.isArray(raw)) return [];
  const options: FormClassOption[] = [];
  for (const item of raw) {
    const obj = asRecord(item);
    const value = nonEmptyString(obj?.value);
    if (value !== '') {
      options.push({ value, label: nonEmptyString(obj?.label) || value });
    }
  }
  return options;
}

/** Page module URL template (`__PAGE_ID__` placeholder) built by the backend module through the UriBuilder. */
export function parsePageModuleUrlTemplate(raw: unknown): string {
  return typeof raw === 'string' && raw.includes('__PAGE_ID__') ? raw : '';
}

export interface BuilderPermissions {
  expert_mode: boolean;
  json: boolean;
  styling_css: boolean;
  finishers: boolean;
  finishers_webhook: boolean;
  ai_generator: boolean;
  forms_delete: boolean;
  submissions_delete: boolean;
  submissions_export: boolean;
  submissions_files: boolean;
}

export const DEFAULT_PERMISSIONS: BuilderPermissions = {
  expert_mode: true,
  json: true,
  styling_css: true,
  finishers: true,
  finishers_webhook: true,
  ai_generator: true,
  forms_delete: true,
  submissions_delete: true,
  submissions_export: true,
  submissions_files: true,
};

/**
 * Parses `builderConfig.permissions` from the backend module.
 * Defaults all flags to `true` when omitted so legacy callers and standalone mounts remain unrestricted.
 */
export function parsePermissions(raw: unknown): BuilderPermissions {
  const obj = asRecord(raw);
  if (!obj) {
    return { ...DEFAULT_PERMISSIONS };
  }
  return {
    expert_mode: Boolean(obj.expert_mode),
    json: Boolean(obj.json),
    styling_css: Boolean(obj.styling_css),
    finishers: Boolean(obj.finishers),
    finishers_webhook: Boolean(obj.finishers_webhook),
    ai_generator: Boolean(obj.ai_generator),
    forms_delete: Boolean(obj.forms_delete),
    submissions_delete: Boolean(obj.submissions_delete),
    submissions_export: Boolean(obj.submissions_export),
    submissions_files: Boolean(obj.submissions_files),
  };
}

/** Resolves initial editor mode (`simple` or `expert`), forcing `simple` when `expert_mode` is denied. */
export function parseDefaultMode(
  raw: unknown,
  permissions: BuilderPermissions
): 'simple' | 'expert' {
  if (!permissions.expert_mode) {
    return 'simple';
  }
  return raw === 'simple' ? 'simple' : 'expert';
}
