import { createApp } from 'vue';
import { plugin as formKitPlugin, defaultConfig, createInput } from '@formkit/vue';
import { createFloatingLabelsPlugin, createMultiStepPlugin } from '@formkit/addons';
import type { FormKitLocale, FormKitLocaleMessages, FormKitLocaleRegistry } from '@formkit/i18n';
import type { FormKitNode, FormKitTypeDefinition } from '@formkit/core';
import FrontendFormApp, { type FrontendFormConfig } from './components/FrontendFormApp.vue';
import AltchaInput from './components/AltchaInput.vue';
import ConfirmationSummary from './components/ConfirmationSummary.vue';

declare global {
  interface Window {
    __FORMSTUDIO_CUSTOM_INPUTS__?: Record<string, FormKitTypeDefinition>;
  }
}

/**
 * Allows project extensions to register custom FormKit input definitions (e.g. a chunked
 * Dropzone uploader) via TYPO3's ImportMap without rebuilding or forking core Vite assets.
 */
export function registerFormstudioInput(name: string, definition: FormKitTypeDefinition): void {
  if (!window.__FORMSTUDIO_CUSTOM_INPUTS__) {
    window.__FORMSTUDIO_CUSTOM_INPUTS__ = {};
  }
  window.__FORMSTUDIO_CUSTOM_INPUTS__[name] = definition;
}

function getRegisteredCustomInputs(): Record<string, FormKitTypeDefinition> {
  return window.__FORMSTUDIO_CUSTOM_INPUTS__ ?? {};
}

function splitLocale(rawLocale: string | undefined): { base: string; exact: string } {
  const cleaned = (rawLocale ?? '').trim().split('.')[0].replace(/_/g, '-');
  const parts = cleaned.split('-').filter(Boolean);
  const base = (parts[0] || 'en').toLowerCase();
  const exact = parts.length > 1 ? `${base}-${parts[1].toUpperCase()}` : base;
  return { base, exact };
}

/**
 * Resolves the FormKit validation/UI locale. When the site language's locale is not shipped by
 * `@formkit/i18n`, the Site Setting `formstudio.i18n.fallbackLocale` (passed as `fallbackLocale`)
 * is used instead of silently degrading to English.
 */
async function loadFormKitLocale(rawLocale?: string, rawFallbackLocale?: string): Promise<{
  activeLocale: string;
  locales?: FormKitLocaleRegistry;
}> {
  const wanted = splitLocale(rawLocale);

  if (wanted.base === 'en') {
    return {
      activeLocale: 'en',
    };
  }

  const i18nModule = await import('@formkit/i18n');
  const registry = i18nModule.locales as unknown as FormKitLocaleRegistry;
  const enLocale = i18nModule.en as unknown as FormKitLocale;

  const fallback = splitLocale(rawFallbackLocale);
  const candidates = [wanted.exact, wanted.base, fallback.exact, fallback.base];
  const resolvedKey = candidates.find((key) => key !== 'en' && registry[key] !== undefined);

  if (resolvedKey === undefined) {
    return {
      activeLocale: 'en',
    };
  }

  return {
    activeLocale: resolvedKey,
    locales: {
      en: enLocale,
      [resolvedKey]: registry[resolvedKey] as FormKitLocale,
    },
  };
}

function buildLocaleMessages(config: FrontendFormConfig): Partial<FormKitLocale> {
  const uiMessages: FormKitLocaleMessages = {};
  if (config.i18n?.['ui.next']) {
    uiMessages.next = config.i18n['ui.next'];
  }
  if (config.i18n?.['ui.previous']) {
    uiMessages.previous = config.i18n['ui.previous'];
  }

  const altchaTemplate =
    config.i18n?.['validation.altcha_missing'] ||
    'Please complete the security verification for %s.';

  const localeMessages: Partial<FormKitLocale> = {
    validation: {
      altcha({ name }: { name: string }) {
        return altchaTemplate.replace('%s', () => name);
      },
    },
  };

  if (Object.keys(uiMessages).length > 0) {
    localeMessages.ui = uiMessages;
  }

  return localeMessages;
}

async function mountSingleForm(el: HTMLElement): Promise<void> {
  if (el.dataset.mounted === 'true') {
    return;
  }

  const rawConfig = el.dataset.formstudioConfig;
  if (!rawConfig) {
    return;
  }

  el.dataset.mounted = 'true';

  try {
    const config = JSON.parse(rawConfig) as FrontendFormConfig;
    const { activeLocale, locales } = await loadFormKitLocale(config.locale, config.fallbackLocale);
    const app = createApp(FrontendFormApp, { config });
    app.use(
      formKitPlugin,
      defaultConfig({
        ...(locales ? { locales } : {}),
        locale: activeLocale,
        plugins: [
          createMultiStepPlugin(),
          createFloatingLabelsPlugin({ useAsDefault: false }),
        ],
        inputs: {
          altcha: createInput(AltchaInput, {
            props: ['challengeEndpoint', 'i18n'],
          }),
          formkit_summary: createInput(ConfirmationSummary, {
            props: ['summarySchema', 'excludeTypes', 'locale', 'i18n'],
          }),
          ...getRegisteredCustomInputs(),
        },
        rules: {
          altcha: (node: FormKitNode) =>
            typeof node.value === 'string' && node.value.trim().length > 0,
        },
        messages: {
          [activeLocale]: buildLocaleMessages(config),
        },
      })
    );
    app.mount(el);
  } catch (e) {
    console.error('Failed to mount FormStudio form:', e);
  }
}

function mountAllFrontendForms(): void {
  const mounts = document.querySelectorAll<HTMLElement>('.tx-formstudio-frontend-mount');
  mounts.forEach((el) => {
    void mountSingleForm(el);
  });
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', mountAllFrontendForms);
} else {
  mountAllFrontendForms();
}
