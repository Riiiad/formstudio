<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { FormKitSchema } from '@formkit/vue';
import type { FormKitSchemaDefinition } from '@formkit/core';
import { FORM_TEMPLATES, type FormTemplateDefinition } from '../utils/formTemplates';
import {
  normalizeFormStyling,
  type FinisherItem,
  type FormKitSchemaNode,
  type FormStylingConfig,
} from '../stores/schemaStore';
import { prepareRenderSchema } from '../utils/renderSchema';
import { t } from '../utils/i18n';

const props = defineProps<{
  allowCancel?: boolean;
  customTemplates?: Array<Record<string, unknown>>;
}>();

const emit = defineEmits<{
  (
    e: 'selectTemplate',
    payload: {
      template: FormTemplateDefinition | null;
      title: string;
      identifier: string;
    }
  ): void;
  (e: 'cancel'): void;
}>();

const selectedTemplateId = ref<string>('contact');
const showPreview = ref<boolean>(true);
const formTitle = ref<string>('Contact Form');
const formIdentifier = ref<string>('contact-form');
const slugManuallyEdited = ref<boolean>(false);
const previewData = ref<Record<string, unknown>>({});

function slugify(raw: string): string {
  return (
    raw
      .toLowerCase()
      .trim()
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-+|-+$/g, '') || 'untitled-form'
  );
}

function normalizeCustomTemplate(
  raw: Record<string, unknown>,
  index: number
): FormTemplateDefinition | null {
  const rawSchema = raw.schema;
  const schemaNodes =
    typeof rawSchema === 'function'
      ? (rawSchema as () => FormKitSchemaNode[])()
      : Array.isArray(rawSchema)
        ? (rawSchema as FormKitSchemaNode[])
        : null;

  if (!schemaNodes || schemaNodes.length === 0) {
    return null;
  }

  const name =
    typeof raw.name === 'string' && raw.name.trim() !== ''
      ? raw.name.trim()
      : typeof raw.title === 'string' && raw.title.trim() !== ''
        ? raw.title.trim()
        : `Custom Template ${index + 1}`;

  const rawId =
    typeof raw.id === 'string' && raw.id.trim() !== ''
      ? raw.id.trim()
      : typeof raw.identifier === 'string' && raw.identifier.trim() !== ''
        ? raw.identifier.trim()
        : slugify(name);

  const defaultTitle =
    typeof raw.defaultTitle === 'string' && raw.defaultTitle.trim() !== ''
      ? raw.defaultTitle.trim()
      : typeof raw.title === 'string' && raw.title.trim() !== ''
        ? raw.title.trim()
        : name;

  const defaultIdentifier =
    typeof raw.defaultIdentifier === 'string' && raw.defaultIdentifier.trim() !== ''
      ? raw.defaultIdentifier.trim()
      : typeof raw.identifier === 'string' && raw.identifier.trim() !== ''
        ? raw.identifier.trim()
        : slugify(defaultTitle);

  const styling = normalizeFormStyling(
    (raw.styling && typeof raw.styling === 'object' && !Array.isArray(raw.styling)
      ? raw.styling
      : {}) as Partial<FormStylingConfig>
  );

  const accentColor =
    typeof raw.accentColor === 'string' && raw.accentColor.trim() !== ''
      ? raw.accentColor.trim()
      : styling.accentColor || '#0284c7';

  const rawFinishers = raw.finishers;
  const finisherList: FinisherItem[] =
    typeof rawFinishers === 'function'
      ? (rawFinishers as () => FinisherItem[])()
      : Array.isArray(rawFinishers)
        ? (rawFinishers as FinisherItem[])
        : [{ type: 'database', retentionDays: 30 }];

  return {
    id: rawId,
    name,
    tagline:
      typeof raw.tagline === 'string' && raw.tagline.trim() !== ''
        ? raw.tagline.trim()
        : typeof raw.description === 'string' && raw.description.trim() !== ''
          ? raw.description.trim()
          : 'Custom starter template.',
    badge:
      typeof raw.badge === 'string' && raw.badge.trim() !== '' ? raw.badge.trim() : 'Custom',
    softBg:
      typeof raw.softBg === 'string' && raw.softBg.trim() !== '' ? raw.softBg.trim() : '#f0f9ff',
    softBorder:
      typeof raw.softBorder === 'string' && raw.softBorder.trim() !== ''
        ? raw.softBorder.trim()
        : '#bae6fd',
    accentColor,
    defaultTitle,
    defaultIdentifier,
    styling,
    schema: () => JSON.parse(JSON.stringify(schemaNodes)) as FormKitSchemaNode[],
    finishers: () => JSON.parse(JSON.stringify(finisherList)) as FinisherItem[],
  };
}

const allTemplates = computed<FormTemplateDefinition[]>(() => {
  const merged = new Map<string, FormTemplateDefinition>();
  for (const tpl of FORM_TEMPLATES) {
    merged.set(tpl.id, tpl);
  }
  if (Array.isArray(props.customTemplates)) {
    props.customTemplates.forEach((raw, idx) => {
      if (raw && typeof raw === 'object' && !Array.isArray(raw)) {
        const normalized = normalizeCustomTemplate(raw, idx);
        if (normalized) {
          merged.set(normalized.id, normalized);
        }
      }
    });
  }
  return Array.from(merged.values());
});

const selectedTemplate = computed<FormTemplateDefinition | null>(
  () => allTemplates.value.find((tpl) => tpl.id === selectedTemplateId.value) ?? null
);

watch(selectedTemplate, (tpl) => {
  previewData.value = {};
  if (!tpl) {
    if (!slugManuallyEdited.value) {
      const suffix = Math.random().toString(36).slice(2, 6);
      formTitle.value = `New Form ${suffix.toUpperCase()}`;
      formIdentifier.value = `new-form-${suffix}`;
    }
    return;
  }
  const suffix = Math.random().toString(36).slice(2, 5);
  formTitle.value = tpl.defaultTitle;
  formIdentifier.value = `${tpl.defaultIdentifier}-${suffix}`;
  slugManuallyEdited.value = false;
});

function onTitleInput(value: string) {
  formTitle.value = value;
  if (!slugManuallyEdited.value) {
    formIdentifier.value = slugify(value);
  }
}

function onSlugInput(value: string) {
  slugManuallyEdited.value = true;
  formIdentifier.value = value;
}

const previewSchema = computed(() => {
  if (!selectedTemplate.value) {
    return [];
  }
  return prepareRenderSchema(
    selectedTemplate.value.schema() as unknown as Array<Record<string, unknown>>,
    {
      isPreview: true,
      floatingLabels: selectedTemplate.value.styling.floatingLabels,
    }
  );
});

function handleCreate() {
  const finalTitle = formTitle.value.trim() || selectedTemplate.value?.defaultTitle || 'Untitled Form';
  const finalSlug = slugify(formIdentifier.value.trim() || finalTitle);
  emit('selectTemplate', {
    template: selectedTemplate.value,
    title: finalTitle,
    identifier: finalSlug,
  });
}

function handleStartBlank() {
  const suffix = Math.random().toString(36).slice(2, 6);
  const finalTitle =
    selectedTemplateId.value === 'blank' && formTitle.value.trim() !== ''
      ? formTitle.value.trim()
      : `New Form ${suffix.toUpperCase()}`;
  const finalSlug =
    selectedTemplateId.value === 'blank' && formIdentifier.value.trim() !== ''
      ? slugify(formIdentifier.value)
      : `new-form-${suffix}`;
  emit('selectTemplate', {
    template: null,
    title: finalTitle,
    identifier: finalSlug,
  });
}
</script>

<template>
  <section
    class="template-gallery-workspace"
    aria-label="Choose a Form Template"
    data-template-gallery="true"
  >
    <div class="template-gallery-header">
      <div>
        <h2>{{ t('templates.title', 'Start a New Form') }}</h2>
        <p class="formstudio-pane-hint mb-0">
          Pick one of {{ allTemplates.length }} modern pre-configured templates to customize, or start from a blank canvas.
        </p>
      </div>
      <div class="template-gallery-header-actions">
        <label class="template-preview-toggle">
          <input
            v-model="showPreview"
            type="checkbox"
            data-template-preview-toggle="true"
          />
          <span>Show Live Preview</span>
        </label>
        <button
          type="button"
          class="btn btn-default"
          data-template-start-blank="true"
          @click="handleStartBlank"
        >
          {{ t('templates.blank', 'Start Blank') }}
        </button>
        <button
          v-if="props.allowCancel"
          type="button"
          class="btn btn-default"
          data-template-cancel="true"
          @click="emit('cancel')"
        >
          {{ t('common.cancel', 'Cancel') }}
        </button>
      </div>
    </div>

    <div :class="['template-gallery-body', { 'has-preview': showPreview && selectedTemplate }]">
      <!-- Left: 6 Soft-Colored Preconfigured Template Cards + Title/Slug -->
      <div class="template-cards-column">
        <div class="template-cards-grid">
          <button
            v-for="tpl in allTemplates"
            :key="tpl.id"
            type="button"
            :class="['template-card', { 'is-selected': selectedTemplateId === tpl.id }]"
            :data-template-card="tpl.id"
            :style="{
              '--tpl-soft-bg': tpl.softBg,
              '--tpl-soft-border': tpl.softBorder,
              '--tpl-accent': tpl.accentColor,
            }"
            @click="selectedTemplateId = tpl.id"
          >
            <div class="template-card-top">
              <span class="template-card-badge">{{ tpl.badge }}</span>
              <span
                class="template-card-dot"
                :style="{ backgroundColor: tpl.accentColor }"
                aria-hidden="true"
              />
            </div>
            <strong class="template-card-title">{{ tpl.name }}</strong>
            <p class="template-card-desc">{{ tpl.tagline }}</p>
          </button>
        </div>

        <!-- Form Title & Slug Setup Bar -->
        <div class="template-setup-bar">
          <div class="finisher-row-2col">
            <label>
              <span>{{ t('properties.form_title', 'Form Title') }}</span>
              <input
                :value="formTitle"
                type="text"
                placeholder="e.g. Contact Form"
                data-template-title-input="true"
                @input="(e) => onTitleInput((e.target as HTMLInputElement).value)"
              />
            </label>
            <label>
              <span>{{ t('properties.identifier', 'Slug / Identifier') }}</span>
              <input
                :value="formIdentifier"
                type="text"
                placeholder="e.g. contact-form"
                data-template-slug-input="true"
                @input="(e) => onSlugInput((e.target as HTMLInputElement).value)"
              />
            </label>
          </div>
          <div class="template-setup-actions">
            <button
              type="button"
              class="btn btn-primary"
              data-template-use-btn="true"
              @click="handleCreate"
            >
              {{ t('templates.use', `Use "${selectedTemplate?.name ?? 'Template'}" Template`, selectedTemplate?.name ?? 'Template') }}
            </button>
          </div>
        </div>
      </div>

      <!-- Right: Optional Interactive Preview of the Selected Template -->
      <div
        v-if="showPreview && selectedTemplate"
        class="template-preview-panel"
        data-template-preview-panel="true"
        :style="{
          '--tpl-soft-bg': selectedTemplate.softBg,
          '--tpl-soft-border': selectedTemplate.softBorder,
        }"
      >
        <div class="template-preview-header">
          <div>
            <span class="template-card-badge">{{ selectedTemplate.badge }} Preview</span>
            <h3 class="mt-1 mb-0">{{ selectedTemplate.name }} Form</h3>
          </div>
          <span class="preview-badge">Interactive</span>
        </div>

        <div
          :class="['tx-formstudio-container', selectedTemplate.styling.customFormClass]"
          :data-fk-layout="selectedTemplate.styling.labelLayout"
          :data-fk-density="selectedTemplate.styling.density"
          :data-fk-radius="selectedTemplate.styling.radius"
          :data-fk-surface="selectedTemplate.styling.surface"
          :data-fk-submit-align="selectedTemplate.styling.submitAlign"
          :style="{ '--fk-form-accent': selectedTemplate.styling.accentColor }"
        >
          <FormKit
            v-model="previewData"
            type="form"
            :submit-label="selectedTemplate.styling.submitLabel || 'Submit'"
            @submit="() => {}"
          >
            <FormKitSchema
              :key="selectedTemplate.id"
              :schema="(previewSchema as unknown as FormKitSchemaDefinition)"
              :data="{ value: previewData }"
            />
          </FormKit>
        </div>
      </div>
    </div>
  </section>
</template>
