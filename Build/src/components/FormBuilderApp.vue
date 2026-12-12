<script setup lang="ts">
import { computed, inject, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { FormKitSchema } from '@formkit/vue';
import type { FormKitSchemaDefinition } from '@formkit/core';
import {
  PALETTE_ITEMS,
  useSchemaStore,
  type CustomFinisherMetadata,
  type FieldTranslationOverlay,
  type FinisherItem,
  type FormKitSchemaNode,
  type FormLanguageOverlay,
  type FormStylingConfig,
  type FormTranslationsMap,
  type LayoutPreset,
  type PaletteItem,
  type RecordTranslationEntry,
  type SiteLanguageOption,
  normalizeHtmlNodeContent,
} from '../stores/schemaStore';
import { t } from '../utils/i18n';
import {
  collapseModuleMenu,
  enterBrowserFullscreen,
  exitBrowserFullscreen,
  isBrowserFullscreen,
  onBrowserFullscreenChange,
  restoreModuleMenu,
} from '../utils/editorFullscreen';
import { confirmDialog, notify } from '../utils/typo3Ui';
import { validateSchemaJson } from '../utils/schemaJsonValidation';
import SubmissionsManager from './SubmissionsManager.vue';
import FormOverview from './FormOverview.vue';
import RichTextEditor from './RichTextEditor.vue';
import FinishersManager from './FinishersManager.vue';
import StylingManager from './StylingManager.vue';
import {
  getRegisteredBackendWorkspace,
  type ExtraWorkspaceDescriptor,
  type WorkspaceApplyCurrentFormPayload,
  type WorkspaceApplyNewFormPayload,
} from '../utils/workspaceRegistry';
import FormTemplateGallery from './FormTemplateGallery.vue';
import CanvasFieldNode from './CanvasFieldNode.vue';
import ValidationBuilder from './ValidationBuilder.vue';
import ConditionBuilder from './ConditionBuilder.vue';
import { openNodePaletteModal } from '../utils/nodePaletteModal';
import { openFormPropertiesModal } from '../utils/formPropertiesModal';
import { prepareRenderSchema } from '../utils/renderSchema';
import {
  BUILDER_CONFIG_KEY,
  parseDefaultMode,
  parsePermissions,
  type BuilderPermissions,
} from '../utils/builderConfig';
import { parseAllowedUploadMimes } from '../utils/uploadTypes';
import type { FormTemplateDefinition } from '../utils/formTemplates';
import {
  collectAvailableFields,
  countValidationRules,
  slugifyFieldName,
} from '../utils/schemaFields';

type BuiltinWorkspaceMode = 'overview' | 'builder' | 'styling' | 'finishers' | 'submissions';
type WorkspaceMode = BuiltinWorkspaceMode | (string & {});

const props = defineProps<{
  pageId?: number;
  initialMode?: WorkspaceMode;
  ajaxEndpoints: Record<string, string>;
  initialForms: Array<Record<string, unknown>>;
  layoutPresets?: LayoutPreset[];
  customFinishers?: CustomFinisherMetadata[];
  siteLanguages?: SiteLanguageOption[];
  extraWorkspaces?: ExtraWorkspaceDescriptor[];
  customInputs?: PaletteItem[];
  customTemplates?: Array<Record<string, unknown>>;
  builderConfig?: Record<string, unknown>;
}>();

const store = useSchemaStore();
if (typeof props.pageId === 'number' && props.pageId > 0 && store.pid === 0) {
  store.pid = props.pageId;
}
const injectedBuilderConfig = inject(BUILDER_CONFIG_KEY, {} as Record<string, unknown>);
const permissions = computed<BuilderPermissions>(() =>
  parsePermissions(props.builderConfig?.permissions ?? injectedBuilderConfig.permissions)
);
const permissionsRecord = computed<Partial<Record<string, boolean>>>(() => ({
  ...permissions.value,
}));
const editorMode = ref<'simple' | 'expert'>(
  parseDefaultMode(
    props.builderConfig?.defaultMode ?? injectedBuilderConfig.defaultMode,
    permissions.value
  )
);
const isSimpleMode = computed<boolean>(
  () => !permissions.value.expert_mode || editorMode.value === 'simple'
);

function toggleEditorMode() {
  if (!permissions.value.expert_mode) {
    editorMode.value = 'simple';
    return;
  }
  editorMode.value = editorMode.value === 'simple' ? 'expert' : 'simple';
}

const savedForms = ref<Array<Record<string, unknown>>>(props.initialForms ?? []);
const draggedNodeId = ref<string | null>(null);
const saveStatusMessage = ref<string>('');
const isSaving = ref<boolean>(false);
const isCloning = ref<boolean>(false);
const isLocalizing = ref<boolean>(false);
const activeTab = ref<'settings' | 'validation' | 'conditions' | 'json'>('settings');
// The entry point only forwards some modes; "overview" is resolved here (URL hash first,
// then the server-rendered data-initial-mode) so the DocHeader and the view agree.
const extraWorkspaceMap = computed<Map<string, ExtraWorkspaceDescriptor>>(() => {
  const map = new Map<string, ExtraWorkspaceDescriptor>();
  for (const ws of props.extraWorkspaces ?? []) {
    if (ws && typeof ws.id === 'string' && ws.id.trim() !== '') {
      map.set(ws.id.trim(), ws);
    }
  }
  return map;
});
const activeExtraWorkspace = computed<ExtraWorkspaceDescriptor | null>(
  () => extraWorkspaceMap.value.get(workspaceMode.value) ?? null
);
const extraWorkspaceHost = ref<HTMLElement | null>(null);
let extraWorkspaceCleanup: (() => void) | null = null;

function isWorkspaceAllowed(mode: WorkspaceMode): boolean {
  if (mode === 'finishers') return permissions.value.finishers;
  if (mode === 'overview' || mode === 'builder' || mode === 'styling' || mode === 'submissions') {
    return true;
  }
  return extraWorkspaceMap.value.has(mode);
}
function resolveInitialMode(): WorkspaceMode {
  const requested =
    window.location.hash.replace(/^#/, '') ||
    document.querySelector<HTMLElement>('.formstudio-builder-root')?.dataset.initialMode ||
    '';
  if (requested === 'overview') return 'overview';
  const candidate = props.initialMode ?? 'builder';
  return isWorkspaceAllowed(candidate) ? candidate : 'builder';
}
const workspaceMode = ref<WorkspaceMode>(resolveInitialMode());
const canvasMode = ref<'design' | 'preview'>('design');
const showTemplateGallery = ref<boolean>(savedForms.value.length === 0 && store.uid === 0);
const previewFormData = ref<Record<string, unknown>>({});

const allowedNodeTypes = computed<string[] | undefined>(() => {
  const raw = props.builderConfig?.allowedNodeTypes;
  if (!Array.isArray(raw)) {
    return undefined;
  }
  const list = raw.filter((v): v is string => typeof v === 'string' && v.trim() !== '');
  return list.length > 0 ? list : undefined;
});

const availableFieldsForSelected = computed(() =>
  collectAvailableFields(store.activeSchema, store.selectedNode?.id)
);
const selectedValidationCount = computed(() =>
  countValidationRules(store.selectedNode?.validation)
);
const selectedHasCondition = computed(
  () => Boolean((store.selectedNode?.if ?? '').trim())
);
const selectedSupportsValidation = computed(() => {
  const type = store.selectedNode?.$formkit ?? '';
  return (
    type !== '' &&
    !['group', 'step', 'multi-step', 'submit', 'reset', 'hidden', 'html', 'contentElement'].includes(type)
  );
});

const isTranslationMode = computed<boolean>(() => store.activeLanguageId > 0);
const activeRecordTranslation = computed<RecordTranslationEntry | null>(() =>
  store.getActiveRecordTranslation()
);

const availableLanguageOptions = computed<Array<{ id: number; code: string; label: string }>>(() => {
  const seenIds = new Set<number>();
  const list: Array<{ id: number; code: string; label: string }> = [];

  for (const lang of props.siteLanguages ?? []) {
    const id = typeof lang.id === 'number' ? lang.id : 0;
    const code = (lang.code || lang.locale || '').trim();
    if (id <= 0 || !code || seenIds.has(id)) continue;
    seenIds.add(id);
    const title = lang.title?.trim() || code;
    list.push({
      id,
      code,
      label: title === code ? code : `${title} (${code})`,
    });
  }

  return list;
});

const activeLanguageLabel = computed<string>(() => {
  if (!isTranslationMode.value) {
    return t('builder.language_default', 'Default (Base)');
  }
  return (
    availableLanguageOptions.value.find((opt) => opt.id === store.activeLanguageId)?.label ??
    store.activeLanguage
  );
});

const activeOverlay = computed<FormLanguageOverlay>(() => {
  if (!isTranslationMode.value) {
    return {};
  }
  if (!store.readOnly) {
    return activeRecordTranslation.value?.overlay ?? {};
  }
  return store.getLanguageOverlay(store.activeLanguage);
});

watch(isTranslationMode, (locked) => {
  if (locked && (activeTab.value === 'validation' || activeTab.value === 'conditions')) {
    activeTab.value = 'settings';
  }
});

const a11yErrorCount = computed(
  () => store.accessibilityIssues.filter((i) => i.severity === 'error').length
);
const a11yWarningCount = computed(
  () => store.accessibilityIssues.filter((i) => i.severity === 'warning').length
);
const a11yStatusLabel = computed(() => {
  if (a11yErrorCount.value > 0) {
    return t('builder.a11y_errors', '%d accessibility error(s)', a11yErrorCount.value);
  }
  if (a11yWarningCount.value > 0) {
    return t('builder.a11y_warnings', '%d accessibility warning(s)', a11yWarningCount.value);
  }
  return t('builder.a11y_ready', 'WCAG 2.2 AA Ready');
});

interface FlattenedTranslatableField {
  key: string;
  type: string;
  groupLabel: string;
  node: FormKitSchemaNode;
  options: OptionItem[];
  supportsLabel: boolean;
  supportsPlaceholder: boolean;
  supportsHelp: boolean;
  supportsLabelHtml: boolean;
  supportsInnerHtml: boolean;
  supportsStepLabels: boolean;
}

const CONTAINER_FIELD_TYPES = new Set(['group', 'repeater', 'multi-step', 'step']);
const PLACEHOLDER_FIELD_TYPES = new Set([
  'text',
  'email',
  'tel',
  'number',
  'textarea',
  'select',
  'date',
  'password',
  'url',
  'search',
]);

function flattenTranslatableFields(
  nodes: FormKitSchemaNode[],
  parentPath = '',
  parentGroupLabel = ''
): FlattenedTranslatableField[] {
  const result: FlattenedTranslatableField[] = [];
  for (const node of nodes) {
    const type = node.$formkit ?? '';
    const name = (node.name ?? '').trim();
    const currentPath = name ? (parentPath ? `${parentPath}.${name}` : name) : parentPath;
    const fieldKey = currentPath || (node.id ?? '');
    const displayLabel = (node.label ?? name ?? type).trim() || fieldKey;

    if (fieldKey && type !== 'hidden' && type !== 'contentElement') {
      const options: OptionItem[] = Array.isArray(node.options)
        ? (node.options as Array<OptionItem | string>).map((opt, i) =>
            typeof opt === 'string'
              ? { label: opt, value: opt }
              : {
                  label: typeof opt?.label === 'string' ? opt.label : `Option ${i + 1}`,
                  value: typeof opt?.value === 'string' ? opt.value : `option_${i + 1}`,
                }
          )
        : [];
      result.push({
        key: fieldKey,
        type: type || 'field',
        groupLabel: parentGroupLabel,
        node,
        options,
        supportsLabel: type !== 'html',
        supportsPlaceholder:
          PLACEHOLDER_FIELD_TYPES.has(type) || typeof node.placeholder === 'string',
        supportsHelp: type !== 'html',
        supportsLabelHtml: type === 'checkbox' || typeof node.labelHtml === 'string',
        supportsInnerHtml: type === 'html',
        supportsStepLabels: type === 'step',
      });
    }

    if (Array.isArray(node.children) && node.children.length > 0) {
      const nextPath = CONTAINER_FIELD_TYPES.has(type) && name ? currentPath : parentPath;
      const nextGroupLabel = CONTAINER_FIELD_TYPES.has(type)
        ? (parentGroupLabel ? `${parentGroupLabel} › ${displayLabel}` : displayLabel)
        : parentGroupLabel;
      result.push(...flattenTranslatableFields(node.children, nextPath, nextGroupLabel));
    }
  }
  return result;
}

const flattenedTranslatableFields = computed<FlattenedTranslatableField[]>(() =>
  flattenTranslatableFields(store.activeSchema)
);

const translatableFinishers = computed(() =>
  store.finishers
    .map((fin, index) => ({ fin, index }))
    .filter(({ fin }) => fin.type === 'email' || fin.type === 'download')
);

function applyOverlayToPreviewNodes(
  nodes: FormKitSchemaNode[],
  overlay: FormLanguageOverlay,
  parentPath = ''
): Array<Record<string, unknown>> {
  return nodes.map((node) => {
    const clone: Record<string, unknown> = { ...(node as Record<string, unknown>) };
    const type = node.$formkit ?? '';
    const name = (node.name ?? '').trim();
    const currentPath = name ? (parentPath ? `${parentPath}.${name}` : name) : parentPath;
    const fieldKey = currentPath || (node.id ?? '');

    const fieldOverlay: FieldTranslationOverlay | undefined =
      overlay.fields?.[fieldKey] ??
      (name ? overlay.fields?.[name] : undefined) ??
      (node.id ? overlay.fields?.[node.id] : undefined);

    if (fieldOverlay) {
      const textProps: Array<Exclude<keyof FieldTranslationOverlay, 'options'>> = [
        'label',
        'labelHtml',
        'placeholder',
        'help',
        'innerHtml',
        'nextLabel',
        'prevLabel',
      ];
      for (const prop of textProps) {
        const val = fieldOverlay[prop];
        if (typeof val === 'string' && val.trim() !== '') {
          clone[prop] = val;
        }
      }
      if (fieldOverlay.options && Array.isArray(node.options)) {
        clone.options = (node.options as Array<OptionItem | string>).map((opt) => {
          if (typeof opt === 'string') {
            return {
              value: opt,
              label: fieldOverlay.options?.[opt] || opt,
            };
          }
          const translated = fieldOverlay.options?.[opt.value];
          return {
            ...opt,
            label: typeof translated === 'string' && translated.trim() !== '' ? translated : opt.label,
          };
        });
      }
    }

    if (Array.isArray(node.children)) {
      const nextPath = CONTAINER_FIELD_TYPES.has(type) && name ? currentPath : parentPath;
      clone.children = applyOverlayToPreviewNodes(node.children, overlay, nextPath);
    }

    return clone;
  });
}

const previewAllowedUploadMimes = computed(() =>
  parseAllowedUploadMimes(
    props.builderConfig?.allowedUploadMimes ?? injectedBuilderConfig.allowedUploadMimes
  )
);

function isFieldUntranslated(field: FlattenedTranslatableField, overlay: FormLanguageOverlay): boolean {
  const fieldOverlay = overlay.fields?.[field.key];
  const checks: Array<[boolean, unknown, unknown]> = [
    [field.supportsLabel, field.node.label, fieldOverlay?.label],
    [field.supportsPlaceholder, field.node.placeholder, fieldOverlay?.placeholder],
    [field.supportsHelp, field.node.help, fieldOverlay?.help],
    [field.supportsLabelHtml, field.node.labelHtml, fieldOverlay?.labelHtml],
    [field.supportsInnerHtml, field.node.innerHtml, fieldOverlay?.innerHtml],
    [field.supportsStepLabels, field.node.nextLabel, fieldOverlay?.nextLabel],
    [field.supportsStepLabels, field.node.prevLabel, fieldOverlay?.prevLabel],
  ];
  for (const [supported, baseVal, transVal] of checks) {
    if (!supported) continue;
    if (typeof baseVal === 'string' && baseVal.trim() !== '') {
      if (typeof transVal !== 'string' || transVal.trim() === '') {
        return true;
      }
    }
  }
  for (const opt of field.options) {
    if (opt.label.trim() !== '') {
      const transOpt = fieldOverlay?.options?.[opt.value];
      if (typeof transOpt !== 'string' || transOpt.trim() === '') {
        return true;
      }
    }
  }
  return false;
}

function isFinisherUntranslated(fin: FinisherItem, index: number, overlay: FormLanguageOverlay): boolean {
  const finOverlay = overlay.finishers?.[String(index)];
  if (fin.type === 'email') {
    return (
      typeof fin.subject === 'string' &&
      fin.subject.trim() !== '' &&
      (typeof finOverlay?.subject !== 'string' || finOverlay.subject.trim() === '')
    );
  }
  if (fin.type === 'download') {
    const missingBtn =
      typeof fin.buttonLabel === 'string' &&
      fin.buttonLabel.trim() !== '' &&
      (typeof finOverlay?.buttonLabel !== 'string' || finOverlay.buttonLabel.trim() === '');
    const missingMsg =
      typeof fin.messageHtml === 'string' &&
      fin.messageHtml.trim() !== '' &&
      (typeof finOverlay?.messageHtml !== 'string' || finOverlay.messageHtml.trim() === '');
    return missingBtn || missingMsg;
  }
  return false;
}

const previewSchema = computed(() => {
  const isTranslated = isTranslationMode.value;
  const sourceNodes = isTranslated
    ? applyOverlayToPreviewNodes(store.activeSchema, activeOverlay.value)
    : (store.activeSchema as unknown as Array<Record<string, unknown>>);

  return prepareRenderSchema(sourceNodes, {
    isPreview: true,
    floatingLabels: store.styling.floatingLabels,
    locale: isTranslated ? store.activeLanguage : undefined,
    allowedUploadMimes: previewAllowedUploadMimes.value,
  });
});

const previewSubmitLabel = computed(() => {
  if (isTranslationMode.value) {
    const translatedSubmit = activeOverlay.value.submitLabel;
    if (typeof translatedSubmit === 'string' && translatedSubmit.trim() !== '') {
      return translatedSubmit;
    }
  }
  return store.styling.submitLabel || t('styling.submit_label', 'Submit Form');
});

function switchToDefaultLanguage() {
  store.activeLanguageId = 0;
  store.activeLanguage = 'default';
}

function onLanguageSelectChange(event: Event) {
  const selectedId = Number((event.target as HTMLSelectElement).value);
  if (!Number.isFinite(selectedId) || selectedId <= 0) {
    switchToDefaultLanguage();
    return;
  }
  const match = availableLanguageOptions.value.find((opt) => opt.id === selectedId);
  if (!match) {
    switchToDefaultLanguage();
    return;
  }
  store.activeLanguageId = match.id;
  store.activeLanguage = match.code;
}

function onVisualRuleChanged() {
  store.activeSchema = [...store.activeSchema];
  previewVersion.value++;
}

function syncFieldNameFromLabel() {
  if (!store.selectedNode || !store.selectedNode.label) return;
  const slug = slugifyFieldName(store.selectedNode.label);
  if (slug) {
    store.selectedNode.name = slug;
    onVisualRuleChanged();
  }
}

const GENERIC_DEFAULT_FIELD_NAMES = new Set([
  'text_field',
  'email',
  'phone',
  'hidden_field',
  'country',
  'amount',
  'message',
  'selection',
  'consent',
  'choice',
  'event_date',
  'attachment',
  'address_group',
  'wizard_steps',
  'notice_block',
  'embedded_content',
  'submit_btn',
  'reset_btn',
  'security_check',
  'custom_field',
  'full_name',
]);
const autoNameNodeIds = new Set<string>();

function isGenericDefaultFieldName(name: string | undefined): boolean {
  const trimmed = (name ?? '').trim();
  if (!trimmed) return true;
  return GENERIC_DEFAULT_FIELD_NAMES.has(trimmed) || /^step_[a-z0-9]+$/i.test(trimmed);
}

function collectAllFieldNames(
  nodes: FormKitSchemaNode[],
  excludeNodeId?: string | null,
  names: Set<string> = new Set()
): Set<string> {
  for (const node of nodes) {
    if (node.id !== excludeNodeId && typeof node.name === 'string' && node.name.trim() !== '') {
      names.add(node.name.trim());
    }
    if (Array.isArray(node.children)) {
      collectAllFieldNames(node.children, excludeNodeId, names);
    }
  }
  return names;
}

function generateUniqueFieldName(label: string, excludeNodeId?: string | null): string {
  const base = slugifyFieldName(label);
  if (!base) return '';
  const existing = collectAllFieldNames(store.activeSchema, excludeNodeId);
  if (!existing.has(base)) return base;
  let suffix = 2;
  while (existing.has(`${base}_${suffix}`)) {
    suffix++;
  }
  return `${base}_${suffix}`;
}

function onSelectedLabelInput() {
  const node = store.selectedNode;
  if (!node || !isSimpleMode.value) return;
  const nodeId = node.id ?? '';
  const shouldAutoName =
    (nodeId !== '' && autoNameNodeIds.has(nodeId)) || isGenericDefaultFieldName(node.name);
  if (!shouldAutoName) return;
  const nextName = generateUniqueFieldName(node.label ?? '', nodeId || null);
  if (!nextName) return;
  if (nodeId !== '') {
    autoNameNodeIds.add(nodeId);
  }
  node.name = nextName;
}

function onManualFieldNameInput() {
  if (store.selectedNode?.id) {
    autoNameNodeIds.delete(store.selectedNode.id);
  }
}

function stripTags(html: unknown): string {
  return typeof html === 'string' ? html.replace(/<[^>]*>/g, '').trim() : '';
}

function onSelectedHtmlChange(key: 'labelHtml' | 'innerHtml', value: string) {
  if (!store.selectedNode) return;
  store.selectedNode[key] = value;
  onVisualRuleChanged();
}

const showBuilderToolbar = computed(
  () => workspaceMode.value !== 'submissions' && workspaceMode.value !== 'overview'
);

// Overview and Submissions bring their own filters; the form picker header is only
// meaningful for the builder, styling, finishers and AI views.
const showFormHeader = computed(
  () => workspaceMode.value !== 'submissions' && workspaceMode.value !== 'overview'
);

// Everything except the builder canvas is a plain list/page: the TYPO3 module body scrolls, no fixed-height box.
const flowLayout = computed(() => workspaceMode.value !== 'builder' || showTemplateGallery.value);

const submissionsFormUid = ref<number>(0);

function onShowSubmissions(formUid: number) {
  submissionsFormUid.value = formUid;
  workspaceMode.value = 'submissions';
  if (window.history && typeof window.history.replaceState === 'function') {
    window.history.replaceState(null, '', '#submissions');
  }
}

const currentFormKey = computed<string>(() => {
  if (store.source === 'file') return `file:${store.identifier}`;
  return store.uid > 0 ? `db:${store.uid}` : '';
});

watch(
  workspaceMode,
  (mode) => {
    if (mode === 'overview') {
      void refreshFormsList();
    }
  },
  { immediate: true }
);

async function onOverviewEdit(target: string) {
  if (!(await confirmDiscardChanges())) return;
  try {
    await loadFormByUid(target);
  } catch (err) {
    notify.error(t('builder.load_failed', 'Loading the form failed'), String(err));
    return;
  }
  showTemplateGallery.value = false;
  workspaceMode.value = 'builder';
  if (window.history && typeof window.history.replaceState === 'function') {
    window.history.replaceState(null, '', '#builder');
  }
}

async function onOverviewChanged() {
  await refreshFormsList();
  if (store.uid > 0 && store.source !== 'file') {
    const stillExists = savedForms.value.some(
      (f) => f.source !== 'file' && Number(f.uid ?? 0) === store.uid
    );
    if (!stillExists) {
      store.resetToNewForm(props.pageId ?? 0);
    }
  }
}

function syncDocHeaderButtons() {
  const buttons = document.querySelectorAll<HTMLElement>('[data-formstudio-workspace-mode]');
  buttons.forEach((btn) => {
    const mode = btn.dataset.formstudioWorkspaceMode as WorkspaceMode | undefined;
    if (mode === 'finishers') {
      btn.hidden = !permissions.value.finishers;
    }
    const isActive = mode === workspaceMode.value;
    btn.classList.toggle('active', isActive);
    btn.setAttribute('aria-pressed', isActive ? 'true' : 'false');
    if (isActive) {
      btn.setAttribute('aria-current', 'page');
    } else {
      btn.removeAttribute('aria-current');
    }

    if (mode === 'finishers') {
      let badge = btn.querySelector<HTMLElement>('[data-formstudio-finisher-count]');
      if (!badge) {
        badge = document.createElement('span');
        badge.className = 'badge text-bg-secondary ms-1';
        badge.setAttribute('data-formstudio-finisher-count', 'true');
        btn.appendChild(badge);
      }
      badge.textContent = String(store.finishers.length);
    }
  });
}

function handleDocHeaderModeClick(event: Event) {
  const target = (event.target as HTMLElement | null)?.closest<HTMLElement>(
    '[data-formstudio-workspace-mode]'
  );
  if (!target) {
    return;
  }
  const mode = target.dataset.formstudioWorkspaceMode;
  if (
    mode &&
    (mode === 'overview' ||
      mode === 'builder' ||
      mode === 'styling' ||
      mode === 'finishers' ||
      mode === 'submissions' ||
      extraWorkspaceMap.value.has(mode))
  ) {
    event.preventDefault();
    if (!isWorkspaceAllowed(mode)) {
      return;
    }
    showTemplateGallery.value = false;
    workspaceMode.value = mode;
    if (window.history && typeof window.history.replaceState === 'function') {
      window.history.replaceState(null, '', `#${mode}`);
    }
  }
}

watch(
  [workspaceMode, () => store.finishers.length, permissions],
  () => {
    syncDocHeaderButtons();
  },
  { flush: 'post' }
);

watch(
  permissions,
  (perms) => {
    if (!perms.expert_mode) {
      editorMode.value = 'simple';
    }
    if (!perms.json && activeTab.value === 'json') {
      activeTab.value = 'settings';
    }
    if (!perms.finishers && workspaceMode.value === 'finishers') {
      workspaceMode.value = 'builder';
    }
  },
  { immediate: true }
);

const JSON_EDIT_KEY = 'formstudio.builder.jsonEditMode';
function readJsonEditMode(): boolean {
  try {
    return window.localStorage.getItem(JSON_EDIT_KEY) === '1';
  } catch {
    return false;
  }
}
const jsonEditMode = ref<boolean>(readJsonEditMode());
const storeJsonText = computed(() => JSON.stringify(store.activeSchema, null, 2));
const jsonDraft = ref<string>(storeJsonText.value);
const jsonTouched = ref<boolean>(false);
const jsonErrors = ref<Array<{ path: string; message: string }>>([]);
const jsonValid = ref<boolean>(true);
const jsonChanged = computed(() => jsonDraft.value !== storeJsonText.value);
let jsonValidateTimer: ReturnType<typeof setTimeout> | undefined;

const selectedDuplicateName = computed<string | null>(() => {
  const id = store.selectedNode?.id;
  return id ? store.duplicateFieldNames.get(id) ?? null : null;
});

const jsonAllowedTypes = computed<string[] | undefined>(() => {
  if (!allowedNodeTypes.value) return undefined;
  const types = new Set<string>(allowedNodeTypes.value);
  for (const item of props.customInputs ?? []) types.add(item.type);
  for (const item of PALETTE_ITEMS) types.add(item.type);
  return Array.from(types);
});

function runJsonValidation() {
  const result = validateSchemaJson(jsonDraft.value, { allowedNodeTypes: jsonAllowedTypes.value });
  jsonValid.value = result.valid;
  jsonErrors.value = result.errors;
}

function onJsonInput() {
  jsonTouched.value = true;
  if (jsonValidateTimer) clearTimeout(jsonValidateTimer);
  jsonValidateTimer = setTimeout(runJsonValidation, 250);
}

function revertJsonDraft() {
  if (jsonValidateTimer) clearTimeout(jsonValidateTimer);
  jsonDraft.value = storeJsonText.value;
  jsonTouched.value = false;
  jsonErrors.value = [];
  jsonValid.value = true;
}

function assignMissingIds(nodes: FormKitSchemaNode[]): void {
  for (const node of nodes) {
    if (typeof node.id !== 'string' || node.id === '') {
      node.id = `node_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`;
    }
    if (Array.isArray(node.children)) assignMissingIds(node.children);
  }
}

function applyJsonDraft() {
  if (store.readOnly || isTranslationMode.value) return;
  if (jsonValidateTimer) clearTimeout(jsonValidateTimer);
  const result = validateSchemaJson(jsonDraft.value, { allowedNodeTypes: jsonAllowedTypes.value });
  jsonValid.value = result.valid;
  jsonErrors.value = result.errors;
  if (!result.valid || !result.schema) return;
  normalizeHtmlNodeContent(result.schema);
  assignMissingIds(result.schema);
  store.activeSchema = result.schema;
  if (!store.selectedNode) {
    store.selectedNodeId = result.schema[0]?.id ?? null;
  }
  previewVersion.value++;
  jsonTouched.value = false;
  jsonDraft.value = storeJsonText.value;
  notify.success(t('builder.json_applied', 'JSON applied'), t('builder.json_applied_msg', 'The form schema was updated from JSON.'));
}

watch(jsonEditMode, (enabled) => {
  try {
    window.localStorage.setItem(JSON_EDIT_KEY, enabled ? '1' : '0');
  } catch {
    // storage unavailable
  }
  if (enabled) revertJsonDraft();
});

// Keep the editor in sync with the store until the user starts editing.
watch(storeJsonText, (text) => {
  if (!jsonTouched.value) {
    jsonDraft.value = text;
    jsonErrors.value = [];
    jsonValid.value = true;
  }
});

function isEditableTarget(target: EventTarget | null): boolean {
  if (!(target instanceof Element)) return false;
  return target.closest('input, textarea, select, [contenteditable]:not([contenteditable="false"])') !== null;
}

function onHistoryKeydown(event: KeyboardEvent) {
  if (!(event.ctrlKey || event.metaKey) || event.altKey) return;
  if (isEditableTarget(event.target)) return;
  if (document.querySelector('.modal.show, typo3-backend-modal')) return;
  const key = event.key.toLowerCase();
  if (key === 'z' && !event.shiftKey) {
    event.preventDefault();
    undoChange();
  } else if ((key === 'z' && event.shiftKey) || (key === 'y' && !event.shiftKey && !event.metaKey)) {
    event.preventDefault();
    redoChange();
  }
}

function undoChange() {
  if (store.readOnly || isTranslationMode.value || !store.canUndo) return;
  store.undo();
  previewVersion.value++;
}

function redoChange() {
  if (store.readOnly || isTranslationMode.value || !store.canRedo) return;
  store.redo();
  previewVersion.value++;
}

function onBeforeUnload(event: BeforeUnloadEvent) {
  if (!store.isDirty) return;
  event.preventDefault();
  event.returnValue = '';
}

// used by the Forms overview integration
async function confirmDiscardChanges(): Promise<boolean> {
  if (!store.isDirty) return true;
  return confirmDialog(
    t('builder.discard_title', 'Discard unsaved changes?'),
    t('builder.discard_message', 'Your changes to "%s" have not been saved.', store.title),
    {
      severity: 'warning',
      okLabel: t('builder.discard_confirm', 'Discard changes'),
    }
  );
}

// ---------------------------------------------------------------------------
// Editor layout: inspector width/collapse, canvas zoom, full screen, form menu
// ---------------------------------------------------------------------------
const INSPECTOR_WIDTH_KEY = 'formstudio.builder.inspectorWidth';
const INSPECTOR_COLLAPSED_KEY = 'formstudio.builder.inspectorCollapsed';
const CANVAS_ZOOM_KEY = 'formstudio.builder.canvasZoom';
const INSPECTOR_MIN_WIDTH = 300;
const INSPECTOR_DEFAULT_WIDTH = 380;
const INSPECTOR_KEY_STEP = 16;
/** "Fit width": the form keeps its frontend container width (48rem) and is scaled down to fit the canvas width. */
const FIT_REFERENCE_WIDTH = 768;
const CANVAS_ZOOM_LEVELS = ['fit', '100', '90', '80', '75'] as const;
type CanvasZoomLevel = (typeof CANVAS_ZOOM_LEVELS)[number];

function readStorage(key: string): string | null {
  try {
    return window.localStorage.getItem(key);
  } catch {
    return null;
  }
}
function writeStorage(key: string, value: string): void {
  try {
    window.localStorage.setItem(key, value);
  } catch {
    // storage unavailable (private mode, quota): the setting just is not persisted
  }
}

const panesEl = ref<HTMLElement | null>(null);
const canvasPaneEl = ref<HTMLElement | null>(null);
const panesWidth = ref(0);
const canvasPaneWidth = ref(0);
const resizingInspector = ref(false);

const storedInspectorWidth = Number.parseInt(readStorage(INSPECTOR_WIDTH_KEY) ?? '', 10);
const inspectorWidth = ref<number>(
  Number.isFinite(storedInspectorWidth) && storedInspectorWidth >= INSPECTOR_MIN_WIDTH
    ? storedInspectorWidth
    : INSPECTOR_DEFAULT_WIDTH
);
const inspectorCollapsed = ref<boolean>(readStorage(INSPECTOR_COLLAPSED_KEY) === '1');

const inspectorMaxWidth = computed(() =>
  Math.max(INSPECTOR_MIN_WIDTH, Math.floor((panesWidth.value || 1200) / 2))
);
const effectiveInspectorWidth = computed(() =>
  Math.min(Math.max(inspectorWidth.value, INSPECTOR_MIN_WIDTH), inspectorMaxWidth.value)
);
const panesStyle = computed(() => ({
  '--fk-inspector-width': `${effectiveInspectorWidth.value}px`,
}));

function setInspectorWidth(px: number): void {
  inspectorWidth.value = Math.round(
    Math.min(Math.max(px, INSPECTOR_MIN_WIDTH), inspectorMaxWidth.value)
  );
  writeStorage(INSPECTOR_WIDTH_KEY, String(inspectorWidth.value));
}

function onResizerPointerDown(event: PointerEvent): void {
  if (event.button !== 0) return;
  event.preventDefault();
  (event.currentTarget as HTMLElement).setPointerCapture?.(event.pointerId);
  resizingInspector.value = true;
}
function onResizerPointerMove(event: PointerEvent): void {
  if (!resizingInspector.value || !panesEl.value) return;
  setInspectorWidth(panesEl.value.getBoundingClientRect().right - event.clientX);
}
function onResizerPointerUp(event: PointerEvent): void {
  if (!resizingInspector.value) return;
  resizingInspector.value = false;
  (event.currentTarget as HTMLElement).releasePointerCapture?.(event.pointerId);
}
function onResizerKeydown(event: KeyboardEvent): void {
  const step = event.shiftKey ? INSPECTOR_KEY_STEP * 4 : INSPECTOR_KEY_STEP;
  let next: number | null = null;
  // The inspector sits on the right: moving the separator left makes it wider.
  if (event.key === 'ArrowLeft') next = effectiveInspectorWidth.value + step;
  else if (event.key === 'ArrowRight') next = effectiveInspectorWidth.value - step;
  else if (event.key === 'Home') next = INSPECTOR_MIN_WIDTH;
  else if (event.key === 'End') next = inspectorMaxWidth.value;
  if (next === null) return;
  event.preventDefault();
  setInspectorWidth(next);
}

function setInspectorCollapsed(collapsed: boolean): void {
  inspectorCollapsed.value = collapsed;
  writeStorage(INSPECTOR_COLLAPSED_KEY, collapsed ? '1' : '0');
}

/** User-initiated selection (canvas click, guardrail list): a collapsed inspector opens again. */
function selectNode(id: string | null | undefined): void {
  store.selectedNodeId = id ?? null;
  if (id && inspectorCollapsed.value) {
    setInspectorCollapsed(false);
  }
}

const storedZoom = readStorage(CANVAS_ZOOM_KEY);
const canvasZoomLevel = ref<CanvasZoomLevel>(
  (CANVAS_ZOOM_LEVELS as readonly string[]).includes(storedZoom ?? '')
    ? (storedZoom as CanvasZoomLevel)
    : '100'
);
watch(canvasZoomLevel, (level) => writeStorage(CANVAS_ZOOM_KEY, level));

const canvasZoomFactor = computed(() => {
  if (canvasZoomLevel.value === 'fit') {
    // pane padding is 1rem on both sides
    const available = Math.max(canvasPaneWidth.value - 32, 0);
    if (available === 0) return 1;
    return Math.round(Math.min(1, Math.max(0.5, available / FIT_REFERENCE_WIDTH)) * 100) / 100;
  }
  return Number.parseInt(canvasZoomLevel.value, 10) / 100;
});
const canvasZoomStyle = computed(() =>
  canvasZoomFactor.value === 1 ? {} : { zoom: String(canvasZoomFactor.value) }
);
const canvasZoomLabel = computed(() =>
  canvasZoomLevel.value === 'fit'
    ? `${t('builder.zoom_fit', 'Fit width')} (${Math.round(canvasZoomFactor.value * 100)}%)`
    : `${canvasZoomLevel.value}%`
);

let layoutObserver: ResizeObserver | undefined;
function observeLayout(): void {
  layoutObserver?.disconnect();
  if (typeof ResizeObserver === 'undefined') return;
  layoutObserver = new ResizeObserver(() => {
    panesWidth.value = panesEl.value?.clientWidth ?? 0;
    canvasPaneWidth.value = canvasPaneEl.value?.clientWidth ?? 0;
  });
  if (panesEl.value) layoutObserver.observe(panesEl.value);
  if (canvasPaneEl.value) layoutObserver.observe(canvasPaneEl.value);
}
watch([panesEl, canvasPaneEl], () => observeLayout(), { flush: 'post' });

// Form actions menu (New Form, Form Properties, Delete Form)
const formMenuOpen = ref(false);
const formMenuEl = ref<HTMLElement | null>(null);
function closeFormMenu(returnFocus = false): void {
  if (!formMenuOpen.value) return;
  formMenuOpen.value = false;
  if (returnFocus) {
    void nextTick(() => formMenuEl.value?.querySelector<HTMLElement>('[data-action="form-menu"]')?.focus());
  }
}
function toggleFormMenu(): void {
  formMenuOpen.value = !formMenuOpen.value;
  if (formMenuOpen.value) {
    void nextTick(() => formMenuEl.value?.querySelector<HTMLElement>('[role="menuitem"]:not([disabled])')?.focus());
  }
}
function onFormMenuItem(action: () => void): void {
  closeFormMenu();
  action();
}
function onFormMenuKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    event.stopPropagation();
    closeFormMenu(true);
    return;
  }
  if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
  const items = Array.from(
    formMenuEl.value?.querySelectorAll<HTMLElement>('[role="menuitem"]:not([disabled])') ?? []
  );
  if (items.length === 0) return;
  event.preventDefault();
  const idx = items.indexOf(document.activeElement as HTMLElement);
  const next = event.key === 'ArrowDown' ? (idx + 1) % items.length : (idx - 1 + items.length) % items.length;
  items[next]?.focus();
}
function onDocumentPointerDown(event: PointerEvent): void {
  if (formMenuOpen.value && formMenuEl.value && !formMenuEl.value.contains(event.target as Node)) {
    closeFormMenu();
  }
}

// Full screen: fixed layer over the module frame + collapsed module menu + browser full screen on the top document
const FULLSCREEN_SHORTCUT_LABEL = 'Alt+Shift+F';
const fullscreen = ref(false);
let moduleMenuCollapsedByUs = false;
let browserFullscreenActive = false;
let stopBrowserFullscreenListener: (() => void) | undefined;

function enterFullscreen(): void {
  if (fullscreen.value || workspaceMode.value !== 'builder' || showTemplateGallery.value) return;
  fullscreen.value = true;
  closeFormMenu();
  document.documentElement.classList.add('formstudio-fullscreen-active');
  moduleMenuCollapsedByUs = collapseModuleMenu();
  // Must be called synchronously from the user gesture. A rejection just keeps the in-frame layer.
  void enterBrowserFullscreen().then((ok) => {
    browserFullscreenActive = ok && fullscreen.value;
    if (ok && !fullscreen.value) void exitBrowserFullscreen();
  });
}

function leaveFullscreen(): void {
  if (!fullscreen.value) return;
  fullscreen.value = false;
  document.documentElement.classList.remove('formstudio-fullscreen-active');
  if (moduleMenuCollapsedByUs) {
    moduleMenuCollapsedByUs = false;
    restoreModuleMenu();
  }
  if (browserFullscreenActive) {
    browserFullscreenActive = false;
    void exitBrowserFullscreen();
  }
}

function toggleFullscreen(): void {
  if (fullscreen.value) leaveFullscreen();
  else enterFullscreen();
}

function onTopFullscreenChange(): void {
  // Esc (or the browser UI) left real full screen: leave the whole mode.
  if (fullscreen.value && browserFullscreenActive && !isBrowserFullscreen()) {
    browserFullscreenActive = false;
    leaveFullscreen();
  }
}

function onEditorKeydown(event: KeyboardEvent): void {
  if (event.altKey && event.shiftKey && !event.ctrlKey && !event.metaKey && event.code === 'KeyF') {
    event.preventDefault();
    toggleFullscreen();
    return;
  }
  if (
    event.key === 'Escape' &&
    fullscreen.value &&
    !browserFullscreenActive &&
    !event.defaultPrevented &&
    !formMenuOpen.value &&
    !isEditableTarget(event.target) &&
    !document.querySelector('.modal.show, typo3-backend-modal')
  ) {
    leaveFullscreen();
  }
}

watch([workspaceMode, showTemplateGallery], () => {
  if (workspaceMode.value !== 'builder' || showTemplateGallery.value) leaveFullscreen();
});

const BUILTIN_WORKSPACE_MODES: BuiltinWorkspaceMode[] = ['overview', 'builder', 'styling', 'finishers', 'submissions'];

function onHashChange() {
  const mode = window.location.hash.replace(/^#/, '') as WorkspaceMode;
  const known =
    BUILTIN_WORKSPACE_MODES.includes(mode as BuiltinWorkspaceMode) || extraWorkspaceMap.value.has(mode);
  if (known && isWorkspaceAllowed(mode) && mode !== workspaceMode.value) {
    showTemplateGallery.value = false;
    workspaceMode.value = mode;
  }
}

function mountActiveExtraWorkspace() {
  if (extraWorkspaceCleanup) {
    extraWorkspaceCleanup();
    extraWorkspaceCleanup = null;
  }
  const ws = activeExtraWorkspace.value;
  const host = extraWorkspaceHost.value;
  if (!ws || !host) return;
  host.innerHTML = '';
  const handler = getRegisteredBackendWorkspace(ws.id);
  if (!handler) return;
  const cleanup = handler.mount(host, {
    config: ws.config,
    pageId: props.pageId ?? 0,
    applyAsNewForm: (payload) => {
      void applyWorkspaceNewForm(payload);
    },
    applyToCurrentForm: (payload) => {
      applyWorkspaceCurrentForm(payload);
    },
    getCurrentForm: () => ({
      uid: store.uid,
      title: store.title,
      identifier: store.identifier,
      schema: store.activeSchema,
      finishers: store.finishers,
      styling: store.styling,
    }),
    switchMode: (mode: string) => {
      if (isWorkspaceAllowed(mode)) {
        showTemplateGallery.value = false;
        workspaceMode.value = mode;
      }
    },
  });
  extraWorkspaceCleanup = typeof cleanup === 'function' ? cleanup : null;
}

watch(
  [activeExtraWorkspace, extraWorkspaceHost],
  () => {
    mountActiveExtraWorkspace();
  },
  { flush: 'post' }
);

function onExternalWorkspaceRegistered() {
  mountActiveExtraWorkspace();
}

// The server renders the `active` class for the mode it knows about (query string), while
// the client may start in another mode (URL hash). TYPO3 can also re-render the DocHeader
// after mount, so re-sync whenever its buttons are replaced.
let docHeaderObserver: MutationObserver | undefined;

onMounted(() => {
  document.addEventListener('click', handleDocHeaderModeClick);
  document.addEventListener('keydown', onHistoryKeydown);
  document.addEventListener('keydown', onEditorKeydown);
  document.addEventListener('pointerdown', onDocumentPointerDown);
  window.addEventListener('pagehide', leaveFullscreen);
  stopBrowserFullscreenListener = onBrowserFullscreenChange(onTopFullscreenChange);
  void import('@typo3/backend/element/icon-element.js').catch(() => undefined);
  observeLayout();
  window.addEventListener('beforeunload', onBeforeUnload);
  window.addEventListener('hashchange', onHashChange);
  window.addEventListener('formstudio:workspace-registered', onExternalWorkspaceRegistered);
  syncDocHeaderButtons();
  void nextTick(syncDocHeaderButtons);
  window.addEventListener('load', syncDocHeaderButtons, { once: true });
  const docHeader = document.querySelector('.module-docheader-buttons');
  if (docHeader && typeof MutationObserver !== 'undefined') {
    docHeaderObserver = new MutationObserver(() => {
      const stale = Array.from(
        document.querySelectorAll<HTMLElement>('[data-formstudio-workspace-mode]')
      ).some(
        (btn) =>
          btn.classList.contains('active') !==
          (btn.dataset.formstudioWorkspaceMode === workspaceMode.value)
      );
      if (stale) syncDocHeaderButtons();
    });
    docHeaderObserver.observe(docHeader, { childList: true, subtree: true, attributes: true, attributeFilter: ['class'] });
  }
});

onUnmounted(() => {
  window.removeEventListener('hashchange', onHashChange);
  window.removeEventListener('formstudio:workspace-registered', onExternalWorkspaceRegistered);
  if (extraWorkspaceCleanup) {
    extraWorkspaceCleanup();
    extraWorkspaceCleanup = null;
  }
  docHeaderObserver?.disconnect();
  document.removeEventListener('click', handleDocHeaderModeClick);
  document.removeEventListener('keydown', onHistoryKeydown);
  document.removeEventListener('keydown', onEditorKeydown);
  document.removeEventListener('pointerdown', onDocumentPointerDown);
  window.removeEventListener('pagehide', leaveFullscreen);
  stopBrowserFullscreenListener?.();
  layoutObserver?.disconnect();
  leaveFullscreen();
  window.removeEventListener('beforeunload', onBeforeUnload);
});

function parseJsonField<T>(raw: unknown, fallback: T): T {
  if (typeof raw === 'string') {
    const trimmed = raw.trim();
    if (!trimmed) return fallback;
    try {
      return JSON.parse(trimmed) as T;
    } catch {
      return fallback;
    }
  }
  if (raw !== undefined && raw !== null) {
    return raw as T;
  }
  return fallback;
}

function parseFormRecordPayload(raw: Record<string, unknown>) {
  const parsedSchema = parseJsonField<FormKitSchemaNode[]>(
    raw.schema ?? raw.schema_json,
    []
  );
  const parsedFinishers = parseJsonField<FinisherItem[]>(
    raw.finishers ?? raw.finishers_json,
    []
  );
  const parsedStyling = parseJsonField<Partial<FormStylingConfig>>(
    raw.styling ?? raw.styling_json,
    {}
  );
  const parsedRecordTranslations =
    raw.recordTranslations && typeof raw.recordTranslations === 'object' && !Array.isArray(raw.recordTranslations)
      ? (raw.recordTranslations as Record<string | number, RecordTranslationEntry>)
      : undefined;

  let parsedFileTranslations: FormTranslationsMap | string | null = null;
  if (raw.fileTranslations && typeof raw.fileTranslations === 'object') {
    parsedFileTranslations = raw.fileTranslations as FormTranslationsMap;
  } else if (typeof raw.fileTranslations === 'string') {
    parsedFileTranslations = raw.fileTranslations;
  } else if (raw.translations && typeof raw.translations === 'object') {
    parsedFileTranslations = raw.translations as FormTranslationsMap;
  } else if (typeof raw.translations === 'string') {
    parsedFileTranslations = raw.translations;
  }

  const formSource: 'database' | 'file' = raw.source === 'file' ? 'file' : 'database';
  const isReadOnly = Boolean(
    raw.readOnly ?? raw.read_only ?? (formSource === 'file')
  );
  const sourceFile =
    typeof raw.sourceFile === 'string'
      ? raw.sourceFile
      : typeof raw.source_file === 'string'
        ? raw.source_file
        : '';

  return {
    uid: Number(raw.uid ?? 0),
    pid: Number(raw.pid ?? props.pageId ?? 0),
    title: String(raw.title ?? 'Contact Form'),
    identifier: String(raw.identifier ?? 'contact-form'),
    schema: Array.isArray(parsedSchema) ? parsedSchema : [],
    finishers: Array.isArray(parsedFinishers) ? parsedFinishers : [],
    styling: parsedStyling,
    recordTranslations: parsedRecordTranslations,
    fileTranslations: parsedFileTranslations,
    source: formSource,
    readOnly: isReadOnly,
    hidden: Boolean(raw.hidden),
    sourceFile,
  };
}

if (savedForms.value.length > 0 && store.uid === 0) {
  const parsedFirst = parseFormRecordPayload(savedForms.value[0]);
  if (parsedFirst.schema.length > 0) {
    store.loadFormRecord(parsedFirst);
  } else {
    store.uid = parsedFirst.uid;
    store.source = parsedFirst.source;
    store.readOnly = parsedFirst.readOnly;
    store.hidden = parsedFirst.hidden;
    store.sourceFile = parsedFirst.sourceFile;
  }
}

function registerAutoNameNodes(node: FormKitSchemaNode | null) {
  if (!node) return;
  if (node.id) {
    autoNameNodeIds.add(node.id);
  }
  if (Array.isArray(node.children)) {
    for (const child of node.children) {
      registerAutoNameNodes(child);
    }
  }
}

function openAddElementModal(parentNodeId?: string | null, parentLabel?: string) {
  if (store.readOnly || isTranslationMode.value) return;
  openNodePaletteModal(
    (item) => {
      store.addNodeFromPalette(item, parentNodeId ?? null);
      registerAutoNameNodes(store.selectedNode);
      previewVersion.value++;
    },
    parentLabel,
    props.customInputs,
    allowedNodeTypes.value
  );
}

async function applyWorkspaceNewForm(payload: WorkspaceApplyNewFormPayload) {
  if (!(await confirmDiscardChanges())) return;
  autoNameNodeIds.clear();
  store.loadFormRecord({
    uid: 0,
    pid: props.pageId ?? 0,
    title: payload.title,
    identifier: payload.identifier,
    schema: payload.schema,
    finishers: payload.finishers ?? [{ type: 'database', retentionDays: 30, storagePid: '', encryptPayload: false }],
    styling: { ...(payload.styling ?? {}) },
  });
  showTemplateGallery.value = false;
  workspaceMode.value = 'builder';
  previewVersion.value++;
  saveStatusMessage.value = payload.statusMessage ?? `Loaded "${payload.title}". Click Save to persist.`;
}

function applyWorkspaceCurrentForm(payload: WorkspaceApplyCurrentFormPayload) {
  store.activeSchema = normalizeHtmlNodeContent(payload.schema);
  if (payload.styling) {
    store.styling = { ...store.styling, ...payload.styling };
  }
  store.selectedNodeId = payload.schema[0]?.id ?? null;
  showTemplateGallery.value = false;
  workspaceMode.value = 'builder';
  previewVersion.value++;
  saveStatusMessage.value = payload.statusMessage ?? 'Updated current form schema.';
}

async function openCreateNewFormModal() {
  // Opening the gallery is non-destructive; discarding is confirmed when a template is applied.
  workspaceMode.value = 'builder';
  showTemplateGallery.value = true;
}

async function applySelectedTemplate(payload: {
  template: FormTemplateDefinition | null;
  title: string;
  identifier: string;
}) {
  if (!(await confirmDiscardChanges())) return;
  autoNameNodeIds.clear();
  if (payload.template) {
    store.loadFormRecord({
      uid: 0,
      pid: props.pageId ?? 0,
      title: payload.title,
      identifier: payload.identifier,
      schema: payload.template.schema(),
      finishers: payload.template.finishers(),
      styling: { ...payload.template.styling },
    });
    saveStatusMessage.value = `Initialized "${payload.title}" from ${payload.template.name} template.`;
  } else {
    store.resetToNewForm(props.pageId ?? 0);
    store.title = payload.title;
    store.identifier = payload.identifier;
    saveStatusMessage.value = `Initialized blank form "${payload.title}".`;
  }
  showTemplateGallery.value = false;
  workspaceMode.value = 'builder';
  canvasMode.value = 'design';
  previewVersion.value++;
}

function openEditFormPropertiesModal() {
  const simple = isSimpleMode.value;
  openFormPropertiesModal({
    mode: 'edit',
    initialTitle: store.title,
    initialIdentifier: store.identifier,
    onSubmit: ({ title, identifier }) => {
      store.title = title;
      if (!simple) {
        store.identifier = identifier;
      }
      saveStatusMessage.value = `Updated form properties ("${title}").`;
    },
  });
  if (simple) {
    setTimeout(() => {
      const docs: Document[] = [document];
      try {
        if (window.top?.document && window.top.document !== document) {
          docs.push(window.top.document);
        }
      } catch {
        // ignore cross-origin frame access
      }
      for (const doc of docs) {
        const idInput = doc.querySelector<HTMLInputElement>(
          '[data-formstudio-properties-modal="edit"] [data-form-prop-identifier="true"]'
        );
        if (idInput) {
          idInput.readOnly = true;
          idInput.disabled = true;
          const group = idInput.closest<HTMLElement>('.mb-2');
          if (group) {
            group.style.display = 'none';
          }
        }
      }
    }, 20);
  }
}

function onCanvasNodeDragStart(nodeId: string) {
  draggedNodeId.value = nodeId;
}

function onCanvasNodeDrop(targetNodeId: string) {
  if (store.readOnly || isTranslationMode.value) {
    draggedNodeId.value = null;
    return;
  }
  if (draggedNodeId.value && targetNodeId && draggedNodeId.value !== targetNodeId) {
    store.reorderNodesById(draggedNodeId.value, targetNodeId);
    previewVersion.value++;
  }
  draggedNodeId.value = null;
}

function onMoveNode(nodeId: string, direction: -1 | 1) {
  if (store.readOnly || isTranslationMode.value) return;
  if (store.moveNode(nodeId, direction)) {
    previewVersion.value++;
  }
}

async function openTypo3ElementBrowser(
  mode: 'db' | 'file',
  allowedTypes: string,
  title: string,
  callback: (typoLink: string, label?: string) => void
) {
  const fieldRef = `formstudio_eb_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`;
  try {
    const ModalModule = await import('@typo3/backend/modal.js');
    const Modal = ModalModule.default;
    const topWin = (window.top ?? window) as unknown as {
      TYPO3?: {
        settings?: {
          Wizards?: { elementBrowserUrl?: string };
          LinkBrowser?: { url?: string };
        };
      };
    };

    const elementBrowserBase = topWin?.TYPO3?.settings?.Wizards?.elementBrowserUrl;
    const targetUrl = elementBrowserBase
      ? `${elementBrowserBase}${elementBrowserBase.includes('?') ? '&' : '?'}${new URLSearchParams({
          mode,
          fieldReference: fieldRef,
          ...(allowedTypes ? { allowedTypes } : {}),
        }).toString()}`
      : (topWin?.TYPO3?.settings?.LinkBrowser?.url ?? '');

    if (!targetUrl) {
      throw new Error('TYPO3 Element Browser URL unavailable');
    }

    let handled = false;
    const cleanup = () => {
      window.removeEventListener('message', handleMessage);
      try {
        if (window.top && window.top !== window) {
          window.top.removeEventListener('message', handleMessage);
        }
      } catch {
        // Ignore cross-origin frame access errors
      }
    };

    const handleMessage = (event: MessageEvent) => {
      if (handled || event.origin !== window.location.origin) {
        return;
      }
      const data = event.data as Record<string, unknown> | null;
      if (!data || typeof data !== 'object') {
        return;
      }

      // Standard TYPO3 Element Browser protocol (v13 & v14)
      if (
        data.actionName === 'typo3:elementBrowser:elementAdded' &&
        typeof data.value === 'string' &&
        (!data.fieldName || data.fieldName === fieldRef)
      ) {
        handled = true;
        const rawVal = data.value;
        const uid = rawVal.split('_').pop() ?? '';
        const label = typeof data.label === 'string' ? data.label : undefined;
        let resolvedLink = rawVal;
        if (mode === 'file' && /^\d+$/.test(uid)) {
          resolvedLink = `t3://file?uid=${uid}`;
        } else if (mode === 'db' && /^\d+$/.test(uid)) {
          resolvedLink = `t3://page?uid=${uid}`;
        }
        callback(resolvedLink, label);
        cleanup();
        Modal.dismiss();
        return;
      }

      // Legacy / LinkBrowser fallback
      if (typeof data.link === 'string') {
        handled = true;
        callback(data.link);
        cleanup();
        Modal.dismiss();
      }
    };

    window.addEventListener('message', handleMessage);
    try {
      if (window.top && window.top !== window) {
        window.top.addEventListener('message', handleMessage);
      }
    } catch {
      // Ignore cross-origin frame access errors
    }

    const modalEl = Modal.advanced({
      type: 'iframe',
      title,
      content: targetUrl,
      size: 'large',
    }) as EventTarget | undefined;

    modalEl?.addEventListener('typo3-modal-hide', cleanup);
  } catch {
    const example = mode === 'file' ? 't3://file?uid=1' : 't3://page?uid=1';
    const manualLink = window.prompt(
      `Enter TYPO3 ${mode === 'file' ? 'File' : 'Page'} Link (e.g. ${example}):`,
      example
    );
    if (manualLink) {
      callback(manualLink);
    }
  }
}

function pickLinkForHelpText() {
  if (!store.selectedNode) return;
  openTypo3ElementBrowser('db', 'pages', 'Select TYPO3 Page (t3://page)', (link: string) => {
    if (store.selectedNode) {
      const current = store.selectedNode.help ?? '';
      store.selectedNode.help = `${current} ${link}`.trim();
    }
  });
}

function pickLinkForRedirectFinisher(index: number) {
  openTypo3ElementBrowser('db', 'pages', 'Select Redirect Target Page', (link: string) => {
    if (store.finishers[index]) {
      store.finishers[index].target = link;
    }
  });
}

function pickFolderForDatabaseFinisher(index: number) {
  openTypo3ElementBrowser('db', 'pages', 'Select Storage Folder / Page', (link: string) => {
    if (store.finishers[index]) {
      store.finishers[index].storagePid = link;
    }
  });
}

function pickFileForDownloadFinisher(index: number) {
  openTypo3ElementBrowser(
    'file',
    '',
    'Select Download File (TYPO3 Filelist)',
    (link: string, label?: string) => {
      const fin = store.finishers[index];
      if (!fin) return;
      fin.fileUrl = link;
      if (!fin.fileName && label) {
        fin.fileName = label;
      }
    }
  );
}

async function saveSchemaToBackend() {
  if (store.readOnly) {
    const msg = t(
      'error.read_only_form',
      'File-based forms are read-only. Clone the form to the database to edit it.'
    );
    saveStatusMessage.value = msg;
    notify.warning(t('builder.save_blocked', 'Save blocked'), msg);
    return;
  }

  if (store.hasBlockingAccessibilityErrors) {
    const msg = t(
      'builder.save_blocked_a11y',
      'Save blocked: Resolve WCAG 2.2 AA accessibility errors before saving.'
    );
    saveStatusMessage.value = msg;
    notify.warning(t('builder.save_blocked', 'Save blocked'), msg);
    return;
  }

  if (store.hasDuplicateFieldNames) {
    const names = Array.from(new Set(store.duplicateFieldNames.values())).join(', ');
    const msg = t('builder.save_blocked_duplicates', 'Field names must be unique within a section. Duplicates: %s', names);
    saveStatusMessage.value = msg;
    notify.warning(t('builder.save_blocked', 'Save blocked'), msg);
    return;
  }

  const saveUrl = props.ajaxEndpoints.save;
  if (!saveUrl) {
    saveStatusMessage.value = 'Missing save AJAX endpoint.';
    notify.error(t('builder.save_failed', 'Save failed'), saveStatusMessage.value);
    return;
  }

  isSaving.value = true;
  try {
    const response = await fetch(saveUrl, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
      },
      body: JSON.stringify({
        uid: store.uid,
        pid: store.pid,
        title: store.title,
        identifier: store.identifier,
        schema: store.activeSchema,
        finishers: store.finishers,
        styling: store.styling,
      }),
    });

    const result = (await response.json().catch(() => ({}))) as Record<string, unknown>;
    if (response.status === 409) {
      saveStatusMessage.value =
        typeof result.error === 'string' && result.error.trim() !== ''
          ? result.error
          : t(
              'error.identifier_conflict',
              `A form with identifier "${store.identifier}" already exists. Please choose another identifier.`,
              store.identifier
            );
      notify.error(t('builder.save_failed', 'Save failed'), saveStatusMessage.value);
      return;
    }

    if (response.status === 422 && Array.isArray(result.duplicateFieldNames)) {
      const names = (result.duplicateFieldNames as unknown[]).map(String).join(', ');
      const msg = t('builder.save_blocked_duplicates', 'Field names must be unique within a section. Duplicates: %s', names);
      saveStatusMessage.value = msg;
      notify.error(t('builder.save_failed', 'Save failed'), msg);
      return;
    }

    if (!response.ok || !result.saved) {
      const errors = Array.isArray(result.accessibilityErrors)
        ? result.accessibilityErrors
        : [result.error ?? 'Unknown error'];
      saveStatusMessage.value = `Save failed: ${errors.filter(Boolean).join(' ')}`;
      notify.error(t('builder.save_failed', 'Save failed'), errors.filter(Boolean).join(' '));
      return;
    }

    store.uid = Number(result.uid);
    store.identifier = String(result.identifier);
    store.source = 'database';
    store.readOnly = false;
    saveStatusMessage.value = t(
      'builder.saved',
      `Form "${store.identifier}" saved (UID ${store.uid}).`,
      store.identifier,
      store.uid
    );
    store.markSaved();
    autoNameNodeIds.clear();
    notify.success(t('builder.save_success_title', 'Form saved'), saveStatusMessage.value);
    await refreshFormsList();
  } catch (err) {
    saveStatusMessage.value = `Network error while saving: ${String(err)}`;
    notify.error(t('builder.save_failed', 'Save failed'), saveStatusMessage.value);
  } finally {
    isSaving.value = false;
  }
}

async function createTranslationForActiveLanguage() {
  if (store.readOnly || !isTranslationMode.value) {
    return;
  }
  if (store.uid <= 0) {
    const msg = t(
      'builder.translation_save_parent_first',
      'Please save the default-language form before creating a translation.'
    );
    saveStatusMessage.value = msg;
    notify.warning(t('builder.save_blocked', 'Save blocked'), msg);
    return;
  }

  const localizeUrl = props.ajaxEndpoints.localize;
  if (!localizeUrl) {
    saveStatusMessage.value = 'Missing localize AJAX endpoint.';
    notify.error(t('builder.save_failed', 'Save failed'), saveStatusMessage.value);
    return;
  }

  isLocalizing.value = true;
  try {
    const response = await fetch(localizeUrl, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
      },
      body: JSON.stringify({
        uid: store.uid,
        languageId: store.activeLanguageId,
      }),
    });

    const result = (await response.json().catch(() => ({}))) as Record<string, unknown>;
    if (response.status === 403) {
      const msg =
        typeof result.error === 'string' && result.error.trim() !== ''
          ? result.error
          : t('error.language_denied', 'You do not have permission to edit this language.');
      saveStatusMessage.value = msg;
      notify.error(t('builder.save_failed', 'Save failed'), msg);
      return;
    }
    if (
      !response.ok ||
      !result.localized ||
      !result.translation ||
      typeof result.translation !== 'object'
    ) {
      const msg =
        typeof result.error === 'string' && result.error.trim() !== ''
          ? result.error
          : 'Failed to create translation.';
      saveStatusMessage.value = msg;
      notify.error(t('builder.save_failed', 'Save failed'), msg);
      return;
    }

    const wasDirty = store.isDirty;
    store.setRecordTranslation(result.translation as RecordTranslationEntry);
    if (!wasDirty) {
      store.markSaved();
    }
    previewVersion.value++;
    saveStatusMessage.value = t('builder.translation_created', 'Translation created.');
    notify.success(t('builder.translation_created', 'Translation created.'), saveStatusMessage.value);
  } catch (err) {
    saveStatusMessage.value = `Network error while creating translation: ${String(err)}`;
    notify.error(t('builder.save_failed', 'Save failed'), saveStatusMessage.value);
  } finally {
    isLocalizing.value = false;
  }
}

async function saveTranslationToBackend() {
  if (store.readOnly || !isTranslationMode.value) {
    return;
  }
  const activeTrans = store.getActiveRecordTranslation();
  if (!activeTrans || store.uid <= 0) {
    const msg = t(
      'builder.translation_missing',
      'No translation record exists for this language yet.'
    );
    saveStatusMessage.value = msg;
    notify.warning(t('builder.save_blocked', 'Save blocked'), msg);
    return;
  }

  const saveTranslationUrl = props.ajaxEndpoints.saveTranslation;
  if (!saveTranslationUrl) {
    saveStatusMessage.value = 'Missing saveTranslation AJAX endpoint.';
    notify.error(t('builder.save_failed', 'Save failed'), saveStatusMessage.value);
    return;
  }

  isSaving.value = true;
  try {
    const response = await fetch(saveTranslationUrl, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
      },
      body: JSON.stringify({
        uid: activeTrans.uid,
        parentUid: store.uid,
        languageId: store.activeLanguageId,
        title: activeTrans.title,
        overlay: activeTrans.overlay,
        hidden: activeTrans.hidden,
      }),
    });

    const result = (await response.json().catch(() => ({}))) as Record<string, unknown>;
    if (response.status === 403) {
      const msg =
        typeof result.error === 'string' && result.error.trim() !== ''
          ? result.error
          : t('error.language_denied', 'You do not have permission to edit this language.');
      saveStatusMessage.value = msg;
      notify.error(t('builder.save_failed', 'Save failed'), msg);
      return;
    }
    if (!response.ok || !result.saved) {
      const msg =
        typeof result.error === 'string' && result.error.trim() !== ''
          ? result.error
          : 'Failed to save translation.';
      saveStatusMessage.value = msg;
      notify.error(t('builder.save_failed', 'Save failed'), msg);
      return;
    }

    if (result.translation && typeof result.translation === 'object') {
      store.setRecordTranslation(result.translation as RecordTranslationEntry);
    }
    store.markSaved();
    previewVersion.value++;
    saveStatusMessage.value = t('builder.translation_saved', 'Translation saved.');
    notify.success(t('builder.translation_saved', 'Translation saved.'), saveStatusMessage.value);
  } catch (err) {
    saveStatusMessage.value = `Network error while saving translation: ${String(err)}`;
    notify.error(t('builder.save_failed', 'Save failed'), saveStatusMessage.value);
  } finally {
    isSaving.value = false;
  }
}

function onSaveClick() {
  if (isTranslationMode.value) {
    void saveTranslationToBackend();
  } else {
    void saveSchemaToBackend();
  }
}

async function cloneToDatabase() {
  const cloneUrl = props.ajaxEndpoints.clone;
  if (!cloneUrl) {
    saveStatusMessage.value = 'Missing clone AJAX endpoint.';
    notify.error(t('builder.clone_failed', 'Clone failed'), saveStatusMessage.value);
    return;
  }

  isCloning.value = true;
  try {
    const response = await fetch(cloneUrl, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
      },
      body: JSON.stringify({
        identifier: store.identifier,
        source: store.source,
        uid: store.uid,
        pid: store.pid || props.pageId || 0,
      }),
    });

    const result = (await response.json().catch(() => ({}))) as Record<string, unknown>;
    if (!response.ok || result.error || result.cloned === false) {
      saveStatusMessage.value =
        typeof result.error === 'string' && result.error.trim() !== ''
          ? result.error
          : 'Failed to clone form to database.';
      notify.error(t('builder.clone_failed', 'Clone failed'), saveStatusMessage.value);
      return;
    }

    await refreshFormsList();
    const clonedForm =
      result.form && typeof result.form === 'object' && !Array.isArray(result.form)
        ? (result.form as Record<string, unknown>)
        : null;
    const clonedUid = Number(result.uid ?? clonedForm?.uid ?? 0);

    if (clonedForm) {
      store.loadFormRecord(
        parseFormRecordPayload({
          ...clonedForm,
          source: 'database',
          readOnly: false,
        })
      );
      previewVersion.value++;
    } else if (clonedUid > 0) {
      await loadFormByUid(clonedUid);
    }

    saveStatusMessage.value = t(
      'builder.cloned',
      `Cloned "${store.title}" to database (UID ${store.uid}).`,
      store.title,
      store.uid
    );
    store.markSaved();
    notify.success(t('builder.clone_success_title', 'Form cloned'), saveStatusMessage.value);
  } catch (err) {
    saveStatusMessage.value = `Network error while cloning: ${String(err)}`;
    notify.error(t('builder.clone_failed', 'Clone failed'), saveStatusMessage.value);
  } finally {
    isCloning.value = false;
  }
}

async function deleteCurrentForm() {
  if (!permissions.value.forms_delete) {
    return;
  }
  if (store.readOnly) {
    saveStatusMessage.value = t(
      'error.read_only_form',
      'File-based forms are read-only. Clone the form to the database to edit it.'
    );
    notify.warning(t('builder.delete_failed', 'Delete failed'), saveStatusMessage.value);
    return;
  }
  if (store.uid <= 0 || !props.ajaxEndpoints.delete) {
    return;
  }
  const confirmed = await confirmDialog(
    t('builder.delete_form', 'Delete Form'),
    t('builder.delete_confirm', 'Delete form "%s" (#%s)? This cannot be undone.', store.title, store.uid),
    { severity: 'error', okLabel: t('builder.delete_form', 'Delete Form') }
  );
  if (!confirmed) {
    return;
  }

  isSaving.value = true;
  try {
    const response = await fetch(props.ajaxEndpoints.delete, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
      },
      body: JSON.stringify({ uid: store.uid }),
    });
    const result = (await response.json().catch(() => ({}))) as Record<string, unknown>;
    if (!response.ok || !result.deleted) {
      saveStatusMessage.value =
        typeof result.error === 'string' && result.error.trim() !== ''
          ? result.error
          : 'Delete failed.';
      notify.error(t('builder.delete_failed', 'Delete failed'), saveStatusMessage.value);
      return;
    }

    const deletedTitle = store.title;
    await refreshFormsList();
    if (savedForms.value.length > 0) {
      const nextValue = formOptionValue(savedForms.value[0]);
      if (nextValue && nextValue !== '0') {
        await loadFormByUid(nextValue);
      } else {
        store.resetToNewForm(props.pageId ?? 0);
      }
    } else {
      store.resetToNewForm(props.pageId ?? 0);
      showTemplateGallery.value = true;
    }
    saveStatusMessage.value = `Deleted "${deletedTitle}".`;
    notify.success(t('builder.delete_success_title', 'Form deleted'), saveStatusMessage.value);
  } catch (err) {
    saveStatusMessage.value = `Network error while deleting: ${String(err)}`;
    notify.error(t('builder.delete_failed', 'Delete failed'), saveStatusMessage.value);
  } finally {
    isSaving.value = false;
  }
}

async function refreshFormsList() {
  if (!props.ajaxEndpoints.list) return;
  try {
    const res = await fetch(props.ajaxEndpoints.list);
    const data = await res.json();
    if (Array.isArray(data.forms)) {
      savedForms.value = data.forms;
    }
  } catch {
    // ignore refresh error
  }
}

function formOptionValue(form: Record<string, unknown>): string {
  if (form.source === 'file') {
    return `file:${String(form.identifier ?? '')}`;
  }
  return String(form.uid ?? 0);
}

function formOptionKey(form: Record<string, unknown>): string {
  return form.source === 'file'
    ? `file:${String(form.identifier ?? '')}`
    : `db:${String(form.uid ?? 0)}`;
}

function formatFormOptionLabel(form: Record<string, unknown>): string {
  const titleText = String(form.title ?? 'Untitled');
  const identText = String(form.identifier ?? '');
  const hiddenSuffix = form.hidden ? ` [${t('builder.hidden_badge', 'Hidden')}]` : '';
  if (form.source === 'file') {
    return `[File] ${titleText} (${identText})${hiddenSuffix}`;
  }
  return `#${String(form.uid ?? 0)} - ${titleText} (${identText})${hiddenSuffix}`;
}

async function onFormSelectChange(event: Event) {
  const select = event.target as HTMLSelectElement;
  const value = select.value;
  if (!value || value === '0') {
    return;
  }
  if (!(await confirmDiscardChanges())) {
    select.value = currentFormOptionValue.value;
    return;
  }
  try {
    await loadFormByUid(value);
  } catch (err) {
    notify.error(t('builder.load_failed', 'Loading the form failed'), String(err));
  }
}

const currentFormOptionValue = computed<string>(() => {
  if (store.source === 'file') return `file:${store.identifier}`;
  return store.uid > 0 ? String(store.uid) : '0';
});

async function loadFormByUid(target: number | string) {
  if (!props.ajaxEndpoints.load) return;
  const rawTarget = String(target).trim();
  if (!rawTarget || rawTarget === '0') return;

  let fetchUrl: string;
  if (rawTarget.startsWith('file:')) {
    const fileId = rawTarget.slice(5);
    if (!fileId) return;
    const separator = props.ajaxEndpoints.load.includes('?') ? '&' : '?';
    fetchUrl = `${props.ajaxEndpoints.load}${separator}identifier=${encodeURIComponent(fileId)}&source=file`;
  } else {
    const url = new URL(props.ajaxEndpoints.load, window.location.origin);
    url.searchParams.set('uid', rawTarget);
    fetchUrl = url.toString();
  }

  const res = await fetch(fetchUrl);
  const data = await res.json();
  if (data.form) {
    autoNameNodeIds.clear();
    store.loadFormRecord(parseFormRecordPayload(data.form as Record<string, unknown>));
    previewVersion.value++;
    saveStatusMessage.value = `Loaded form "${data.form.title}".`;
    notify.success(t('builder.load_success_title', 'Form loaded'), saveStatusMessage.value);
  }
}

function ensureNodeAriaAttrs() {
  if (store.selectedNode && !store.selectedNode.attrs) {
    store.selectedNode.attrs = {};
  }
}

interface OptionItem {
  label: string;
  value: string;
}

function nodeSupportsOptions(node?: FormKitSchemaNode | null): boolean {
  if (!node) return false;
  return (
    node.$formkit === 'select' ||
    node.$formkit === 'radio' ||
    (node.$formkit === 'checkbox' && (Array.isArray(node.options) || Boolean(node.options))) ||
    Array.isArray(node.options)
  );
}

function getNormalizedOptions(node: FormKitSchemaNode): OptionItem[] {
  if (!Array.isArray(node.options)) {
    node.options = [];
  }
  return (node.options as Array<OptionItem | string>).map((opt, i) => {
    if (typeof opt === 'string') {
      return { label: opt, value: opt };
    }
    return {
      label: typeof opt?.label === 'string' ? opt.label : `Option ${i + 1}`,
      value: typeof opt?.value === 'string' ? opt.value : `option_${i + 1}`,
    };
  });
}

const previewVersion = ref<number>(0);

function addOptionToSelectedNode() {
  if (!store.selectedNode) return;
  const currentOptions = getNormalizedOptions(store.selectedNode);
  const nextIdx = currentOptions.length + 1;
  currentOptions.push({
    label: `Option ${nextIdx}`,
    value: `option_${nextIdx}`,
  });
  store.selectedNode.options = currentOptions;
  store.activeSchema = [...store.activeSchema];
  previewVersion.value++;
}

function removeOptionFromSelectedNode(index: number) {
  if (!store.selectedNode || !Array.isArray(store.selectedNode.options)) return;
  const newOptions = getNormalizedOptions(store.selectedNode);
  newOptions.splice(index, 1);
  store.selectedNode.options = newOptions;
  store.activeSchema = [...store.activeSchema];
  previewVersion.value++;
}

function updateOption(index: number, key: 'label' | 'value', val: string) {
  if (!store.selectedNode || !Array.isArray(store.selectedNode.options)) return;
  const newOptions = getNormalizedOptions(store.selectedNode);
  if (newOptions[index]) {
    newOptions[index] = {
      ...newOptions[index],
      [key]: val,
    };
  }
  store.selectedNode.options = newOptions;
  store.activeSchema = [...store.activeSchema];
  previewVersion.value++;
}
</script>

<template>
  <div
    class="formstudio-builder-shell"
    :class="{ 'formstudio-builder-shell--flow': flowLayout, 'formstudio-builder-shell--fullscreen': fullscreen }"
  >
    <!-- Compact full-screen toolbar (replaces header + canvas toolbar while the editor is maximized) -->
    <div
      v-if="fullscreen"
      class="formstudio-fs-toolbar"
      data-fullscreen-toolbar="true"
      role="toolbar"
      :aria-label="t('builder.fullscreen', 'Full screen')"
    >
      <div class="formstudio-fs-title">
        <strong class="formkit-active-form-title" :title="store.title">{{ store.title }}</strong>
        <span
          v-if="store.isDirty && !store.readOnly"
          class="badge text-bg-warning"
          data-unsaved-badge="true"
        >
          {{ t('builder.unsaved_changes', 'Unsaved changes') }}
        </span>
      </div>
      <div class="canvas-mode-toggle" role="tablist" aria-label="Canvas Mode">
        <button
          type="button"
          role="tab"
          :aria-selected="canvasMode === 'design'"
          :class="['canvas-mode-btn', { active: canvasMode === 'design' }]"
          data-canvas-mode="design"
          @click="canvasMode = 'design'"
        >
          {{ t('builder.design', 'Design & Reorder') }}
        </button>
        <button
          type="button"
          role="tab"
          :aria-selected="canvasMode === 'preview'"
          :class="['canvas-mode-btn', { active: canvasMode === 'preview' }]"
          data-canvas-mode="preview"
          @click="canvasMode = 'preview'"
        >
          {{ t('builder.live_preview', 'Interactive Preview') }}
        </button>
      </div>
      <div class="btn-group btn-group-sm" role="group" :aria-label="t('builder.history', 'Undo and redo')">
        <button
          type="button"
          class="btn btn-default btn-sm btn-icon-only"
          data-action="undo"
          :disabled="store.readOnly || isTranslationMode || !store.canUndo"
          :title="t('builder.undo', 'Undo') + ' (Ctrl+Z)'"
          :aria-label="t('builder.undo', 'Undo')"
          @click="undoChange"
        >
          <typo3-backend-icon identifier="actions-undo" size="small" />
        </button>
        <button
          type="button"
          class="btn btn-default btn-sm btn-icon-only"
          data-action="redo"
          :disabled="store.readOnly || isTranslationMode || !store.canRedo"
          :title="t('builder.redo', 'Redo') + ' (Ctrl+Shift+Z)'"
          :aria-label="t('builder.redo', 'Redo')"
          @click="redoChange"
        >
          <typo3-backend-icon identifier="actions-redo" size="small" />
        </button>
      </div>
      <label class="canvas-zoom-control">
        <span class="visually-hidden">{{ t('builder.zoom', 'Zoom') }}</span>
        <select
          v-model="canvasZoomLevel"
          data-canvas-zoom="true"
          :title="t('builder.zoom', 'Zoom') + ': ' + canvasZoomLabel"
          :aria-label="t('builder.zoom', 'Zoom')"
        >
          <option value="fit">{{ t('builder.zoom_fit', 'Fit width') }}</option>
          <option value="100">100%</option>
          <option value="90">90%</option>
          <option value="80">80%</option>
          <option value="75">75%</option>
        </select>
      </label>
      <button
        v-if="canvasMode === 'design' && !isTranslationMode"
        type="button"
        class="btn btn-default btn-sm btn-add-element"
        @click="openAddElementModal()"
      >
        + {{ t('builder.add_element', 'Add Element') }}
      </button>
      <span class="formstudio-fs-spacer" />
      <button
        v-if="permissions.expert_mode"
        type="button"
        class="btn btn-default btn-sm"
        data-action="toggle-editor-mode"
        :aria-pressed="editorMode === 'expert'"
        :title="isSimpleMode ? t('builder.mode_expert', 'Expert mode') : t('builder.mode_simple', 'Simple mode')"
        @click="toggleEditorMode"
      >
        {{ isSimpleMode ? t('builder.mode_simple', 'Simple mode') : t('builder.mode_expert', 'Expert mode') }}
      </button>
      <button
        type="button"
        class="btn btn-primary btn-sm"
        data-action="save-form"
        :disabled="isSaving || isCloning || isLocalizing || store.readOnly || (isTranslationMode ? !activeRecordTranslation : store.hasBlockingAccessibilityErrors)"
        @click="onSaveClick"
      >
        {{ isSaving ? t('builder.saving', 'Saving...') : t('builder.save_schema', 'Save') }}
      </button>
      <button
        type="button"
        class="btn btn-default btn-sm"
        data-action="toggle-fullscreen"
        :title="t('builder.fullscreen_exit', 'Exit full screen') + ' (' + FULLSCREEN_SHORTCUT_LABEL + ')'"
        @click="leaveFullscreen"
      >
        <typo3-backend-icon identifier="actions-close" size="small" />
        {{ t('builder.fullscreen_exit', 'Exit full screen') }}
      </button>
    </div>

    <!-- Header: ONE compact row (title, form select, language, status, unsaved badge, Save, overflow menu) -->
    <header v-else-if="showFormHeader" class="formstudio-builder-header">
      <div class="formkit-active-form-summary">
        <strong class="formkit-active-form-title" :title="store.title">{{ store.title }}</strong>
        <code v-if="!isSimpleMode" class="formkit-active-form-slug" :title="store.identifier">{{ store.identifier }}</code>
        <span
          v-if="store.readOnly"
          class="badge text-bg-info"
          data-badge-readonly="true"
          :title="store.sourceFile || undefined"
        >
          {{ t('builder.read_only_file', 'File (Read-only)') }}
        </span>
        <span
          v-if="store.hidden"
          class="badge text-bg-warning"
          data-badge-hidden="true"
        >
          {{ t('builder.hidden_badge', 'Hidden') }}
        </span>
      </div>
      <select
        v-if="savedForms.length"
        class="formkit-load-select"
        :value="currentFormOptionValue"
        :aria-label="t('builder.select_form', 'Load existing form')"
        @change="onFormSelectChange"
      >
        <option value="0">-- {{ t('builder.select_form', 'Switch Form') }} ({{ savedForms.length }}) --</option>
        <option v-for="f in savedForms" :key="formOptionKey(f)" :value="formOptionValue(f)">
          {{ formatFormOptionLabel(f) }}
        </option>
      </select>

      <!-- Language Switcher for Native Record Translations / Read-only File Overlays -->
      <label
        v-if="workspaceMode === 'builder'"
        class="formstudio-meta-field"
        data-formstudio-language-switcher="true"
      >
        <span>{{ t('builder.language_label', 'Language') }}:</span>
        <select
          :value="store.activeLanguageId"
          :aria-label="t('builder.language_label', 'Language')"
          data-language-select="true"
          @change="onLanguageSelectChange"
        >
          <option :value="0">{{ t('builder.language_default', 'Default (Base)') }}</option>
          <option
            v-for="lang in availableLanguageOptions"
            :key="lang.id"
            :value="lang.id"
          >
            {{ lang.label }}
          </option>
        </select>
      </label>

      <!-- Status message: inline in the row (toasts carry the same text; errors stay until dismissed there) -->
      <p
        class="formstudio-status-line"
        role="status"
        aria-live="polite"
        :title="saveStatusMessage || undefined"
      >{{ saveStatusMessage }}</p>

      <div class="formstudio-builder-actions">
        <span
          v-if="store.isDirty && !store.readOnly && showBuilderToolbar"
          class="badge text-bg-warning"
          data-unsaved-badge="true"
        >
          {{ t('builder.unsaved_changes', 'Unsaved changes') }}
        </span>
        <button
          v-if="store.readOnly && showBuilderToolbar"
          type="button"
          class="btn btn-primary"
          data-action="clone-to-db"
          :disabled="isCloning || isSaving"
          @click="cloneToDatabase"
        >
          {{ t('builder.clone_to_db', 'Clone to Database') }}
        </button>
        <button
          v-if="showBuilderToolbar"
          type="button"
          class="btn btn-primary"
          data-action="save-form"
          :disabled="isSaving || isCloning || isLocalizing || store.readOnly || (isTranslationMode ? !activeRecordTranslation : store.hasBlockingAccessibilityErrors)"
          :title="store.readOnly ? t('error.read_only_form', 'File-based forms are read-only. Clone the form to the database to edit it.') : undefined"
          @click="onSaveClick"
        >
          {{ isSaving ? t('builder.saving', 'Saving...') : t('builder.save_schema', 'Save') }}
        </button>
        <div v-if="showBuilderToolbar" ref="formMenuEl" class="formstudio-form-menu" @keydown="onFormMenuKeydown">
          <button
            type="button"
            class="btn btn-default"
            data-action="form-menu"
            aria-haspopup="menu"
            :aria-expanded="formMenuOpen"
            :title="t('builder.more_actions', 'More form actions')"
            :aria-label="t('builder.more_actions', 'More form actions')"
            @click="toggleFormMenu"
          >
            <typo3-backend-icon identifier="actions-menu-alternative" size="small" />
          </button>
          <div v-if="formMenuOpen" class="formstudio-form-menu-list" role="menu">
            <button
              type="button"
              role="menuitem"
              data-action="new-form"
              @click="onFormMenuItem(openCreateNewFormModal)"
            >
              + {{ t('builder.new_form', 'New Form') }}
            </button>
            <button
              type="button"
              role="menuitem"
              data-action="edit-form-properties"
              :disabled="store.readOnly || isTranslationMode"
              @click="onFormMenuItem(openEditFormPropertiesModal)"
            >
              {{ t('builder.properties', 'Form Properties') }}
            </button>
            <button
              v-if="permissions.forms_delete && (store.uid > 0 || store.readOnly)"
              type="button"
              role="menuitem"
              class="is-danger"
              data-action="delete-form"
              :disabled="isSaving || isCloning || store.readOnly || isTranslationMode || store.uid <= 0"
              :title="store.readOnly ? t('error.read_only_form', 'File-based forms are read-only. Clone the form to the database to edit it.') : undefined"
              @click="onFormMenuItem(deleteCurrentForm)"
            >
              {{ t('builder.delete_form', 'Delete Form') }}
            </button>
          </div>
        </div>
      </div>
    </header>

    <!-- TEMPLATE PICKER (when creating a new form or when no forms exist yet) -->
    <FormTemplateGallery
      v-if="showTemplateGallery"
      :allow-cancel="savedForms.length > 0 || store.activeSchema.length > 0"
      :custom-templates="props.customTemplates"
      @select-template="applySelectedTemplate"
      @cancel="showTemplateGallery = false"
    />

    <!-- FORMS OVERVIEW -->
    <FormOverview
      v-else-if="workspaceMode === 'overview'"
      :forms="savedForms"
      :ajax-endpoints="props.ajaxEndpoints"
      :page-id="props.pageId"
      :current-form-key="currentFormKey"
      :permissions="permissionsRecord"
      @edit="onOverviewEdit"
      @create="openCreateNewFormModal"
      @changed="onOverviewChanged"
      @show-submissions="onShowSubmissions"
    />

    <!-- SUBMISSIONS MANAGER VIEW -->
    <SubmissionsManager
      v-else-if="workspaceMode === 'submissions'"
      :ajax-endpoints="props.ajaxEndpoints"
      :forms="savedForms"
      :default-form-uid="store.uid"
      :initial-form-uid="submissionsFormUid"
      :permissions="permissionsRecord"
    />

    <!-- DEDICATED STYLING TAB -->
    <StylingManager
      v-else-if="workspaceMode === 'styling'"
      :can-edit-css="permissions.styling_css"
    />

    <!-- COMPANION EXTENSION WORKSPACES (e.g. formstudio_ai / formstudio_pro) -->
    <div
      v-else-if="activeExtraWorkspace"
      ref="extraWorkspaceHost"
      class="formstudio-extra-workspace-host"
      :data-workspace-id="activeExtraWorkspace.id"
    />

    <!-- DEDICATED FINISHERS TAB -->
    <FinishersManager
      v-else-if="workspaceMode === 'finishers' && permissions.finishers"
      :custom-finishers="props.customFinishers ?? []"
      :can-manage-webhooks="permissions.finishers_webhook"
      @pick-folder="pickFolderForDatabaseFinisher"
      @pick-redirect-page="pickLinkForRedirectFinisher"
      @pick-download-file="pickFileForDownloadFinisher"
    />

    <!-- 2-Pane Builder Workspace (Node Palette opens in native TYPO3 Modal) -->
    <div
      v-else
      ref="panesEl"
      :class="['formstudio-builder-panes', { 'is-inspector-collapsed': inspectorCollapsed, 'is-resizing': resizingInspector }]"
      :style="panesStyle"
    >
      <!-- MAIN PANE: Direct-Manipulation WYSIWYG Canvas (Design / Interactive Preview) -->
      <main
        ref="canvasPaneEl"
        class="formkit-pane formstudio-pane-canvas"
        aria-label="Visual Form Canvas"
      >
        <div v-if="!fullscreen" class="canvas-topbar">
          <div class="canvas-mode-toggle" role="tablist" aria-label="Canvas Mode">
            <button
              type="button"
              role="tab"
              :aria-selected="canvasMode === 'design'"
              :class="['canvas-mode-btn', { active: canvasMode === 'design' }]"
              data-canvas-mode="design"
              @click="canvasMode = 'design'"
            >
              {{ t('builder.design', 'Design & Reorder') }}
            </button>
            <button
              type="button"
              role="tab"
              :aria-selected="canvasMode === 'preview'"
              :class="['canvas-mode-btn', { active: canvasMode === 'preview' }]"
              data-canvas-mode="preview"
              @click="canvasMode = 'preview'"
            >
              {{ t('builder.live_preview', 'Interactive Preview') }}
            </button>
          </div>

          <div class="d-flex align-items-center gap-2">
            <div class="btn-group btn-group-sm" role="group" :aria-label="t('builder.history', 'Undo and redo')">
              <button
                type="button"
                class="btn btn-default btn-sm btn-icon-only"
                data-action="undo"
                :disabled="store.readOnly || isTranslationMode || !store.canUndo"
                :title="t('builder.undo', 'Undo') + ' (Ctrl+Z)'"
                :aria-label="t('builder.undo', 'Undo')"
                @click="undoChange"
              >
                <typo3-backend-icon identifier="actions-undo" size="small" />
              </button>
              <button
                type="button"
                class="btn btn-default btn-sm btn-icon-only"
                data-action="redo"
                :disabled="store.readOnly || isTranslationMode || !store.canRedo"
                :title="t('builder.redo', 'Redo') + ' (Ctrl+Shift+Z)'"
                :aria-label="t('builder.redo', 'Redo')"
                @click="redoChange"
              >
                <typo3-backend-icon identifier="actions-redo" size="small" />
              </button>
            </div>
            <label class="canvas-zoom-control">
              <span class="visually-hidden">{{ t('builder.zoom', 'Zoom') }}</span>
              <select
                v-model="canvasZoomLevel"
                data-canvas-zoom="true"
                :title="t('builder.zoom', 'Zoom') + ': ' + canvasZoomLabel"
                :aria-label="t('builder.zoom', 'Zoom')"
              >
                <option value="fit">{{ t('builder.zoom_fit', 'Fit width') }}</option>
                <option value="100">100%</option>
                <option value="90">90%</option>
                <option value="80">80%</option>
                <option value="75">75%</option>
              </select>
            </label>
            <span
              class="node-badge-rules"
              :style="
                a11yErrorCount > 0
                  ? { borderColor: '#ef4444', color: '#ef4444' }
                  : a11yWarningCount > 0
                    ? { borderColor: '#f59e0b', color: '#b45309' }
                    : { borderColor: '#059669', color: '#059669' }
              "
              data-a11y-status-badge="true"
            >
              {{ a11yStatusLabel }}
            </span>

            <button
              v-if="canvasMode === 'design' && !isTranslationMode"
              type="button"
              class="btn btn-primary btn-sm btn-add-element"
              @click="openAddElementModal()"
            >
              + {{ t('builder.add_element', 'Add Element') }}
            </button>
            <button
              v-if="permissions.expert_mode"
              type="button"
              class="btn btn-default btn-sm"
              data-action="toggle-editor-mode"
              :aria-pressed="editorMode === 'expert'"
              :title="isSimpleMode ? t('builder.mode_expert', 'Expert mode') : t('builder.mode_simple', 'Simple mode')"
              @click="toggleEditorMode"
            >
              {{ isSimpleMode ? t('builder.mode_simple', 'Simple mode') : t('builder.mode_expert', 'Expert mode') }}
            </button>
            <button
              v-if="workspaceMode === 'builder'"
              type="button"
              class="btn btn-default btn-sm"
              data-action="toggle-fullscreen"
              :title="t('builder.fullscreen', 'Full screen') + ' (' + FULLSCREEN_SHORTCUT_LABEL + ')'"
              @click="enterFullscreen"
            >
              <typo3-backend-icon identifier="actions-fullscreen" size="small" />
              {{ t('builder.fullscreen', 'Full screen') }}
            </button>
          </div>
        </div>

        <!-- TRANSLATION MODE EDITOR (when a non-default language is active in design mode) -->
        <div
          v-if="canvasMode === 'design' && isTranslationMode"
          class="finishers-editor"
          data-translation-overlay-editor="true"
        >
          <div class="alert alert-info mb-0" role="status" data-structure-locked-banner="true">
            {{ t('builder.structure_locked', 'Translation mode — form structure is locked to the default language.') }}
          </div>

          <!-- DB Form: No translation record yet -->
          <div
            v-if="!store.readOnly && !activeRecordTranslation"
            class="finisher-card"
            data-translation-missing="true"
          >
            <div class="finisher-card-header">
              <div>
                <h3 class="mb-1">
                  {{ t('builder.translations_title', `Translations (${activeLanguageLabel})`, activeLanguageLabel) }}
                </h3>
                <p v-if="store.uid <= 0" class="formstudio-pane-hint mb-0">
                  {{ t('builder.translation_save_parent_first', 'Please save the default-language form before creating a translation.') }}
                </p>
                <p v-else class="formstudio-pane-hint mb-0">
                  {{ t('builder.translation_missing', 'No translation record exists for this language yet.') }}
                </p>
              </div>
              <div class="finisher-card-actions">
                <button
                  type="button"
                  class="btn btn-primary btn-sm"
                  data-action="create-translation"
                  :disabled="isLocalizing || store.uid <= 0"
                  @click="createTranslationForActiveLanguage"
                >
                  {{ isLocalizing ? t('common.loading', 'Loading...') : t('builder.create_translation', 'Create translation') }}
                </button>
                <button
                  type="button"
                  data-action="back-to-default-language"
                  @click="switchToDefaultLanguage"
                >
                  {{ t('builder.language_default', 'Default (Base)') }}
                </button>
              </div>
            </div>
          </div>

          <!-- DB Form: Translation record exists -->
          <template v-else-if="!store.readOnly && activeRecordTranslation">
            <div class="finisher-card">
              <div class="finisher-card-header">
                <div>
                  <h3 class="mb-1">
                    {{ t('builder.translations_title', `Translations (${activeLanguageLabel})`, activeLanguageLabel) }}
                  </h3>
                  <p class="formstudio-pane-hint mb-0">
                    {{
                      t(
                        'builder.translations_hint',
                        'Override form, field, and finisher texts for this language. Empty fields fall back to the base language.',
                        activeLanguageLabel
                      )
                    }}
                  </p>
                </div>
                <div class="finisher-card-actions">
                  <button
                    type="button"
                    data-action="copy-defaults"
                    @click="store.copyDefaultsToActiveTranslation(); previewVersion++;"
                  >
                    {{ t('builder.copy_from_default', 'Copy texts from default') }}
                  </button>
                  <button
                    type="button"
                    data-action="back-to-default-language"
                    @click="switchToDefaultLanguage"
                  >
                    {{ t('builder.language_default', 'Default (Base)') }}
                  </button>
                </div>
              </div>
              <label class="finisher-checkbox-row mt-2 mb-0">
                <input
                  type="checkbox"
                  :checked="activeRecordTranslation.hidden"
                  data-translation-hidden="true"
                  @change="(e) => store.updateActiveTranslationHidden((e.target as HTMLInputElement).checked)"
                />
                <span>{{ t('builder.hidden_badge', 'Hidden') }}</span>
              </label>
            </div>

            <!-- Form-level texts -->
            <div class="finisher-card">
              <h4 class="mb-2">{{ t('builder.translations_form_section', 'Form & Submit') }}</h4>
              <div class="finisher-row-2col">
                <label>
                  <span>
                    {{ t('properties.form_title', 'Form Title') }}
                    <span
                      v-if="!activeRecordTranslation.title.trim()"
                      class="node-badge-rules ms-1"
                      data-untranslated-badge="true"
                    >
                      {{ t('builder.untranslated', 'Untranslated') }}
                    </span>
                  </span>
                  <input
                    :value="activeRecordTranslation.title"
                    type="text"
                    :placeholder="t('builder.translations_base_value', `Default: ${store.title}`, store.title)"
                    data-translation-form-title="true"
                    @input="(e) => store.updateActiveTranslationTitle((e.target as HTMLInputElement).value)"
                  />
                </label>
                <label>
                  <span>
                    {{ t('styling.submit_label', 'Submit Button Label') }}
                    <span
                      v-if="store.styling.submitLabel.trim() !== '' && !(activeRecordTranslation.overlay.submitLabel ?? '').trim()"
                      class="node-badge-rules ms-1"
                      data-untranslated-badge="true"
                    >
                      {{ t('builder.untranslated', 'Untranslated') }}
                    </span>
                  </span>
                  <input
                    :value="activeRecordTranslation.overlay.submitLabel ?? ''"
                    type="text"
                    :placeholder="t('builder.translations_base_value', `Default: ${store.styling.submitLabel || 'Submit'}`, store.styling.submitLabel || 'Submit')"
                    data-translation-submit-label="true"
                    @input="(e) => store.updateActiveTranslationSubmitLabel((e.target as HTMLInputElement).value)"
                  />
                </label>
              </div>
            </div>

            <!-- Field-level translations -->
            <div class="finisher-card">
              <h4 class="mb-2">
                {{ t('builder.translations_fields_section', 'Field Translations') }} ({{ flattenedTranslatableFields.length }})
              </h4>
              <div v-if="flattenedTranslatableFields.length === 0" class="options-empty">
                {{ t('builder.empty_canvas', 'This form has no fields yet.') }}
              </div>
              <div v-else class="finishers-editor">
                <div
                  v-for="field in flattenedTranslatableFields"
                  :key="field.key"
                  class="rule-card"
                  :data-translation-field-key="field.key"
                >
                  <div class="rule-card-header">
                    <div class="canvas-field-meta">
                      <span class="node-type-pill">{{ field.type }}</span>
                      <strong>{{ field.node.label || field.node.name || field.key }}</strong>
                      <span v-if="field.groupLabel" class="formstudio-pane-hint mb-0">{{ field.groupLabel }}</span>
                      <code v-if="!isSimpleMode" class="canvas-field-name">{{ field.key }}</code>
                      <span
                        v-if="isFieldUntranslated(field, activeRecordTranslation.overlay)"
                        class="node-badge-rules"
                        data-untranslated-badge="true"
                      >
                        {{ t('builder.untranslated', 'Untranslated') }}
                      </span>
                    </div>
                  </div>

                  <div class="finisher-row-2col">
                    <label v-if="field.supportsLabel">
                      <span>{{ t('builder.field_label', 'Field Label') }}</span>
                      <input
                        :value="activeRecordTranslation.overlay.fields?.[field.key]?.label ?? ''"
                        type="text"
                        :placeholder="t('builder.translations_base_value', `Default: ${field.node.label || ''}`, field.node.label || '')"
                        @input="(e) => store.updateActiveTranslationField(field.key, 'label', (e.target as HTMLInputElement).value)"
                      />
                    </label>
                    <label v-if="field.supportsPlaceholder">
                      <span>{{ t('builder.field_placeholder', 'Placeholder Text') }}</span>
                      <input
                        :value="activeRecordTranslation.overlay.fields?.[field.key]?.placeholder ?? ''"
                        type="text"
                        :placeholder="t('builder.translations_base_value', `Default: ${field.node.placeholder || ''}`, field.node.placeholder || '')"
                        @input="(e) => store.updateActiveTranslationField(field.key, 'placeholder', (e.target as HTMLInputElement).value)"
                      />
                    </label>
                  </div>

                  <label v-if="field.supportsHelp">
                    <span>{{ t('builder.field_help', 'Help Text') }}</span>
                    <input
                      :value="activeRecordTranslation.overlay.fields?.[field.key]?.help ?? ''"
                      type="text"
                      :placeholder="t('builder.translations_base_value', `Default: ${field.node.help || ''}`, field.node.help || '')"
                      @input="(e) => store.updateActiveTranslationField(field.key, 'help', (e.target as HTMLInputElement).value)"
                    />
                  </label>

                  <div v-if="field.supportsLabelHtml" class="formkit-rte-field">
                    <span>{{ t('builder.field_label_html', 'HTML Label') }}</span>
                    <RichTextEditor
                      mode="inline"
                      :model-value="activeRecordTranslation.overlay.fields?.[field.key]?.labelHtml ?? ''"
                      :placeholder="stripTags(field.node.labelHtml)"
                      :aria-label="t('builder.field_label_html', 'HTML Label')"
                      @update:model-value="(v: string) => store.updateActiveTranslationField(field.key, 'labelHtml', v)"
                    />
                  </div>

                  <div v-if="field.supportsInnerHtml" class="formkit-rte-field">
                    <span>{{ t('builder.field_inner_html', 'Notice / HTML Content') }}</span>
                    <RichTextEditor
                      mode="block"
                      :model-value="activeRecordTranslation.overlay.fields?.[field.key]?.innerHtml ?? ''"
                      :placeholder="stripTags(field.node.innerHtml)"
                      :aria-label="t('builder.field_inner_html', 'Notice / HTML Content')"
                      @update:model-value="(v: string) => store.updateActiveTranslationField(field.key, 'innerHtml', v)"
                    />
                  </div>

                  <div v-if="field.supportsStepLabels" class="finisher-row-2col">
                    <label>
                      <span>{{ t('builder.field_next_label', 'Next Button Label') }}</span>
                      <input
                        :value="activeRecordTranslation.overlay.fields?.[field.key]?.nextLabel ?? ''"
                        type="text"
                        :placeholder="field.node.nextLabel || ''"
                        @input="(e) => store.updateActiveTranslationField(field.key, 'nextLabel', (e.target as HTMLInputElement).value)"
                      />
                    </label>
                    <label>
                      <span>{{ t('builder.field_prev_label', 'Previous Button Label') }}</span>
                      <input
                        :value="activeRecordTranslation.overlay.fields?.[field.key]?.prevLabel ?? ''"
                        type="text"
                        :placeholder="field.node.prevLabel || ''"
                        @input="(e) => store.updateActiveTranslationField(field.key, 'prevLabel', (e.target as HTMLInputElement).value)"
                      />
                    </label>
                  </div>

                  <div v-if="field.options.length > 0" class="inspector-options-section">
                    <span class="option-field-label">{{ t('builder.field_options', 'Choices & Options') }}</span>
                    <div
                      v-for="opt in field.options"
                      :key="opt.value"
                      class="finisher-row-2col"
                    >
                      <span class="formstudio-pane-hint mb-0" style="align-self: center;">
                        <code>{{ opt.value }}</code> — {{ opt.label }}
                      </span>
                      <input
                        :value="activeRecordTranslation.overlay.fields?.[field.key]?.options?.[opt.value] ?? ''"
                        type="text"
                        :placeholder="opt.label"
                        @input="(e) => store.updateActiveTranslationOption(field.key, opt.value, (e.target as HTMLInputElement).value)"
                      />
                    </div>
                  </div>
                </div>
              </div>
            </div>

            <!-- Finisher-level translations -->
            <div v-if="translatableFinishers.length > 0" class="finisher-card">
              <h4 class="mb-2">{{ t('builder.translations_finishers_section', 'Finisher Translations') }}</h4>
              <div class="finishers-editor">
                <div
                  v-for="{ fin, index } in translatableFinishers"
                  :key="index"
                  class="rule-card"
                  :data-translation-finisher-index="index"
                >
                  <div class="rule-card-header">
                    <div class="canvas-field-meta">
                      <span class="node-type-pill">#{{ index + 1 }}</span>
                      <strong>{{ fin.type.toUpperCase() }}</strong>
                      <span
                        v-if="isFinisherUntranslated(fin, index, activeRecordTranslation.overlay)"
                        class="node-badge-rules"
                        data-untranslated-badge="true"
                      >
                        {{ t('builder.untranslated', 'Untranslated') }}
                      </span>
                    </div>
                  </div>

                  <label v-if="fin.type === 'email'">
                    <span>{{ t('finishers.subject', 'Subject') }}</span>
                    <input
                      :value="activeRecordTranslation.overlay.finishers?.[String(index)]?.subject ?? ''"
                      type="text"
                      :placeholder="fin.subject ?? ''"
                      @input="(e) => store.updateActiveTranslationFinisher(index, 'subject', (e.target as HTMLInputElement).value)"
                    />
                  </label>

                  <template v-else-if="fin.type === 'download'">
                    <label>
                      <span>{{ t('finishers.button_label', 'Download Button Label') }}</span>
                      <input
                        :value="activeRecordTranslation.overlay.finishers?.[String(index)]?.buttonLabel ?? ''"
                        type="text"
                        :placeholder="fin.buttonLabel ?? ''"
                        @input="(e) => store.updateActiveTranslationFinisher(index, 'buttonLabel', (e.target as HTMLInputElement).value)"
                      />
                    </label>
                    <div class="formkit-rte-field">
                      <span>{{ t('finishers.message_html', 'Confirmation Message HTML') }}</span>
                      <RichTextEditor
                        mode="block"
                        :model-value="activeRecordTranslation.overlay.finishers?.[String(index)]?.messageHtml ?? ''"
                        :placeholder="stripTags(fin.messageHtml)"
                        :aria-label="t('finishers.message_html', 'Confirmation Message HTML')"
                        @update:model-value="(v: string) => store.updateActiveTranslationFinisher(index, 'messageHtml', v)"
                      />
                    </div>
                  </template>
                </div>
              </div>
            </div>
          </template>

          <!-- File-based form: Read-only in-file translations -->
          <template v-else>
            <div class="finisher-card" data-translation-readonly="true">
              <div class="finisher-card-header">
                <div>
                  <h3 class="mb-1">
                    {{ t('builder.translations_title', `Translations (${activeLanguageLabel})`, activeLanguageLabel) }}
                  </h3>
                  <p class="formstudio-pane-hint mb-0">
                    {{
                      t(
                        'builder.file_translation_hint',
                        'File-based forms are read-only and translated in their .formstudio.json or XLIFF file.'
                      )
                    }}
                    <code v-if="store.sourceFile" class="ms-1">{{ store.sourceFile }}</code>
                  </p>
                </div>
                <div class="finisher-card-actions">
                  <button
                    type="button"
                    data-action="back-to-default-language"
                    @click="switchToDefaultLanguage"
                  >
                    {{ t('builder.language_default', 'Default (Base)') }}
                  </button>
                </div>
              </div>
            </div>

            <div class="finisher-card">
              <h4 class="mb-2">{{ t('builder.translations_form_section', 'Form & Submit') }}</h4>
              <div class="finisher-row-2col">
                <label>
                  <span>{{ t('properties.form_title', 'Form Title') }}</span>
                  <input
                    :value="activeOverlay.title ?? ''"
                    type="text"
                    readonly
                    disabled
                    :placeholder="t('builder.translations_base_value', `Default: ${store.title}`, store.title)"
                    data-translation-form-title="true"
                  />
                </label>
                <label>
                  <span>{{ t('styling.submit_label', 'Submit Button Label') }}</span>
                  <input
                    :value="activeOverlay.submitLabel ?? ''"
                    type="text"
                    readonly
                    disabled
                    :placeholder="t('builder.translations_base_value', `Default: ${store.styling.submitLabel || 'Submit'}`, store.styling.submitLabel || 'Submit')"
                    data-translation-submit-label="true"
                  />
                </label>
              </div>
              <label v-if="store.translations._translationFile">
                <span>{{ t('builder.translations_file_label', 'XLIFF Translation File (optional)') }}</span>
                <input
                  :value="store.translations._translationFile ?? ''"
                  type="text"
                  readonly
                  disabled
                  data-translation-file-input="true"
                />
              </label>
            </div>

            <div class="finisher-card">
              <h4 class="mb-2">
                {{ t('builder.translations_fields_section', 'Field Translations') }} ({{ flattenedTranslatableFields.length }})
              </h4>
              <div v-if="flattenedTranslatableFields.length === 0" class="options-empty">
                {{ t('builder.empty_canvas', 'This form has no fields yet.') }}
              </div>
              <div v-else class="finishers-editor">
                <div
                  v-for="field in flattenedTranslatableFields"
                  :key="field.key"
                  class="rule-card"
                  :data-translation-field-key="field.key"
                >
                  <div class="rule-card-header">
                    <div class="canvas-field-meta">
                      <span class="node-type-pill">{{ field.type }}</span>
                      <strong>{{ field.node.label || field.node.name || field.key }}</strong>
                      <span v-if="field.groupLabel" class="formstudio-pane-hint mb-0">{{ field.groupLabel }}</span>
                      <code v-if="!isSimpleMode" class="canvas-field-name">{{ field.key }}</code>
                      <span
                        v-if="isFieldUntranslated(field, activeOverlay)"
                        class="node-badge-rules"
                        data-untranslated-badge="true"
                      >
                        {{ t('builder.untranslated', 'Untranslated') }}
                      </span>
                    </div>
                  </div>

                  <div class="finisher-row-2col">
                    <label v-if="field.supportsLabel">
                      <span>{{ t('builder.field_label', 'Field Label') }}</span>
                      <input
                        :value="activeOverlay.fields?.[field.key]?.label ?? ''"
                        type="text"
                        readonly
                        disabled
                        :placeholder="t('builder.translations_base_value', `Default: ${field.node.label || ''}`, field.node.label || '')"
                      />
                    </label>
                    <label v-if="field.supportsPlaceholder">
                      <span>{{ t('builder.field_placeholder', 'Placeholder Text') }}</span>
                      <input
                        :value="activeOverlay.fields?.[field.key]?.placeholder ?? ''"
                        type="text"
                        readonly
                        disabled
                        :placeholder="t('builder.translations_base_value', `Default: ${field.node.placeholder || ''}`, field.node.placeholder || '')"
                      />
                    </label>
                  </div>

                  <label v-if="field.supportsHelp">
                    <span>{{ t('builder.field_help', 'Help Text') }}</span>
                    <input
                      :value="activeOverlay.fields?.[field.key]?.help ?? ''"
                      type="text"
                      readonly
                      disabled
                      :placeholder="t('builder.translations_base_value', `Default: ${field.node.help || ''}`, field.node.help || '')"
                    />
                  </label>

                  <div v-if="field.supportsLabelHtml" class="formkit-rte-field">
                    <span>{{ t('builder.field_label_html', 'HTML Label') }}</span>
                    <RichTextEditor
                      mode="inline"
                      :model-value="activeOverlay.fields?.[field.key]?.labelHtml ?? ''"
                      :placeholder="stripTags(field.node.labelHtml)"
                      :aria-label="t('builder.field_label_html', 'HTML Label')"
                      :readonly="true"
                    />
                  </div>

                  <div v-if="field.supportsInnerHtml" class="formkit-rte-field">
                    <span>{{ t('builder.field_inner_html', 'Notice / HTML Content') }}</span>
                    <RichTextEditor
                      mode="block"
                      :model-value="activeOverlay.fields?.[field.key]?.innerHtml ?? ''"
                      :placeholder="stripTags(field.node.innerHtml)"
                      :aria-label="t('builder.field_inner_html', 'Notice / HTML Content')"
                      :readonly="true"
                    />
                  </div>

                  <div v-if="field.supportsStepLabels" class="finisher-row-2col">
                    <label>
                      <span>{{ t('builder.field_next_label', 'Next Button Label') }}</span>
                      <input
                        :value="activeOverlay.fields?.[field.key]?.nextLabel ?? ''"
                        type="text"
                        readonly
                        disabled
                        :placeholder="field.node.nextLabel || ''"
                      />
                    </label>
                    <label>
                      <span>{{ t('builder.field_prev_label', 'Previous Button Label') }}</span>
                      <input
                        :value="activeOverlay.fields?.[field.key]?.prevLabel ?? ''"
                        type="text"
                        readonly
                        disabled
                        :placeholder="field.node.prevLabel || ''"
                      />
                    </label>
                  </div>

                  <div v-if="field.options.length > 0" class="inspector-options-section">
                    <span class="option-field-label">{{ t('builder.field_options', 'Choices & Options') }}</span>
                    <div
                      v-for="opt in field.options"
                      :key="opt.value"
                      class="finisher-row-2col"
                    >
                      <span class="formstudio-pane-hint mb-0" style="align-self: center;">
                        <code>{{ opt.value }}</code> — {{ opt.label }}
                      </span>
                      <input
                        :value="activeOverlay.fields?.[field.key]?.options?.[opt.value] ?? ''"
                        type="text"
                        readonly
                        disabled
                        :placeholder="opt.label"
                      />
                    </div>
                  </div>
                </div>
              </div>
            </div>

            <div v-if="translatableFinishers.length > 0" class="finisher-card">
              <h4 class="mb-2">{{ t('builder.translations_finishers_section', 'Finisher Translations') }}</h4>
              <div class="finishers-editor">
                <div
                  v-for="{ fin, index } in translatableFinishers"
                  :key="index"
                  class="rule-card"
                  :data-translation-finisher-index="index"
                >
                  <div class="rule-card-header">
                    <div class="canvas-field-meta">
                      <span class="node-type-pill">#{{ index + 1 }}</span>
                      <strong>{{ fin.type.toUpperCase() }}</strong>
                    </div>
                  </div>

                  <label v-if="fin.type === 'email'">
                    <span>{{ t('finishers.subject', 'Subject') }}</span>
                    <input
                      :value="activeOverlay.finishers?.[String(index)]?.subject ?? ''"
                      type="text"
                      readonly
                      disabled
                      :placeholder="fin.subject ?? ''"
                    />
                  </label>

                  <template v-else-if="fin.type === 'download'">
                    <label>
                      <span>{{ t('finishers.button_label', 'Download Button Label') }}</span>
                      <input
                        :value="activeOverlay.finishers?.[String(index)]?.buttonLabel ?? ''"
                        type="text"
                        readonly
                        disabled
                        :placeholder="fin.buttonLabel ?? ''"
                      />
                    </label>
                    <div class="formkit-rte-field">
                      <span>{{ t('finishers.message_html', 'Confirmation Message HTML') }}</span>
                      <RichTextEditor
                        mode="block"
                        :model-value="activeOverlay.finishers?.[String(index)]?.messageHtml ?? ''"
                        :placeholder="stripTags(fin.messageHtml)"
                        :aria-label="t('finishers.message_html', 'Confirmation Message HTML')"
                        :readonly="true"
                      />
                    </div>
                  </template>
                </div>
              </div>
            </div>
          </template>
        </div>

        <!-- DESIGN MODE: Click, Drag, or Use Up/Down Arrows directly on rendered fields -->
        <div
          v-else-if="canvasMode === 'design'"
          :class="['canvas-design-surface', 'tx-formstudio-container', store.styling.customFormClass]"
          :data-fk-layout="store.styling.labelLayout"
          :data-fk-density="store.styling.density"
          :data-fk-radius="store.styling.radius"
          :data-fk-surface="store.styling.surface"
          :data-fk-submit-align="store.styling.submitAlign"
          :style="{ '--fk-form-accent': store.styling.accentColor, ...canvasZoomStyle }"
        >
          <div v-if="store.activeSchema.length === 0" class="canvas-empty-state">
            <p>{{ t('builder.empty_canvas', 'This form has no fields yet.') }}</p>
            <button
              v-if="!isTranslationMode"
              type="button"
              class="btn btn-primary"
              @click="openAddElementModal()"
            >
              + {{ t('builder.add_element', 'Add Your First Element') }}
            </button>
          </div>

          <FormKit v-else type="form" :actions="false">
            <div class="canvas-fields-stack">
              <CanvasFieldNode
                v-for="(node, idx) in store.activeSchema"
                :key="`${node.id ?? idx}_${store.styling.floatingLabels}`"
                :node="node"
                :index="idx"
                :sibling-count="store.activeSchema.length"
                :depth="0"
                :selected-node-id="store.selectedNodeId"
                :preview-version="previewVersion"
                :floating-labels="store.styling.floatingLabels"
                :simple-mode="isSimpleMode"
                @select="selectNode"
                @remove="(id) => { store.removeNodeById(id); previewVersion++; }"
                @move="onMoveNode"
                @drag-start="onCanvasNodeDragStart"
                @drop-on="onCanvasNodeDrop"
                @add-step="(msId) => { store.addStepToMultiStep(msId); registerAutoNameNodes(store.selectedNode); previewVersion++; }"
                @add-child="(parentId, parentLabel) => openAddElementModal(parentId, parentLabel)"
              />
            </div>
          </FormKit>

          <button
            v-if="store.activeSchema.length > 0 && !isTranslationMode"
            type="button"
            class="canvas-append-btn"
            @click="openAddElementModal()"
          >
            + {{ t('builder.add_element', 'Add Another Element') }}
          </button>
        </div>

        <!-- INTERACTIVE PREVIEW MODE: Pure Frontend Rendering (live conditions, validation & multi-step) -->
        <div
          v-else
          :class="['live-preview-box', 'tx-formstudio-container', store.styling.customFormClass]"
          :data-fk-layout="store.styling.labelLayout"
          :data-fk-density="store.styling.density"
          :data-fk-radius="store.styling.radius"
          :data-fk-surface="store.styling.surface"
          :data-fk-submit-align="store.styling.submitAlign"
          :style="{ '--fk-form-accent': store.styling.accentColor, ...canvasZoomStyle }"
        >
          <p class="formstudio-pane-hint">
            Interactive test mode: conditional rules, multi-step navigation, and validation behave identically to the frontend.
            <span v-if="isTranslationMode" class="preview-badge ms-1">
              {{ activeLanguageLabel }}
            </span>
          </p>
          <FormKit v-model="previewFormData" type="form" :actions="false">
            <FormKitSchema
              :key="`${previewVersion}_${store.styling.floatingLabels}_${store.activeLanguageId}_${store.activeLanguage}`"
              :schema="(previewSchema as unknown as FormKitSchemaDefinition)"
              :data="{ value: previewFormData }"
            />
            <div class="formkit-actions">
              <button type="submit" class="formkit-input" disabled>
                {{ previewSubmitLabel }}
              </button>
            </div>
          </FormKit>
        </div>
      </main>

      <!-- Drag handle / keyboard separator between canvas and inspector -->
      <div
        v-if="!inspectorCollapsed"
        class="formstudio-pane-resizer"
        role="separator"
        aria-orientation="vertical"
        tabindex="0"
        data-inspector-resizer="true"
        :aria-label="t('builder.inspector_resize', 'Resize inspector (arrow keys)')"
        :aria-valuemin="INSPECTOR_MIN_WIDTH"
        :aria-valuemax="inspectorMaxWidth"
        :aria-valuenow="effectiveInspectorWidth"
        @pointerdown="onResizerPointerDown"
        @pointermove="onResizerPointerMove"
        @pointerup="onResizerPointerUp"
        @pointercancel="onResizerPointerUp"
        @keydown="onResizerKeydown"
      />

      <!-- Collapsed inspector: narrow rail -->
      <aside
        v-if="inspectorCollapsed"
        class="formkit-pane formkit-inspector-rail"
        data-inspector-rail="true"
        :aria-label="t('builder.inspector_rail', 'Inspector')"
      >
        <button
          type="button"
          class="btn btn-default btn-sm"
          data-action="expand-inspector"
          :title="t('builder.inspector_expand', 'Expand inspector')"
          :aria-label="t('builder.inspector_expand', 'Expand inspector')"
          @click="setInspectorCollapsed(false)"
        >
          <typo3-backend-icon identifier="actions-chevron-left" size="small" />
        </button>
        <span class="formkit-inspector-rail-label" aria-hidden="true">{{ t('builder.inspector_rail', 'Inspector') }}</span>
      </aside>

      <!-- RIGHT PANE: Visual Field Settings, Validation Builder, Condition Builder & JSON -->
      <aside v-else class="formkit-pane formstudio-pane-inspector" aria-label="Node Inspector and Accessibility">
        <div class="inspector-head">
        <div class="inspector-tabs" role="tablist">
          <button
            type="button"
            role="tab"
            :aria-selected="activeTab === 'settings'"
            :class="{ active: activeTab === 'settings' }"
            data-inspector-tab="settings"
            @click="activeTab = 'settings'"
          >
            {{ t('builder.tab.settings', 'Settings') }}
          </button>
          <button
            v-if="!isTranslationMode"
            type="button"
            role="tab"
            :aria-selected="activeTab === 'validation'"
            :class="{ active: activeTab === 'validation' }"
            data-inspector-tab="validation"
            @click="activeTab = 'validation'"
          >
            {{ t('builder.tab.validation', 'Validation') }}
            <span v-if="selectedValidationCount > 0" class="inspector-tab-badge">
              {{ selectedValidationCount }}
            </span>
          </button>
          <button
            v-if="!isTranslationMode"
            type="button"
            role="tab"
            :aria-selected="activeTab === 'conditions'"
            :class="{ active: activeTab === 'conditions' }"
            data-inspector-tab="conditions"
            @click="activeTab = 'conditions'"
          >
            {{ t('builder.tab.conditions', 'Conditions') }}
            <span v-if="selectedHasCondition" class="inspector-tab-badge is-condition">
              On
            </span>
          </button>
          <button
            v-if="permissions.json"
            type="button"
            role="tab"
            :aria-selected="activeTab === 'json'"
            :class="{ active: activeTab === 'json' }"
            data-inspector-tab="json"
            @click="activeTab = 'json'"
          >
            {{ t('builder.tab.json', 'JSON') }}
          </button>
        </div>
        <button
            type="button"
            class="inspector-collapse-btn"
            data-action="collapse-inspector"
            :title="t('builder.inspector_collapse', 'Collapse inspector')"
            :aria-label="t('builder.inspector_collapse', 'Collapse inspector')"
            @click="setInspectorCollapsed(true)"
          >
            <typo3-backend-icon identifier="actions-chevron-right" size="small" />
          </button>
        </div>

        <!-- Accessibility Guardrail Banner -->
        <div
          v-if="store.accessibilityIssues.length > 0"
          class="a11y-guardrail-box"
          role="alert"
        >
          <h4>WCAG 2.2 AA / EAA Guardrails</h4>
          <ul>
            <li
              v-for="(issue, i) in store.accessibilityIssues"
              :key="i"
              :class="`a11y-${issue.severity}`"
              @click="selectNode(issue.nodeId)"
            >
              <strong>[{{ issue.severity.toUpperCase() }}]</strong> {{ issue.message }}
            </li>
          </ul>
        </div>

        <!-- General Field Settings -->
        <fieldset
          v-if="activeTab === 'settings' && store.selectedNode"
          :disabled="store.readOnly || isTranslationMode"
          class="inspector-form border-0 p-0 m-0"
        >
          <div v-if="isTranslationMode" class="alert alert-info mb-2" role="status">
            {{ t('builder.structure_locked', 'Translation mode — form structure is locked to the default language.') }}
          </div>
          <label>
            <span>{{ t('builder.field_label', 'Field Label') }} *</span>
            <input
              v-model="store.selectedNode.label"
              type="text"
              placeholder="e.g. Full Name"
              @input="onSelectedLabelInput"
            />
          </label>

          <div v-if="store.selectedNode.$formkit === 'checkbox'" class="formkit-rte-field">
            <span>{{ t('builder.field_label_html', 'HTML Label (optional, e.g. Privacy Policy link)') }}</span>
            <RichTextEditor
              mode="inline"
              :model-value="store.selectedNode.labelHtml ?? ''"
              :aria-label="t('builder.field_label_html', 'HTML Label (optional, e.g. Privacy Policy link)')"
              :readonly="store.readOnly || isTranslationMode"
              @update:model-value="onSelectedHtmlChange('labelHtml', $event)"
            />
          </div>

          <div v-if="store.selectedNode.$formkit === 'html'" class="formkit-rte-field">
            <span>{{ t('builder.field_inner_html', 'Notice / HTML Content') }}</span>
            <RichTextEditor
              mode="block"
              :model-value="store.selectedNode.innerHtml ?? ''"
              :aria-label="t('builder.field_inner_html', 'Notice / HTML Content')"
              :readonly="store.readOnly || isTranslationMode"
              @update:model-value="onSelectedHtmlChange('innerHtml', $event)"
            />
          </div>

          <label v-if="store.selectedNode.$formkit === 'contentElement'">
            <span>TYPO3 Content Element UID (tt_content)</span>
            <input
              v-model.number="store.selectedNode.contentElementUid"
              type="number"
              min="0"
              placeholder="e.g. 42"
              @input="onVisualRuleChanged"
            />
          </label>

          <label v-if="store.selectedNode.$formkit === 'hidden'">
            <span>Default Value</span>
            <input
              v-model="store.selectedNode.value"
              type="text"
              placeholder="Static default value (or set dynamically via event)"
              @input="onVisualRuleChanged"
            />
          </label>

          <div v-if="store.selectedNode.$formkit === 'multi-step'" class="inspector-options-section">
            <label class="finisher-checkbox-row">
              <input
                type="checkbox"
                :checked="Boolean(store.selectedNode.showConfirmationStep)"
                @change="(e) => { if (store.selectedNode) { store.selectedNode.showConfirmationStep = (e.target as HTMLInputElement).checked; onVisualRuleChanged(); } }"
              />
              <span>Show Confirmation / Review Step before Submit</span>
            </label>
            <label v-if="store.selectedNode.showConfirmationStep">
              <span>Exclude field types from summary (comma-separated)</span>
              <input
                v-model="store.selectedNode.excludeFromSummary"
                type="text"
                placeholder="hidden,altcha,dropzone,submit,reset,html,contentElement"
                @input="onVisualRuleChanged"
              />
            </label>
          </div>

          <div v-if="store.selectedNode.$formkit === 'step'" class="finisher-row-2col">
            <label>
              <span>{{ t('builder.field_next_label', 'Next Button Label (optional)') }}</span>
              <input
                v-model="store.selectedNode.nextLabel"
                type="text"
                placeholder="Defaults to localized Next"
                @input="onVisualRuleChanged"
              />
            </label>
            <label>
              <span>{{ t('builder.field_prev_label', 'Previous Button Label (optional)') }}</span>
              <input
                v-model="store.selectedNode.prevLabel"
                type="text"
                placeholder="Defaults to localized Back"
                @input="onVisualRuleChanged"
              />
            </label>
          </div>

          <label v-if="selectedSupportsValidation">
            <span>{{ t('builder.field_placeholder', 'Placeholder Text') }}</span>
            <input v-model="store.selectedNode.placeholder" type="text" placeholder="Optional hint inside the input" />
          </label>

          <label v-if="store.selectedNode.$formkit !== 'hidden' && store.selectedNode.$formkit !== 'html' && store.selectedNode.$formkit !== 'contentElement'">
            <span>{{ t('builder.field_help', 'Help Text (supports TYPO3 links)') }}</span>
            <div class="input-with-action">
              <input v-model="store.selectedNode.help" type="text" placeholder="Short guidance shown below the field" />
              <button
                type="button"
                :title="t('builder.pick_link', 'Link')"
                @click="pickLinkForHelpText"
              >
                <typo3-backend-icon identifier="actions-link" size="small" />
                {{ t('builder.pick_link', 'Link') }}
              </button>
            </div>
          </label>

          <!-- Layout Class Preset (configurable via Page TSconfig mod.web_formstudio.layoutPresets.*) -->
          <label
            v-if="store.selectedNode.$formkit !== 'hidden' && (permissions.styling_css || (props.layoutPresets && props.layoutPresets.length > 0))"
          >
            <span>{{ isSimpleMode ? t('builder.width', 'Width') : t('builder.field_layout', 'Layout / CSS Class') }}</span>
            <div class="input-with-action">
              <select
                v-if="props.layoutPresets && props.layoutPresets.length > 0"
                :value="store.selectedNode.outerClass ?? ''"
                @change="(e) => { if (store.selectedNode) { store.selectedNode.outerClass = (e.target as HTMLSelectElement).value; onVisualRuleChanged(); } }"
              >
                <option value="">Default</option>
                <option
                  v-for="preset in props.layoutPresets"
                  :key="preset.value"
                  :value="preset.value"
                >
                  {{ isSimpleMode ? preset.label : `${preset.label} (${preset.value})` }}
                </option>
              </select>
              <input
                v-if="permissions.styling_css"
                v-model="store.selectedNode.outerClass"
                type="text"
                placeholder="Custom CSS class"
                @input="onVisualRuleChanged"
              />
            </div>
          </label>

          <!-- Choices & Options Editor (Select / Radio / Checkbox) -->
          <div v-if="nodeSupportsOptions(store.selectedNode)" class="inspector-options-section">
            <div class="options-header">
              <h4>{{ t('builder.field_options', 'Choices & Options') }}</h4>
              <button type="button" class="btn-add-option" @click="addOptionToSelectedNode">
                + {{ t('common.add', 'Add Option') }}
              </button>
            </div>
            <p class="formstudio-pane-hint">Configure available choices (visible label and submitted value).</p>

            <div
              v-if="!store.selectedNode.options || (Array.isArray(store.selectedNode.options) && store.selectedNode.options.length === 0)"
              class="options-empty"
            >
              <em>No choices configured. Click "+ Add Option" to add one.</em>
            </div>

            <div
              v-for="(opt, oIdx) in getNormalizedOptions(store.selectedNode)"
              :key="oIdx"
              class="option-row"
            >
              <div class="option-field">
                <span class="option-field-label">Label</span>
                <input
                  :value="opt.label"
                  type="text"
                  placeholder="Visible Label"
                  @input="(e) => updateOption(oIdx, 'label', (e.target as HTMLInputElement).value)"
                />
              </div>
              <div class="option-field">
                <span class="option-field-label">Value</span>
                <input
                  :value="opt.value"
                  type="text"
                  placeholder="submitted_value"
                  @input="(e) => updateOption(oIdx, 'value', (e.target as HTMLInputElement).value)"
                />
              </div>
              <button
                type="button"
                class="btn-remove-option"
                title="Remove option"
                aria-label="Remove option"
                @click="removeOptionFromSelectedNode(oIdx)"
              >
                &times;
              </button>
            </div>
          </div>

          <!-- Technical & Accessibility Settings (collapsed by default for cleaner UX) -->
          <details v-if="!isSimpleMode" class="advanced-disclosure">
            <summary>Technical &amp; Accessibility</summary>
            <label>
              <span>{{ t('builder.field_name', 'Field Name (used in emails & exports)') }}</span>
              <div class="input-with-action">
                <input
                  v-model="store.selectedNode.name"
                  type="text"
                  :class="{ 'is-invalid': selectedDuplicateName }"
                  :aria-invalid="selectedDuplicateName ? 'true' : undefined"
                  :aria-describedby="selectedDuplicateName ? 'formkit-field-name-error' : undefined"
                  @input="onManualFieldNameInput"
                />
                <button
                  type="button"
                  title="Generate machine name from Label"
                  @click="syncFieldNameFromLabel"
                >
                  From Label
                </button>
              </div>
              <div
                v-if="selectedDuplicateName"
                id="formkit-field-name-error"
                class="invalid-feedback d-block"
              >
                {{ t('builder.duplicate_name_hint', 'Field name "%s" is already used in this section.', selectedDuplicateName) }}
              </div>
            </label>

            <label @focusin="ensureNodeAriaAttrs">
              <span>Explicit ARIA Label (screen readers)</span>
              <input
                v-if="store.selectedNode.attrs"
                v-model="store.selectedNode.attrs['aria-label']"
                type="text"
                placeholder="Optional if visible label is provided"
              />
              <input
                v-else
                type="text"
                placeholder="Click to set aria-label"
                @focus="ensureNodeAriaAttrs"
              />
            </label>
          </details>
        </fieldset>

        <!-- Visual Validation Builder -->
        <div v-else-if="activeTab === 'validation' && !isTranslationMode && store.selectedNode">
          <ValidationBuilder
            v-if="selectedSupportsValidation"
            :node="store.selectedNode"
            :available-fields="availableFieldsForSelected"
            :simple-mode="isSimpleMode"
            @changed="onVisualRuleChanged"
          />
          <div v-else class="options-empty">
            Container elements ({{ store.selectedNode.$formkit }}) do not have direct input validation. Select a field inside it to configure validation rules.
          </div>
        </div>

        <!-- Visual Conditional Visibility Builder -->
        <div v-else-if="activeTab === 'conditions' && !isTranslationMode && store.selectedNode">
          <ConditionBuilder
            :node="store.selectedNode"
            :available-fields="availableFieldsForSelected"
            @changed="onVisualRuleChanged"
          />
        </div>

        <!-- Raw JSON Preview -->
        <div v-else-if="activeTab === 'json' && permissions.json" class="json-viewer">
          <div v-if="!isTranslationMode" class="form-check form-switch mb-2">
            <input
              id="formkit-json-edit-toggle"
              v-model="jsonEditMode"
              class="form-check-input"
              type="checkbox"
              role="switch"
            />
            <label class="form-check-label" for="formkit-json-edit-toggle">
              {{ t('builder.json_edit_toggle', 'Edit JSON (advanced)') }}
            </label>
          </div>
          <template v-if="jsonEditMode && !isTranslationMode">
            <textarea
              v-model="jsonDraft"
              class="form-control formkit-json-editor"
              rows="24"
              spellcheck="false"
              :readonly="store.readOnly || isTranslationMode"
              :aria-label="t('builder.json_editor_label', 'Form schema JSON')"
              :aria-invalid="jsonErrors.length > 0 ? 'true' : undefined"
              aria-describedby="formkit-json-errors"
              @input="onJsonInput"
            ></textarea>
            <div id="formkit-json-errors" role="alert" aria-live="polite">
              <ul v-if="jsonErrors.length > 0" class="list-unstyled text-danger small mt-2 mb-0">
                <li v-for="(err, i) in jsonErrors" :key="i">
                  <code>{{ err.path }}</code> {{ err.message }}
                </li>
              </ul>
            </div>
            <div class="d-flex gap-2 mt-2">
              <button
                type="button"
                class="btn btn-primary btn-sm"
                data-action="apply-json"
                :disabled="store.readOnly || isTranslationMode || !jsonValid || !jsonChanged"
                @click="applyJsonDraft"
              >
                {{ t('builder.json_apply', 'Apply JSON') }}
              </button>
              <button
                type="button"
                class="btn btn-default btn-sm"
                data-action="revert-json"
                :disabled="!jsonChanged"
                @click="revertJsonDraft"
              >
                {{ t('builder.json_revert', 'Revert') }}
              </button>
            </div>
          </template>
          <pre v-else>{{ JSON.stringify(store.activeSchema, null, 2) }}</pre>
        </div>

        <div v-else class="options-empty">
          {{ t('builder.inspector_empty', 'Select a field on the canvas to configure its properties.') }}
        </div>
      </aside>
    </div>
  </div>
</template>
