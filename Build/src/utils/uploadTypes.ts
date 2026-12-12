/**
 * Upload type policy shared by the builder (mirror of `Rzt\Formstudio\Service\UploadMimePolicy`):
 * the site setting `formstudio.uploads.allowedMimes` is the ceiling, a field's `mime:` rule narrows it.
 */

export const DENIED_UPLOAD_MIMES = new Set([
  'application/x-php',
  'text/x-php',
  'application/x-httpd-php',
  'text/html',
  'application/xhtml+xml',
  'image/svg+xml',
  'application/javascript',
  'text/javascript',
  'application/x-sh',
  'application/x-shellscript',
  'application/x-executable',
  'application/x-msdownload',
]);

export const MIME_EXTENSIONS: Record<string, string[]> = {
  'application/pdf': ['pdf'],
  'image/jpeg': ['jpg', 'jpeg'],
  'image/png': ['png'],
  'image/webp': ['webp'],
  'image/gif': ['gif'],
  'text/plain': ['txt'],
  'text/csv': ['csv'],
  'application/zip': ['zip'],
  'application/msword': ['doc'],
  'application/vnd.openxmlformats-officedocument.wordprocessingml.document': ['docx'],
  'application/vnd.ms-excel': ['xls'],
  'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet': ['xlsx'],
  'application/vnd.ms-powerpoint': ['ppt'],
  'application/vnd.openxmlformats-officedocument.presentationml.presentation': ['pptx'],
  'application/vnd.oasis.opendocument.text': ['odt'],
  'application/vnd.oasis.opendocument.spreadsheet': ['ods'],
  'application/rtf': ['rtf'],
};

const EXTENSION_TO_MIME: Record<string, string> = Object.fromEntries(
  Object.entries(MIME_EXTENSIONS).flatMap(([mime, exts]) => exts.map((ext) => [ext, mime]))
);

/** Reads the allowed upload types from the builder config; null means "no restriction known". */
export function parseAllowedUploadMimes(raw: unknown): string[] | null {
  if (!Array.isArray(raw)) return null;
  return raw
    .filter((item): item is string => typeof item === 'string')
    .map((item) => item.trim())
    .filter((item) => item !== '' && !DENIED_UPLOAD_MIMES.has(item));
}

/** MIME arguments of the first `mime:` / `file_mime:` rule of a validation definition, or null without a rule. */
export function extractRuleMimes(validation: unknown): string[] | null {
  const lists: string[][] = [];
  if (typeof validation === 'string') {
    for (const segment of validation.split('|')) {
      const cleaned = segment.trim().replace(/^[+?*]+/, '').replace(/^\(\d+\)/, '');
      const idx = cleaned.indexOf(':');
      if (idx < 0) continue;
      const name = cleaned.slice(0, idx).trim().toLowerCase();
      if (name === 'mime' || name === 'file_mime') {
        lists.push(cleaned.slice(idx + 1).split(',').map((v) => v.trim()));
      }
    }
  } else if (Array.isArray(validation)) {
    for (const entry of validation) {
      if (Array.isArray(entry) && ['mime', 'file_mime'].includes(String(entry[0]).toLowerCase())) {
        lists.push(entry.slice(1).map((v) => String(v).trim()));
      }
    }
  }
  for (const list of lists) {
    const filtered = list.filter((v) => v !== '');
    if (filtered.length > 0) return filtered.filter((v) => !DENIED_UPLOAD_MIMES.has(v));
  }
  return null;
}

export function effectiveMimes(validation: unknown, siteAllowed: string[]): string[] {
  const rule = extractRuleMimes(validation);
  return rule === null ? [...siteAllowed] : rule.filter((m) => siteAllowed.includes(m));
}

/** Entries of an `accept` string that cannot be matched with the site list. */
export function acceptEntriesOutsideSite(accept: unknown, siteAllowed: string[]): string[] {
  if (typeof accept !== 'string') return [];
  const outside: string[] = [];
  for (const raw of accept.split(',')) {
    const entry = raw.trim();
    if (entry === '') continue;
    if (entry.startsWith('.')) {
      const mime = EXTENSION_TO_MIME[entry.slice(1).toLowerCase()];
      if (!mime || !siteAllowed.includes(mime)) outside.push(entry);
    } else if (entry.endsWith('/*')) {
      const prefix = entry.slice(0, -1);
      if (!siteAllowed.some((m) => m.startsWith(prefix))) outside.push(entry);
    } else if (!siteAllowed.includes(entry)) {
      outside.push(entry);
    }
  }
  return outside;
}

export function deriveAccept(existing: unknown, effective: string[]): string {
  if (effective.length === 0) return '';
  const entries: string[] = [];
  const current = typeof existing === 'string' ? existing.trim() : '';
  if (current === '') {
    for (const mime of effective) {
      for (const ext of MIME_EXTENSIONS[mime] ?? []) entries.push('.' + ext);
      entries.push(mime);
    }
  } else {
    for (const raw of current.split(',')) {
      const entry = raw.trim();
      if (entry === '') continue;
      if (entry.startsWith('.')) {
        const mime = EXTENSION_TO_MIME[entry.slice(1).toLowerCase()];
        if (mime && effective.includes(mime)) entries.push(entry.toLowerCase());
      } else if (entry.endsWith('/*')) {
        if (effective.some((m) => m.startsWith(entry.slice(0, -1)))) entries.push(entry);
      } else if (effective.includes(entry)) {
        entries.push(entry);
      }
    }
  }
  return Array.from(new Set(entries)).join(',');
}
