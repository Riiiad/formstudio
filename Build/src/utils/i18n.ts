/**
 * Lightweight TYPO3 Backend i18n helper reading labels populated by
 * PageRenderer::addInlineLanguageLabelFile() on window.TYPO3.lang.
 */
export function t(
  key: string,
  fallback: string,
  ...args: Array<string | number>
): string {
  const langMap = typeof window !== 'undefined' ? window.TYPO3?.lang : undefined;
  const raw = langMap?.[`formstudio.${key}`] ?? langMap?.[key];
  let template = typeof raw === 'string' && raw.trim() !== '' ? raw : fallback;

  if (args.length > 0) {
    let idx = 0;
    template = template.replace(/%[sd]/g, (match) => {
      if (idx >= args.length) {
        return match;
      }
      return String(args[idx++]);
    });
  }

  return template;
}
