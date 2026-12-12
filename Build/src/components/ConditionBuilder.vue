<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import type { FormKitSchemaNode } from '../stores/schemaStore';
import {
  parseConditionExpression,
  serializeConditionGroup,
  type ConditionOperator,
  type ConditionRuleRow,
  type SelectableField,
} from '../utils/schemaFields';
import { t } from '../utils/i18n';

const props = defineProps<{
  node: FormKitSchemaNode;
  availableFields: SelectableField[];
}>();

const emit = defineEmits<{
  (e: 'changed'): void;
}>();

const enabled = ref<boolean>(false);
const combinator = ref<'and' | 'or'>('and');
const rules = ref<ConditionRuleRow[]>([]);
const isCustomExpression = ref<boolean>(false);

const fieldsByPath = computed(() => {
  const map = new Map<string, SelectableField>();
  for (const field of props.availableFields) {
    map.set(field.path, field);
  }
  return map;
});

function hydrateFromNode() {
  const parsed = parseConditionExpression(props.node.if);
  enabled.value = parsed.enabled;
  combinator.value = parsed.combinator;
  rules.value = parsed.rules;
  isCustomExpression.value = parsed.isCustom;
}

watch(
  () => [props.node.id, props.node.if],
  () => {
    hydrateFromNode();
  },
  { immediate: true }
);

function getDefaultRule(): ConditionRuleRow {
  const firstField = props.availableFields[0];
  if (!firstField) {
    return { field: '', operator: 'equals', value: '' };
  }
  if (firstField.type === 'checkbox' && firstField.options.length === 0) {
    return { field: firstField.path, operator: 'is_checked', value: 'true' };
  }
  if (firstField.options.length > 0) {
    return { field: firstField.path, operator: 'equals', value: firstField.options[0].value };
  }
  return { field: firstField.path, operator: 'equals', value: '' };
}

function commitToNode() {
  if (!enabled.value) {
    props.node.if = '';
    emit('changed');
    return;
  }
  isCustomExpression.value = false;
  props.node.if = serializeConditionGroup(combinator.value, rules.value, fieldsByPath.value);
  emit('changed');
}

function toggleEnabled(checked: boolean) {
  enabled.value = checked;
  if (checked && rules.value.length === 0) {
    rules.value = [getDefaultRule()];
  }
  commitToNode();
}

function addConditionRow() {
  rules.value.push(getDefaultRule());
  commitToNode();
}

function removeConditionRow(index: number) {
  rules.value.splice(index, 1);
  if (rules.value.length === 0) {
    enabled.value = false;
  }
  commitToNode();
}

function onFieldChange(index: number, newFieldPath: string) {
  const field = fieldsByPath.value.get(newFieldPath);
  const row = rules.value[index];
  if (!row) return;
  row.field = newFieldPath;

  if (field?.type === 'checkbox' && field.options.length === 0) {
    row.operator = 'is_checked';
    row.value = 'true';
  } else if (field && field.options.length > 0) {
    row.operator = 'equals';
    row.value = field.options[0].value;
  } else {
    if (row.operator === 'is_checked' || row.operator === 'is_not_checked') {
      row.operator = 'equals';
    }
    row.value = '';
  }
  commitToNode();
}

function onOperatorChange(index: number, newOp: ConditionOperator) {
  const row = rules.value[index];
  if (!row) return;
  row.operator = newOp;
  if (newOp === 'is_checked') row.value = 'true';
  else if (newOp === 'is_not_checked') row.value = 'false';
  else if (newOp === 'is_empty' || newOp === 'is_not_empty') row.value = '';
  commitToNode();
}

function onValueChange(index: number, newValue: string) {
  const row = rules.value[index];
  if (!row) return;
  row.value = newValue;
  commitToNode();
}

function getOperatorsForField(fieldPath: string): Array<{ value: ConditionOperator; label: string }> {
  const field = fieldsByPath.value.get(fieldPath);
  if (field?.type === 'checkbox' && field.options.length === 0) {
    return [
      { value: 'is_checked', label: 'is checked' },
      { value: 'is_not_checked', label: 'is not checked' },
    ];
  }
  if (field?.type === 'number') {
    return [
      { value: 'equals', label: 'equals (=)' },
      { value: 'not_equals', label: 'does not equal (≠)' },
      { value: 'gt', label: 'is greater than (>)' },
      { value: 'gte', label: 'is at least (≥)' },
      { value: 'lt', label: 'is less than (<)' },
      { value: 'lte', label: 'is at most (≤)' },
      { value: 'is_not_empty', label: 'is filled in' },
      { value: 'is_empty', label: 'is empty' },
    ];
  }
  return [
    { value: 'equals', label: 'equals' },
    { value: 'not_equals', label: 'does not equal' },
    { value: 'is_not_empty', label: 'is filled in' },
    { value: 'is_empty', label: 'is empty' },
  ];
}

function operatorNeedsValue(op: ConditionOperator): boolean {
  return !['is_checked', 'is_not_checked', 'is_empty', 'is_not_empty'].includes(op);
}

const humanSummary = computed<string>(() => {
  if (!enabled.value || rules.value.length === 0) return '';
  const parts = rules.value
    .filter((r) => r.field)
    .map((r) => {
      const field = fieldsByPath.value.get(r.field);
      const fieldLabel = field?.label ?? r.field;
      const optionLabel = field?.options.find((o) => o.value === r.value)?.label;
      const displayVal = optionLabel ?? r.value;

      switch (r.operator) {
        case 'is_checked':
          return `"${fieldLabel}" is checked`;
        case 'is_not_checked':
          return `"${fieldLabel}" is not checked`;
        case 'is_not_empty':
          return `"${fieldLabel}" is filled in`;
        case 'is_empty':
          return `"${fieldLabel}" is empty`;
        case 'equals':
          return `"${fieldLabel}" equals "${displayVal}"`;
        case 'not_equals':
          return `"${fieldLabel}" is not "${displayVal}"`;
        case 'gt':
          return `"${fieldLabel}" > ${displayVal}`;
        case 'gte':
          return `"${fieldLabel}" ≥ ${displayVal}`;
        case 'lt':
          return `"${fieldLabel}" < ${displayVal}`;
        case 'lte':
          return `"${fieldLabel}" ≤ ${displayVal}`;
      }
    });

  if (parts.length === 0) return '';
  const joiner = combinator.value === 'or' ? ' OR ' : ' AND ';
  return `Show this field when ${parts.join(joiner)}.`;
});
</script>

<template>
  <div class="visual-builder-panel" data-condition-builder="true">
    <!-- Enable / Disable Conditional Visibility -->
    <label class="toggle-card">
      <div class="toggle-card-text">
        <strong>{{ t('conditions.title', 'Conditional Visibility') }}</strong>
        <span>{{ enabled ? 'Only show this field when specific answers are given in other fields.' : t('conditions.always_visible', 'Always visible unless conditional rules are enabled.') }}</span>
      </div>
      <input
        type="checkbox"
        class="toggle-checkbox"
        data-condition-toggle="true"
        :checked="enabled"
        :disabled="availableFields.length === 0 && !enabled"
        @change="(e) => toggleEnabled((e.target as HTMLInputElement).checked)"
      />
    </label>

    <div v-if="availableFields.length === 0 && !enabled" class="options-empty">
      Add at least one other field to the form first to create a visibility condition.
    </div>

    <template v-if="enabled">
      <div v-if="isCustomExpression" class="builder-summary-pill">
        Using a custom expression. Edit it in Advanced below or click Reset to use visual rules.
        <button
          type="button"
          class="btn btn-default btn-sm mt-2"
          @click="isCustomExpression = false; rules = [getDefaultRule()]; commitToNode();"
        >
          Switch to Visual Rules
        </button>
      </div>

      <template v-else>
        <!-- Plain-English Summary -->
        <div v-if="humanSummary" class="builder-summary-pill" data-condition-summary="true">
          {{ humanSummary }}
        </div>

        <!-- Combinator (ALL vs ANY) when multiple rules exist -->
        <div v-if="rules.length > 1" class="condition-combinator-row">
          <span>Show when</span>
          <select
            v-model="combinator"
            aria-label="Condition match logic"
            @change="commitToNode"
          >
            <option value="and">ALL conditions match (AND)</option>
            <option value="or">ANY condition matches (OR)</option>
          </select>
        </div>

        <!-- Condition Rule Rows -->
        <div class="rule-cards-list">
          <div
            v-for="(row, idx) in rules"
            :key="idx"
            class="rule-card"
            data-condition-row="true"
          >
            <div class="rule-card-header">
              <strong>Condition #{{ idx + 1 }}</strong>
              <button
                type="button"
                class="btn-rule-remove"
                title="Remove condition"
                aria-label="Remove condition"
                @click="removeConditionRow(idx)"
              >
                &times;
              </button>
            </div>

            <label class="rule-inline-field">
              <span>When field</span>
              <select
                :value="row.field"
                data-condition-field-select="true"
                @change="(e) => onFieldChange(idx, (e.target as HTMLSelectElement).value)"
              >
                <option value="">-- Choose field --</option>
                <option v-for="field in availableFields" :key="field.id" :value="field.path">
                  {{ field.groupLabel ? `${field.groupLabel} › ` : '' }}{{ field.label }} ({{ field.type }})
                </option>
              </select>
            </label>

            <label class="rule-inline-field">
              <span>Condition</span>
              <select
                :value="row.operator"
                data-condition-operator-select="true"
                @change="(e) => onOperatorChange(idx, (e.target as HTMLSelectElement).value as ConditionOperator)"
              >
                <option
                  v-for="op in getOperatorsForField(row.field)"
                  :key="op.value"
                  :value="op.value"
                >
                  {{ op.label }}
                </option>
              </select>
            </label>

            <!-- Value Input: adapts to Select/Radio options, Number, Date, or Text -->
            <label v-if="operatorNeedsValue(row.operator)" class="rule-inline-field">
              <span>Value</span>
              <select
                v-if="(fieldsByPath.get(row.field)?.options.length ?? 0) > 0"
                :value="row.value"
                data-condition-value-input="true"
                @change="(e) => onValueChange(idx, (e.target as HTMLSelectElement).value)"
              >
                <option value="">-- Choose option --</option>
                <option
                  v-for="opt in fieldsByPath.get(row.field)?.options ?? []"
                  :key="opt.value"
                  :value="opt.value"
                >
                  {{ opt.label }}
                </option>
              </select>
              <input
                v-else-if="fieldsByPath.get(row.field)?.type === 'number'"
                type="number"
                :value="row.value"
                placeholder="Enter number"
                data-condition-value-input="true"
                @input="(e) => onValueChange(idx, (e.target as HTMLInputElement).value)"
              />
              <input
                v-else-if="fieldsByPath.get(row.field)?.type === 'date'"
                type="date"
                :value="row.value"
                data-condition-value-input="true"
                @input="(e) => onValueChange(idx, (e.target as HTMLInputElement).value)"
              />
              <input
                v-else
                type="text"
                :value="row.value"
                placeholder="Enter expected value"
                data-condition-value-input="true"
                @input="(e) => onValueChange(idx, (e.target as HTMLInputElement).value)"
              />
            </label>
          </div>
        </div>

        <button
          type="button"
          class="btn btn-default btn-sm"
          data-condition-add-row="true"
          @click="addConditionRow"
        >
          + {{ t('conditions.add_rule', 'Add Another Condition') }}
        </button>
      </template>
    </template>

    <!-- Power-User Advanced Raw Disclosure -->
    <details class="advanced-disclosure">
      <summary>Advanced: Raw condition expression</summary>
      <label>
        <span>FormKit <code>if</code> expression</span>
        <input
          v-model="node.if"
          type="text"
          placeholder="$value.other_field == 'yes'"
          @input="emit('changed')"
        />
      </label>
    </details>
  </div>
</template>
