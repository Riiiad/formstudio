import { deriveAccept, effectiveMimes } from './uploadTypes';
import { sanitizeBlockHtml, sanitizeInlineHtml } from './htmlSanitizer';

export interface RenderSchemaOptions {
  isPreview?: boolean;
  locale?: string;
  floatingLabels?: boolean;
  challengeEndpoint?: string;
  i18n?: Record<string, string>;
  /** Site `formstudio.uploads.allowedMimes`; when set, file pickers show only what the server accepts. */
  allowedUploadMimes?: string[] | null;
}

const ALLOWED_FORMKIT_TYPES = new Set([
  'text',
  'email',
  'tel',
  'number',
  'textarea',
  'select',
  'checkbox',
  'radio',
  'date',
  'file',
  'hidden',
  'altcha',
  'group',
  'repeater',
  'multi-step',
  'step',
  'html',
  'contentElement',
  'submit',
  'reset',
  'formkit_summary',
]);

const DANGEROUS_NODE_KEYS = new Set([
  'sectionsSchema',
  'sections-schema',
  'slots',
  'plugins',
  'innerHTML',
  'outerHTML',
]);

const DANGEROUS_ATTR_KEYS = new Set(['innerhtml', 'outerhtml', 'style', 'srcdoc']);
const ALLOWED_ON_KEYS = new Set(['onvalue', 'on-value']);

function isDangerousEventKey(key: string): boolean {
  const lower = key.toLowerCase();
  return lower.startsWith('on') && !ALLOWED_ON_KEYS.has(lower);
}

function sanitizeAttrsObject(rawAttrs: unknown): Record<string, unknown> | undefined {
  if (!rawAttrs || typeof rawAttrs !== 'object' || Array.isArray(rawAttrs)) {
    return undefined;
  }
  const safeAttrs: Record<string, unknown> = {};
  for (const [key, value] of Object.entries(rawAttrs as Record<string, unknown>)) {
    if (DANGEROUS_ATTR_KEYS.has(key.toLowerCase()) || isDangerousEventKey(key)) {
      continue;
    }
    safeAttrs[key] = value;
  }
  return safeAttrs;
}

function cloneSafeNode(rawNode: Record<string, unknown>): Record<string, unknown> {
  const safeNode: Record<string, unknown> = {};
  for (const [key, value] of Object.entries(rawNode)) {
    if (DANGEROUS_NODE_KEYS.has(key) || isDangerousEventKey(key)) {
      continue;
    }
    if (key === 'attrs') {
      const safeAttrs = sanitizeAttrsObject(value);
      if (safeAttrs !== undefined) {
        safeNode.attrs = safeAttrs;
      }
      continue;
    }
    safeNode[key] = value;
  }
  return safeNode;
}

const FLOATING_LABEL_TYPES = new Set([
  'text',
  'email',
  'tel',
  'number',
  'textarea',
  'date',
  'password',
  'url',
  'search',
]);

/**
 * Transforms stored FormKit schema nodes into runtime-ready FormKit schema nodes:
 * - Converts `labelHtml` on checkboxes into FormKit's native `sectionsSchema.label.attrs.innerHTML` (sanitized).
 * - Converts `html` notice nodes into sanitized `$el: 'div'` blocks.
 * - Converts `contentElement` nodes into either server-rendered `_renderedHtml` (trusted TYPO3 cObject output)
 *   or a clear Backend Live Preview placeholder.
 * - Maps `outerClass` cleanly onto FormKit's `outer-class` prop.
 */
export function prepareRenderSchema(
  nodes: Array<Record<string, unknown>>,
  options: RenderSchemaOptions = {}
): Array<Record<string, unknown>> {
  if (!Array.isArray(nodes)) {
    return [];
  }
  return nodes
    .map((rawNode) => transformNode(rawNode, options))
    .filter((node): node is Record<string, unknown> => node !== null);
}

/**
 * Gives every rendered node a stable Vue `key` (node id, else type + name). Without keys Vue patches sibling
 * components by position, so a conditional (`if`) field that appears after mount - e.g. as soon as the default
 * value of a radio makes its condition true - is "inserted" by re-using the neighbouring component instance:
 * the new field then renders with the wrong label/options/name (preferred_channel showed the privacy label and
 * posted as `privacy_consent`, the message textarea was replaced by an ALTCHA widget).
 */
function transformNode(
  rawNode: Record<string, unknown>,
  options: RenderSchemaOptions
): Record<string, unknown> | null {
  const node = transformNodeInner(rawNode, options);
  if (node === null || typeof node.key === 'string') {
    return node;
  }
  const id = typeof rawNode.id === 'string' ? rawNode.id.trim() : '';
  const name = typeof rawNode.name === 'string' ? rawNode.name.trim() : '';
  const type = typeof rawNode.$formkit === 'string' ? rawNode.$formkit : 'node';
  const key = id !== '' ? id : name !== '' ? `${type}:${name}` : '';
  if (key !== '') {
    node.key = `fk-${key}`;
  }
  return node;
}

function transformNodeInner(
  rawNode: Record<string, unknown>,
  options: RenderSchemaOptions
): Record<string, unknown> | null {
  if (!rawNode || typeof rawNode !== 'object' || Array.isArray(rawNode)) {
    return null;
  }
  if ('$el' in rawNode || '$cmp' in rawNode) {
    return null;
  }

  const formkitType = typeof rawNode.$formkit === 'string' ? rawNode.$formkit : '';
  if (!ALLOWED_FORMKIT_TYPES.has(formkitType)) {
    return null;
  }

  const node = cloneSafeNode(rawNode);

  // Honest file picker (same rule as the frontend config): accept = field mime rule ∩ site allowedMimes
  if (formkitType === 'file' && Array.isArray(options.allowedUploadMimes)) {
    const accept = deriveAccept(node.accept, effectiveMimes(node.validation, options.allowedUploadMimes));
    if (accept !== '') node.accept = accept;
    else delete node.accept;
  }

  // FormKit's multi-step defaults to allowIncomplete=true, i.e. "Next" would skip steps with invalid required
  // fields. A form builder wizard has to block on the current step unless the schema opts in explicitly.
  if (formkitType === 'multi-step' && typeof node.allowIncomplete !== 'boolean') {
    node.allowIncomplete = false;
  }

  if (formkitType === 'html') {
    const rawHtml = typeof node.innerHtml === 'string' ? node.innerHtml : '';
    const outerClass = typeof node.outerClass === 'string' ? node.outerClass.trim() : '';
    const rendered: Record<string, unknown> = {
      $el: 'div',
      attrs: {
        class: ['tx-formstudio-html-block', outerClass].filter(Boolean).join(' '),
        innerHTML: sanitizeBlockHtml(rawHtml),
      },
    };
    if (typeof node.if === 'string' && node.if.trim() !== '') {
      rendered.if = node.if;
    }
    return rendered;
  }

  // FormKit has no "reset" input type ("Unknown input type" error, nothing rendered). Render a native reset
  // button; FrontendFormApp intercepts the form's reset event and resets the FormKit state through the core API.
  if (formkitType === 'reset') {
    const label = typeof node.label === 'string' && node.label.trim() !== '' ? node.label.trim() : 'Reset';
    const outerClass = typeof node.outerClass === 'string' ? node.outerClass.trim() : '';
    const buttonAttrs: Record<string, unknown> = {
      type: 'reset',
      class: 'formkit-input tx-formstudio-reset',
    };
    if (typeof node.name === 'string' && node.name !== '') buttonAttrs.name = node.name;
    if (typeof node.id === 'string' && node.id !== '') buttonAttrs.id = node.id;
    const rendered: Record<string, unknown> = {
      $el: 'div',
      attrs: { class: ['formkit-outer', 'tx-formstudio-reset-outer', outerClass].filter(Boolean).join(' '), 'data-type': 'reset' },
      children: [{ $el: 'button', attrs: buttonAttrs, children: label }],
    };
    if (typeof node.if === 'string' && node.if.trim() !== '') {
      rendered.if = node.if;
    }
    return rendered;
  }

  if (formkitType === 'contentElement') {
    const ceUid = Number(node.contentElementUid ?? 0);
    const outerClass = typeof node.outerClass === 'string' ? node.outerClass.trim() : '';
    const serverHtml = typeof node._renderedHtml === 'string' ? node._renderedHtml : '';
    const previewFallback =
      ceUid > 0
        ? `<div class="tx-formstudio-ce-placeholder">Embedded TYPO3 Content Element #${ceUid} (rendered on frontend)</div>`
        : '<div class="tx-formstudio-ce-placeholder">Embedded TYPO3 Content Element (set tt_content UID in Settings)</div>';

    const rendered: Record<string, unknown> = {
      $el: 'div',
      attrs: {
        class: ['tx-formstudio-content-element', outerClass].filter(Boolean).join(' '),
        innerHTML: serverHtml !== '' ? serverHtml : options.isPreview ? previewFallback : '',
      },
    };
    if (typeof node.if === 'string' && node.if.trim() !== '') {
      rendered.if = node.if;
    }
    return rendered;
  }

  if (typeof node.outerClass === 'string' && node.outerClass.trim() !== '') {
    node['outer-class'] = node.outerClass.trim();
  }

  if (options.floatingLabels && FLOATING_LABEL_TYPES.has(formkitType)) {
    node.floatingLabel = true;
  } else if (FLOATING_LABEL_TYPES.has(formkitType)) {
    delete node.floatingLabel;
  }

  if (formkitType === 'step') {
    if (typeof node.nextLabel === 'string' && node.nextLabel.trim() !== '') {
      node['next-label'] = node.nextLabel.trim();
    }
    if (typeof node.prevLabel === 'string' && node.prevLabel.trim() !== '') {
      node['previous-label'] = node.prevLabel.trim();
    }
  }

  if (formkitType === 'checkbox' && typeof node.labelHtml === 'string' && node.labelHtml.trim() !== '') {
    node.sectionsSchema = {
      label: {
        attrs: {
          innerHTML: sanitizeInlineHtml(node.labelHtml),
        },
      },
    };
  }

  if (formkitType === 'altcha') {
    if (
      typeof options.challengeEndpoint === 'string' &&
      options.challengeEndpoint.trim() !== ''
    ) {
      const endpoint = options.challengeEndpoint.trim();
      node.challengeEndpoint = endpoint;
      const safeAttrs = sanitizeAttrsObject(node.attrs) ?? {};
      node.attrs = {
        ...safeAttrs,
        challengeEndpoint: endpoint,
      };
    }
    if (options.i18n) {
      node.i18n = options.i18n;
    }
  }

  if (Array.isArray(node.children)) {
    const transformedChildren = (node.children as Array<Record<string, unknown>>)
      .map((child) => transformNode(child, options))
      .filter((child): child is Record<string, unknown> => child !== null);

    if (formkitType === 'multi-step' && Boolean(node.showConfirmationStep)) {
      const locale = (options.locale ?? 'en').toLowerCase();
      const reviewLabel =
        options.i18n?.['ui.review_step'] ||
        (locale.startsWith('de')
          ? 'Prüfen & Absenden'
          : locale.startsWith('fr')
            ? 'Vérifier et confirmer'
            : 'Review & Confirm');
      const excludeTypes =
        typeof node.excludeFromSummary === 'string' && node.excludeFromSummary.trim() !== ''
          ? node.excludeFromSummary.trim()
          : 'hidden,altcha,dropzone,submit,reset,html,contentElement';

      transformedChildren.push({
        $formkit: 'step',
        name: '__confirmation_review',
        label: reviewLabel,
        children: [
          {
            $formkit: 'formkit_summary',
            name: '__summary_view',
            // Snapshot: the review step pushed below must not become part of its own summary schema (circular).
            summarySchema: [{ ...node, children: [...transformedChildren] }],
            excludeTypes,
            locale,
            ...(options.i18n ? { i18n: options.i18n } : {}),
          },
        ],
      });
    }

    node.children = transformedChildren;
  }

  return node;
}
