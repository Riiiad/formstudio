const INLINE_ALLOWED_TAGS = new Set(['a', 'strong', 'b', 'em', 'i', 'u', 'br', 'span', 'small', 'code']);
const BLOCK_ALLOWED_TAGS = new Set([
  ...INLINE_ALLOWED_TAGS,
  'p',
  'div',
  'h2',
  'h3',
  'h4',
  'h5',
  'ul',
  'ol',
  'li',
  'blockquote',
  'hr',
]);

/** Elements removed together with their whole subtree; any other unknown element is unwrapped. */
const DROP_WITH_CONTENT_TAGS = new Set([
  'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'template',
  'noscript', 'noembed', 'noframes', 'svg', 'math', 'textarea', 'select', 'option', 'title',
  'xmp', 'plaintext', 'head', 'meta', 'link', 'base', 'form', 'input', 'button',
]);

/** Allowed elements that never carry attributes (not even class). */
const NO_ATTRIBUTE_TAGS = new Set(['code']);

const SAFE_URL_PROTOCOLS = /^(?:https?:\/\/|mailto:|tel:|#|\/(?![/\\]))/i;
const CONTROL_CHARS_PATTERN = /[\u0000-\u001f\u007f]/;

/**
 * Validates URLs used for redirects or file downloads.
 * Allows http(s):// URLs and single-slash relative paths while rejecting
 * empty values, control characters, protocol-relative URLs (//), and
 * dangerous schemes (javascript:, data:, vbscript:).
 */
export function isSafeNavigationUrl(url: string): boolean {
  if (typeof url !== 'string') {
    return false;
  }
  const trimmed = url.trim();
  if (trimmed === '' || CONTROL_CHARS_PATTERN.test(trimmed)) {
    return false;
  }
  return /^(?:https?:\/\/|\/(?![/\\]))/i.test(trimmed);
}

/**
 * Walks the untrusted tree (living in the inert template document) and builds the clean
 * output in a separate inert document. Untrusted nodes are never adopted into the live
 * document, so no resource loads or event handlers can fire during sanitizing.
 */
function sanitizeElementTree(source: ParentNode, allowedTags: Set<string>): string {
  const doc = document.implementation.createHTMLDocument('');

  const cleanNode = (node: Node): Node | null => {
    if (node.nodeType === Node.TEXT_NODE) {
      return doc.createTextNode(node.textContent ?? '');
    }

    if (node.nodeType !== Node.ELEMENT_NODE) {
      return null;
    }

    const el = node as HTMLElement;
    const tag = el.tagName.toLowerCase();

    if (DROP_WITH_CONTENT_TAGS.has(tag)) {
      return null;
    }

    if (!allowedTags.has(tag)) {
      const frag = doc.createDocumentFragment();
      for (const child of Array.from(el.childNodes)) {
        const cleanedChild = cleanNode(child);
        if (cleanedChild) frag.appendChild(cleanedChild);
      }
      return frag;
    }

    const cleanEl = doc.createElement(tag);

    if (tag === 'a') {
      const href = (el.getAttribute('href') ?? '').trim();
      if (href !== '' && !CONTROL_CHARS_PATTERN.test(href) && SAFE_URL_PROTOCOLS.test(href)) {
        cleanEl.setAttribute('href', href);
      }
      const target = (el.getAttribute('target') ?? '').trim();
      if (target === '_blank' || target === '_self') {
        cleanEl.setAttribute('target', target);
        if (target === '_blank') {
          cleanEl.setAttribute('rel', 'noopener noreferrer');
        }
      }
    }

    const cls = NO_ATTRIBUTE_TAGS.has(tag) ? '' : (el.getAttribute('class') ?? '').trim();
    if (cls !== '') {
      const safeClasses = cls
        .split(/\s+/)
        .filter((c) => /^[a-zA-Z0-9_-]+$/.test(c))
        .join(' ');
      if (safeClasses !== '') {
        cleanEl.setAttribute('class', safeClasses);
      }
    }

    for (const child of Array.from(el.childNodes)) {
      const cleanedChild = cleanNode(child);
      if (cleanedChild) {
        cleanEl.appendChild(cleanedChild);
      }
    }

    return cleanEl;
  };

  const wrapper = doc.createElement('div');
  for (const child of Array.from(source.childNodes)) {
    const cleaned = cleanNode(child);
    if (cleaned) {
      wrapper.appendChild(cleaned);
    }
  }
  return wrapper.innerHTML;
}

/**
 * Sanitizes inline HTML (e.g. privacy policy / terms links inside checkbox labels).
 */
export function sanitizeInlineHtml(raw: string): string {
  if (!raw || typeof document === 'undefined') {
    return raw ?? '';
  }
  const tpl = document.createElement('template');
  tpl.innerHTML = raw;
  return sanitizeElementTree(tpl.content, INLINE_ALLOWED_TAGS);
}

/**
 * Sanitizes block-level HTML (e.g. static notice blocks or inline thank-you messages).
 */
export function sanitizeBlockHtml(raw: string): string {
  if (!raw || typeof document === 'undefined') {
    return raw ?? '';
  }
  const tpl = document.createElement('template');
  tpl.innerHTML = raw;
  return sanitizeElementTree(tpl.content, BLOCK_ALLOWED_TAGS);
}
