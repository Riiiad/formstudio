<script setup lang="ts">
import { computed, inject, ref } from 'vue';
import { t } from '../utils/i18n';
import { DRAWER_KEY } from '../utils/typo3Ui';
import {
  appendQueryParams,
  buildSubmissionEntries,
  formatFileSize,
  pageModuleUrl,
  type SubmissionEntry,
  type SubmissionFile,
} from '../utils/submissionLabels';
import type { SubmissionRecord } from './SubmissionsManager.vue';

const props = defineProps<{
  submission: SubmissionRecord;
  labels: Record<string, string>;
  pageModuleUrlTemplate: string;
  fileDownloadEndpoint?: string;
  exportEndpoint?: string;
  canDownloadFiles?: boolean;
  canExport?: boolean;
  zipExportAvailable?: boolean;
  /** Runs the confirm + delete flow; resolves true when the submission was erased. */
  onDelete?: (uid: number) => Promise<boolean>;
}>();

const drawer = inject(DRAWER_KEY, null);
const deleting = ref(false);

const entries = computed<SubmissionEntry[]>(() =>
  buildSubmissionEntries(props.submission.payload ?? {}, props.submission.flatFields ?? {}, props.labels),
);
const pageUrl = computed(() => pageModuleUrl(props.pageModuleUrlTemplate, props.submission.pid));

function formatTimestamp(ts: number): string {
  return ts && ts > 0 ? new Date(ts * 1000).toLocaleString() : '—';
}

function canDownloadFile(file: SubmissionFile): boolean {
  return (
    props.canDownloadFiles !== false &&
    Boolean(props.fileDownloadEndpoint) &&
    typeof file.fileUid === 'number' &&
    file.fileUid > 0
  );
}

function fileDownloadUrl(fieldPath: string, fileUid: number): string {
  return appendQueryParams(props.fileDownloadEndpoint ?? '', {
    submission: props.submission.uid,
    field: fieldPath,
    file: fileUid,
  });
}

function exportUrl(format: 'json' | 'csv' | 'zip'): string {
  return appendQueryParams(props.exportEndpoint ?? '', {
    uid: props.submission.uid,
    format,
  });
}

async function remove(): Promise<void> {
  if (!props.onDelete) return;
  deleting.value = true;
  try {
    if (await props.onDelete(props.submission.uid)) {
      drawer?.close();
    }
  } finally {
    deleting.value = false;
  }
}
</script>

<template>
  <div class="fk-d-submission">
    <h3>{{ t('drawer.details', 'Details') }}</h3>
    <dl class="fk-d-meta" data-drawer-meta="true">
      <dt>{{ t('drawer.submission_uid', 'Submission') }}</dt>
      <dd>#{{ submission.uid }}</dd>
      <dt>{{ t('drawer.form', 'Form') }}</dt>
      <dd>{{ submission.formTitle }} <code>#{{ submission.formUid }}</code></dd>
      <dt>{{ t('drawer.submitted', 'Submitted') }}</dt>
      <dd>{{ formatTimestamp(submission.crdate) }}</dd>
      <dt>{{ t('drawer.storage_page', 'Storage page') }}</dt>
      <dd>
        <a v-if="pageUrl" :href="pageUrl" target="_top" data-drawer-page-link="true">PID {{ submission.pid }}</a>
        <code v-else>PID {{ submission.pid }}</code>
      </dd>
      <dt>{{ t('drawer.retention', 'GDPR retention') }}</dt>
      <dd>{{ submission.retentionTtl > 0 ? formatTimestamp(submission.retentionTtl) : t('drawer.no_ttl', 'No TTL') }}</dd>
      <dt>{{ t('drawer.security', 'Security') }}</dt>
      <dd>{{ submission.encrypted ? t('submissions.encrypted', 'AES-256-GCM') : t('submissions.plaintext', 'Plaintext') }}</dd>
    </dl>

    <h3>{{ t('drawer.submitted_data', 'Submitted data') }}</h3>
    <div v-if="entries.length === 0" class="fk-d-muted">{{ t('drawer.no_data', 'This submission has no stored values.') }}</div>
    <div v-else class="fk-d-fields submission-detail-grid" data-drawer-fields="true">
      <template v-for="entry in entries" :key="entry.path">
        <div v-if="entry.kind === 'group'" class="fk-d-row is-group" :style="{ paddingInlineStart: `${0.7 + entry.depth * 1}rem` }">
          {{ entry.label ?? entry.key }}
          <code v-if="entry.label && entry.label !== entry.key">{{ entry.key }}</code>
        </div>
        <div v-else class="fk-d-row" :style="{ paddingInlineStart: `${0.7 + entry.depth * 1}rem` }">
          <div class="fk-d-key">
            <span>{{ entry.label ?? entry.key }}</span>
            <code v-if="entry.label">{{ entry.key }}</code>
          </div>
          <div v-if="entry.kind === 'files'" class="fk-d-value">
            <ul class="fk-d-files">
              <li v-for="(file, i) in entry.files" :key="i">
                <a
                  v-if="canDownloadFile(file)"
                  :href="fileDownloadUrl(entry.path, file.fileUid ?? 0)"
                  target="_blank"
                  rel="noopener"
                  download
                  data-drawer-file-link="true"
                >{{ file.name }}</a>
                <span v-else>{{ file.name }}</span>
                <small>
                  <template v-if="file.mime || formatFileSize(file.size)">{{ [file.mime, formatFileSize(file.size)].filter(Boolean).join(', ') }}</template>
                  <template v-if="!canDownloadFile(file)">
                    <template v-if="file.mime || formatFileSize(file.size)"> · </template>{{
                      canDownloadFiles === false
                        ? t('drawer.file_no_permission', 'file download requires permission')
                        : t('drawer.file_unavailable', 'file not available for download')
                    }}
                  </template>
                </small>
              </li>
            </ul>
          </div>
          <div v-else class="fk-d-value" :class="{ 'fk-d-empty': !entry.value }">{{ entry.value || '—' }}</div>
        </div>
      </template>
    </div>

    <div class="fk-d-actions">
      <template v-if="canExport !== false && exportEndpoint">
        <a :href="exportUrl('json')" class="btn btn-default" download data-drawer-action="export-json">
          {{ t('drawer.export_json', 'Export JSON') }}
        </a>
        <a :href="exportUrl('csv')" class="btn btn-default" download data-drawer-action="export-csv">
          {{ t('drawer.export_csv', 'Export CSV') }}
        </a>
        <a
          v-if="zipExportAvailable && canDownloadFiles !== false"
          :href="exportUrl('zip')"
          class="btn btn-default"
          download
          data-drawer-action="export-zip"
        >
          {{ t('drawer.export_zip', 'Export ZIP') }}
        </a>
      </template>
      <button v-if="onDelete" type="button" class="btn btn-danger" :disabled="deleting" data-drawer-action="delete" @click="remove">
        {{ t('submissions.delete_row', 'Delete submission #%s', submission.uid) }}
      </button>
      <button type="button" class="btn btn-default" @click="drawer?.close()">{{ t('common.close', 'Close') }}</button>
    </div>
  </div>
</template>
