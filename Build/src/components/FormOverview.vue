<script setup lang="ts">
import { computed, inject, onBeforeUnmount, onMounted, ref } from 'vue';
import { t } from '../utils/i18n';
import { confirmDialog, notify, openDrawer } from '../utils/typo3Ui';
import { BUILDER_CONFIG_KEY, parsePageModuleUrlTemplate } from '../utils/builderConfig';
import FormDrawer from './FormDrawer.vue';

interface UsagePage {
  uid: number;
  title: string;
}

interface OverviewForm {
  key: string;
  uid: number;
  identifier: string;
  title: string;
  source: 'database' | 'file';
  hidden: boolean;
  pid: number;
  usageCount: number;
  contentElementCount: number;
  usagePages: UsagePage[];
  submissionCount: number;
}

const props = defineProps<{
  forms: Array<Record<string, unknown>>;
  ajaxEndpoints: Record<string, string>;
  pageId?: number;
  currentFormKey?: string;
  permissions?: Partial<Record<string, boolean>>;
}>();

const canJson = computed(() => props.permissions?.json !== false);
const canDeleteForms = computed(() => props.permissions?.forms_delete !== false);

const emit = defineEmits<{
  (e: 'edit', target: string): void;
  (e: 'create'): void;
  (e: 'changed'): void;
  (e: 'show-submissions', formUid: number): void;
}>();

const builderConfig = inject(BUILDER_CONFIG_KEY, {} as Record<string, unknown>);
const pageModuleUrlTemplate = parsePageModuleUrlTemplate(builderConfig.pageModuleUrlTemplate);

const MAX_IMPORT_BYTES = 1024 * 1024;

const search = ref('');
const filter = ref<'all' | 'database' | 'file' | 'hidden'>('all');
const sortBy = ref<'title' | 'usage'>('title');
const sortDir = ref<'asc' | 'desc'>('asc');
const busy = ref<Record<string, boolean>>({});
const importing = ref(false);
const statusMessage = ref('');
const fileInput = ref<HTMLInputElement | null>(null);
const rootEl = ref<HTMLElement | null>(null);
const toolbarEl = ref<HTMLElement | null>(null);
let toolbarObserver: ResizeObserver | undefined;

onMounted(() => {
  // The table header sticks below the (sticky) toolbar, whose height changes when it wraps.
  if (toolbarEl.value && typeof ResizeObserver !== 'undefined') {
    toolbarObserver = new ResizeObserver(() => {
      rootEl.value?.style.setProperty('--fk-toolbar-h', `${toolbarEl.value?.offsetHeight ?? 0}px`);
    });
    toolbarObserver.observe(toolbarEl.value);
  }
});
onBeforeUnmount(() => toolbarObserver?.disconnect());

function openDetails(f: OverviewForm, event: Event): void {
  void openDrawer({
    title: f.title,
    component: FormDrawer,
    props: {
      form: f,
      submissionsEndpoint: props.ajaxEndpoints.submissionsList ?? '',
      pageModuleUrlTemplate,
      onEdit: () => emit('edit', editTarget(f)),
      onShowSubmissions: () => emit('show-submissions', f.uid),
    },
    trigger: event.currentTarget as HTMLElement,
    focusFallback: () => rootEl.value,
    resizeIdentifier: 'formkitForm',
  });
}

function normalize(raw: Record<string, unknown>): OverviewForm {
  const source = raw.source === 'file' ? 'file' : 'database';
  const uid = Number(raw.uid ?? 0);
  const identifier = String(raw.identifier ?? '');
  const pages = Array.isArray(raw.usagePages) ? (raw.usagePages as UsagePage[]) : [];
  const usageCount = Number(raw.usageCount ?? 0);
  return {
    key: source === 'file' ? `file:${identifier}` : `db:${uid}`,
    uid,
    identifier,
    title: String(raw.title ?? identifier),
    source,
    hidden: raw.hidden === true,
    pid: Number(raw.pid ?? 0),
    usageCount,
    contentElementCount: Number(raw.contentElementCount ?? 0),
    usagePages: pages,
    submissionCount: Number(raw.submissionCount ?? 0),
  };
}

const rows = computed<OverviewForm[]>(() => {
  const q = search.value.trim().toLowerCase();
  const list = props.forms.map(normalize).filter((f) => {
    if (q !== '' && !f.title.toLowerCase().includes(q) && !f.identifier.toLowerCase().includes(q)) return false;
    if (filter.value === 'database') return f.source === 'database';
    if (filter.value === 'file') return f.source === 'file';
    if (filter.value === 'hidden') return f.hidden;
    return true;
  });
  const dir = sortDir.value === 'asc' ? 1 : -1;
  return list.sort((a, b) =>
    sortBy.value === 'usage'
      ? (a.usageCount - b.usageCount) * dir
      : a.title.localeCompare(b.title, undefined, { sensitivity: 'base' }) * dir,
  );
});

function toggleSort(column: 'title' | 'usage') {
  if (sortBy.value === column) {
    sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc';
  } else {
    sortBy.value = column;
    sortDir.value = column === 'usage' ? 'desc' : 'asc';
  }
}

function ariaSort(column: 'title' | 'usage'): 'ascending' | 'descending' | 'none' {
  if (sortBy.value !== column) return 'none';
  return sortDir.value === 'asc' ? 'ascending' : 'descending';
}

function usageTooltip(f: OverviewForm): string {
  const lines = f.usagePages.map((p) => `${p.title} (#${p.uid})`);
  if (f.usageCount > f.usagePages.length) {
    lines.push(t('overview.more_pages', '+%s more', f.usageCount - f.usagePages.length));
  }
  return lines.join('\n');
}

function endpointUrl(name: string, params: Record<string, string> = {}): string {
  const base = props.ajaxEndpoints[name];
  if (!base) return '#';
  const url = new URL(base, window.location.origin);
  for (const [k, v] of Object.entries(params)) url.searchParams.set(k, v);
  return url.toString();
}

function exportUrl(f: OverviewForm): string {
  return f.source === 'file'
    ? endpointUrl('export', { identifier: f.identifier, source: 'file' })
    : endpointUrl('export', { uid: String(f.uid) });
}

function editTarget(f: OverviewForm): string {
  return f.source === 'file' ? `file:${f.identifier}` : String(f.uid);
}

async function postJson(name: string, body: Record<string, unknown>): Promise<{ ok: boolean; data: Record<string, any> }> {
  const res = await fetch(endpointUrl(name), {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(body),
  });
  let data: Record<string, any> = {};
  try {
    data = await res.json();
  } catch {
    data = {};
  }
  return { ok: res.ok, data };
}

async function duplicate(f: OverviewForm) {
  const id = `clone:${f.key}`;
  if (busy.value[id]) return;
  busy.value[id] = true;
  try {
    const body = f.source === 'file' ? { identifier: f.identifier, source: 'file', pid: props.pageId ?? 0 } : { uid: f.uid };
    const { ok, data } = await postJson('clone', body);
    if (ok && data.cloned) {
      const msg = t('overview.cloned', 'Form duplicated as "%s".', String(data.title ?? ''));
      notify.success(msg);
      statusMessage.value = msg;
      emit('changed');
    } else {
      notify.error(t('overview.clone_failed', 'Duplicating the form failed'), String(data.error ?? ''));
    }
  } catch (err) {
    notify.error(t('overview.clone_failed', 'Duplicating the form failed'), String(err));
  } finally {
    busy.value[id] = false;
  }
}

async function remove(f: OverviewForm) {
  if (!canDeleteForms.value) return;
  const id = `delete:${f.key}`;
  if (busy.value[id]) return;
  let message = t('overview.delete_confirm', 'Delete the form "%s"?', f.title);
  if (f.usageCount > 0) {
    message +=
      '\n\n' +
      t(
        'overview.delete_used_warning',
        'This form is used on %s page(s). Those content elements will stop rendering.',
        f.usageCount,
      );
  }
  const ok = await confirmDialog(t('overview.delete_title', 'Delete form'), message, {
    severity: 'error',
    okLabel: t('common.delete', 'Delete'),
  });
  if (!ok) return;
  busy.value[id] = true;
  try {
    const { ok: httpOk, data } = await postJson('delete', { uid: f.uid });
    if (httpOk && data.deleted) {
      const msg = t('overview.deleted', 'Form "%s" deleted.', f.title);
      notify.success(msg);
      statusMessage.value = msg;
      emit('changed');
    } else {
      notify.error(t('overview.delete_failed', 'Deleting the form failed'), String(data.error ?? ''));
    }
  } catch (err) {
    notify.error(t('overview.delete_failed', 'Deleting the form failed'), String(err));
  } finally {
    busy.value[id] = false;
  }
}

function openImport() {
  if (!canJson.value) return;
  fileInput.value?.click();
}

async function onImportFile(event: Event) {
  if (!canJson.value) return;
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0];
  const title = t('overview.import_failed', 'Import failed');
  try {
    if (!file) return;
    if (file.size > MAX_IMPORT_BYTES) {
      notify.error(title, t('overview.import_too_large', 'The file is larger than 1 MiB.'));
      return;
    }
    let definition: unknown;
    try {
      definition = JSON.parse(await file.text());
    } catch (err) {
      notify.error(title, t('overview.import_syntax', 'The file is not valid JSON: %s', String(err)));
      return;
    }
    if (
      definition === null ||
      typeof definition !== 'object' ||
      Array.isArray(definition) ||
      !Array.isArray((definition as Record<string, unknown>).schema)
    ) {
      notify.error(title, t('overview.import_shape', 'The file is not a FormStudio form definition (missing "schema" array).'));
      return;
    }
    importing.value = true;
    const { ok, data } = await postJson('import', { pid: props.pageId ?? 0, definition });
    if (ok && data.imported) {
      const msg = t('overview.imported', 'Form "%s" imported.', String(data.title ?? ''));
      notify.success(msg);
      statusMessage.value = msg;
      emit('changed');
      emit('edit', String(data.uid));
    } else {
      const details: string[] = [];
      if (data.error) details.push(String(data.error));
      if (Array.isArray(data.accessibilityErrors)) details.push(...data.accessibilityErrors.map(String));
      if (Array.isArray(data.duplicateFieldNames) && data.duplicateFieldNames.length > 0) {
        details.push(t('overview.duplicate_fields', 'Duplicate field names: %s', data.duplicateFieldNames.join(', ')));
      }
      notify.error(title, details.join(' | '));
    }
  } catch (err) {
    notify.error(title, String(err));
  } finally {
    importing.value = false;
    input.value = '';
  }
}
</script>

<template>
  <section ref="rootEl" class="formkit-overview" :aria-label="t('overview.title', 'Forms overview')">
    <div ref="toolbarEl" class="formkit-overview-toolbar">
      <label class="formkit-overview-field">
        <span class="visually-hidden">{{ t('overview.search_label', 'Search forms') }}</span>
        <input
          v-model="search"
          type="search"
          class="form-control"
          :placeholder="t('overview.search_placeholder', 'Search title or identifier...')"
          :aria-label="t('overview.search_label', 'Search forms')"
        />
      </label>
      <label class="formkit-overview-field">
        <span class="visually-hidden">{{ t('overview.filter_label', 'Filter forms') }}</span>
        <select v-model="filter" class="form-select form-control" :aria-label="t('overview.filter_label', 'Filter forms')">
          <option value="all">{{ t('overview.filter_all', 'All') }}</option>
          <option value="database">{{ t('overview.filter_database', 'Database') }}</option>
          <option value="file">{{ t('overview.filter_file', 'File') }}</option>
          <option value="hidden">{{ t('overview.filter_hidden', 'Hidden') }}</option>
        </select>
      </label>
      <div class="formkit-overview-actions">
        <button type="button" class="btn btn-primary" @click="emit('create')">
          {{ t('overview.new_form', 'New form') }}
        </button>
        <button
          v-if="canJson"
          type="button"
          class="btn btn-default"
          :disabled="importing"
          :aria-busy="importing"
          @click="openImport"
        >
          {{ importing ? t('common.loading', 'Loading...') : t('overview.import_json', 'Import JSON') }}
        </button>
        <input
          v-if="canJson"
          ref="fileInput"
          type="file"
          accept=".json,application/json"
          class="d-none"
          tabindex="-1"
          :aria-label="t('overview.import_json', 'Import JSON')"
          @change="onImportFile"
        />
      </div>
    </div>

    <div class="visually-hidden" role="status" aria-live="polite">{{ statusMessage }}</div>

    <div v-if="rows.length === 0" class="formkit-overview-empty alert alert-info" role="status">
      {{
        forms.length === 0
          ? t('overview.empty', 'No forms yet. Create a new form or import a JSON definition.')
          : t('overview.no_matches', 'No forms match the current search or filter.')
      }}
    </div>

    <div v-else class="table-fit formkit-overview-table-wrap">
      <table class="table table-striped table-hover formkit-overview-table">
        <thead>
          <tr>
            <th scope="col" :aria-sort="ariaSort('title')">
              <button type="button" class="btn btn-link p-0 fw-bold" @click="toggleSort('title')">
                {{ t('overview.col_title', 'Title') }}
                <span aria-hidden="true">{{ sortBy === 'title' ? (sortDir === 'asc' ? '▲' : '▼') : '' }}</span>
              </button>
            </th>
            <th scope="col">{{ t('overview.col_source', 'Source') }}</th>
            <th scope="col">{{ t('overview.col_status', 'Status') }}</th>
            <th scope="col" :aria-sort="ariaSort('usage')">
              <button type="button" class="btn btn-link p-0 fw-bold" @click="toggleSort('usage')">
                {{ t('overview.col_usage', 'Usage') }}
                <span aria-hidden="true">{{ sortBy === 'usage' ? (sortDir === 'asc' ? '▲' : '▼') : '' }}</span>
              </button>
            </th>
            <th scope="col">{{ t('overview.col_submissions', 'Submissions') }}</th>
            <th scope="col">{{ t('overview.col_actions', 'Actions') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="f in rows" :key="f.key" :class="{ 'table-active': f.key === currentFormKey }" :aria-current="f.key === currentFormKey ? 'true' : undefined">
            <td>
              <button
                type="button"
                class="btn btn-link p-0 text-start formkit-overview-title"
                aria-haspopup="dialog"
                :aria-label="t('overview.details_aria', 'Show details of form %s', f.title)"
                @click="openDetails(f, $event)"
              >
                <strong>{{ f.title }}</strong>
              </button>
              <div class="text-muted small"><code>{{ f.identifier }}</code></div>
            </td>
            <td>
              <span class="badge" :class="f.source === 'file' ? 'badge-info bg-info' : 'badge-primary bg-primary'">
                {{ f.source === 'file' ? t('overview.source_file', 'File') : t('overview.source_db', 'DB') }}
              </span>
            </td>
            <td>
              <span class="badge" :class="f.hidden ? 'badge-warning bg-warning' : 'badge-success bg-success'">
                {{ f.hidden ? t('overview.status_hidden', 'Hidden') : t('overview.status_active', 'Active') }}
              </span>
            </td>
            <td>
              <span v-if="f.usageCount === 0" class="text-muted">{{ t('overview.not_used', 'Not used') }}</span>
              <span v-else :title="usageTooltip(f)" tabindex="0">
                {{ t('overview.used_on', 'Used on %s page(s)', f.usageCount) }}
              </span>
            </td>
            <td>{{ f.submissionCount }}</td>
            <td>
              <div class="btn-group" role="group" :aria-label="t('overview.actions_for', 'Actions for %s', f.title)">
                <button
                  type="button"
                  class="btn btn-default btn-sm"
                  aria-haspopup="dialog"
                  :aria-label="t('overview.details_aria', 'Show details of form %s', f.title)"
                  @click="openDetails(f, $event)"
                >
                  {{ t('overview.details', 'Details') }}
                </button>
                <button
                  type="button"
                  class="btn btn-default btn-sm"
                  :aria-label="t('overview.edit_aria', 'Edit form %s', f.title)"
                  @click="emit('edit', editTarget(f))"
                >
                  {{ t('overview.edit', 'Edit') }}
                </button>
                <button
                  type="button"
                  class="btn btn-default btn-sm"
                  :disabled="busy[`clone:${f.key}`]"
                  :aria-busy="busy[`clone:${f.key}`] ? 'true' : undefined"
                  :aria-label="t('overview.duplicate_aria', 'Duplicate form %s', f.title)"
                  @click="duplicate(f)"
                >
                  {{ t('overview.duplicate', 'Duplicate') }}
                </button>
                <a
                  v-if="canJson"
                  class="btn btn-default btn-sm"
                  :href="exportUrl(f)"
                  download
                  :aria-label="t('overview.export_aria', 'Export form %s as JSON', f.title)"
                >
                  {{ t('overview.export', 'Export JSON') }}
                </a>
                <button
                  v-if="canDeleteForms && f.source === 'database'"
                  type="button"
                  class="btn btn-danger btn-sm"
                  :disabled="busy[`delete:${f.key}`]"
                  :aria-busy="busy[`delete:${f.key}`] ? 'true' : undefined"
                  :aria-label="t('overview.delete_aria', 'Delete form %s', f.title)"
                  @click="remove(f)"
                >
                  {{ t('common.delete', 'Delete') }}
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>
