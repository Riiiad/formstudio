<script setup lang="ts">
import { computed } from 'vue';
import { useSchemaStore, type CustomFinisherMetadata, type FinisherItem } from '../stores/schemaStore';
import { collectAvailableFields, type SelectableField } from '../utils/schemaFields';
import { t } from '../utils/i18n';
import RichTextEditor from './RichTextEditor.vue';

const props = withDefaults(
  defineProps<{
    customFinishers?: CustomFinisherMetadata[];
    canManageWebhooks?: boolean;
  }>(),
  {
    canManageWebhooks: true,
  }
);

function isWebhookLocked(fin: FinisherItem): boolean {
  return fin.type === 'webhook' && !props.canManageWebhooks;
}

const store = useSchemaStore();

const emit = defineEmits<{
  (e: 'pickFolder', finisherIndex: number): void;
  (e: 'pickRedirectPage', finisherIndex: number): void;
  (e: 'pickDownloadFile', finisherIndex: number): void;
}>();

const availableFields = computed<SelectableField[]>(() =>
  collectAvailableFields(store.activeSchema)
);

function findCustomMeta(type: string): CustomFinisherMetadata | undefined {
  return (props.customFinishers ?? []).find((m) => m.type === type);
}

function addCustomFinisher(meta: CustomFinisherMetadata) {
  const entry: Record<string, unknown> = { type: meta.type, condition: '' };
  for (const field of meta.fields ?? []) {
    entry[field.name] = field.default ?? (field.type === 'checkbox' ? false : '');
  }
  store.finishers.push(entry as { type: string });
}

function addFinisher(type: 'email' | 'database' | 'webhook' | 'redirect' | 'download') {
  if (type === 'webhook' && !props.canManageWebhooks) {
    return;
  }
  if (type === 'email') {
    store.finishers.push({
      type: 'email',
      recipientAddress: 'info@example.org',
      senderAddress: 'noreply@example.org',
      senderName: '',
      replyToAddress: '',
      ccAddress: '',
      bccAddress: '',
      subject: `Submission: ${store.title}`,
      attachUploads: true,
      condition: '',
    });
  } else if (type === 'database') {
    store.finishers.push({
      type: 'database',
      retentionDays: 30,
      storagePid: '',
      encryptPayload: false,
      disableIpLog: false,
      condition: '',
    });
  } else if (type === 'webhook') {
    store.finishers.push({
      type: 'webhook',
      url: 'https://api.example.org/webhook',
      secret: '',
      timeout: 10,
      maxRetries: 2,
      customHeaders: '',
      condition: '',
    });
  } else if (type === 'redirect') {
    store.finishers.push({
      type: 'redirect',
      target: 't3://page?uid=1',
      condition: '',
    });
  } else if (type === 'download') {
    store.finishers.push({
      type: 'download',
      fileUrl: '',
      fileName: '',
      buttonLabel: 'Download PDF',
      messageHtml: '',
      autoDownload: false,
      condition: '',
    });
  }
}

function applyQuickCondition(fin: FinisherItem, fieldPath: string, optionValue?: string) {
  if (!fieldPath) {
    fin.condition = '';
    return;
  }
  if (optionValue !== undefined && optionValue !== '') {
    const escaped = optionValue.replace(/'/g, "\\'");
    fin.condition = `$value.${fieldPath} == '${escaped}'`;
  } else {
    fin.condition = `$value.${fieldPath}`;
  }
}

function moveFinisher(index: number, direction: -1 | 1) {
  const target = index + direction;
  if (target < 0 || target >= store.finishers.length) return;
  const [moved] = store.finishers.splice(index, 1);
  store.finishers.splice(target, 0, moved);
}
</script>

<template>
  <section class="finishers-workspace" :aria-label="t('finishers.title', 'Form Finishers Configuration')">
    <div class="finishers-workspace-toolbar">
      <div>
        <h3>{{ t('finishers.title', 'Finishers Pipeline') }} ({{ store.finishers.length }})</h3>
        <p class="formstudio-pane-hint mb-0">
          Finishers execute sequentially after Zero-Trust server-side validation succeeds.
        </p>
      </div>
      <div class="finisher-add-buttons">
        <button type="button" class="btn btn-default" @click="addFinisher('email')">+ {{ t('finishers.email', 'Email') }}</button>
        <button type="button" class="btn btn-default" @click="addFinisher('database')">+ {{ t('finishers.database', 'Database Storage') }}</button>
        <button v-if="props.canManageWebhooks" type="button" class="btn btn-default" @click="addFinisher('webhook')">+ {{ t('finishers.webhook', 'Webhook') }}</button>
        <button type="button" class="btn btn-default" @click="addFinisher('redirect')">+ {{ t('finishers.redirect', 'Redirect') }}</button>
        <button type="button" class="btn btn-default" @click="addFinisher('download')">+ {{ t('finishers.download', 'File Download') }}</button>
        <button
          v-for="meta in props.customFinishers ?? []"
          :key="meta.type"
          type="button"
          class="btn btn-default"
          :title="meta.description || meta.label"
          @click="addCustomFinisher(meta)"
        >
          + {{ meta.label }}
        </button>
      </div>
    </div>

    <div v-if="store.finishers.length === 0" class="submissions-empty">
      {{ t('finishers.empty', 'No finishers configured yet. Add an Email, Database Storage, Webhook, or Redirect finisher above.') }}
    </div>

    <div v-else class="finishers-grid">
      <div
        v-for="(fin, idx) in store.finishers"
        :key="idx"
        class="finisher-card"
      >
        <div class="finisher-card-header">
          <div class="finisher-card-title">
            <span class="node-type-pill">#{{ idx + 1 }}</span>
            <strong>{{ fin.type.toUpperCase() }} Finisher</strong>
          </div>
          <div class="finisher-card-actions">
            <button
              type="button"
              :disabled="idx === 0"
              title="Move up"
              @click="moveFinisher(idx, -1)"
            >
              &uarr;
            </button>
            <button
              type="button"
              :disabled="idx === store.finishers.length - 1"
              title="Move down"
              @click="moveFinisher(idx, 1)"
            >
              &darr;
            </button>
            <button v-if="!isWebhookLocked(fin)" type="button" class="btn-finisher-remove" @click="store.finishers.splice(idx, 1)">
              {{ t('common.delete', 'Remove') }}
            </button>
          </div>
        </div>

        <template v-if="fin.type === 'email'">
          <label>
            <span>Recipient Email (supports {field_name})</span>
            <input v-model="fin.recipientAddress" type="text" placeholder="admin@example.org or {email_address}" />
          </label>
          <div class="finisher-row-2col">
            <label>
              <span>Sender Email</span>
              <input v-model="fin.senderAddress" type="email" />
            </label>
            <label>
              <span>Sender Name (optional)</span>
              <input v-model="fin.senderName" type="text" placeholder="Website Forms" />
            </label>
          </div>
          <label>
            <span>Reply-To Email (supports {email_address})</span>
            <input v-model="fin.replyToAddress" type="text" placeholder="{email_address}" />
          </label>
          <div class="finisher-row-2col">
            <label>
              <span>CC (optional, comma-separated)</span>
              <input v-model="fin.ccAddress" type="text" placeholder="cc@example.org" />
            </label>
            <label>
              <span>BCC (optional, comma-separated)</span>
              <input v-model="fin.bccAddress" type="text" placeholder="bcc@example.org" />
            </label>
          </div>
          <label>
            <span>{{ t('finishers.subject', 'Subject') }} (supports {field_name}, {form_title}, {page_title})</span>
            <input v-model="fin.subject" type="text" />
          </label>
          <label class="finisher-checkbox-row">
            <input
              type="checkbox"
              :checked="fin.attachUploads !== false"
              @change="(e) => (fin.attachUploads = (e.target as HTMLInputElement).checked)"
            />
            <span>Attach Uploaded Files to Email</span>
          </label>
        </template>

        <template v-else-if="fin.type === 'database'">
          <label>
            <span>Storage Folder / Page (PID or t3://page?uid=...)</span>
            <div class="input-with-action">
              <input
                v-model="fin.storagePid"
                type="text"
                placeholder="Empty = Page where form is placed"
              />
              <button type="button" @click="emit('pickFolder', idx)">
                Pick Folder
              </button>
            </div>
          </label>
          <label>
            <span>GDPR Retention TTL (Days)</span>
            <input v-model.number="fin.retentionDays" type="number" min="1" max="3650" />
          </label>
          <label class="finisher-checkbox-row">
            <input
              type="checkbox"
              :checked="Boolean(fin.encryptPayload)"
              @change="(e) => (fin.encryptPayload = (e.target as HTMLInputElement).checked)"
            />
            <span>Encrypt Payload at Rest (AES-256-GCM)</span>
          </label>
          <label class="finisher-checkbox-row">
            <input
              type="checkbox"
              :checked="Boolean(fin.disableIpLog)"
              @change="(e) => (fin.disableIpLog = (e.target as HTMLInputElement).checked)"
            />
            <span>Disable IP Logging (GDPR strict mode)</span>
          </label>
        </template>

        <template v-else-if="fin.type === 'webhook'">
          <p v-if="!props.canManageWebhooks" class="formstudio-pane-hint" data-webhook-readonly-hint="true">
            {{ t('finishers.webhook_readonly', 'Webhook finishers can only be changed by users with webhook permission.') }}
          </p>
          <label>
            <span>Webhook URL</span>
            <input v-model="fin.url" type="url" :disabled="!props.canManageWebhooks" />
          </label>
          <label>
            <span>HMAC Signing Secret</span>
            <input v-model="fin.secret" type="text" :disabled="!props.canManageWebhooks" />
          </label>
          <div class="finisher-row-2col">
            <label>
              <span>Timeout (sec)</span>
              <input v-model.number="fin.timeout" type="number" min="1" max="30" :disabled="!props.canManageWebhooks" />
            </label>
            <label>
              <span>Max Retries</span>
              <input v-model.number="fin.maxRetries" type="number" min="0" max="5" :disabled="!props.canManageWebhooks" />
            </label>
          </div>
          <label>
            <span>Custom Headers (JSON object)</span>
            <input v-model="fin.customHeaders" type="text" placeholder='{"X-Api-Key": "..."}' :disabled="!props.canManageWebhooks" />
          </label>
        </template>

        <template v-else-if="fin.type === 'redirect'">
          <label>
            <span>Target TypoLink (t3://page?uid=...)</span>
            <div class="input-with-action">
              <input v-model="fin.target" type="text" />
              <button type="button" @click="emit('pickRedirectPage', idx)">
                Pick Page
              </button>
            </div>
          </label>
        </template>

        <template v-else-if="fin.type === 'download'">
          <label>
            <span>Download File (t3://file?uid=... or /fileadmin/...)</span>
            <div class="input-with-action">
              <input
                v-model="fin.fileUrl"
                type="text"
                placeholder="t3://file?uid=12 or /fileadmin/checklist.pdf"
              />
              <button type="button" @click="emit('pickDownloadFile', idx)">
                Pick File
              </button>
            </div>
          </label>
          <div class="finisher-row-2col">
            <label>
              <span>{{ t('finishers.button_label', 'Download Button Label') }}</span>
              <input
                v-model="fin.buttonLabel"
                type="text"
                placeholder="Download Checklist (PDF)"
              />
            </label>
            <label>
              <span>Custom Filename (optional)</span>
              <input
                v-model="fin.fileName"
                type="text"
                placeholder="Checkliste-Trockenfutter.pdf"
              />
            </label>
          </div>
          <div class="formkit-rte-field">
            <span>{{ t('finishers.message_html', 'Confirmation Message HTML (optional, supports {field_name})') }}</span>
            <RichTextEditor
              mode="block"
              :model-value="typeof fin.messageHtml === 'string' ? fin.messageHtml : ''"
              :aria-label="t('finishers.message_html', 'Confirmation Message HTML (optional, supports {field_name})')"
              @update:model-value="(v: string) => (fin.messageHtml = v)"
            />
          </div>
          <label class="finisher-checkbox-row">
            <input
              type="checkbox"
              :checked="Boolean(fin.autoDownload)"
              @change="(e) => (fin.autoDownload = (e.target as HTMLInputElement).checked)"
            />
            <span>Auto-start file download immediately after submit</span>
          </label>
        </template>

        <template v-else-if="findCustomMeta(fin.type)">
          <p v-if="findCustomMeta(fin.type)?.description" class="formstudio-pane-hint">
            {{ findCustomMeta(fin.type)?.description }}
          </p>
          <template v-for="field in findCustomMeta(fin.type)?.fields ?? []" :key="field.name">
            <label v-if="field.type === 'checkbox'" class="finisher-checkbox-row">
              <input
                type="checkbox"
                :checked="Boolean(fin[field.name])"
                @change="(e) => (fin[field.name] = (e.target as HTMLInputElement).checked)"
              />
              <span>{{ field.label }}</span>
            </label>
            <label v-else>
              <span>{{ field.label }}</span>
              <input
                v-if="field.type === 'number'"
                :value="fin[field.name] ?? ''"
                type="number"
                :placeholder="field.placeholder ?? ''"
                @input="(e) => (fin[field.name] = Number((e.target as HTMLInputElement).value))"
              />
              <input
                v-else
                :value="String(fin[field.name] ?? '')"
                :type="field.type"
                :placeholder="field.placeholder ?? ''"
                @input="(e) => (fin[field.name] = (e.target as HTMLInputElement).value)"
              />
            </label>
          </template>
        </template>

        <div class="finisher-condition-box">
          <label>
            <span>Run Condition (optional — runs always when empty)</span>
            <input
              v-model="fin.condition"
              type="text"
              placeholder="e.g. $value.product_area == 'trockenfutter'"
              :disabled="isWebhookLocked(fin)"
            />
          </label>
          <div v-if="availableFields.length > 0" class="finisher-condition-presets">
            <span class="formstudio-pane-hint">Quick insert:</span>
            <select
              class="finisher-condition-select"
              aria-label="Insert field condition"
              :disabled="isWebhookLocked(fin)"
              @change="(e) => {
                const raw = (e.target as HTMLSelectElement).value;
                if (!raw) return;
                const [fPath, optVal] = raw.split('::');
                applyQuickCondition(fin, fPath, optVal);
                (e.target as HTMLSelectElement).value = '';
              }"
            >
              <option value="">+ Choose field / option...</option>
              <template v-for="field in availableFields" :key="field.path">
                <option v-if="field.options.length === 0" :value="`${field.path}::`">
                  {{ field.label }} is not empty
                </option>
                <option
                  v-for="opt in field.options"
                  :key="`${field.path}_${opt.value}`"
                  :value="`${field.path}::${opt.value}`"
                >
                  {{ field.label }} = {{ opt.label }}
                </option>
              </template>
            </select>
            <button
              v-if="fin.condition && !isWebhookLocked(fin)"
              type="button"
              class="btn-finisher-clear-cond"
              @click="fin.condition = ''"
            >
              Clear
            </button>
          </div>
        </div>
      </div>
    </div>
  </section>
</template>
