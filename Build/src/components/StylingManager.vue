<script setup lang="ts">
import { computed, inject, ref } from 'vue';
import { FormKitSchema } from '@formkit/vue';
import type { FormKitSchemaDefinition } from '@formkit/core';
import { newFormStyling, useSchemaStore } from '../stores/schemaStore';
import { prepareRenderSchema } from '../utils/renderSchema';
import { t } from '../utils/i18n';
import { BUILDER_CONFIG_KEY, parseFormClassOptions } from '../utils/builderConfig';

const props = withDefaults(
  defineProps<{
    canEditCss?: boolean;
  }>(),
  {
    canEditCss: true,
  }
);

const store = useSchemaStore();
const builderConfig = inject(BUILDER_CONFIG_KEY, {});

// Page TSconfig `mod.web_formstudio.customFormClasses.`: when set, editors pick from this allowlist.
const formClassOptions = computed(() => parseFormClassOptions(builderConfig.customFormClasses));
const currentClassIsListed = computed(
  () =>
    store.styling.customFormClass === '' ||
    formClassOptions.value.some((option) => option.value === store.styling.customFormClass)
);
const sampleData = ref<Record<string, unknown>>({
  sample_name: '',
  sample_email: 'jane.doe@example.org',
  sample_topic: 'general',
  sample_message: '',
});

const sampleSchema = computed(() =>
  prepareRenderSchema(
    [
      {
        $formkit: 'text',
        name: 'sample_name',
        label: 'Full Name',
        placeholder: 'e.g. Jane Doe',
      },
      {
        $formkit: 'email',
        name: 'sample_email',
        label: 'Email Address',
        placeholder: 'jane@example.org',
      },
      {
        $formkit: 'select',
        name: 'sample_topic',
        label: 'Topic',
        options: [
          { label: 'General Inquiry', value: 'general' },
          { label: 'Quote Request', value: 'quote' },
        ],
      },
      {
        $formkit: 'textarea',
        name: 'sample_message',
        label: 'Message',
        placeholder: 'Write your message here...',
      },
    ],
    {
      isPreview: true,
      floatingLabels: store.styling.floatingLabels,
    }
  )
);

const previewKey = computed(() => JSON.stringify(store.styling));

function resetStyling() {
  store.styling = newFormStyling();
}
</script>

<template>
  <section class="styling-workspace" :aria-label="t('styling.title', 'Form Styling Configuration')" data-styling-workspace="true">
    <div class="finishers-workspace-toolbar">
      <div>
        <h3>{{ t('styling.title', 'Form Styling & Appearance') }}</h3>
        <p class="formstudio-pane-hint mb-0">
          {{ t('styling.subtitle', 'Configure form-wide visual options applied consistently across all fields on the frontend.') }}
        </p>
      </div>
      <button type="button" class="btn btn-default" @click="resetStyling">
        {{ t('styling.reset_defaults', 'Reset to Defaults') }}
      </button>
    </div>

    <div class="styling-layout">
      <!-- Left: Styling Controls -->
      <div class="styling-controls-column">
        <div class="finisher-card">
          <h4>Labels &amp; Spacing</h4>

          <label class="finisher-checkbox-row">
            <input
              v-model="store.styling.floatingLabels"
              type="checkbox"
              data-styling-floating-labels="true"
            />
            <span>Floating Labels (animate labels inside text inputs)</span>
          </label>

          <label>
            <span>Label Layout</span>
            <select v-model="store.styling.labelLayout" data-styling-label-layout="true">
              <option value="stacked">Stacked (label above input)</option>
              <option value="horizontal">Horizontal (2-column label / field)</option>
            </select>
          </label>

          <div class="finisher-row-2col">
            <label>
              <span>Field Spacing / Density</span>
              <select v-model="store.styling.density" data-styling-density="true">
                <option value="compact">Compact</option>
                <option value="comfortable">Comfortable (Default)</option>
                <option value="spacious">Spacious</option>
              </select>
            </label>

            <label>
              <span>Corner Radius</span>
              <select v-model="store.styling.radius" data-styling-radius="true">
                <option value="sharp">Sharp (0px)</option>
                <option value="rounded">Rounded (6px)</option>
                <option value="pill">Soft / Pill (12px)</option>
              </select>
            </label>
          </div>
        </div>

        <div class="finisher-card">
          <h4>Theme &amp; Surface</h4>

          <div class="finisher-row-2col">
            <label>
              <span>Accent / Primary Color</span>
              <div class="styling-color-row">
                <input
                  v-model="store.styling.accentColor"
                  type="color"
                  class="styling-color-picker"
                  aria-label="Accent color picker"
                />
                <input
                  v-model="store.styling.accentColor"
                  type="text"
                  placeholder="#1d4ed8"
                  data-styling-accent-color="true"
                />
              </div>
            </label>

            <label>
              <span>Container Surface</span>
              <select v-model="store.styling.surface" data-styling-surface="true">
                <option value="clean">Clean (transparent)</option>
                <option value="card">Card (bordered white panel)</option>
                <option value="tinted">Subtle Tinted Panel</option>
              </select>
            </label>
          </div>

          <label v-if="props.canEditCss">
            <span>{{ t('styling.custom_class', 'Custom Form CSS Class (optional)') }}</span>
            <select
              v-if="formClassOptions.length > 0"
              v-model="store.styling.customFormClass"
              data-styling-custom-class="true"
            >
              <option value="">{{ t('styling.custom_class_none', '-- None --') }}</option>
              <option v-if="!currentClassIsListed" :value="store.styling.customFormClass">
                {{ store.styling.customFormClass }} ({{ t('styling.custom_class_unlisted', 'not in allowed list') }})
              </option>
              <option v-for="option in formClassOptions" :key="option.value" :value="option.value">
                {{ option.label }}
              </option>
            </select>
            <input
              v-else
              v-model="store.styling.customFormClass"
              type="text"
              placeholder="e.g. layout2 or otr-form"
              data-styling-custom-class="true"
            />
          </label>
        </div>

        <div class="finisher-card">
          <h4>Submit Button</h4>

          <div class="finisher-row-2col">
            <label>
              <span>{{ t('styling.submit_label', 'Submit Button Label (optional)') }}</span>
              <input
                v-model="store.styling.submitLabel"
                type="text"
                placeholder="Defaults to localized Submit"
                data-styling-submit-label="true"
              />
            </label>

            <label>
              <span>Button Alignment</span>
              <select v-model="store.styling.submitAlign" data-styling-submit-align="true">
                <option value="left">Left</option>
                <option value="full">Full Width (100%)</option>
                <option value="right">Right</option>
              </select>
            </label>
          </div>
        </div>
      </div>

      <!-- Right: Live Styling Preview -->
      <div class="styling-preview-column">
        <div class="finisher-card">
          <div class="canvas-live-header">
            <h4 class="mb-0">Live Styling Preview</h4>
            <span class="preview-badge">Updates Instantly</span>
          </div>
          <p class="formstudio-pane-hint">
            Click or type into the sample fields below to preview floating labels, spacing, colors, and button layout.
          </p>
          <div
            :class="['tx-formstudio-container', store.styling.customFormClass]"
            :data-fk-layout="store.styling.labelLayout"
            :data-fk-density="store.styling.density"
            :data-fk-radius="store.styling.radius"
            :data-fk-surface="store.styling.surface"
            :data-fk-submit-align="store.styling.submitAlign"
            :style="{ '--fk-form-accent': store.styling.accentColor }"
          >
            <FormKit
              v-model="sampleData"
              type="form"
              :submit-label="store.styling.submitLabel || 'Submit'"
              @submit="() => {}"
            >
              <FormKitSchema
                :key="previewKey"
                :schema="(sampleSchema as unknown as FormKitSchemaDefinition)"
              />
            </FormKit>
          </div>
        </div>
      </div>
    </div>
  </section>
</template>
