import { createApp } from 'vue';
import { createPinia } from 'pinia';
import { plugin as formKitPlugin, defaultConfig, createInput } from '@formkit/vue';
import { createFloatingLabelsPlugin, createMultiStepPlugin } from '@formkit/addons';
import type { FormKitNode } from '@formkit/core';
import FormBuilderApp from './components/FormBuilderApp.vue';
import AltchaInput from './components/AltchaInput.vue';
import ConfirmationSummary from './components/ConfirmationSummary.vue';
import type {
  FormKitSchemaNode,
  PaletteItem,
  SiteLanguageOption,
} from './stores/schemaStore';
import { t } from './utils/i18n';
import { BUILDER_CONFIG_KEY } from './utils/builderConfig';
import { setFormStylingDefaults } from './stores/schemaStore';
import type { ExtraWorkspaceDescriptor } from './utils/workspaceRegistry';

function normalizeCustomInputs(raw: unknown): PaletteItem[] {
  if (!Array.isArray(raw)) {
    return [];
  }
  const normalized: PaletteItem[] = [];
  for (const entry of raw) {
    if (!entry || typeof entry !== 'object' || Array.isArray(entry)) {
      continue;
    }
    const item = entry as Record<string, unknown>;
    const type = typeof item.type === 'string' ? item.type.trim() : '';
    if (!type) {
      continue;
    }
    const title =
      typeof item.title === 'string' && item.title.trim() !== ''
        ? item.title.trim()
        : typeof item.label === 'string' && item.label.trim() !== ''
          ? item.label.trim()
          : type;
    const category: PaletteItem['category'] =
      item.category === 'structure' || item.category === 'security' ? item.category : 'input';

    const rawDefaultNode = item.defaultNode;
    const defaultNode: () => FormKitSchemaNode =
      typeof rawDefaultNode === 'function'
        ? (rawDefaultNode as () => FormKitSchemaNode)
        : () => {
            const templateObj =
              rawDefaultNode && typeof rawDefaultNode === 'object' && !Array.isArray(rawDefaultNode)
                ? (JSON.parse(JSON.stringify(rawDefaultNode)) as FormKitSchemaNode)
                : ({} as FormKitSchemaNode);
            return {
              $formkit: type,
              name: type.replace(/[^a-z0-9_]+/gi, '_').toLowerCase() || 'custom_field',
              label: title,
              ...templateObj,
              id: `node_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`,
            };
          };

    normalized.push({
      type,
      title,
      category,
      defaultNode,
    });
  }
  return normalized;
}

function mountBackendBuilder() {
  const rootEl = document.getElementById('formstudio-backend-builder-app');
  if (!rootEl) {
    return;
  }

  let ajaxEndpoints: Record<string, string> = {};
  let initialForms: Array<Record<string, unknown>> = [];
  let layoutPresets: Array<{ label: string; value: string }> = [];
  let customFinishers: Array<Record<string, unknown>> = [];
  let customInputs: PaletteItem[] = [];
  let customTemplates: Array<Record<string, unknown>> = [];
  let builderConfig: Record<string, unknown> = {};
  let siteLanguages: SiteLanguageOption[] = [];
  let extraWorkspaces: ExtraWorkspaceDescriptor[] = [];

  try {
    ajaxEndpoints = JSON.parse(rootEl.dataset.ajaxEndpoints ?? '{}');
  } catch {
    ajaxEndpoints = {};
  }

  try {
    initialForms = JSON.parse(rootEl.dataset.initialForms ?? '[]');
  } catch {
    initialForms = [];
  }

  try {
    layoutPresets = JSON.parse(rootEl.dataset.layoutPresets ?? '[]');
  } catch {
    layoutPresets = [];
  }

  try {
    customFinishers = JSON.parse(rootEl.dataset.customFinishers ?? '[]');
  } catch {
    customFinishers = [];
  }

  try {
    customInputs = normalizeCustomInputs(JSON.parse(rootEl.dataset.customInputs ?? '[]'));
  } catch {
    customInputs = [];
  }

  try {
    const parsedTemplates = JSON.parse(rootEl.dataset.customTemplates ?? '[]');
    customTemplates = Array.isArray(parsedTemplates) ? parsedTemplates : [];
  } catch {
    customTemplates = [];
  }

  try {
    const parsedConfig = JSON.parse(rootEl.dataset.builderConfig ?? '{}');
    builderConfig =
      parsedConfig && typeof parsedConfig === 'object' && !Array.isArray(parsedConfig)
        ? (parsedConfig as Record<string, unknown>)
        : {};
  } catch {
    builderConfig = {};
  }

  try {
    const parsedLanguages = JSON.parse(rootEl.dataset.siteLanguages ?? '[]');
    siteLanguages = Array.isArray(parsedLanguages) ? parsedLanguages : [];
  } catch {
    siteLanguages = [];
  }

  try {
    const parsedWorkspaces = JSON.parse(rootEl.dataset.extraWorkspaces ?? '[]');
    extraWorkspaces = Array.isArray(parsedWorkspaces) ? parsedWorkspaces : [];
  } catch {
    extraWorkspaces = [];
  }

  const pageId = Number(rootEl.dataset.pageId ?? '0') || 0;
  const extraWorkspaceIds = new Set(extraWorkspaces.map((w) => w.id));
  const rawMode =
    window.location.hash.replace(/^#/, '') || rootEl.dataset.initialMode || 'builder';
  const initialMode =
    rawMode === 'styling' ||
    rawMode === 'finishers' ||
    rawMode === 'submissions' ||
    rawMode === 'overview' ||
    extraWorkspaceIds.has(rawMode)
      ? rawMode
      : 'builder';

  // Page TSconfig styling defaults apply to new forms; must be registered before the store is created.
  setFormStylingDefaults(builderConfig.stylingDefaults);

  const app = createApp(FormBuilderApp, {
    pageId,
    initialMode,
    ajaxEndpoints,
    initialForms,
    layoutPresets,
    customFinishers,
    customInputs,
    customTemplates,
    builderConfig,
    siteLanguages,
    extraWorkspaces,
  });

  app.provide(BUILDER_CONFIG_KEY, builderConfig);
  app.use(createPinia());
  app.use(
    formKitPlugin,
    defaultConfig({
      plugins: [
        createMultiStepPlugin(),
        createFloatingLabelsPlugin({ useAsDefault: false }),
      ],
      inputs: {
        altcha: createInput(AltchaInput),
        formkit_summary: createInput(ConfirmationSummary, {
          props: ['summarySchema', 'excludeTypes', 'locale'],
        }),
      },
      rules: {
        altcha: (node: FormKitNode) =>
          typeof node.value === 'string' && node.value.trim().length > 0,
      },
      messages: {
        en: {
          validation: {
            altcha({ name }: { name: string }) {
              return t(
                'validation.altcha',
                `Please complete the security verification for ${name}.`,
                name
              );
            },
          },
        },
      },
    })
  );

  app.mount(rootEl);
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', mountBackendBuilder);
} else {
  mountBackendBuilder();
}
