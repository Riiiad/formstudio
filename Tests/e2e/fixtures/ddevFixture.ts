import { execFileSync } from 'node:child_process';
import path from 'node:path';

/**
 * Thin wrapper around Build/Scripts/e2eFixture.php, executed inside DDEV (locally and in CI's DDEV job).
 * Fixture records are created through DataHandler and hard-deleted again by cleanup().
 */
const REPO_ROOT = path.resolve(__dirname, '../../..');
const DEFAULT_DDEV_DIR = (process.env.BASE_URL || '').includes('core13') ? 'core-13' : 'core-14';
const DDEV_PROJECT_DIR = path.join(REPO_ROOT, process.env.DDEV_DIR || DEFAULT_DDEV_DIR);

function run(args: string[]): unknown {
  const quoted = args.map((a) => `'${a.replace(/'/g, `'\\''`)}'`).join(' ');
  const out = execFileSync(
    'ddev',
    ['exec', `cd /var/www/html && php ../Build/Scripts/e2eFixture.php ${quoted}`],
    { cwd: DDEV_PROJECT_DIR, encoding: 'utf-8' },
  );
  const line = out.trim().split('\n').filter((l) => l.startsWith('{')).pop();
  if (!line) {
    throw new Error(`e2eFixture produced no JSON: ${out}`);
  }
  return JSON.parse(line);
}

/** Path of a fixture file as seen inside the DDEV container (repo is mounted at /var/www). */
export function containerPath(repoRelative: string): string {
  return path.posix.join('/var/www', repoRelative.split(path.sep).join('/'));
}

export function importForm(repoRelativeJson: string, redirectPage?: number): { formUid: number; identifier: string } {
  const args = ['import', containerPath(repoRelativeJson)];
  if (redirectPage) {
    args.push(`--redirect-page=${redirectPage}`);
  }
  return run(args) as { formUid: number; identifier: string };
}

export function placeForm(formUid: number): { pageUid: number; contentUid: number; url: string } {
  return run(['place', String(formUid)]) as { pageUid: number; contentUid: number; url: string };
}

export function cleanupFixture(pageUid: number, formUid?: number): void {
  const args = ['cleanup', String(pageUid)];
  if (formUid) {
    args.push(String(formUid));
  }
  run(args);
}

export interface FixtureCounts {
  pages: number;
  tt_content: number;
  tx_formstudio_domain_model_form: number;
  tx_formstudio_domain_model_submission: number;
  sys_file: number;
  maxFormUid: number;
}

/** Inserts plain submission rows ("{n}" in the payload template becomes the row number); removed with the form by cleanup. */
export function addSubmissions(formUid: number, count: number, repoRelativePayloadJson: string): number[] {
  const result = run(['add-submissions', String(formUid), String(count), containerPath(repoRelativePayloadJson)]) as {
    submissionUids: number[];
  };
  return result.submissionUids;
}

/** Row counts incl. deleted/hidden rows (proves a spec leaves nothing behind) plus the highest form uid. */
export function fixtureCounts(): FixtureCounts {
  return run(['counts']) as FixtureCounts;
}

/** Hard-deletes every form (soft-deleted or not) with a uid above the given one, incl. submissions and uploads. */
export function purgeFormsAfter(uid: number): void {
  run(['purge-forms-after', String(uid)]);
}
