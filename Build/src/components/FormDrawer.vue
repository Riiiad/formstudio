<script setup lang="ts">
import { computed, inject, onMounted, ref } from 'vue';
import { t } from '../utils/i18n';
import { DRAWER_KEY } from '../utils/typo3Ui';
import { pageModuleUrl } from '../utils/submissionLabels';

export interface DrawerForm {
  uid: number;
  identifier: string;
  title: string;
  source: 'database' | 'file';
  hidden: boolean;
  pid: number;
  usageCount: number;
  usagePages: Array<{ uid: number; title: string }>;
  submissionCount: number;
}

interface LatestSubmission {
  uid: number;
  crdate: number;
  flatFields: Record<string, string>;
}

const props = defineProps<{
  form: DrawerForm;
  submissionsEndpoint: string;
  pageModuleUrlTemplate: string;
  onEdit: () => void;
  onShowSubmissions: () => void;
}>();

const drawer = inject(DRAWER_KEY, null);
const total = ref<number>(props.form.submissionCount);
const latest = ref<LatestSubmission[]>([]);
const loading = ref(false);
const failed = ref(false);

const hasSubmissions = computed(() => props.form.source === 'database' && props.form.uid > 0);

function formatTimestamp(ts: number): string {
  return ts && ts > 0 ? new Date(ts * 1000).toLocaleString() : '—';
}

function preview(fields: Record<string, string>): string {
  return Object.entries(fields)
    .slice(0, 2)
    .map(([k, v]) => `${k}: ${v}`)
    .join(' · ');
}

onMounted(async () => {
  if (!hasSubmissions.value || !props.submissionsEndpoint) return;
  loading.value = true;
  try {
    const url = new URL(props.submissionsEndpoint, window.location.origin);
    url.searchParams.set('formUid', String(props.form.uid));
    url.searchParams.set('perPage', '5');
    url.searchParams.set('page', '1');
    const res = await fetch(url.toString());
    const data = await res.json();
    if (!res.ok) {
      failed.value = true;
      return;
    }
    latest.value = Array.isArray(data.submissions) ? data.submissions.slice(0, 5) : [];
    total.value = Number(data.total ?? latest.value.length);
  } catch {
    failed.value = true;
  } finally {
    loading.value = false;
  }
});

function edit(): void {
  drawer?.close();
  props.onEdit();
}

function showSubmissions(): void {
  drawer?.close();
  props.onShowSubmissions();
}
</script>

<template>
  <div class="fk-d-form">
    <h3>{{ t('drawer.details', 'Details') }}</h3>
    <dl class="fk-d-meta">
      <dt>{{ t('overview.col_title', 'Title') }}</dt>
      <dd>{{ form.title }}</dd>
      <dt>{{ t('drawer.identifier', 'Identifier') }}</dt>
      <dd><code>{{ form.identifier }}</code></dd>
      <dt>{{ t('overview.col_source', 'Source') }}</dt>
      <dd>{{ form.source === 'file' ? t('overview.source_file', 'File') : t('overview.source_db', 'DB') }}</dd>
      <dt>{{ t('overview.col_status', 'Status') }}</dt>
      <dd>{{ form.hidden ? t('overview.status_hidden', 'Hidden') : t('overview.status_active', 'Active') }}</dd>
      <template v-if="form.source === 'database'">
        <dt>UID</dt>
        <dd>#{{ form.uid }}</dd>
        <dt>{{ t('drawer.storage_page', 'Storage page') }}</dt>
        <dd>PID {{ form.pid }}</dd>
      </template>
    </dl>

    <h3>{{ t('drawer.usage', 'Used on pages') }}</h3>
    <p v-if="form.usageCount === 0" class="fk-d-muted" data-drawer-usage-empty="true">{{ t('overview.not_used', 'Not used') }}</p>
    <ul v-else class="fk-d-pages" data-drawer-usage="true">
      <li v-for="p in form.usagePages" :key="p.uid">
        <span>{{ p.title }} <code>#{{ p.uid }}</code></span>
        <a
          v-if="pageModuleUrl(pageModuleUrlTemplate, p.uid)"
          :href="pageModuleUrl(pageModuleUrlTemplate, p.uid)"
          target="_top"
          data-drawer-page-link="true"
        >
          {{ t('drawer.open_page_module', 'Open in Page module') }}
        </a>
      </li>
      <li v-if="form.usageCount > form.usagePages.length" class="fk-d-muted">
        {{ t('overview.more_pages', '+%s more', form.usageCount - form.usagePages.length) }}
      </li>
    </ul>

    <h3>{{ t('overview.col_submissions', 'Submissions') }}</h3>
    <p data-drawer-submission-count="true">
      <strong>{{ total }}</strong>
      {{ t('drawer.submissions_total', 'submission(s) stored') }}
    </p>
    <p v-if="failed" class="fk-d-muted">{{ t('submissions.load_failed', 'Failed to load submissions.') }}</p>
    <table v-else-if="latest.length > 0" class="table table-striped table-hover table-sm" data-drawer-latest="true">
      <thead>
        <tr>
          <th scope="col">UID</th>
          <th scope="col">{{ t('drawer.submitted', 'Submitted') }}</th>
          <th scope="col">{{ t('submissions.title_data', 'Submitted Data') }}</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="s in latest" :key="s.uid">
          <td>#{{ s.uid }}</td>
          <td>{{ formatTimestamp(s.crdate) }}</td>
          <td>{{ preview(s.flatFields) }}</td>
        </tr>
      </tbody>
    </table>
    <p v-else-if="!loading" class="fk-d-muted">{{ t('drawer.no_submissions', 'No submissions yet.') }}</p>

    <div class="fk-d-actions">
      <button type="button" class="btn btn-primary" data-drawer-action="edit" @click="edit">{{ t('overview.edit', 'Edit') }}</button>
      <button v-if="hasSubmissions && total > 0" type="button" class="btn btn-default" @click="showSubmissions">
        {{ t('drawer.show_submissions', 'Show all submissions') }}
      </button>
      <button type="button" class="btn btn-default" @click="drawer?.close()">{{ t('common.close', 'Close') }}</button>
    </div>
  </div>
</template>
