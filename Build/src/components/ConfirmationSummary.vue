<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue';
import type { FormKitFrameworkContext } from '@formkit/core';

interface SummaryField {
  path: string;
  label: string;
  value: string;
}

const props = defineProps<{
  context: FormKitFrameworkContext;
}>();

const DEFAULT_EXCLUDED = ['hidden', 'altcha', 'dropzone', 'submit', 'reset', 'html', 'contentElement', 'formkit_summary'];

const i18n = computed<Record<string, string>>(() => {
  const raw = props.context.node.props?.i18n ?? props.context.attrs?.i18n;
  if (raw && typeof raw === 'object' && !Array.isArray(raw)) {
    return raw as Record<string, string>;
  }
  return {};
});

const locale = computed<string>(() => {
  const raw = props.context.attrs?.locale ?? props.context.node.props?.locale ?? 'en';
  return String(raw).toLowerCase();
});

const headingText = computed<string>(() => {
  if (i18n.value['ui.summary_heading']) return i18n.value['ui.summary_heading'];
  if (locale.value.startsWith('de')) return 'Bitte prüfen Sie Ihre Angaben';
  if (locale.value.startsWith('fr')) return 'Veuillez vérifier vos informations';
  return 'Please review your information';
});

const emptyText = computed<string>(() => {
  if (i18n.value['ui.summary_empty']) return i18n.value['ui.summary_empty'];
  if (locale.value.startsWith('de')) return 'Noch keine Angaben vorhanden.';
  if (locale.value.startsWith('fr')) return 'Aucune donnée saisie pour le moment.';
  return 'No values entered yet.';
});

const excludedSet = computed<Set<string>>(() => {
  const customRaw = String(props.context.node.props?.excludeTypes ?? '');
  if (!customRaw.trim()) {
    return new Set(DEFAULT_EXCLUDED);
  }
  const items = customRaw
    .split(',')
    .map((s) => s.trim())
    .filter(Boolean);
  return new Set([...items, 'formkit_summary']);
});

function resolveOptionLabel(
  val: unknown,
  options?: Array<{ label: string; value: string } | string>
): string {
  if (!Array.isArray(options) || options.length === 0) {
    return String(val ?? '');
  }
  const strVal = String(val ?? '');
  for (const opt of options) {
    if (typeof opt === 'string') {
      if (opt === strVal) return opt;
    } else if (opt && String(opt.value) === strVal) {
      return opt.label;
    }
  }
  return strVal;
}

function formatValue(
  raw: unknown,
  options?: Array<{ label: string; value: string } | string>
): string {
  if (raw === null || raw === undefined || raw === '') return '';
  if (typeof raw === 'boolean') {
    const yesLabel =
      i18n.value['ui.yes'] ||
      (locale.value.startsWith('de') ? 'Ja' : locale.value.startsWith('fr') ? 'Oui' : 'Yes');
    const noLabel =
      i18n.value['ui.no'] ||
      (locale.value.startsWith('de') ? 'Nein' : locale.value.startsWith('fr') ? 'Non' : 'No');
    return raw ? yesLabel : noLabel;
  }
  if (Array.isArray(raw)) {
    return raw
      .map((item) => {
        if (item && typeof item === 'object' && 'name' in item) {
          return String((item as { name: unknown }).name);
        }
        return resolveOptionLabel(item, options);
      })
      .filter(Boolean)
      .join(', ');
  }
  return resolveOptionLabel(raw, options);
}

// `node.value` is a plain getter, so a computed reading it only runs once (with the values from mount time).
// Mirror the root form value into a ref that is refreshed on every commit so the review step stays live.
const rootNode = props.context.node.at('$root');
const rootValue = ref<Record<string, unknown>>(readRootValue());
function readRootValue(): Record<string, unknown> {
  const raw = rootNode?.value;
  return raw && typeof raw === 'object' ? { ...(raw as Record<string, unknown>) } : {};
}
const commitReceipt = rootNode?.on('commit', () => {
  rootValue.value = readRootValue();
});
onBeforeUnmount(() => {
  if (commitReceipt) {
    rootNode?.off(commitReceipt);
  }
});

const summaryRows = computed<SummaryField[]>(() => {
  const rootVal = rootValue.value;
  const rawSteps = (props.context.node.props?.summarySchema ?? []) as Array<Record<string, unknown>>;
  const rows: SummaryField[] = [];

  const walk = (
    nodes: Array<Record<string, unknown>>,
    scopeData: Record<string, unknown>,
    prefix: string
  ) => {
    for (const node of nodes) {
      const type = typeof node.$formkit === 'string' ? node.$formkit : '';
      const name = typeof node.name === 'string' ? node.name : '';

      if (!type || excludedSet.value.has(type)) {
        continue;
      }

      if (type === 'multi-step' || type === 'step' || type === 'group') {
        const nextScope =
          name && scopeData && typeof scopeData[name] === 'object' && scopeData[name] !== null && !Array.isArray(scopeData[name])
            ? (scopeData[name] as Record<string, unknown>)
            : scopeData;
        const nextPrefix = name ? (prefix ? `${prefix}.${name}` : name) : prefix;
        if (Array.isArray(node.children)) {
          walk(node.children as Array<Record<string, unknown>>, nextScope, nextPrefix);
        }
        continue;
      }

      if (!name) continue;
      const val = scopeData ? scopeData[name] : undefined;
      const formatted = formatValue(
        val,
        node.options as Array<{ label: string; value: string } | string> | undefined
      );
      if (formatted === '') continue;

      const label =
        typeof node.label === 'string' && node.label.trim() !== ''
          ? node.label.trim()
          : name;

      rows.push({
        path: prefix ? `${prefix}.${name}` : name,
        label,
        value: formatted,
      });
    }
  };

  walk(rawSteps, rootVal, '');
  return rows;
});
</script>

<template>
  <div class="tx-formstudio-confirmation-summary">
    <h4 class="tx-formstudio-summary-heading">{{ headingText }}</h4>
    <p v-if="summaryRows.length === 0" class="tx-formstudio-summary-empty">
      {{ emptyText }}
    </p>
    <dl v-else class="tx-formstudio-summary-list">
      <div v-for="row in summaryRows" :key="row.path" class="tx-formstudio-summary-row">
        <dt>{{ row.label }}</dt>
        <dd>{{ row.value }}</dd>
      </div>
    </dl>
  </div>
</template>
