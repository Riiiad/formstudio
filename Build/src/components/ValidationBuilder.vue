<script setup lang="ts">
import { computed, inject, ref } from 'vue';
import type { FormKitSchemaNode } from '../stores/schemaStore';
import {
  parseValidationString,
  serializeValidationRules,
  type ParsedValidationRule,
  type SelectableField,
} from '../utils/schemaFields';
import { t } from '../utils/i18n';
import { BUILDER_CONFIG_KEY, parseMimePresets, parseValidationPresets } from '../utils/builderConfig';
import {
  acceptEntriesOutsideSite,
  extractRuleMimes,
  parseAllowedUploadMimes,
} from '../utils/uploadTypes';

const props = withDefaults(
  defineProps<{
    node: FormKitSchemaNode;
    availableFields: SelectableField[];
    simpleMode?: boolean;
  }>(),
  {
    simpleMode: false,
  }
);

const emit = defineEmits<{
  (e: 'changed'): void;
}>();

interface RuleDefinition {
  name: string;
  label: string;
  description: string;
  defaultArgs: string[];
  applicableTypes?: string[];
}

const ALL_RULE_DEFINITIONS: RuleDefinition[] = [
  {
    name: 'length',
    label: 'Text Length (Min / Max)',
    description: 'Limit the minimum and maximum number of characters.',
    defaultArgs: ['2', '200'],
    applicableTypes: ['text', 'email', 'textarea'],
  },
  {
    name: 'email',
    label: 'Valid Email Address',
    description: 'Must look like name@domain.com.',
    defaultArgs: [],
    applicableTypes: ['text', 'email'],
  },
  {
    name: 'url',
    label: 'Valid Website URL',
    description: 'Must be a valid web link (e.g. https://example.org).',
    defaultArgs: [],
    applicableTypes: ['text'],
  },
  {
    name: 'alpha',
    label: 'Letters Only',
    description: 'Allow only alphabetical letters (no numbers or symbols).',
    defaultArgs: [],
    applicableTypes: ['text'],
  },
  {
    name: 'alphanumeric',
    label: 'Letters & Numbers Only',
    description: 'Allow only letters and digits (no special characters).',
    defaultArgs: [],
    applicableTypes: ['text'],
  },
  {
    name: 'confirm',
    label: 'Must Match Another Field',
    description: 'Useful for confirming an email address or password.',
    defaultArgs: [''],
    applicableTypes: ['text', 'email'],
  },
  {
    name: 'min',
    label: 'Minimum Value',
    description: 'Number must be at least this value.',
    defaultArgs: ['0'],
    applicableTypes: ['number'],
  },
  {
    name: 'max',
    label: 'Maximum Value',
    description: 'Number cannot be greater than this value.',
    defaultArgs: ['100'],
    applicableTypes: ['number'],
  },
  {
    name: 'between',
    label: 'Number Range (Between)',
    description: 'Number must fall within a minimum and maximum range.',
    defaultArgs: ['1', '100'],
    applicableTypes: ['number'],
  },
  {
    name: 'number',
    label: 'Valid Number',
    description: 'Input must be numeric.',
    defaultArgs: [],
    applicableTypes: ['text', 'number'],
  },
  {
    name: 'date_after',
    label: 'Date After',
    description: 'Selected date must be later than this date.',
    defaultArgs: [new Date().toISOString().slice(0, 10)],
    applicableTypes: ['date'],
  },
  {
    name: 'date_before',
    label: 'Date Before',
    description: 'Selected date must be earlier than this date.',
    defaultArgs: ['2030-12-31'],
    applicableTypes: ['date'],
  },
  {
    name: 'date_between',
    label: 'Date Between',
    description: 'Selected date must fall between a start and end date.',
    defaultArgs: [new Date().toISOString().slice(0, 10), '2030-12-31'],
    applicableTypes: ['date'],
  },
  {
    name: 'mime',
    label: 'Allowed File Types',
    description: 'Restrict uploads to safe document or image formats.',
    defaultArgs: ['application/pdf', 'image/png', 'image/jpeg'],
    applicableTypes: ['file'],
  },
  {
    name: 'matches',
    label: 'Format Pattern (Preset / Regex)',
    description: 'Validate phone numbers, postal codes, or custom formats.',
    defaultArgs: ['/^[0-9+\\-\\s()]{6,20}$/'],
    applicableTypes: ['text', 'textarea'],
  },
];

const MIME_PRESETS = [
  { id: 'pdf', label: 'PDF (.pdf)', mimes: ['application/pdf'] },
  { id: 'images', label: 'Images (.jpg, .png, .webp)', mimes: ['image/jpeg', 'image/png', 'image/webp'] },
  {
    id: 'word',
    label: 'Word Docs (.doc, .docx)',
    mimes: [
      'application/msword',
      'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ],
  },
  {
    id: 'sheets',
    label: 'Spreadsheets (.csv, .xlsx)',
    mimes: [
      'text/csv',
      'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ],
  },
];

const REGEX_PRESETS = [
  { label: 'Phone Number', pattern: '/^[0-9+\\-\\s()]{6,20}$/' },
  { label: 'German Postal Code (PLZ)', pattern: '/^[0-9]{5}$/' },
  { label: 'US ZIP Code', pattern: '/^[0-9]{5}(-[0-9]{4})?$/' },
  { label: 'EU VAT ID (e.g. DE123456789)', pattern: '/^[A-Z]{2}[A-Z0-9]{8,12}$/' },
];

const builderConfig = inject(BUILDER_CONFIG_KEY, {});

// Page TSconfig `mod.web_formstudio.validationPresets.` / `mimePresets.` (site-specific presets)
const sitePatternPresets = computed(() => parseValidationPresets(builderConfig.validationPresets));
const siteMimePresets = computed(() => parseMimePresets(builderConfig.mimePresets));

// Site setting `formstudio.uploads.allowedMimes` is the ceiling (null = unknown, nothing is restricted)
const siteAllowedMimes = computed(() => parseAllowedUploadMimes(builderConfig.allowedUploadMimes));

function isMimeAllowedOnSite(mime: string): boolean {
  return siteAllowedMimes.value === null || siteAllowedMimes.value.includes(mime);
}

function isPresetAllowedOnSite(presetMimes: string[]): boolean {
  return presetMimes.every(isMimeAllowedOnSite);
}

/** Site types that no built-in preset covers (e.g. application/zip): offered as single checkboxes. */
const otherSiteMimes = computed<string[]>(() => {
  if (siteAllowedMimes.value === null) return [];
  const covered = new Set(MIME_PRESETS.flatMap((p) => p.mimes));
  return siteAllowedMimes.value.filter((m) => !covered.has(m));
});

/** Types this file field asks for (mime rule or `accept`) that the site does not allow. */
const typesOutsideSite = computed<string[]>(() => {
  const site = siteAllowedMimes.value;
  if (fieldType.value !== 'file' || site === null) return [];
  const outside = (extractRuleMimes(props.node.validation) ?? []).filter((m) => !site.includes(m));
  for (const entry of acceptEntriesOutsideSite(props.node.accept, site)) {
    if (!outside.includes(entry)) outside.push(entry);
  }
  return outside;
});

function applyMimePresetList(ruleIndex: number, mimes: string[]) {
  const next = parsedRules.value.map((r, i) => (i === ruleIndex ? { ...r, args: [...mimes] } : r));
  writeRules(next);
}

const selectedRuleToAdd = ref<string>('');

const fieldType = computed(() => props.node.$formkit ?? 'text');
const isSingleCheckbox = computed(
  () => fieldType.value === 'checkbox' && (!Array.isArray(props.node.options) || props.node.options.length === 0)
);
const requiredRuleName = computed(() => (isSingleCheckbox.value ? 'accepted' : 'required'));

const parsedRules = computed<ParsedValidationRule[]>(() =>
  parseValidationString(props.node.validation)
);

const isRequired = computed<boolean>(() =>
  parsedRules.value.some((r) => r.name === 'required' || r.name === 'accepted')
);

const additionalRules = computed<Array<{ rule: ParsedValidationRule; index: number }>>(() =>
  parsedRules.value
    .map((rule, index) => ({ rule, index }))
    .filter(({ rule }) => rule.name !== 'required' && rule.name !== 'accepted' && rule.name !== 'altcha')
);

const availableRuleChoices = computed<RuleDefinition[]>(() => {
  const existing = new Set(parsedRules.value.map((r) => r.name));
  return ALL_RULE_DEFINITIONS.filter((def) => {
    if (existing.has(def.name)) return false;
    if (!def.applicableTypes) return true;
    return def.applicableTypes.includes(fieldType.value);
  });
});

const maxFileSizeMb = computed<number>({
  get() {
    const bytes = typeof props.node.maxSize === 'number' && props.node.maxSize > 0
      ? props.node.maxSize
      : 10485760;
    return Math.max(1, Math.round((bytes / (1024 * 1024)) * 10) / 10);
  },
  set(mb: number) {
    const safeMb = Number.isFinite(mb) && mb > 0 ? Math.min(mb, 100) : 10;
    props.node.maxSize = Math.round(safeMb * 1024 * 1024);
    emit('changed');
  },
});

function writeRules(nextRules: ParsedValidationRule[]) {
  props.node.validation = serializeValidationRules(nextRules);
  emit('changed');
}

function toggleRequired(checked: boolean) {
  const withoutReq = parsedRules.value.filter((r) => r.name !== 'required' && r.name !== 'accepted');
  if (checked) {
    writeRules([{ name: requiredRuleName.value, args: [] }, ...withoutReq]);
  } else {
    writeRules(withoutReq);
  }
}

function addSelectedRule() {
  const ruleName = selectedRuleToAdd.value;
  if (!ruleName) return;
  const def = ALL_RULE_DEFINITIONS.find((d) => d.name === ruleName);
  if (!def) return;

  let args = [...def.defaultArgs];
  if (ruleName === 'mime' && siteAllowedMimes.value !== null) {
    const allowedDefaults = args.filter(isMimeAllowedOnSite);
    args = allowedDefaults.length > 0 ? allowedDefaults : siteAllowedMimes.value.slice(0, 1);
  }
  if (ruleName === 'confirm' && props.availableFields.length > 0) {
    args[0] = props.availableFields[0].path;
  }

  writeRules([...parsedRules.value, { name: def.name, args }]);
  selectedRuleToAdd.value = '';
}

function removeRuleAt(index: number) {
  const next = [...parsedRules.value];
  next.splice(index, 1);
  writeRules(next);
}

function updateRuleArg(index: number, argIndex: number, value: string) {
  const next = parsedRules.value.map((r, i) => {
    if (i !== index) return r;
    const args = [...r.args];
    while (args.length <= argIndex) args.push('');
    args[argIndex] = value;
    return { ...r, args };
  });
  writeRules(next);
}

function isMimePresetChecked(rule: ParsedValidationRule, presetMimes: string[]): boolean {
  return presetMimes.every((m) => rule.args.includes(m));
}

function toggleMimePreset(ruleIndex: number, presetMimes: string[], checked: boolean) {
  const next = parsedRules.value.map((r, i) => {
    if (i !== ruleIndex) return r;
    const set = new Set(r.args);
    for (const m of presetMimes) {
      if (checked) set.add(m);
      else set.delete(m);
    }
    return { ...r, args: Array.from(set) };
  });
  writeRules(next);
}

function getRuleLabel(name: string): string {
  return ALL_RULE_DEFINITIONS.find((d) => d.name === name)?.label ?? name;
}

const summaryItems = computed<string[]>(() => {
  const items: string[] = [];
  if (isRequired.value) {
    items.push(isSingleCheckbox.value ? 'Must be checked' : 'Required');
  }
  for (const { rule } of additionalRules.value) {
    if (rule.name === 'length') {
      const [min, max] = rule.args;
      items.push(max ? `${min || 0}–${max} characters` : `At least ${min || 0} characters`);
    } else if (rule.name === 'min') {
      items.push(`Min ${rule.args[0] ?? 0}`);
    } else if (rule.name === 'max') {
      items.push(`Max ${rule.args[0] ?? ''}`);
    } else if (rule.name === 'between') {
      items.push(`Between ${rule.args[0] ?? 0} and ${rule.args[1] ?? ''}`);
    } else if (rule.name === 'date_after') {
      items.push(`After ${rule.args[0] ?? ''}`);
    } else if (rule.name === 'date_before') {
      items.push(`Before ${rule.args[0] ?? ''}`);
    } else if (rule.name === 'date_between') {
      items.push(`${rule.args[0] ?? ''} to ${rule.args[1] ?? ''}`);
    } else if (rule.name === 'confirm') {
      const target = props.availableFields.find((f) => f.path === rule.args[0]);
      items.push(`Matches "${target?.label ?? rule.args[0] ?? '...'}"`);
    } else if (rule.name === 'mime') {
      items.push(`${rule.args.length} file format(s)`);
    } else {
      items.push(getRuleLabel(rule.name));
    }
  }
  return items;
});
</script>

<template>
  <div class="visual-builder-panel" data-validation-builder="true">
    <div
      v-if="typesOutsideSite.length > 0"
      class="alert alert-warning py-2 px-3 small mb-2"
      role="alert"
      data-validation-mime-site-warning="true"
    >
      {{
        t(
          'validation.mime_site_warning',
          'This file field lists types this site does not allow: %s. They are not offered in the file picker and uploads of these types are rejected.',
          typesOutsideSite.join(', ')
        )
      }}
    </div>
    <!-- Primary Required Toggle -->
    <label class="toggle-card">
      <div class="toggle-card-text">
        <strong>{{ isSingleCheckbox ? 'Must Be Checked' : t('validation.required', 'Required Field') }}</strong>
        <span>
          {{
            isSingleCheckbox
              ? 'Visitors must check this box before submitting.'
              : 'Visitors cannot leave this field empty.'
          }}
        </span>
      </div>
      <input
        type="checkbox"
        class="toggle-checkbox"
        data-validation-required-toggle="true"
        :checked="isRequired"
        @change="(e) => toggleRequired((e.target as HTMLInputElement).checked)"
      />
    </label>

    <!-- File Size Shortcut (MB instead of bytes) -->
    <div v-if="fieldType === 'file'" class="rule-card">
      <div class="rule-card-header">
        <strong>Maximum File Size</strong>
      </div>
      <div class="rule-inline-row">
        <label class="rule-inline-field">
          <span>Max size (MB)</span>
          <input
            v-model.number="maxFileSizeMb"
            type="number"
            min="1"
            max="100"
            step="1"
          />
        </label>
      </div>
    </div>

    <!-- Plain-English Summary -->
    <div v-if="summaryItems.length > 0" class="builder-summary-pill">
      {{ summaryItems.join(' · ') }}
    </div>

    <!-- Active Additional Rules -->
    <div v-if="additionalRules.length > 0" class="rule-cards-list">
      <div
        v-for="{ rule, index } in additionalRules"
        :key="`${rule.name}_${index}`"
        class="rule-card"
        :data-validation-rule="rule.name"
      >
        <div class="rule-card-header">
          <strong>{{ getRuleLabel(rule.name) }}</strong>
          <button
            type="button"
            class="btn-rule-remove"
            title="Remove rule"
            aria-label="Remove rule"
            @click="removeRuleAt(index)"
          >
            &times;
          </button>
        </div>

        <!-- length:min,max -->
        <div v-if="rule.name === 'length'" class="rule-inline-row">
          <label class="rule-inline-field">
            <span>Min chars</span>
            <input
              type="number"
              min="0"
              :value="rule.args[0] ?? ''"
              placeholder="0"
              @input="(e) => updateRuleArg(index, 0, (e.target as HTMLInputElement).value)"
            />
          </label>
          <label class="rule-inline-field">
            <span>Max chars</span>
            <input
              type="number"
              min="1"
              :value="rule.args[1] ?? ''"
              placeholder="200"
              @input="(e) => updateRuleArg(index, 1, (e.target as HTMLInputElement).value)"
            />
          </label>
        </div>

        <!-- min / max -->
        <div v-else-if="rule.name === 'min' || rule.name === 'max'" class="rule-inline-row">
          <label class="rule-inline-field">
            <span>{{ rule.name === 'min' ? 'Minimum number' : 'Maximum number' }}</span>
            <input
              type="number"
              :value="rule.args[0] ?? ''"
              @input="(e) => updateRuleArg(index, 0, (e.target as HTMLInputElement).value)"
            />
          </label>
        </div>

        <!-- between -->
        <div v-else-if="rule.name === 'between'" class="rule-inline-row">
          <label class="rule-inline-field">
            <span>Min</span>
            <input
              type="number"
              :value="rule.args[0] ?? ''"
              @input="(e) => updateRuleArg(index, 0, (e.target as HTMLInputElement).value)"
            />
          </label>
          <label class="rule-inline-field">
            <span>Max</span>
            <input
              type="number"
              :value="rule.args[1] ?? ''"
              @input="(e) => updateRuleArg(index, 1, (e.target as HTMLInputElement).value)"
            />
          </label>
        </div>

        <!-- date_after / date_before -->
        <div v-else-if="rule.name === 'date_after' || rule.name === 'date_before'" class="rule-inline-row">
          <label class="rule-inline-field">
            <span>{{ rule.name === 'date_after' ? 'Earliest allowed date' : 'Latest allowed date' }}</span>
            <input
              type="date"
              :value="rule.args[0] ?? ''"
              @input="(e) => updateRuleArg(index, 0, (e.target as HTMLInputElement).value)"
            />
          </label>
        </div>

        <!-- date_between -->
        <div v-else-if="rule.name === 'date_between'" class="rule-inline-row">
          <label class="rule-inline-field">
            <span>From date</span>
            <input
              type="date"
              :value="rule.args[0] ?? ''"
              @input="(e) => updateRuleArg(index, 0, (e.target as HTMLInputElement).value)"
            />
          </label>
          <label class="rule-inline-field">
            <span>To date</span>
            <input
              type="date"
              :value="rule.args[1] ?? ''"
              @input="(e) => updateRuleArg(index, 1, (e.target as HTMLInputElement).value)"
            />
          </label>
        </div>

        <!-- confirm -->
        <div v-else-if="rule.name === 'confirm'" class="rule-inline-row">
          <label class="rule-inline-field">
            <span>Must match field</span>
            <select
              :value="rule.args[0] ?? ''"
              @change="(e) => updateRuleArg(index, 0, (e.target as HTMLSelectElement).value)"
            >
              <option value="">-- Choose field --</option>
              <option v-for="field in availableFields" :key="field.id" :value="field.path">
                {{ field.groupLabel ? `${field.groupLabel} › ` : '' }}{{ field.label }}
              </option>
            </select>
          </label>
        </div>

        <!-- mime -->
        <div v-else-if="rule.name === 'mime'" class="mime-preset-list">
          <label v-if="siteMimePresets.length > 0" class="rule-inline-field">
            <span>{{ t('validation.preset', 'Preset') }}</span>
            <select
              data-validation-mime-preset="true"
              @change="(e) => {
                const target = e.target as HTMLSelectElement;
                const preset = siteMimePresets.find((p) => p.id === target.value);
                if (preset) applyMimePresetList(index, preset.mimes);
                target.value = '';
              }"
            >
              <option value="">{{ t('validation.mime_preset_apply', 'Apply a preset...') }}</option>
              <option
                v-for="preset in siteMimePresets"
                :key="preset.id"
                :value="preset.id"
                :disabled="!isPresetAllowedOnSite(preset.mimes)"
              >
                {{ preset.label }}{{ isPresetAllowedOnSite(preset.mimes) ? '' : ' (' + t('validation.mime_not_allowed_site', 'not allowed on this site') + ')' }}
              </option>
            </select>
          </label>
          <label
            v-for="preset in MIME_PRESETS"
            :key="preset.id"
            class="finisher-checkbox-row"
            :class="{ 'text-muted': !isPresetAllowedOnSite(preset.mimes) }"
            :data-mime-preset-allowed="isPresetAllowedOnSite(preset.mimes) ? 'true' : 'false'"
          >
            <input
              type="checkbox"
              :checked="isMimePresetChecked(rule, preset.mimes)"
              :disabled="!isPresetAllowedOnSite(preset.mimes) && !isMimePresetChecked(rule, preset.mimes)"
              @change="(e) => toggleMimePreset(index, preset.mimes, (e.target as HTMLInputElement).checked)"
            />
            <span>
              {{ preset.label }}
              <em v-if="!isPresetAllowedOnSite(preset.mimes)">
                ({{ t('validation.mime_not_allowed_site', 'not allowed on this site') }})
              </em>
            </span>
          </label>
          <label
            v-for="mime in otherSiteMimes"
            :key="'site-' + mime"
            class="finisher-checkbox-row"
            data-mime-site-type="true"
          >
            <input
              type="checkbox"
              :checked="rule.args.includes(mime)"
              @change="(e) => toggleMimePreset(index, [mime], (e.target as HTMLInputElement).checked)"
            />
            <span>{{ mime }}</span>
          </label>
          <p v-if="rule.args.some((m) => !isMimeAllowedOnSite(m))" class="small text-warning mb-0">
            {{ t('validation.mime_not_allowed_site', 'not allowed on this site') }}:
            {{ rule.args.filter((m) => !isMimeAllowedOnSite(m)).join(', ') }}
          </p>
        </div>

        <!-- matches / regex -->
        <div v-else-if="rule.name === 'matches' || rule.name === 'regex'" class="rule-stack">
          <label class="rule-inline-field">
            <span>{{ t('validation.preset', 'Preset') }}</span>
            <select
              data-validation-pattern-preset="true"
              :value="[...REGEX_PRESETS, ...sitePatternPresets].some((p) => p.pattern === rule.args[0]) ? rule.args[0] : ''"
              @change="(e) => {
                const v = (e.target as HTMLSelectElement).value;
                if (v) updateRuleArg(index, 0, v);
              }"
            >
              <option value="">{{ t('validation.preset_custom', 'Custom pattern...') }}</option>
              <optgroup v-if="sitePatternPresets.length > 0" :label="t('validation.preset_site', 'Site presets')">
                <option v-for="preset in sitePatternPresets" :key="'site-' + preset.id" :value="preset.pattern">
                  {{ preset.label }}
                </option>
              </optgroup>
              <option v-for="preset in REGEX_PRESETS" :key="preset.label" :value="preset.pattern">
                {{ preset.label }}
              </option>
            </select>
          </label>
          <label v-if="!simpleMode" class="rule-inline-field">
            <span>Pattern</span>
            <input
              type="text"
              :value="rule.args[0] ?? ''"
              placeholder="/^[A-Z0-9-]+$/"
              @input="(e) => updateRuleArg(index, 0, (e.target as HTMLInputElement).value)"
            />
          </label>
        </div>

        <p v-else class="rule-hint">
          {{ ALL_RULE_DEFINITIONS.find((d) => d.name === rule.name)?.description ?? 'Active validation rule.' }}
        </p>
      </div>
    </div>

    <!-- Add Rule Picker -->
    <div v-if="availableRuleChoices.length > 0" class="rule-add-bar">
      <select
        v-model="selectedRuleToAdd"
        :aria-label="t('validation.add_rule', 'Choose a validation rule to add')"
        data-validation-rule-select="true"
      >
        <option value="">+ {{ t('validation.add_rule', 'Add validation rule...') }}</option>
        <option v-for="choice in availableRuleChoices" :key="choice.name" :value="choice.name">
          {{ choice.label }}
        </option>
      </select>
      <button
        type="button"
        class="btn btn-default btn-sm"
        data-validation-rule-add="true"
        :disabled="!selectedRuleToAdd"
        @click="addSelectedRule"
      >
        {{ t('common.add', 'Add') }}
      </button>
    </div>

    <!-- Power-User Advanced Raw Disclosure -->
    <details v-if="!simpleMode" class="advanced-disclosure">
      <summary>Advanced: Raw validation string</summary>
      <label>
        <span>FormKit validation expression</span>
        <input
          v-model="node.validation"
          type="text"
          placeholder="e.g. required|email|length:5,120"
          @input="emit('changed')"
        />
      </label>
    </details>
  </div>
</template>
