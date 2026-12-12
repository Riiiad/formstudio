<script setup lang="ts">
import { computed, inject, ref } from 'vue';
import { FormKitSchema } from '@formkit/vue';
import type { FormKitSchemaDefinition } from '@formkit/core';
import type { FormKitSchemaNode } from '../stores/schemaStore';
import { countValidationRules, isNodeRequired } from '../utils/schemaFields';
import { prepareRenderSchema } from '../utils/renderSchema';
import { BUILDER_CONFIG_KEY } from '../utils/builderConfig';
import { acceptEntriesOutsideSite, extractRuleMimes, parseAllowedUploadMimes } from '../utils/uploadTypes';
import { t } from '../utils/i18n';
import { useSchemaStore } from '../stores/schemaStore';

defineOptions({
  name: 'CanvasFieldNode',
});

const props = withDefaults(
  defineProps<{
    node: FormKitSchemaNode;
    index: number;
    siblingCount: number;
    depth?: number;
    selectedNodeId: string | null;
    previewVersion: number;
    floatingLabels?: boolean;
    simpleMode?: boolean;
  }>(),
  {
    simpleMode: false,
  }
);

const emit = defineEmits<{
  (e: 'select', nodeId: string | null): void;
  (e: 'remove', nodeId: string): void;
  (e: 'move', nodeId: string, direction: -1 | 1): void;
  (e: 'dragStart', nodeId: string): void;
  (e: 'dropOn', targetNodeId: string): void;
  (e: 'addStep', multiStepNodeId: string): void;
  (e: 'addChild', parentNodeId: string, parentLabel: string): void;
}>();

const schemaStore = useSchemaStore();
const duplicateName = computed(() =>
  props.node.id ? schemaStore.duplicateFieldNames.get(props.node.id) ?? null : null
);
const duplicateHint = computed(() =>
  t('builder.duplicate_name_hint', 'Field name "%s" is already used in this section.', duplicateName.value ?? '')
);
const isDragOver = ref(false);
const currentDepth = props.depth ?? 0;

const nodeType = computed(() => props.node.$formkit || props.node.$el || 'node');
const FIELD_TYPE_LABELS: Record<string, [string, string]> = {
  text: ['field_type.text', 'Text field'],
  email: ['field_type.email', 'Email'],
  textarea: ['field_type.textarea', 'Text area'],
  select: ['field_type.select', 'Dropdown'],
  checkbox: ['field_type.checkbox', 'Checkbox'],
  radio: ['field_type.radio', 'Radio buttons'],
  date: ['field_type.date', 'Date'],
  number: ['field_type.number', 'Number'],
  tel: ['field_type.tel', 'Phone'],
  file: ['field_type.file', 'File upload'],
  hidden: ['field_type.hidden', 'Hidden field'],
  group: ['field_type.group', 'Field group'],
  'multi-step': ['field_type.multi_step', 'Multi-step'],
  step: ['field_type.step', 'Step'],
  html: ['field_type.html', 'Notice text'],
  contentElement: ['field_type.content_element', 'Content element'],
  altcha: ['field_type.altcha', 'Spam protection'],
  submit: ['field_type.submit', 'Submit button'],
  reset: ['field_type.reset', 'Reset button'],
};
const displayNodeType = computed(() => {
  if (!props.simpleMode) return nodeType.value;
  const entry = FIELD_TYPE_LABELS[nodeType.value];
  return entry ? t(entry[0], entry[1]) : nodeType.value;
});
const isContainer = computed(() => Array.isArray(props.node.children));
const isSelected = computed(() => props.selectedNodeId === props.node.id);
const required = computed(() => isNodeRequired(props.node));
const ruleCount = computed(() => countValidationRules(props.node.validation));
const hasCondition = computed(() => Boolean((props.node.if ?? '').trim()));

/**
 * Prepares a single leaf node for WYSIWYG Design Mode rendering.
 * Strips `if` conditions so conditional fields remain visible and clickable while designing
 * (editors can switch to "Interactive Preview" to test live conditional show/hide).
 */
const builderConfig = inject(BUILDER_CONFIG_KEY, {});
const typesOutsideSite = computed<string[]>(() => {
  const site = parseAllowedUploadMimes(builderConfig.allowedUploadMimes);
  if (props.node.$formkit !== 'file' || site === null) return [];
  const outside = (extractRuleMimes(props.node.validation) ?? []).filter((m) => !site.includes(m));
  for (const entry of acceptEntriesOutsideSite(props.node.accept, site)) {
    if (!outside.includes(entry)) outside.push(entry);
  }
  return outside;
});
const singlePreviewSchema = computed(() => {
  const clone: Record<string, unknown> = { ...(props.node as Record<string, unknown>) };
  delete clone.if;
  return prepareRenderSchema([clone], {
    isPreview: true,
    floatingLabels: Boolean(props.floatingLabels),
    allowedUploadMimes: parseAllowedUploadMimes(builderConfig.allowedUploadMimes),
  });
});

function onDragStart(event: DragEvent) {
  if (!props.node.id) return;
  event.dataTransfer?.setData('text/plain', props.node.id);
  if (event.dataTransfer) {
    event.dataTransfer.effectAllowed = 'move';
  }
  emit('dragStart', props.node.id);
}

function onDragOver() {
  isDragOver.value = true;
}

function onDragLeave() {
  isDragOver.value = false;
}

function onDrop() {
  isDragOver.value = false;
  if (props.node.id) {
    emit('dropOn', props.node.id);
  }
}
</script>

<template>
  <div
    :class="[
      'canvas-field-card',
      {
        'is-selected': isSelected,
        'is-container': isContainer,
        'is-conditional': hasCondition,
        'is-drag-over': isDragOver,
        'is-nested': currentDepth > 0,
      },
    ]"
    :data-canvas-node-id="node.id ?? ''"
    :data-canvas-node-type="nodeType"
    draggable="true"
    @dragstart.stop="onDragStart"
    @dragover.prevent.stop="onDragOver"
    @dragleave.stop="onDragLeave"
    @drop.prevent.stop="onDrop"
    @click.stop="emit('select', node.id ?? null)"
  >
    <!-- Compact Floating/Top Action Bar -->
    <div class="canvas-field-toolbar">
      <div class="canvas-field-meta">
        <span class="canvas-drag-handle" title="Drag to reorder" aria-hidden="true">
          <typo3-backend-icon identifier="actions-drag" size="small" />
        </span>
        <span class="node-type-pill">{{ displayNodeType }}</span>
        <strong v-if="isContainer" class="canvas-container-title">
          {{ node.label || (simpleMode ? '' : node.name) || 'Container' }}
        </strong>
        <code v-if="!simpleMode && node.name" class="canvas-field-name">{{ node.name }}</code>
        <span v-if="required" class="node-badge-required" title="Required field">*</span>
        <span
          v-if="typesOutsideSite.length > 0"
          class="badge text-bg-warning"
          :title="t('validation.mime_site_warning', 'This file field lists types this site does not allow: %s. They are not offered in the file picker and uploads of these types are rejected.', typesOutsideSite.join(', '))"
          data-file-types-warning="true"
        >
          {{ t('validation.mime_site_badge', 'File types not allowed') }}
        </span>
        <span
          v-if="duplicateName"
          class="badge text-bg-warning"
          :title="duplicateHint"
        >
          {{ t('builder.duplicate_name_badge', 'Duplicate name') }}
        </span>
        <span
          v-if="hasCondition"
          class="node-badge-condition"
          :title="`Conditional: ${node.if}`"
        >
          If
        </span>
        <span
          v-if="ruleCount > 0"
          class="node-badge-rules"
          :title="`${ruleCount} validation rule(s)`"
        >
          {{ ruleCount }} {{ ruleCount === 1 ? 'rule' : 'rules' }}
        </span>
      </div>

      <div class="canvas-field-actions">
        <button
          type="button"
          class="canvas-move-btn"
          data-action="move-up"
          :disabled="index === 0"
          title="Move up"
          aria-label="Move field up"
          @click.stop="node.id && emit('move', node.id, -1)"
        >
          <typo3-backend-icon identifier="actions-move-up" size="small" />
        </button>
        <button
          type="button"
          class="canvas-move-btn"
          data-action="move-down"
          :disabled="index >= siblingCount - 1"
          title="Move down"
          aria-label="Move field down"
          @click.stop="node.id && emit('move', node.id, 1)"
        >
          <typo3-backend-icon identifier="actions-move-down" size="small" />
        </button>
        <button
          v-if="node.$formkit === 'multi-step' && node.id"
          type="button"
          class="btn-add-step"
          title="Add Wizard Step"
          @click.stop="emit('addStep', node.id)"
        >
          + Step
        </button>
        <button
          v-if="isContainer && node.$formkit !== 'multi-step' && node.id"
          type="button"
          class="btn-add-child"
          title="Add Element Inside Container"
          @click.stop="emit('addChild', node.id, node.label || node.name || 'Container')"
        >
          + Field
        </button>
        <button
          type="button"
          class="node-remove-btn"
          data-action="remove"
          :title="t('common.delete', 'Remove element')"
          :aria-label="t('common.delete', 'Remove element')"
          @click.stop="node.id && emit('remove', node.id)"
        >
          <typo3-backend-icon identifier="actions-delete" size="small" />
        </button>
      </div>
    </div>

    <!-- Container Body (Multi-Step / Step / Group) -->
    <div v-if="isContainer" class="canvas-container-body">
      <div
        v-if="!node.children || node.children.length === 0"
        class="canvas-container-empty"
      >
        <span>Empty {{ displayNodeType }}.</span>
        <button
          v-if="node.$formkit === 'multi-step' && node.id"
          type="button"
          class="btn-add-step"
          @click.stop="emit('addStep', node.id)"
        >
          + Add Step
        </button>
        <button
          v-else-if="node.id"
          type="button"
          class="btn-add-child"
          @click.stop="emit('addChild', node.id, node.label || node.name || 'Container')"
        >
          + {{ t('builder.add_element', 'Add Field') }}
        </button>
      </div>
      <div v-else class="canvas-children-stack">
        <CanvasFieldNode
          v-for="(child, childIdx) in node.children"
          :key="`${child.id ?? childIdx}_${previewVersion}`"
          :node="child"
          :index="childIdx"
          :sibling-count="node.children.length"
          :depth="currentDepth + 1"
          :selected-node-id="selectedNodeId"
          :preview-version="previewVersion"
          :floating-labels="floatingLabels"
          :simple-mode="simpleMode"
          @select="(id) => emit('select', id)"
          @remove="(id) => emit('remove', id)"
          @move="(id, dir) => emit('move', id, dir)"
          @drag-start="(id) => emit('dragStart', id)"
          @drop-on="(targetId) => emit('dropOn', targetId)"
          @add-step="(msId) => emit('addStep', msId)"
          @add-child="(parentId, parentLabel) => emit('addChild', parentId, parentLabel)"
        />
      </div>
    </div>

    <!-- Hidden Input Visual Indicator -->
    <div v-else-if="node.$formkit === 'hidden'" class="canvas-hidden-preview">
      {{ t('field_type.hidden', 'Hidden field') }}
      <code v-if="!simpleMode && node.name">{{ node.name }}</code>
      <span v-if="node.value"> = <strong>{{ node.value }}</strong></span>
    </div>

    <!-- Direct WYSIWYG FormKit Field Preview -->
    <div v-else class="canvas-field-preview">
      <FormKitSchema
        :key="`${node.id ?? index}_${previewVersion}`"
        :schema="(singlePreviewSchema as unknown as FormKitSchemaDefinition)"
      />
    </div>
  </div>
</template>
