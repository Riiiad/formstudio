<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import { FormKitSchema } from '@formkit/vue';
import { reset as resetFormKit } from '@formkit/core';
import type { FormKitNode, FormKitSchemaDefinition } from '@formkit/core';
import { prepareRenderSchema } from '../utils/renderSchema';
import { isSafeNavigationUrl, sanitizeBlockHtml } from '../utils/htmlSanitizer';
import { normalizeFormStyling, type FormStylingConfig } from '../stores/schemaStore';

export interface DownloadItem {
  url: string;
  fileName: string;
  buttonLabel: string;
  autoDownload: boolean;
}

export interface FrontendFormConfig {
  formUid: number;
  pageUid?: number;
  contentElementUid?: number;
  locale?: string;
  fallbackLocale?: string;
  identifier: string;
  title: string;
  schema: Array<Record<string, unknown>>;
  styling?: Partial<FormStylingConfig>;
  overrides?: Record<string, unknown>;
  initialValues?: Record<string, unknown>;
  csrfToken: string;
  submitEndpoint: string;
  schemaEndpoint: string;
  tokenEndpoint?: string;
  challengeEndpoint?: string;
  i18n?: Record<string, string>;
}

interface SubmissionResponse {
  submitted?: boolean;
  tokenExpired?: boolean;
  errors?: Record<string, string | string[]>;
  formErrors?: string[];
  redirectUrl?: string;
  downloads?: unknown;
  thankYouHtml?: string;
}

const props = defineProps<{
  config: FrontendFormConfig;
}>();

const containerRef = ref<HTMLElement | null>(null);
const successBannerRef = ref<HTMLElement | null>(null);
const submittedSuccess = ref<boolean>(false);
const statusBanner = ref<string>('');
const statusBannerHtml = ref<string>('');
const downloads = ref<DownloadItem[]>([]);
const formData = ref<Record<string, unknown>>({ ...(props.config.initialValues ?? {}) });
const activeCsrfToken = ref<string>(props.config.csrfToken ?? '');

function msg(key: string, fallback: string): string {
  return props.config.i18n?.[key] || fallback;
}

function isTokenStale(token: string): boolean {
  if (!token) {
    return true;
  }
  const ts = Number(token.split('.')[0]);
  if (!Number.isFinite(ts) || ts <= 0) {
    return true;
  }
  return Math.floor(Date.now() / 1000) - ts > 3600;
}

async function refreshCsrfToken(): Promise<string | null> {
  const endpoint = props.config.tokenEndpoint;
  if (!endpoint) {
    return null;
  }
  try {
    const response = await fetch(endpoint, {
      method: 'GET',
      headers: { Accept: 'application/json' },
      cache: 'no-store',
    });
    if (!response.ok) {
      return null;
    }
    const data = (await response.json()) as { csrfToken?: unknown };
    if (typeof data.csrfToken === 'string' && data.csrfToken !== '') {
      activeCsrfToken.value = data.csrfToken;
      return data.csrfToken;
    }
    return null;
  } catch {
    return null;
  }
}

/**
 * Multi-step forms: a server-side error can belong to a field in a step that is not the visible one (e.g. a rejected
 * upload reported while the user sits on the review step). Switch to the step holding the first error so it is seen.
 */
function revealStepOfFirstInvalidField() {
  const root = containerRef.value;
  const step = root
    ?.querySelector<HTMLElement>('.formkit-step [data-invalid="true"], .formkit-step .formkit-message[data-message-type="error"]')
    ?.closest<HTMLElement>('.formkit-step');
  if (!root || !step || !step.hasAttribute('hidden') || step.id === '') {
    return;
  }
  root.querySelector<HTMLElement>(`.formkit-tab[aria-controls="${CSS.escape(step.id)}"]`)?.click();
}

function focusFirstInvalidField() {
  nextTick(() => {
    revealStepOfFirstInvalidField();
    nextTick(() => focusFirstInvalidFieldNow());
  });
}

function focusFirstInvalidFieldNow() {
  const root = containerRef.value;
  const firstInvalid = root?.querySelector<HTMLElement>(
    '[data-invalid="true"] input:not([type="hidden"]), [data-invalid="true"] select, [data-invalid="true"] textarea'
  );
  if (firstInvalid) {
    firstInvalid.focus();
    return;
  }
  // Server-side field errors are plain error messages (no data-invalid): focus the input of the first visible one.
  root
    ?.querySelector<HTMLElement>('.formkit-step:not([hidden]) .formkit-message[data-message-type="error"]')
    ?.closest<HTMLElement>('.formkit-outer')
    ?.querySelector<HTMLElement>('input:not([type="hidden"]), select, textarea')
    ?.focus();
}

function triggerBackgroundDownload(item: DownloadItem) {
  const link = document.createElement('a');
  link.href = item.url;
  link.download = item.fileName || '';
  link.rel = 'noopener';
  link.style.display = 'none';
  document.body.appendChild(link);
  link.click();
  document.body.removeChild(link);
}

const activeStyling = computed<FormStylingConfig>(() => {
  const base = normalizeFormStyling(props.config.styling);
  if (typeof props.config.overrides?.floatingLabels === 'boolean') {
    base.floatingLabels = props.config.overrides.floatingLabels;
  }
  return base;
});

/** A schema-defined submit button replaces FormKit's built-in one (otherwise the form shows two submit buttons). */
function containsSubmitNode(nodes: unknown): boolean {
  if (!Array.isArray(nodes)) {
    return false;
  }
  return nodes.some((node) => {
    if (!node || typeof node !== 'object') {
      return false;
    }
    const record = node as Record<string, unknown>;
    return record.$formkit === 'submit' || containsSubmitNode(record.children);
  });
}
const hasSchemaSubmit = computed(() => containsSubmitNode(props.config.schema));

const formId = computed(() =>
  props.config.contentElementUid
    ? `formkit_${props.config.identifier}_${props.config.contentElementUid}_${props.config.formUid}`
    : `formkit_${props.config.identifier}_${props.config.formUid}`
);

/** Native reset (button type="reset" inside the form): reset the FormKit state instead of the DOM. */
function handleFormReset() {
  statusBanner.value = '';
  resetFormKit(formId.value);
  containerRef.value
    ?.querySelectorAll<HTMLElement>('[data-altcha-widget="true"]')
    .forEach((widget) => widget.dispatchEvent(new CustomEvent('formkit-altcha-reset', { bubbles: false })));
}

const renderSchema = computed(() =>
  prepareRenderSchema(props.config.schema, {
    isPreview: false,
    locale: props.config.locale,
    floatingLabels: activeStyling.value.floatingLabels,
    challengeEndpoint: props.config.challengeEndpoint,
    i18n: props.config.i18n,
  })
);

interface ExtractedFilesResult {
  cleanedData: Record<string, unknown>;
  files: Array<{ fieldPath: string; file: File }>;
}

function isFormKitFileList(value: unknown): value is Array<{ name: string; file?: File }> {
  return (
    Array.isArray(value) &&
    value.length > 0 &&
    value.every(
      (entry) =>
        entry !== null &&
        typeof entry === 'object' &&
        'file' in entry &&
        (entry as { file?: unknown }).file instanceof File
    )
  );
}

function extractFilesFromPayload(
  source: Record<string, unknown>,
  prefix = ''
): ExtractedFilesResult {
  const cleanedData: Record<string, unknown> = {};
  const files: Array<{ fieldPath: string; file: File }> = [];

  for (const [key, value] of Object.entries(source)) {
    const fieldPath = prefix ? `${prefix}.${key}` : key;

    if (value instanceof File) {
      files.push({ fieldPath, file: value });
      cleanedData[key] = [];
      continue;
    }

    if (isFormKitFileList(value)) {
      for (const item of value) {
        if (item.file instanceof File) {
          files.push({ fieldPath, file: item.file });
        }
      }
      cleanedData[key] = [];
      continue;
    }

    if (value !== null && typeof value === 'object' && !Array.isArray(value)) {
      const nested = extractFilesFromPayload(value as Record<string, unknown>, fieldPath);
      cleanedData[key] = nested.cleanedData;
      files.push(...nested.files);
      continue;
    }

    cleanedData[key] = value;
  }

  return { cleanedData, files };
}

async function sendSubmission(
  cleanedData: Record<string, unknown>,
  files: Array<{ fieldPath: string; file: File }>,
  token: string
): Promise<Response> {
  if (files.length > 0) {
    const multipart = new FormData();
    multipart.append('formUid', String(props.config.formUid));
    multipart.append('formIdentifier', props.config.identifier ?? '');
    multipart.append('pageUid', String(props.config.pageUid ?? 0));
    multipart.append('contentElementUid', String(props.config.contentElementUid ?? 0));
    multipart.append('locale', props.config.locale ?? 'en');
    multipart.append('_csrfToken', token);
    multipart.append('data', JSON.stringify(cleanedData));

    for (const item of files) {
      multipart.append(`files[${item.fieldPath}][]`, item.file, item.file.name);
    }

    return fetch(props.config.submitEndpoint, {
      method: 'POST',
      headers: {
        'X-FormKit-Token': token,
      },
      body: multipart,
    });
  }

  return fetch(props.config.submitEndpoint, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'X-FormKit-Token': token,
    },
    body: JSON.stringify({
      formUid: props.config.formUid,
      formIdentifier: props.config.identifier ?? '',
      pageUid: props.config.pageUid ?? 0,
      contentElementUid: props.config.contentElementUid ?? 0,
      locale: props.config.locale ?? 'en',
      _csrfToken: token,
      data: cleanedData,
    }),
  });
}

async function handleSubmit(
  submittedData: Record<string, unknown>,
  node?: FormKitNode
) {
  statusBanner.value = '';
  node?.clearErrors();

  try {
    const { cleanedData, files } = extractFilesFromPayload(submittedData);

    if (props.config.tokenEndpoint && isTokenStale(activeCsrfToken.value)) {
      await refreshCsrfToken();
    }

    let response = await sendSubmission(cleanedData, files, activeCsrfToken.value);
    let result = (await response.json()) as SubmissionResponse;

    if (
      response.status === 403 &&
      result?.tokenExpired === true &&
      props.config.tokenEndpoint
    ) {
      const refreshed = await refreshCsrfToken();
      if (refreshed) {
        response = await sendSubmission(cleanedData, files, refreshed);
        result = (await response.json()) as SubmissionResponse;
      }
    }

    if (response.status === 422 && result.errors) {
      const errorMap = result.errors;
      const errorKeys = Object.keys(errorMap);
      node?.setErrors(
        Array.isArray(result.formErrors) ? result.formErrors : [],
        errorMap
      );
      containerRef.value
        ?.querySelectorAll<HTMLElement>('[data-altcha-widget="true"]')
        .forEach((widget) => {
          const fieldName = widget.dataset.altchaField ?? '';
          const altchaFailed =
            fieldName !== '' &&
            errorKeys.some((k) => k === fieldName || k.endsWith(`.${fieldName}`));
          if (altchaFailed) {
            widget.dispatchEvent(new CustomEvent('formkit-altcha-reset', { bubbles: false }));
          }
        });
      focusFirstInvalidField();
      return;
    }

    if (!response.ok || !result.submitted) {
      const formErrors = Array.isArray(result.formErrors)
        ? result.formErrors
        : [msg('error.submission_failed', 'Submission could not be processed.')];
      node?.setErrors(formErrors);
      return;
    }

    if (
      typeof result.redirectUrl === 'string' &&
      result.redirectUrl !== '' &&
      isSafeNavigationUrl(result.redirectUrl)
    ) {
      window.location.href = result.redirectUrl;
      return;
    }

    const incomingDownloads: DownloadItem[] = Array.isArray(result.downloads)
      ? result.downloads.filter(
          (item: unknown): item is DownloadItem =>
            item !== null &&
            typeof item === 'object' &&
            typeof (item as DownloadItem).url === 'string' &&
            isSafeNavigationUrl((item as DownloadItem).url)
        )
      : [];
    downloads.value = incomingDownloads;

    submittedSuccess.value = true;
    const rawThankYouHtml =
      (typeof result.thankYouHtml === 'string' && result.thankYouHtml.trim() !== ''
        ? result.thankYouHtml
        : typeof props.config.overrides?.thankYouHtml === 'string' &&
            props.config.overrides.thankYouHtml.trim() !== ''
          ? props.config.overrides.thankYouHtml
          : '');

    if (rawThankYouHtml !== '') {
      statusBannerHtml.value = sanitizeBlockHtml(rawThankYouHtml);
    } else {
      statusBanner.value =
        incomingDownloads.length > 0
          ? msg('ui.success_download', 'Thank you! Your download is ready.')
          : msg('ui.success_default', 'Thank you! Your submission has been received.');
    }

    // Move keyboard & screen-reader focus cleanly to the confirmation banner (WCAG 2.2 AA)
    await nextTick();
    successBannerRef.value?.focus();

    for (const dl of incomingDownloads) {
      if (dl.autoDownload) {
        triggerBackgroundDownload(dl);
      }
    }
  } catch {
    node?.setErrors([
      msg('error.network', 'A network error occurred while submitting the form.'),
    ]);
  }
}
</script>

<template>
  <div
    ref="containerRef"
    :class="['tx-formstudio-container', activeStyling.customFormClass]"
    :data-fk-layout="activeStyling.labelLayout"
    :data-fk-density="activeStyling.density"
    :data-fk-radius="activeStyling.radius"
    :data-fk-surface="activeStyling.surface"
    :data-fk-submit-align="activeStyling.submitAlign"
    :style="{ '--fk-form-accent': activeStyling.accentColor }"
  >
    <div
      v-if="submittedSuccess"
      ref="successBannerRef"
      class="tx-formstudio-success-banner"
      role="status"
      aria-live="polite"
      tabindex="-1"
    >
      <div v-if="statusBannerHtml" class="tx-formstudio-success-message" v-html="statusBannerHtml" />
      <p v-else class="tx-formstudio-success-message">{{ statusBanner }}</p>

      <div v-if="downloads.length > 0" class="tx-formstudio-download-list">
        <a
          v-for="(dl, idx) in downloads"
          :key="`${dl.url}_${idx}`"
          :href="dl.url"
          :download="dl.fileName || ''"
          class="tx-formstudio-download-btn"
        >
          {{ dl.buttonLabel }}
        </a>
      </div>
    </div>

    <FormKit
      v-else
      v-model="formData"
      type="form"
      :id="formId"
      :actions="!hasSchemaSubmit"
      :submit-label="activeStyling.submitLabel || undefined"
      @reset.prevent="handleFormReset"
      @submit="handleSubmit"
      @submit-invalid="focusFirstInvalidField"
    >
      <FormKitSchema
        :schema="(renderSchema as unknown as FormKitSchemaDefinition)"
        :data="{ value: formData }"
      />
    </FormKit>
  </div>
</template>
