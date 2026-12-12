<script setup lang="ts">
import { computed, inject, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { t } from '../utils/i18n';
import { confirmDialog, notify, openDrawer } from '../utils/typo3Ui';
import { BUILDER_CONFIG_KEY, parsePageModuleUrlTemplate } from '../utils/builderConfig';
import { buildLabelMap, schemaOfForm } from '../utils/submissionLabels';
import SubmissionDrawer from './SubmissionDrawer.vue';

export interface SubmissionRecord {
  uid: number;
  pid: number;
  formUid: number;
  formTitle: string;
  crdate: number;
  retentionTtl: number;
  encrypted: boolean;
  payload: Record<string, unknown>;
  flatFields: Record<string, string>;
}

const props = defineProps<{
  ajaxEndpoints: Record<string, string>;
  forms: Array<Record<string, unknown>>;
  defaultFormUid?: number;
  /** Preselects a form (e.g. when coming from the form drawer). */
  initialFormUid?: number;
  permissions?: Partial<Record<string, boolean>>;
}>();

const canDeleteSubmissions = computed(() => props.permissions?.submissions_delete !== false);
const canExportSubmissions = computed(() => props.permissions?.submissions_export !== false);
const canDownloadFiles = computed(() => props.permissions?.submissions_files !== false);

const builderConfig = inject(BUILDER_CONFIG_KEY, {} as Record<string, unknown>);
const pageModuleUrlTemplate = parsePageModuleUrlTemplate(builderConfig.pageModuleUrlTemplate);
const zipExportAvailable = computed(() => Boolean(builderConfig?.zipExportAvailable));

const selectedFormUid = ref<number>(props.initialFormUid ?? 0);
const searchQuery = ref<string>('');
const dateFrom = ref<string>('');
const dateTo = ref<string>('');
const perPage = ref<number>(25);
const page = ref<number>(1);
const total = ref<number>(0);
const pages = ref<number>(1);
const truncated = ref<boolean>(false);
const submissions = ref<SubmissionRecord[]>([]);
const loading = ref<boolean>(false);
const deleting = ref<boolean>(false);
const statusMessage = ref<string>('');
const tableWrap = ref<HTMLElement | null>(null);
const toolbarEl = ref<HTMLElement | null>(null);
const rootEl = ref<HTMLElement | null>(null);
let toolbarObserver: ResizeObserver | undefined;
const selectedUids = ref<number[]>([]);
const headerCheckbox = ref<HTMLInputElement | null>(null);

const dateRangeInvalid = computed(
  () => dateFrom.value !== '' && dateTo.value !== '' && dateFrom.value > dateTo.value,
);

const exportCsvUrl = computed(() => buildExportUrl('csv'));
const exportJsonUrl = computed(() => buildExportUrl('json'));

const rangeStart = computed(() => (total.value === 0 ? 0 : (page.value - 1) * perPage.value + 1));
const rangeEnd = computed(() => Math.min(total.value, (page.value - 1) * perPage.value + submissions.value.length));

const allOnPageSelected = computed(
  () => submissions.value.length > 0 && submissions.value.every((s) => selectedUids.value.includes(s.uid)),
);
const someOnPageSelected = computed(() => selectedUids.value.length > 0 && !allOnPageSelected.value);

const pageItems = computed<Array<number | 'gap-start' | 'gap-end'>>(() => {
  const last = pages.value;
  const items: Array<number | 'gap-start' | 'gap-end'> = [];
  const from = Math.max(2, page.value - 2);
  const to = Math.min(last - 1, page.value + 2);
  items.push(1);
  if (from > 2) items.push('gap-start');
  for (let n = from; n <= to; n++) items.push(n);
  if (to < last - 1) items.push('gap-end');
  if (last > 1) items.push(last);
  return items;
});

function applyFilterParams(url: URL): void {
  if (selectedFormUid.value > 0) {
    url.searchParams.set('formUid', String(selectedFormUid.value));
  }
  if (searchQuery.value.trim() !== '') {
    url.searchParams.set('search', searchQuery.value.trim());
  }
  if (dateFrom.value !== '') url.searchParams.set('dateFrom', dateFrom.value);
  if (dateTo.value !== '') url.searchParams.set('dateTo', dateTo.value);
}

function buildExportUrl(format: 'csv' | 'json'): string {
  const base = props.ajaxEndpoints.submissionsExport;
  if (!base) return '#';
  const url = new URL(base, window.location.origin);
  url.searchParams.set('format', format);
  applyFilterParams(url);
  return url.toString();
}

function onExportClick(): void {
  notify.info(t('submissions.export_started', 'Export started'));
}

async function fetchSubmissions() {
  const endpoint = props.ajaxEndpoints.submissionsList;
  if (!endpoint) {
    statusMessage.value = t('submissions.endpoint_missing', 'Submissions list endpoint is not configured.');
    return;
  }
  if (dateRangeInvalid.value) {
    statusMessage.value = t('submissions.date_invalid', 'The "from" date must not be after the "to" date.');
    return;
  }

  loading.value = true;
  statusMessage.value = '';
  try {
    const url = new URL(endpoint, window.location.origin);
    applyFilterParams(url);
    url.searchParams.set('page', String(page.value));
    url.searchParams.set('perPage', String(perPage.value));

    const res = await fetch(url.toString());
    const data = await res.json();
    if (!res.ok) {
      statusMessage.value = data.error ?? t('submissions.load_failed', 'Failed to load submissions.');
      return;
    }
    submissions.value = Array.isArray(data.submissions) ? data.submissions : [];
    total.value = Number(data.total ?? submissions.value.length);
    pages.value = Math.max(1, Number(data.pages ?? 1));
    truncated.value = data.truncated === true;
    if (page.value > pages.value) {
      page.value = pages.value; // page watcher refetches
    }
  } catch (err) {
    statusMessage.value = t('submissions.load_error', 'Error loading submissions: %s', String(err));
  } finally {
    loading.value = false;
  }
}

async function postDelete(body: Record<string, unknown>): Promise<Record<string, any> | null> {
  const endpoint = props.ajaxEndpoints.submissionsDelete;
  if (!endpoint) return null;
  try {
    const res = await fetch(new URL(endpoint, window.location.origin).toString(), {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
    });
    const data = await res.json();
    if (!res.ok) {
      notify.error(t('submissions.delete_failed', 'Deletion failed'), String(data.error ?? res.status));
      return null;
    }
    return data;
  } catch (err) {
    notify.error(t('submissions.delete_failed', 'Deletion failed'), String(err));
    return null;
  }
}

async function afterDelete(): Promise<void> {
  selectedUids.value = [];
  await fetchSubmissions();
}

async function deleteSubmission(uid: number): Promise<boolean> {
  if (!canDeleteSubmissions.value) return false;
  const ok = await confirmDialog(
    t('submissions.delete_title', 'Delete submission'),
    t(
      'submissions.delete_confirm',
      'Permanently erase submission #%s including uploaded files (GDPR)? This cannot be undone.',
      uid,
    ),
    { severity: 'error', okLabel: t('common.delete', 'Delete') },
  );
  if (!ok) return false;
  deleting.value = true;
  try {
    const data = await postDelete({ uid });
    if (!data) return false;
    if (data.deleted) {
      notify.success(t('submissions.deleted_one', 'Submission #%s permanently erased (GDPR).', uid));
      statusMessage.value = t('submissions.deleted_one', 'Submission #%s permanently erased (GDPR).', uid);
      await afterDelete();
      return true;
    }
    notify.error(t('submissions.delete_failed', 'Deletion failed'), t('submissions.delete_one_failed', 'Could not delete submission #%s.', uid));
    return false;
  } finally {
    deleting.value = false;
  }
}

async function deleteSelected() {
  if (!canDeleteSubmissions.value) return;
  const uids = [...selectedUids.value];
  if (uids.length === 0) return;
  const ok = await confirmDialog(
    t('submissions.bulk_delete_title', 'Delete selected submissions'),
    t(
      'submissions.bulk_delete_confirm',
      'Permanently erase %s submission(s) including uploaded files? This is a GDPR erasure and cannot be undone.',
      uids.length,
    ),
    { severity: 'error', okLabel: t('common.delete', 'Delete') },
  );
  if (!ok) return;
  deleting.value = true;
  try {
    const data = await postDelete({ uids });
    if (!data) return;
    const count = Number(data.deletedCount ?? 0);
    notify.success(t('submissions.bulk_deleted', '%s submission(s) permanently erased.', count));
    statusMessage.value = t('submissions.bulk_deleted', '%s submission(s) permanently erased.', count);
    const failed: number[] = Array.isArray(data.failed) ? data.failed : [];
    if (failed.length > 0) {
      notify.warning(
        t('submissions.bulk_failed', 'Some submissions could not be deleted'),
        t('submissions.bulk_failed_uids', 'UIDs: %s', failed.join(', ')),
      );
    }
    await afterDelete();
  } finally {
    deleting.value = false;
  }
}

function toggleRow(uid: number, checked: boolean) {
  const set = new Set(selectedUids.value);
  if (checked) set.add(uid);
  else set.delete(uid);
  selectedUids.value = [...set];
}

function toggleAll(checked: boolean) {
  selectedUids.value = checked ? submissions.value.map((s) => s.uid) : [];
}

function goToPage(n: number) {
  if (n < 1 || n > pages.value || n === page.value) return;
  page.value = n;
}

function formatTimestamp(ts: number): string {
  if (!ts || ts <= 0) return '—';
  return new Date(ts * 1000).toLocaleString();
}

const labelMaps = computed<Map<number, Record<string, string>>>(() => {
  const map = new Map<number, Record<string, string>>();
  for (const f of props.forms) {
    map.set(Number(f.uid), buildLabelMap(schemaOfForm(f)));
  }
  return map;
});

function openDetails(item: SubmissionRecord, event: Event): void {
  void openDrawer({
    title: t('drawer.submission_title', 'Submission #%s', item.uid),
    component: SubmissionDrawer,
    props: {
      submission: item,
      labels: labelMaps.value.get(item.formUid) ?? {},
      pageModuleUrlTemplate,
      fileDownloadEndpoint: props.ajaxEndpoints.submissionFile ?? '',
      exportEndpoint: props.ajaxEndpoints.submissionExport ?? '',
      canDownloadFiles: canDownloadFiles.value,
      canExport: canExportSubmissions.value,
      zipExportAvailable: zipExportAvailable.value,
      onDelete: canDeleteSubmissions.value ? deleteSubmission : undefined,
    },
    trigger: event.currentTarget as HTMLElement,
    focusFallback: () => tableWrap.value?.querySelector<HTMLElement>('.btn-submission-action') ?? rootEl.value,
    resizeIdentifier: 'formkitSubmission',
  });
}

function previewFieldEntries(flatFields: Record<string, string>): Array<[string, string]> {
  return Object.entries(flatFields)
    .slice(0, 2)
    .map(([key, value]) => [key.split('.').pop() ?? key, value] as [string, string]);
}

let searchTimer: ReturnType<typeof setTimeout> | undefined;

// Any filter change resets to page 1 (a page change alone does not).
watch([selectedFormUid, dateFrom, dateTo, perPage], () => {
  selectedUids.value = [];
  if (page.value !== 1) {
    page.value = 1; // triggers the page watcher
  } else {
    fetchSubmissions();
  }
});

watch(searchQuery, () => {
  clearTimeout(searchTimer);
  searchTimer = setTimeout(() => {
    selectedUids.value = [];
    if (page.value !== 1) page.value = 1;
    else fetchSubmissions();
  }, 300);
});

watch(page, () => {
  selectedUids.value = [];
  fetchSubmissions();
});

watch([allOnPageSelected, someOnPageSelected], () => {
  if (headerCheckbox.value) headerCheckbox.value.indeterminate = someOnPageSelected.value;
});

onMounted(() => {
  fetchSubmissions();
  // The table header sticks below the (sticky) toolbar, whose height changes when the filters wrap.
  if (toolbarEl.value && rootEl.value && typeof ResizeObserver !== 'undefined') {
    toolbarObserver = new ResizeObserver(() => {
      rootEl.value?.style.setProperty('--fk-toolbar-h', `${toolbarEl.value?.offsetHeight ?? 0}px`);
    });
    toolbarObserver.observe(toolbarEl.value);
  }
});

onBeforeUnmount(() => {
  clearTimeout(searchTimer);
  toolbarObserver?.disconnect();
});
</script>

<template>
  <section ref="rootEl" class="submissions-manager" :aria-label="t('submissions.title', 'Form Submissions Manager')">
    <div ref="toolbarEl" class="submissions-toolbar">
      <div class="submissions-filters">
        <label class="submissions-filter-field">
          <span>{{ t('submissions.form', 'Form') }}</span>
          <select v-model.number="selectedFormUid" class="form-select form-control">
            <option :value="0">{{ t('submissions.all_forms', 'All Forms') }} ({{ forms.length }})</option>
            <option v-for="f in forms" :key="String(f.uid)" :value="Number(f.uid)">
              #{{ f.uid }} - {{ f.title }}
            </option>
          </select>
        </label>

        <label class="submissions-filter-field">
          <span>{{ t('common.search', 'Search') }}</span>
          <input
            v-model="searchQuery"
            type="search"
            class="form-control"
            :placeholder="t('submissions.search_placeholder', 'Filter by name, email, field...')"
          />
        </label>

        <label class="submissions-filter-field">
          <span>{{ t('submissions.date_from', 'From') }}</span>
          <input v-model="dateFrom" type="date" class="form-control" :max="dateTo || undefined" :aria-invalid="dateRangeInvalid" />
        </label>

        <label class="submissions-filter-field">
          <span>{{ t('submissions.date_to', 'To') }}</span>
          <input v-model="dateTo" type="date" class="form-control" :min="dateFrom || undefined" :aria-invalid="dateRangeInvalid" />
        </label>

        <label class="submissions-filter-field">
          <span>{{ t('submissions.per_page', 'Per page') }}</span>
          <select v-model.number="perPage" class="form-select form-control">
            <option :value="25">25</option>
            <option :value="50">50</option>
            <option :value="100">100</option>
          </select>
        </label>

        <button type="button" class="btn btn-default" :disabled="loading" @click="fetchSubmissions">
          {{ loading ? t('common.loading', 'Loading...') : t('submissions.refresh', 'Refresh') }}
        </button>
      </div>

      <div v-if="canDeleteSubmissions || canExportSubmissions" class="submissions-exports">
        <button
          v-if="canDeleteSubmissions"
          type="button"
          class="btn btn-danger"
          :disabled="selectedUids.length === 0 || deleting"
          :aria-busy="deleting"
          @click="deleteSelected"
        >
          {{ t('submissions.delete_selected', 'Delete selected (%s)', selectedUids.length) }}
        </button>
        <a v-if="canExportSubmissions" :href="exportCsvUrl" class="btn btn-default" download @click="onExportClick">
          {{ t('submissions.export_csv', 'Export CSV') }}
        </a>
        <a v-if="canExportSubmissions" :href="exportJsonUrl" class="btn btn-default" download @click="onExportClick">
          {{ t('submissions.export_json', 'Export JSON') }}
        </a>
      </div>
    </div>

    <div v-if="dateRangeInvalid" class="alert alert-danger" role="alert">
      {{ t('submissions.date_invalid', 'The "from" date must not be after the "to" date.') }}
    </div>

    <div v-if="truncated" class="alert alert-warning" role="alert">
      {{ t('submissions.truncated', 'Search covers only the newest 5000 submissions; narrow the date range.') }}
    </div>

    <div class="submissions-status-region" role="status" aria-live="polite">
      <div v-if="statusMessage" class="formstudio-status-badge submissions-status">{{ statusMessage }}</div>
    </div>

    <div v-if="!loading && submissions.length === 0" class="submissions-empty">
      {{ t('submissions.empty', 'No submissions found for the current filter.') }}
    </div>

    <div v-else ref="tableWrap" class="submissions-table-wrap" :aria-busy="loading">
      <table class="table table-striped table-hover submissions-table">
        <thead>
          <tr>
            <th v-if="canDeleteSubmissions" scope="col">
              <input
                ref="headerCheckbox"
                type="checkbox"
                :checked="allOnPageSelected"
                :aria-label="t('submissions.select_all', 'Select all submissions on this page')"
                @change="toggleAll(($event.target as HTMLInputElement).checked)"
              />
            </th>
            <th scope="col">UID</th>
            <th scope="col">{{ t('drawer.form', 'Form') }}</th>
            <th scope="col">{{ t('drawer.submitted', 'Submitted') }}</th>
            <th scope="col">{{ t('drawer.security', 'Security') }}</th>
            <th scope="col">{{ t('submissions.title_data', 'Submitted Data') }}</th>
            <th scope="col">{{ t('overview.col_actions', 'Actions') }}</th>
          </tr>
        </thead>
        <tbody>
          <template v-for="item in submissions" :key="item.uid">
            <tr :class="{ 'table-active': selectedUids.includes(item.uid) }">
              <td v-if="canDeleteSubmissions">
                <input
                  type="checkbox"
                  :checked="selectedUids.includes(item.uid)"
                  :aria-label="t('submissions.select_row', 'Select submission #%s', item.uid)"
                  @change="toggleRow(item.uid, ($event.target as HTMLInputElement).checked)"
                />
              </td>
              <td class="text-nowrap"><strong>#{{ item.uid }}</strong></td>
              <td>{{ item.formTitle }}</td>
              <td class="text-nowrap">{{ formatTimestamp(item.crdate) }}</td>
              <td>
                <span class="submission-security-badge" :class="{ 'is-encrypted': item.encrypted }">
                  {{ item.encrypted ? t('submissions.encrypted', 'AES-256-GCM') : t('submissions.plaintext', 'Plaintext') }}
                </span>
              </td>
              <td class="submission-chips-cell">
                <div class="submission-field-chips">
                  <span
                    v-for="[fieldKey, fieldVal] in previewFieldEntries(item.flatFields)"
                    :key="fieldKey"
                    class="submission-field-chip"
                    :title="`${fieldKey}: ${fieldVal}`"
                  >
                    <strong>{{ fieldKey }}:</strong> {{ fieldVal }}
                  </span>
                </div>
              </td>
              <td class="submission-actions-cell">
                <button
                  type="button"
                  class="btn-submission-action"
                  aria-haspopup="dialog"
                  @click="openDetails(item, $event)"
                >
                  {{ t('submissions.details', 'Details') }}
                </button>
                <button
                  v-if="canDeleteSubmissions"
                  type="button"
                  class="btn-submission-delete"
                  :disabled="deleting"
                  :aria-label="t('submissions.delete_row', 'Delete submission #%s', item.uid)"
                  @click="deleteSubmission(item.uid)"
                >
                  {{ t('common.delete', 'Delete') }}
                </button>
              </td>
            </tr>

          </template>
        </tbody>
      </table>
    </div>

    <div v-if="total > 0" class="submissions-pagination">
      <span class="submissions-range">
        {{ t('submissions.showing', 'Showing %s–%s of %s', rangeStart, rangeEnd, total) }}
      </span>
      <nav v-if="pages > 1" :aria-label="t('submissions.pagination', 'Submissions pagination')">
        <ul class="pagination mb-0">
          <li class="page-item" :class="{ disabled: page <= 1 }">
            <button type="button" class="page-link" :disabled="page <= 1" @click="goToPage(page - 1)">
              {{ t('common.previous', 'Previous') }}
            </button>
          </li>
          <template v-for="item in pageItems" :key="String(item)">
            <li v-if="typeof item === 'string'" class="page-item disabled" aria-hidden="true">
              <span class="page-link">…</span>
            </li>
            <li v-else class="page-item" :class="{ active: item === page }">
              <button
                type="button"
                class="page-link"
                :aria-current="item === page ? 'page' : undefined"
                :aria-label="t('submissions.page_n', 'Page %s', item)"
                @click="goToPage(item)"
              >
                {{ item }}
              </button>
            </li>
          </template>
          <li class="page-item" :class="{ disabled: page >= pages }">
            <button type="button" class="page-link" :disabled="page >= pages" @click="goToPage(page + 1)">
              {{ t('common.next', 'Next') }}
            </button>
          </li>
        </ul>
      </nav>
    </div>
  </section>
</template>
