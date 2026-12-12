import { defineStore } from 'pinia';
import { computed, ref, watch } from 'vue';
import { findDuplicateFieldNames } from '../utils/fieldNames';
import { COUNTRY_OPTIONS } from '../utils/countries';

export interface LayoutPreset {
  label: string;
  value: string;
}

export interface SiteLanguageOption {
  id?: number;
  code: string;
  locale: string;
  title: string;
  flag?: string;
}

export interface FieldTranslationOverlay {
  label?: string;
  labelHtml?: string;
  placeholder?: string;
  help?: string;
  innerHtml?: string;
  nextLabel?: string;
  prevLabel?: string;
  options?: Record<string, string>;
}

export interface FinisherTranslationOverlay {
  subject?: string;
  buttonLabel?: string;
  messageHtml?: string;
}

export interface FormLanguageOverlay {
  title?: string;
  submitLabel?: string;
  fields?: Record<string, FieldTranslationOverlay>;
  finishers?: Record<string, FinisherTranslationOverlay>;
}

export interface FormTranslationsMap {
  _translationFile?: string;
  [locale: string]: FormLanguageOverlay | string | undefined;
}

export interface RecordTranslationEntry {
  uid: number;
  languageId: number;
  title: string;
  hidden: boolean;
  overlay: FormLanguageOverlay;
}

export interface FormStylingConfig {
  floatingLabels: boolean;
  labelLayout: 'stacked' | 'horizontal';
  density: 'compact' | 'comfortable' | 'spacious';
  radius: 'sharp' | 'rounded' | 'pill';
  surface: 'clean' | 'card' | 'tinted';
  accentColor: string;
  submitAlign: 'left' | 'full' | 'right';
  submitLabel: string;
  customFormClass: string;
}

export const DEFAULT_FORM_STYLING: FormStylingConfig = {
  floatingLabels: false,
  labelLayout: 'stacked',
  density: 'comfortable',
  radius: 'rounded',
  surface: 'clean',
  accentColor: '#1d4ed8',
  submitAlign: 'left',
  submitLabel: '',
  customFormClass: '',
};

export function normalizeFormStyling(raw?: Partial<FormStylingConfig> | null): FormStylingConfig {
  if (!raw || typeof raw !== 'object') {
    return { ...DEFAULT_FORM_STYLING };
  }
  return {
    floatingLabels: Boolean(raw.floatingLabels),
    labelLayout: raw.labelLayout === 'horizontal' ? 'horizontal' : 'stacked',
    density: raw.density === 'compact' || raw.density === 'spacious' ? raw.density : 'comfortable',
    radius: raw.radius === 'sharp' || raw.radius === 'pill' ? raw.radius : 'rounded',
    surface: raw.surface === 'card' || raw.surface === 'tinted' ? raw.surface : 'clean',
    accentColor:
      typeof raw.accentColor === 'string' && /^#[0-9a-fA-F]{6}$/.test(raw.accentColor.trim())
        ? raw.accentColor.trim()
        : DEFAULT_FORM_STYLING.accentColor,
    submitAlign: raw.submitAlign === 'full' || raw.submitAlign === 'right' ? raw.submitAlign : 'left',
    submitLabel: typeof raw.submitLabel === 'string' ? raw.submitLabel : '',
    customFormClass: typeof raw.customFormClass === 'string' ? raw.customFormClass : '',
  };
}

let siteStylingDefaults: Partial<FormStylingConfig> = {};

/**
 * Registers Page TSconfig `mod.web_formstudio.stylingDefaults.` as the base styling of NEW forms.
 * TSconfig values are strings, so booleans are coerced explicitly; every value is still
 * validated by `normalizeFormStyling` when applied.
 */
export function setFormStylingDefaults(raw: unknown): void {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) {
    siteStylingDefaults = {};
    return;
  }
  const source = raw as Record<string, unknown>;
  const partial: Record<string, unknown> = {};
  for (const key of Object.keys(DEFAULT_FORM_STYLING)) {
    if (source[key] === undefined || source[key] === null) continue;
    partial[key] =
      key === 'floatingLabels'
        ? source[key] === true || source[key] === 1 || source[key] === '1' || String(source[key]).toLowerCase() === 'true'
        : source[key];
  }
  siteStylingDefaults = partial as Partial<FormStylingConfig>;
}

/** Styling for a brand-new form: built-in defaults overlaid with the configured site defaults. */
export function newFormStyling(): FormStylingConfig {
  return normalizeFormStyling({ ...DEFAULT_FORM_STYLING, ...siteStylingDefaults });
}

export interface FormKitSchemaNode {
  $formkit?: string;
  $el?: string;
  id?: string;
  name?: string;
  label?: string;
  labelHtml?: string;
  help?: string;
  placeholder?: string;
  value?: string;
  validation?: string;
  if?: string;
  outerClass?: string;
  innerHtml?: string;
  contentElementUid?: number;
  nextLabel?: string;
  prevLabel?: string;
  showConfirmationStep?: boolean;
  excludeFromSummary?: string;
  options?: Array<{ label: string; value: string }> | string[];
  attrs?: Record<string, string>;
  children?: FormKitSchemaNode[];
  [key: string]: unknown;
}

/**
 * Hand-written / exported definitions often carry notice markup as `content` on `$formkit: 'html'` nodes,
 * while the canvas, preview and renderer only read `innerHtml`. Map it (when `innerHtml` is absent) and drop `content`.
 */
export function normalizeHtmlNodeContent(nodes: FormKitSchemaNode[]): FormKitSchemaNode[] {
  for (const node of nodes) {
    if (!node || typeof node !== 'object') continue;
    if (node.$formkit === 'html' && 'content' in node) {
      if (typeof node.innerHtml !== 'string' && typeof node.content === 'string') {
        node.innerHtml = node.content;
      }
      delete node.content;
    }
    if (Array.isArray(node.children)) normalizeHtmlNodeContent(node.children);
  }
  return nodes;
}

export interface CustomFinisherField {
  name: string;
  label: string;
  type: 'text' | 'url' | 'number' | 'checkbox';
  placeholder?: string;
  default?: string | number | boolean;
}

export interface CustomFinisherMetadata {
  type: string;
  label: string;
  description?: string;
  fields?: CustomFinisherField[];
}

export interface FinisherItem {
  type: string;
  recipientAddress?: string;
  senderAddress?: string;
  senderName?: string;
  replyToAddress?: string;
  ccAddress?: string;
  bccAddress?: string;
  subject?: string;
  attachUploads?: boolean;
  retentionDays?: number;
  storagePid?: string | number;
  encryptPayload?: boolean;
  disableIpLog?: boolean;
  url?: string;
  secret?: string;
  timeout?: number;
  maxRetries?: number;
  customHeaders?: string;
  target?: string;
  fileUrl?: string;
  fileName?: string;
  buttonLabel?: string;
  messageHtml?: string;
  autoDownload?: boolean;
  condition?: string;
  [key: string]: unknown;
}

export interface AccessibilityIssue {
  nodeId: string;
  fieldName: string;
  severity: 'error' | 'warning';
  message: string;
}

export interface PaletteItem {
  type: string;
  title: string;
  category: 'input' | 'structure' | 'security';
  defaultNode: () => FormKitSchemaNode;
}

export const PALETTE_ITEMS: PaletteItem[] = [
  {
    type: 'text',
    title: 'Text Input',
    category: 'input',
    defaultNode: () => ({
      id: `node_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
      $formkit: 'text',
      name: 'text_field',
      label: 'Text Field',
      help: '',
      validation: 'required',
    }),
  },
  {
    type: 'email',
    title: 'Email Address',
    category: 'input',
    defaultNode: () => ({
      id: `node_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
      $formkit: 'email',
      name: 'email',
      label: 'Email Address',
      validation: 'required|email',
    }),
  },
  {
    type: 'tel',
    title: 'Phone Number',
    category: 'input',
    defaultNode: () => ({
      id: `node_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
      $formkit: 'tel',
      name: 'phone',
      label: 'Phone Number',
      placeholder: '+49 ...',
    }),
  },
  {
    type: 'hidden',
    title: 'Hidden Field',
    category: 'input',
    defaultNode: () => ({
      id: `node_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
      $formkit: 'hidden',
      name: 'hidden_field',
      value: '',
    }),
  },
  {
    type: 'country',
    title: 'Country Select',
    category: 'input',
    defaultNode: () => ({
      id: `node_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
      $formkit: 'select',
      name: 'country',
      label: 'Country',
      placeholder: 'Please select a country',
      options: COUNTRY_OPTIONS.map((c) => ({ ...c })),
      validation: 'required',
    }),
  },
  {
    type: 'number',
    title: 'Number Input',
    category: 'input',
    defaultNode: () => ({
      id: `node_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
      $formkit: 'number',
      name: 'amount',
      label: 'Amount',
      validation: 'min:0',
    }),
  },
  {
    type: 'textarea',
    title: 'Textarea (Multi-line)',
    category: 'input',
    defaultNode: () => ({
      id: `node_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
      $formkit: 'textarea',
      name: 'message',
      label: 'Your Message',
      help: 'Please enter your message or question.',
      validation: 'required|length:5,1000',
    }),
  },
  {
    type: 'select',
    title: 'Select Dropdown',
    category: 'input',
    defaultNode: () => ({
      id: `node_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
      $formkit: 'select',
      name: 'selection',
      label: 'Choose an Option',
      options: [
        { label: 'Option A', value: 'a' },
        { label: 'Option B', value: 'b' },
      ],
      validation: 'required',
    }),
  },
  {
    type: 'checkbox',
    title: 'Checkbox',
    category: 'input',
    defaultNode: () => ({
      id: `node_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
      $formkit: 'checkbox',
      name: 'consent',
      label: 'I agree to the privacy policy',
      validation: 'accepted',
    }),
  },
  {
    type: 'radio',
    title: 'Radio Group',
    category: 'input',
    defaultNode: () => ({
      id: `node_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
      $formkit: 'radio',
      name: 'choice',
      label: 'Select Choice',
      options: [
        { label: 'Yes', value: 'yes' },
        { label: 'No', value: 'no' },
      ],
      validation: 'required',
    }),
  },
  {
    type: 'date',
    title: 'Date Picker',
    category: 'input',
    defaultNode: () => ({
      id: `node_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
      $formkit: 'date',
      name: 'event_date',
      label: 'Preferred Date',
      validation: 'required',
    }),
  },
  {
    type: 'file',
    title: 'File Upload',
    category: 'input',
    defaultNode: () => ({
      id: `node_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
      $formkit: 'file',
      name: 'attachment',
      label: 'Upload Document (PDF/Image)',
      validation: 'mime:application/pdf,image/png,image/jpeg',
      maxSize: 10485760,
    }),
  },
  {
    type: 'group',
    title: 'Field Group',
    category: 'structure',
    defaultNode: () => ({
      id: `node_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
      $formkit: 'group',
      name: 'address_group',
      label: 'Address Group',
      children: [],
    }),
  },
  {
    type: 'multi-step',
    title: 'Multi-Step Container',
    category: 'structure',
    defaultNode: () => {
      const ts = Date.now();
      return {
        id: `node_${ts}_${Math.random().toString(36).slice(2, 6)}`,
        $formkit: 'multi-step',
        name: 'wizard_steps',
        label: 'Multi-Step Wizard',
        children: [
          {
            id: `step_${ts}_1`,
            $formkit: 'step',
            name: 'step_1',
            label: 'Step 1: Contact',
            children: [],
          },
          {
            id: `step_${ts}_2`,
            $formkit: 'step',
            name: 'step_2',
            label: 'Step 2: Details',
            children: [],
          },
        ],
      };
    },
  },
  {
    type: 'step',
    title: 'Wizard Step',
    category: 'structure',
    defaultNode: () => ({
      id: `step_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
      $formkit: 'step',
      name: `step_${Math.random().toString(36).slice(2, 5)}`,
      label: 'New Wizard Step',
      children: [],
    }),
  },
  {
    type: 'html',
    title: 'Notice / HTML Block',
    category: 'structure',
    defaultNode: () => ({
      id: `node_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
      $formkit: 'html',
      name: 'notice_block',
      label: 'Notice Text',
      innerHtml: '<p>Informational notice text.</p>',
    }),
  },
  {
    type: 'contentElement',
    title: 'TYPO3 Content Element',
    category: 'structure',
    defaultNode: () => ({
      id: `node_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
      $formkit: 'contentElement',
      name: 'embedded_content',
      label: 'Embedded Content Element',
      contentElementUid: 0,
    }),
  },
  {
    type: 'submit',
    title: 'Conditional Submit Button',
    category: 'structure',
    defaultNode: () => ({
      id: `node_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
      $formkit: 'submit',
      name: 'submit_btn',
      label: 'Submit',
    }),
  },
  {
    type: 'reset',
    title: 'Reset Button',
    category: 'structure',
    defaultNode: () => ({
      id: `node_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
      $formkit: 'reset',
      name: 'reset_btn',
      label: 'Reset Form',
    }),
  },
  {
    type: 'altcha',
    title: 'ALTCHA Proof-of-Work',
    category: 'security',
    defaultNode: () => ({
      id: `node_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
      $formkit: 'altcha',
      name: 'security_check',
      label: 'Security Verification (ALTCHA Proof-of-Work)',
      help: 'CRA & GDPR compliant zero-tracking cryptographic proof-of-work verification.',
      validation: 'required|altcha',
    }),
  },
];

const NON_INTERACTIVE_TYPES = new Set([
  'hidden',
  'group',
  'step',
  'multi-step',
  'submit',
  'reset',
  'html',
  'contentElement',
]);

export const useSchemaStore = defineStore('formstudioBuilderSchema', () => {
  const uid = ref<number>(0);
  const pid = ref<number>(0);
  const title = ref<string>('Contact Form');
  const identifier = ref<string>('contact-form');
  const source = ref<'database' | 'file'>('database');
  const readOnly = ref<boolean>(false);
  const hidden = ref<boolean>(false);
  const sourceFile = ref<string>('');
  const activeSchema = ref<FormKitSchemaNode[]>([
    {
      id: 'node_initial_name',
      $formkit: 'text',
      name: 'full_name',
      label: 'Full Name',
      validation: 'required|length:2,100',
    },
    {
      id: 'node_initial_email',
      $formkit: 'email',
      name: 'email',
      label: 'Email Address',
      validation: 'required|email',
    },
  ]);

  const finishers = ref<FinisherItem[]>([
    {
      type: 'database',
      retentionDays: 30,
    },
  ]);

  const styling = ref<FormStylingConfig>(newFormStyling());
  const translations = ref<FormTranslationsMap>({});
  const recordTranslations = ref<Record<number, RecordTranslationEntry>>({});
  const activeLanguageId = ref<number>(0);
  const activeLanguage = ref<string>('default');

  watch(
    activeLanguageId,
    (id) => {
      if (id === 0) {
        activeLanguage.value = 'default';
      }
    },
    { flush: 'sync' }
  );

  const selectedNodeId = ref<string | null>('node_initial_name');

  const findNodeById = (
    nodes: FormKitSchemaNode[],
    id: string | null
  ): FormKitSchemaNode | null => {
    if (!id) return null;
    for (const node of nodes) {
      if (node.id === id) return node;
      if (Array.isArray(node.children)) {
        const found = findNodeById(node.children, id);
        if (found) return found;
      }
    }
    return null;
  };

  const selectedNode = computed<FormKitSchemaNode | null>(() =>
    findNodeById(activeSchema.value, selectedNodeId.value)
  );

  const accessibilityIssues = computed<AccessibilityIssue[]>(() => {
    const issues: AccessibilityIssue[] = [];

    const inspectNodes = (nodes: FormKitSchemaNode[]) => {
      for (const node of nodes) {
        const type = node.$formkit;
        if (type && !NON_INTERACTIVE_TYPES.has(type)) {
          const label = (node.label ?? '').trim();
          const labelHtmlText = (node.labelHtml ?? '').replace(/<[^>]*>/g, '').trim();
          const ariaLabel = (node.attrs?.['aria-label'] ?? '').trim();
          const ariaLabelledBy = (node.attrs?.['aria-labelledby'] ?? '').trim();
          const placeholder = (node.placeholder ?? node.attrs?.placeholder ?? '').trim();

          if (!label && !labelHtmlText && !ariaLabel && !ariaLabelledBy) {
            issues.push({
              nodeId: node.id ?? '',
              fieldName: node.name ?? type,
              severity: 'error',
              message: `Interactive input "${node.name ?? type}" lacks a visible label or explicit aria-label (WCAG 2.2 AA / EAA violation).`,
            });
          }

          if (placeholder && !label) {
            issues.push({
              nodeId: node.id ?? '',
              fieldName: node.name ?? type,
              severity: 'warning',
              message: `Input "${node.name ?? type}" uses placeholder text without a visible label.`,
            });
          }
        }

        if (Array.isArray(node.children)) {
          inspectNodes(node.children);
        }
      }
    };

    inspectNodes(activeSchema.value);
    return issues;
  });

  const hasBlockingAccessibilityErrors = computed<boolean>(() =>
    accessibilityIssues.value.some((i) => i.severity === 'error')
  );

  const duplicateFieldNames = computed<Map<string, string>>(() =>
    findDuplicateFieldNames(activeSchema.value)
  );
  const hasDuplicateFieldNames = computed<boolean>(() => duplicateFieldNames.value.size > 0);

  // ---- Undo / redo + dirty tracking ----
  const HISTORY_LIMIT = 50;
  const serializeState = (): string =>
    JSON.stringify({
      activeSchema: activeSchema.value,
      finishers: finishers.value,
      styling: styling.value,
      translations: exportTranslationsPayload(),
      recordTranslations: recordTranslations.value,
      title: title.value,
      identifier: identifier.value,
    });

  const history = ref<string[]>([]);
  const historyIndex = ref<number>(-1);
  const savedSnapshot = ref<string>('');
  let applyingHistory = false;
  let captureTimer: ReturnType<typeof setTimeout> | undefined;

  const canUndo = computed<boolean>(() => !readOnly.value && historyIndex.value > 0);
  const canRedo = computed<boolean>(
    () => !readOnly.value && historyIndex.value < history.value.length - 1
  );
  const isDirty = computed<boolean>(() => serializeState() !== savedSnapshot.value);

  function captureSnapshot(): void {
    if (applyingHistory) return;
    const snap = serializeState();
    if (history.value[historyIndex.value] === snap) return;
    const next = history.value.slice(0, historyIndex.value + 1);
    next.push(snap);
    while (next.length > HISTORY_LIMIT) next.shift();
    history.value = next;
    historyIndex.value = next.length - 1;
  }

  function resetHistory(): void {
    if (captureTimer) clearTimeout(captureTimer);
    captureTimer = undefined;
    const snap = serializeState();
    history.value = [snap];
    historyIndex.value = 0;
    savedSnapshot.value = snap;
  }

  function markSaved(): void {
    if (captureTimer) {
      clearTimeout(captureTimer);
      captureTimer = undefined;
      captureSnapshot();
    }
    savedSnapshot.value = serializeState();
  }

  function applySnapshot(raw: string): void {
    const data = JSON.parse(raw) as {
      activeSchema: FormKitSchemaNode[];
      finishers: FinisherItem[];
      styling: FormStylingConfig;
      translations: FormTranslationsMap;
      recordTranslations?: Record<number, RecordTranslationEntry>;
      title: string;
      identifier: string;
    };
    applyingHistory = true;
    activeSchema.value = data.activeSchema;
    finishers.value = data.finishers;
    styling.value = data.styling;
    translations.value = data.translations;
    recordTranslations.value = data.recordTranslations ?? {};
    title.value = data.title;
    identifier.value = data.identifier;
    if (!findNodeById(activeSchema.value, selectedNodeId.value)) {
      selectedNodeId.value = activeSchema.value[0]?.id ?? null;
    }
    // Let the deep watcher flush while capture is suppressed.
    void Promise.resolve().then(() => {
      setTimeout(() => {
        applyingHistory = false;
      }, 0);
    });
  }

  function flushPendingCapture(): void {
    if (captureTimer) {
      clearTimeout(captureTimer);
      captureTimer = undefined;
      captureSnapshot();
    }
  }

  function undo(): void {
    if (!canUndo.value) return;
    flushPendingCapture();
    if (historyIndex.value <= 0) return;
    historyIndex.value -= 1;
    applySnapshot(history.value[historyIndex.value]);
  }

  function redo(): void {
    if (!canRedo.value) return;
    flushPendingCapture();
    if (historyIndex.value >= history.value.length - 1) return;
    historyIndex.value += 1;
    applySnapshot(history.value[historyIndex.value]);
  }

  watch(
    [activeSchema, finishers, styling, translations, recordTranslations, title, identifier],
    () => {
      if (applyingHistory) return;
      if (captureTimer) clearTimeout(captureTimer);
      captureTimer = setTimeout(() => {
        captureTimer = undefined;
        captureSnapshot();
      }, 400);
    },
    { deep: true }
  );

  function addNodeFromPalette(paletteItem: PaletteItem, parentNodeId?: string | null) {
    const newNode = paletteItem.defaultNode();
    if (parentNodeId) {
      const parent = findNodeById(activeSchema.value, parentNodeId);
      if (parent && Array.isArray(parent.children)) {
        parent.children.push(newNode);
        selectedNodeId.value = newNode.id ?? null;
        return;
      }
    }
    activeSchema.value.push(newNode);
    selectedNodeId.value = newNode.id ?? null;
  }

  function addStepToMultiStep(multiStepNodeId: string) {
    const parent = findNodeById(activeSchema.value, multiStepNodeId);
    if (!parent || !Array.isArray(parent.children)) {
      return;
    }
    const nextNum = parent.children.length + 1;
    const newStep: FormKitSchemaNode = {
      id: `step_${Date.now()}_${nextNum}`,
      $formkit: 'step',
      name: `step_${nextNum}`,
      label: `Step ${nextNum}`,
      children: [],
    };
    parent.children.push(newStep);
    activeSchema.value = [...activeSchema.value];
    selectedNodeId.value = newStep.id ?? null;
  }

  function removeNodeById(targetId: string) {
    const removeFromList = (list: FormKitSchemaNode[]): boolean => {
      const idx = list.findIndex((n) => n.id === targetId);
      if (idx !== -1) {
        list.splice(idx, 1);
        return true;
      }
      for (const item of list) {
        if (Array.isArray(item.children) && removeFromList(item.children)) {
          return true;
        }
      }
      return false;
    };

    removeFromList(activeSchema.value);
    if (selectedNodeId.value === targetId) {
      selectedNodeId.value = activeSchema.value[0]?.id ?? null;
    }
  }

  function reorderRootNodes(fromIndex: number, toIndex: number) {
    if (
      fromIndex < 0 ||
      toIndex < 0 ||
      fromIndex >= activeSchema.value.length ||
      toIndex >= activeSchema.value.length ||
      fromIndex === toIndex
    ) {
      return;
    }
    const [moved] = activeSchema.value.splice(fromIndex, 1);
    activeSchema.value.splice(toIndex, 0, moved);
    activeSchema.value = [...activeSchema.value];
  }

  function moveNode(targetId: string, direction: -1 | 1): boolean {
    const moveInList = (list: FormKitSchemaNode[]): boolean => {
      const idx = list.findIndex((n) => n.id === targetId);
      if (idx !== -1) {
        const nextIdx = idx + direction;
        if (nextIdx < 0 || nextIdx >= list.length) {
          return false;
        }
        const [moved] = list.splice(idx, 1);
        list.splice(nextIdx, 0, moved);
        return true;
      }
      for (const item of list) {
        if (Array.isArray(item.children) && moveInList(item.children)) {
          return true;
        }
      }
      return false;
    };

    const moved = moveInList(activeSchema.value);
    if (moved) {
      activeSchema.value = [...activeSchema.value];
    }
    return moved;
  }

  function reorderNodesById(sourceId: string, targetId: string): boolean {
    if (!sourceId || !targetId || sourceId === targetId) {
      return false;
    }
    const reorderInList = (list: FormKitSchemaNode[]): boolean => {
      const fromIdx = list.findIndex((n) => n.id === sourceId);
      const toIdx = list.findIndex((n) => n.id === targetId);
      if (fromIdx !== -1 && toIdx !== -1) {
        const [moved] = list.splice(fromIdx, 1);
        list.splice(toIdx, 0, moved);
        return true;
      }
      for (const item of list) {
        if (Array.isArray(item.children) && reorderInList(item.children)) {
          return true;
        }
      }
      return false;
    };

    const moved = reorderInList(activeSchema.value);
    if (moved) {
      activeSchema.value = [...activeSchema.value];
    }
    return moved;
  }

  function pruneOverlay(raw: unknown): FormLanguageOverlay | null {
    if (!raw || typeof raw !== 'object' || Array.isArray(raw)) {
      return null;
    }
    const source = raw as Record<string, unknown>;
    const overlay: FormLanguageOverlay = {};

    if (typeof source.title === 'string' && source.title.trim() !== '') {
      overlay.title = source.title;
    }
    if (typeof source.submitLabel === 'string' && source.submitLabel.trim() !== '') {
      overlay.submitLabel = source.submitLabel;
    }

    if (source.fields && typeof source.fields === 'object' && !Array.isArray(source.fields)) {
      const cleanFields: Record<string, FieldTranslationOverlay> = {};
      const stringProps: Array<Exclude<keyof FieldTranslationOverlay, 'options'>> = [
        'label',
        'labelHtml',
        'placeholder',
        'help',
        'innerHtml',
        'nextLabel',
        'prevLabel',
      ];
      for (const [fieldKey, rawField] of Object.entries(source.fields as Record<string, unknown>)) {
        if (!fieldKey || !rawField || typeof rawField !== 'object' || Array.isArray(rawField)) {
          continue;
        }
        const fSrc = rawField as Record<string, unknown>;
        const fOut: FieldTranslationOverlay = {};
        for (const prop of stringProps) {
          const val = fSrc[prop];
          if (typeof val === 'string' && val.trim() !== '') {
            fOut[prop] = val;
          }
        }
        if (fSrc.options && typeof fSrc.options === 'object' && !Array.isArray(fSrc.options)) {
          const cleanOpts: Record<string, string> = {};
          for (const [optKey, optVal] of Object.entries(fSrc.options as Record<string, unknown>)) {
            if (typeof optVal === 'string' && optVal.trim() !== '') {
              cleanOpts[optKey] = optVal;
            }
          }
          if (Object.keys(cleanOpts).length > 0) {
            fOut.options = cleanOpts;
          }
        }
        if (Object.keys(fOut).length > 0) {
          cleanFields[fieldKey] = fOut;
        }
      }
      if (Object.keys(cleanFields).length > 0) {
        overlay.fields = cleanFields;
      }
    }

    if (source.finishers && typeof source.finishers === 'object' && !Array.isArray(source.finishers)) {
      const cleanFinishers: Record<string, FinisherTranslationOverlay> = {};
      const finProps: Array<keyof FinisherTranslationOverlay> = [
        'subject',
        'buttonLabel',
        'messageHtml',
      ];
      for (const [finKey, rawFin] of Object.entries(source.finishers as Record<string, unknown>)) {
        if (!finKey || !rawFin || typeof rawFin !== 'object' || Array.isArray(rawFin)) {
          continue;
        }
        const finSrc = rawFin as Record<string, unknown>;
        const finOut: FinisherTranslationOverlay = {};
        for (const prop of finProps) {
          const val = finSrc[prop];
          if (typeof val === 'string' && val.trim() !== '') {
            finOut[prop] = val;
          }
        }
        if (Object.keys(finOut).length > 0) {
          cleanFinishers[finKey] = finOut;
        }
      }
      if (Object.keys(cleanFinishers).length > 0) {
        overlay.finishers = cleanFinishers;
      }
    }

    return Object.keys(overlay).length > 0 ? overlay : null;
  }

  function normalizeTranslationsMap(raw?: FormTranslationsMap | string | null): FormTranslationsMap {
    let parsed: unknown = raw;
    if (typeof raw === 'string') {
      const trimmed = raw.trim();
      if (!trimmed) {
        return {};
      }
      try {
        parsed = JSON.parse(trimmed);
      } catch {
        return {};
      }
    }
    if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) {
      return {};
    }

    const result: FormTranslationsMap = {};
    for (const [key, value] of Object.entries(parsed as Record<string, unknown>)) {
      if (key === '_translationFile') {
        if (typeof value === 'string' && value.trim() !== '') {
          result._translationFile = value.trim();
        }
        continue;
      }
      if (key === 'default' || key.trim() === '') {
        continue;
      }
      const overlay = pruneOverlay(value);
      if (overlay) {
        result[key] = overlay;
      }
    }
    return result;
  }

  function isValidOverlayLang(lang: string): boolean {
    const trimmed = lang.trim();
    return trimmed !== '' && trimmed !== 'default' && trimmed !== '_translationFile';
  }

  function getLanguageOverlay(lang: string): FormLanguageOverlay {
    if (!isValidOverlayLang(lang)) {
      return {};
    }
    const entry = translations.value[lang];
    if (!entry || typeof entry !== 'object' || Array.isArray(entry)) {
      return {};
    }
    return entry;
  }

  function ensureLanguageOverlay(lang: string): FormLanguageOverlay | null {
    if (!isValidOverlayLang(lang)) {
      return null;
    }
    const existing = translations.value[lang];
    if (!existing || typeof existing !== 'object' || Array.isArray(existing)) {
      const fresh: FormLanguageOverlay = {};
      translations.value = {
        ...translations.value,
        [lang]: fresh,
      };
      return fresh;
    }
    return existing;
  }

  function setFormTranslationValue(
    lang: string,
    field: 'title' | 'submitLabel',
    value: string
  ): void {
    const overlay = ensureLanguageOverlay(lang);
    if (!overlay) return;
    if (value === '') {
      delete overlay[field];
    } else {
      overlay[field] = value;
    }
    translations.value = { ...translations.value };
  }

  function setFieldTranslationValue(
    lang: string,
    fieldKey: string,
    prop: 'label' | 'labelHtml' | 'placeholder' | 'help' | 'innerHtml' | 'nextLabel' | 'prevLabel',
    value: string
  ): void {
    if (!fieldKey) return;
    const overlay = ensureLanguageOverlay(lang);
    if (!overlay) return;
    if (!overlay.fields) {
      overlay.fields = {};
    }
    if (!overlay.fields[fieldKey]) {
      overlay.fields[fieldKey] = {};
    }
    if (value === '') {
      delete overlay.fields[fieldKey][prop];
    } else {
      overlay.fields[fieldKey][prop] = value;
    }
    translations.value = { ...translations.value };
  }

  function setFieldOptionTranslation(
    lang: string,
    fieldKey: string,
    optionValue: string,
    label: string
  ): void {
    if (!fieldKey || optionValue === '') return;
    const overlay = ensureLanguageOverlay(lang);
    if (!overlay) return;
    if (!overlay.fields) {
      overlay.fields = {};
    }
    if (!overlay.fields[fieldKey]) {
      overlay.fields[fieldKey] = {};
    }
    if (!overlay.fields[fieldKey].options) {
      overlay.fields[fieldKey].options = {};
    }
    if (label === '') {
      delete overlay.fields[fieldKey].options[optionValue];
    } else {
      overlay.fields[fieldKey].options[optionValue] = label;
    }
    translations.value = { ...translations.value };
  }

  function setFinisherTranslationValue(
    lang: string,
    finisherIndex: number,
    prop: 'subject' | 'buttonLabel' | 'messageHtml',
    value: string
  ): void {
    if (finisherIndex < 0) return;
    const overlay = ensureLanguageOverlay(lang);
    if (!overlay) return;
    if (!overlay.finishers) {
      overlay.finishers = {};
    }
    const key = String(finisherIndex);
    if (!overlay.finishers[key]) {
      overlay.finishers[key] = {};
    }
    if (value === '') {
      delete overlay.finishers[key][prop];
    } else {
      overlay.finishers[key][prop] = value;
    }
    translations.value = { ...translations.value };
  }

  function setTranslationFile(file: string): void {
    const next = { ...translations.value };
    if (file.trim() === '') {
      delete next._translationFile;
    } else {
      next._translationFile = file;
    }
    translations.value = next;
  }

  function clearLanguageTranslations(lang: string): void {
    if (!isValidOverlayLang(lang)) return;
    const next = { ...translations.value };
    delete next[lang];
    translations.value = next;
  }

  function exportTranslationsPayload(): FormTranslationsMap {
    return normalizeTranslationsMap(translations.value);
  }

  type FieldTranslationProp =
    | 'label'
    | 'labelHtml'
    | 'placeholder'
    | 'help'
    | 'innerHtml'
    | 'nextLabel'
    | 'prevLabel';
  type FinisherTranslationProp = 'subject' | 'buttonLabel' | 'messageHtml';

  function normalizeRecordTranslations(raw: unknown): Record<number, RecordTranslationEntry> {
    if (!raw || typeof raw !== 'object' || Array.isArray(raw)) {
      return {};
    }
    const result: Record<number, RecordTranslationEntry> = {};
    for (const [key, val] of Object.entries(raw as Record<string, unknown>)) {
      if (!val || typeof val !== 'object' || Array.isArray(val)) continue;
      const entry = val as Record<string, unknown>;
      const langId = Number(entry.languageId ?? key);
      if (!Number.isFinite(langId) || langId <= 0) continue;
      result[langId] = {
        uid: Number(entry.uid ?? 0),
        languageId: langId,
        title: typeof entry.title === 'string' ? entry.title : '',
        hidden: Boolean(entry.hidden),
        overlay: pruneOverlay(entry.overlay) ?? {},
      };
    }
    return result;
  }

  function setRecordTranslation(entry: RecordTranslationEntry): void {
    const langId = Number(entry.languageId);
    if (!Number.isFinite(langId) || langId <= 0) return;
    recordTranslations.value = {
      ...recordTranslations.value,
      [langId]: {
        uid: Number(entry.uid ?? 0),
        languageId: langId,
        title: typeof entry.title === 'string' ? entry.title : '',
        hidden: Boolean(entry.hidden),
        overlay: pruneOverlay(entry.overlay) ?? {},
      },
    };
  }

  function getActiveRecordTranslation(): RecordTranslationEntry | null {
    if (activeLanguageId.value <= 0) {
      return null;
    }
    return recordTranslations.value[activeLanguageId.value] ?? null;
  }

  function updateActiveTranslationTitle(nextTitle: string): void {
    const current = getActiveRecordTranslation();
    if (!current) return;
    current.title = nextTitle;
    recordTranslations.value = { ...recordTranslations.value };
  }

  function updateActiveTranslationSubmitLabel(nextSubmitLabel: string): void {
    const current = getActiveRecordTranslation();
    if (!current) return;
    if (nextSubmitLabel === '') {
      delete current.overlay.submitLabel;
    } else {
      current.overlay.submitLabel = nextSubmitLabel;
    }
    recordTranslations.value = { ...recordTranslations.value };
  }

  function updateActiveTranslationHidden(isHidden: boolean): void {
    const current = getActiveRecordTranslation();
    if (!current) return;
    current.hidden = isHidden;
    recordTranslations.value = { ...recordTranslations.value };
  }

  function updateActiveTranslationField(
    fieldKey: string,
    prop: FieldTranslationProp,
    value: string
  ): void {
    const current = getActiveRecordTranslation();
    if (!current || !fieldKey) return;
    if (!current.overlay.fields) {
      current.overlay.fields = {};
    }
    if (!current.overlay.fields[fieldKey]) {
      current.overlay.fields[fieldKey] = {};
    }
    if (value === '') {
      delete current.overlay.fields[fieldKey][prop];
    } else {
      current.overlay.fields[fieldKey][prop] = value;
    }
    recordTranslations.value = { ...recordTranslations.value };
  }

  function updateActiveTranslationOption(
    fieldKey: string,
    optionValue: string,
    label: string
  ): void {
    const current = getActiveRecordTranslation();
    if (!current || !fieldKey || optionValue === '') return;
    if (!current.overlay.fields) {
      current.overlay.fields = {};
    }
    if (!current.overlay.fields[fieldKey]) {
      current.overlay.fields[fieldKey] = {};
    }
    if (!current.overlay.fields[fieldKey].options) {
      current.overlay.fields[fieldKey].options = {};
    }
    if (label === '') {
      delete current.overlay.fields[fieldKey].options[optionValue];
    } else {
      current.overlay.fields[fieldKey].options[optionValue] = label;
    }
    recordTranslations.value = { ...recordTranslations.value };
  }

  function updateActiveTranslationFinisher(
    finisherIndex: number,
    prop: FinisherTranslationProp,
    value: string
  ): void {
    const current = getActiveRecordTranslation();
    if (!current || finisherIndex < 0) return;
    if (!current.overlay.finishers) {
      current.overlay.finishers = {};
    }
    const key = String(finisherIndex);
    if (!current.overlay.finishers[key]) {
      current.overlay.finishers[key] = {};
    }
    if (value === '') {
      delete current.overlay.finishers[key][prop];
    } else {
      current.overlay.finishers[key][prop] = value;
    }
    recordTranslations.value = { ...recordTranslations.value };
  }

  function copyDefaultsToActiveTranslation(): void {
    const current = getActiveRecordTranslation();
    if (!current) return;

    if (!current.title || current.title.trim() === '') {
      current.title = title.value;
    }
    if (
      (!current.overlay.submitLabel || current.overlay.submitLabel.trim() === '') &&
      styling.value.submitLabel.trim() !== ''
    ) {
      current.overlay.submitLabel = styling.value.submitLabel;
    }

    const CONTAINER_TYPES = new Set(['group', 'repeater', 'multi-step', 'step']);
    const FIELD_TEXT_PROPS: FieldTranslationProp[] = [
      'label',
      'labelHtml',
      'placeholder',
      'help',
      'innerHtml',
      'nextLabel',
      'prevLabel',
    ];

    const copyNodes = (nodes: FormKitSchemaNode[], parentPath = ''): void => {
      for (const node of nodes) {
        const type = node.$formkit ?? '';
        const name = (node.name ?? '').trim();
        const currentPath = name ? (parentPath ? `${parentPath}.${name}` : name) : parentPath;
        const fieldKey = currentPath || (node.id ?? '');

        if (fieldKey && type !== 'hidden' && type !== 'contentElement') {
          if (!current.overlay.fields) {
            current.overlay.fields = {};
          }
          if (!current.overlay.fields[fieldKey]) {
            current.overlay.fields[fieldKey] = {};
          }
          const fieldOverlay = current.overlay.fields[fieldKey];

          for (const prop of FIELD_TEXT_PROPS) {
            const defaultVal = node[prop];
            const existing = fieldOverlay[prop];
            if (
              typeof defaultVal === 'string' &&
              defaultVal.trim() !== '' &&
              (typeof existing !== 'string' || existing.trim() === '')
            ) {
              fieldOverlay[prop] = defaultVal;
            }
          }

          if (Array.isArray(node.options)) {
            for (const opt of node.options) {
              const optVal =
                typeof opt === 'string'
                  ? opt
                  : typeof opt?.value === 'string'
                    ? opt.value
                    : '';
              const optLabel =
                typeof opt === 'string'
                  ? opt
                  : typeof opt?.label === 'string'
                    ? opt.label
                    : '';
              if (optVal === '' || optLabel.trim() === '') continue;
              if (!fieldOverlay.options) {
                fieldOverlay.options = {};
              }
              const existingOpt = fieldOverlay.options[optVal];
              if (typeof existingOpt !== 'string' || existingOpt.trim() === '') {
                fieldOverlay.options[optVal] = optLabel;
              }
            }
          }

          if (Object.keys(fieldOverlay).length === 0) {
            delete current.overlay.fields[fieldKey];
          }
        }

        if (Array.isArray(node.children) && node.children.length > 0) {
          const nextPath = CONTAINER_TYPES.has(type) && name ? currentPath : parentPath;
          copyNodes(node.children, nextPath);
        }
      }
    };

    copyNodes(activeSchema.value);

    const FINISHER_TEXT_PROPS: FinisherTranslationProp[] = [
      'subject',
      'buttonLabel',
      'messageHtml',
    ];
    finishers.value.forEach((fin, index) => {
      const key = String(index);
      for (const prop of FINISHER_TEXT_PROPS) {
        const defaultVal = fin[prop];
        if (typeof defaultVal !== 'string' || defaultVal.trim() === '') continue;
        if (!current.overlay.finishers) {
          current.overlay.finishers = {};
        }
        if (!current.overlay.finishers[key]) {
          current.overlay.finishers[key] = {};
        }
        const existing = current.overlay.finishers[key][prop];
        if (typeof existing !== 'string' || existing.trim() === '') {
          current.overlay.finishers[key][prop] = defaultVal;
        }
      }
    });

    recordTranslations.value = { ...recordTranslations.value };
  }

  function loadFormRecord(record: {
    uid: number;
    pid: number;
    title: string;
    identifier: string;
    schema: FormKitSchemaNode[];
    finishers: FinisherItem[];
    styling?: Partial<FormStylingConfig> | null;
    recordTranslations?: Record<string | number, RecordTranslationEntry> | null;
    fileTranslations?: FormTranslationsMap | string | null;
    translations?: FormTranslationsMap | string | null;
    source?: 'database' | 'file';
    readOnly?: boolean;
    hidden?: boolean;
    sourceFile?: string;
  }) {
    uid.value = record.uid;
    pid.value = record.pid;
    title.value = record.title;
    identifier.value = record.identifier;
    activeSchema.value = Array.isArray(record.schema) ? normalizeHtmlNodeContent(record.schema) : [];
    finishers.value = Array.isArray(record.finishers) ? record.finishers : [];
    styling.value = normalizeFormStyling(record.styling);
    const formSource: 'database' | 'file' = record.source === 'file' ? 'file' : 'database';
    recordTranslations.value =
      formSource === 'database' ? normalizeRecordTranslations(record.recordTranslations) : {};
    translations.value =
      formSource === 'file'
        ? normalizeTranslationsMap(record.fileTranslations ?? record.translations)
        : normalizeTranslationsMap(record.fileTranslations);
    source.value = formSource;
    readOnly.value = Boolean(record.readOnly);
    hidden.value = Boolean(record.hidden);
    sourceFile.value = typeof record.sourceFile === 'string' ? record.sourceFile : '';
    activeLanguageId.value = 0;
    activeLanguage.value = 'default';
    selectedNodeId.value = activeSchema.value[0]?.id ?? null;
    resetHistory();
  }

  function resetToNewForm(defaultPid = 0) {
    uid.value = 0;
    pid.value = defaultPid;
    source.value = 'database';
    readOnly.value = false;
    hidden.value = false;
    sourceFile.value = '';
    const suffix = Math.random().toString(36).slice(2, 6);
    title.value = `New Form ${suffix.toUpperCase()}`;
    identifier.value = `new-form-${suffix}`;
    activeSchema.value = [
      {
        id: `node_${Date.now()}_1`,
        $formkit: 'text',
        name: 'full_name',
        label: 'Full Name',
        validation: 'required|length:2,100',
      },
    ];
    finishers.value = [
      {
        type: 'database',
        retentionDays: 30,
      },
    ];
    styling.value = newFormStyling();
    translations.value = {};
    recordTranslations.value = {};
    activeLanguageId.value = 0;
    activeLanguage.value = 'default';
    selectedNodeId.value = activeSchema.value[0]?.id ?? null;
    resetHistory();
  }

  resetHistory();

  return {
    uid,
    pid,
    title,
    identifier,
    source,
    readOnly,
    hidden,
    sourceFile,
    activeSchema,
    finishers,
    styling,
    translations,
    recordTranslations,
    activeLanguageId,
    activeLanguage,
    selectedNodeId,
    selectedNode,
    accessibilityIssues,
    hasBlockingAccessibilityErrors,
    duplicateFieldNames,
    hasDuplicateFieldNames,
    canUndo,
    canRedo,
    isDirty,
    undo,
    redo,
    resetHistory,
    markSaved,
    addNodeFromPalette,
    addStepToMultiStep,
    removeNodeById,
    reorderRootNodes,
    moveNode,
    reorderNodesById,
    loadFormRecord,
    resetToNewForm,
    getLanguageOverlay,
    setFormTranslationValue,
    setFieldTranslationValue,
    setFieldOptionTranslation,
    setFinisherTranslationValue,
    setTranslationFile,
    clearLanguageTranslations,
    exportTranslationsPayload,
    setRecordTranslation,
    getActiveRecordTranslation,
    updateActiveTranslationTitle,
    updateActiveTranslationSubmitLabel,
    updateActiveTranslationHidden,
    updateActiveTranslationField,
    updateActiveTranslationOption,
    updateActiveTranslationFinisher,
    copyDefaultsToActiveTranslation,
  };
});
