import { test, expect, type FrameLocator, type Page } from '@playwright/test';
import { addSubmissions, cleanupFixture, fixtureCounts, importForm, placeForm } from './fixtures/ddevFixture';

/**
 * Forms / Submissions lists scroll with the TYPO3 module (no fixed-height box, no nested scroll area) and
 * the read-only details (submission, form) open in TYPO3's drawer instead of an expanded table row.
 */
test.use({ viewport: { width: 1366, height: 768 } });

const SUBMISSIONS = 30;

async function login(page: Page): Promise<void> {
  await page.goto('/typo3/login');
  await page.locator('#t3-username, input[name="username"]').fill('e2e_admin');
  await page.locator('#t3-password, input[name="p_field"]').fill('E2ePassword123!');
  await page.locator('button[type="submit"]').click();
  await page.waitForURL(/\/typo3\//);
}

async function openMode(page: Page, mode: 'overview' | 'submissions'): Promise<FrameLocator> {
  await page.locator('[role="menuitem"]:has-text("FormStudio Builder"), a:has-text("FormStudio Builder")').first().click();
  const frame = page.frameLocator('iframe');
  await expect(frame.locator('.formstudio-builder-shell')).toBeVisible({ timeout: 15000 });
  await frame.locator(`.module-docheader-buttons [data-formstudio-workspace-mode="${mode}"]`).click();
  return frame;
}

/** Scroll containers (other than the document) between the row and the root that actually scroll vertically. */
async function nestedScrollContainers(rowSelector: string, page: Page): Promise<string[]> {
  const moduleFrame = page.frames().find((f) => f !== page.mainFrame() && /formstudio/.test(f.url()))!;
  return moduleFrame.evaluate((selector) => {
    const rows = document.querySelectorAll(selector);
    const row = rows[rows.length - 1] as HTMLElement | undefined;
    const offenders: string[] = [];
    for (let el = row?.parentElement ?? null; el && el !== document.documentElement && el !== document.body; el = el.parentElement) {
      const overflowY = getComputedStyle(el).overflowY;
      if ((overflowY === 'auto' || overflowY === 'scroll') && el.scrollHeight > el.clientHeight + 1) {
        offenders.push(`${el.tagName}.${el.className}`);
      }
    }
    return offenders;
  }, rowSelector);
}

async function expectNoHorizontalOverflow(page: Page): Promise<void> {
  const moduleFrame = page.frames().find((f) => f !== page.mainFrame() && /formstudio/.test(f.url()))!;
  const overflow = await moduleFrame.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  expect(overflow).toBeLessThanOrEqual(0);
}

test.describe.serial('Full-height lists and read-only drawers', () => {
  let formUid = 0;
  let pageUid = 0;
  let submissionUids: number[] = [];
  let before = fixtureCounts();

  test.beforeAll(() => {
    before = fixtureCounts();
    const form = importForm('Tests/e2e/fixtures/forms/drawer-demo.formstudio.json');
    formUid = form.formUid;
    pageUid = placeForm(formUid).pageUid;
    submissionUids = addSubmissions(formUid, SUBMISSIONS, 'Tests/e2e/fixtures/forms/drawer-demo.submission.json');
  });

  test.afterAll(() => {
    if (formUid > 0) {
      cleanupFixture(pageUid, formUid);
    }
    const after = fixtureCounts();
    expect({ ...after, maxFormUid: 0 }).toEqual({ ...before, maxFormUid: 0 });
  });

  test.beforeEach(async ({ page }) => {
    await login(page);
  });

  test('Forms list: last row is reachable by page scroll, no nested scroll container, no horizontal overflow at 1366px', async ({ page }) => {
    const frame = await openMode(page, 'overview');
    const rows = frame.locator('.formkit-overview tbody tr');
    await expect(rows.first()).toBeVisible();
    expect(await rows.count()).toBeGreaterThan(8);
    expect(await nestedScrollContainers('.formkit-overview tbody tr', page)).toEqual([]);
    await rows.last().scrollIntoViewIfNeeded();
    await expect(rows.last()).toBeInViewport();
    // The filter bar stays visible while the list is scrolled.
    await expect(frame.locator('.formkit-overview-toolbar')).toBeInViewport();
    await expectNoHorizontalOverflow(page);
  });

  test('Submissions list: last row is reachable by page scroll, no nested scroll container, no horizontal overflow at 1366px', async ({ page }) => {
    const frame = await openMode(page, 'submissions');
    const rows = frame.locator('.submissions-table tbody tr');
    await expect(rows.first()).toBeVisible({ timeout: 10000 });
    expect(await rows.count()).toBe(25);
    expect(await nestedScrollContainers('.submissions-table tbody tr', page)).toEqual([]);
    await rows.last().scrollIntoViewIfNeeded();
    await expect(rows.last()).toBeInViewport();
    await expect(frame.locator('.submissions-toolbar')).toBeInViewport();
    await expect(frame.locator('.submissions-table thead th').first()).toBeInViewport();
    // The Actions column must be on screen (this is what used to get clipped).
    await expect(rows.last().locator('button:has-text("Delete")')).toBeInViewport();
    await expectNoHorizontalOverflow(page);
  });

  test('Submission drawer shows labelled values, groups and files; Esc closes it and focus returns to the Details button', async ({ page }) => {
    const frame = await openMode(page, 'submissions');
    await frame.locator('.submissions-manager select').first().selectOption({ value: String(formUid) });
    const rows = frame.locator('.submissions-table tbody tr');
    await expect(rows.first()).toContainText(`#${submissionUids[submissionUids.length - 1]}`, { timeout: 10000 });
    // No expanded detail row any more.
    await expect(frame.locator('.submission-detail-row')).toHaveCount(0);

    const trigger = rows.first().locator('button:has-text("Details")');
    await trigger.click();
    const drawer = page.locator('typo3-backend-modal');
    await expect(drawer.locator('dialog.modal-position-sheet, dialog')).toBeVisible();
    const fields = drawer.locator('[data-drawer-fields]');
    await expect(fields).toContainText('Full name');
    await expect(fields).toContainText('full_name');
    await expect(fields).toContainText(`Drawer Tester ${SUBMISSIONS}`);
    await expect(fields).toContainText('Personal information');
    await expect(fields).toContainText('unlabelled_extra');
    await expect(fields).toContainText('kept under its key');
    await expect(fields.locator('a', { hasText: `brief-${SUBMISSIONS}.pdf` })).toHaveAttribute('href', /brief-/);
    await expect(fields).toContainText(`private-${SUBMISSIONS}.png`);
    await expect(drawer.locator('[data-drawer-meta]')).toContainText(`#${submissionUids[submissionUids.length - 1]}`);

    await page.keyboard.press('Escape');
    await expect(drawer).toHaveCount(0, { timeout: 10000 });
    await expect(trigger).toBeFocused();
  });

  test('Form drawer lists usage pages with a Page module link, submission count and the latest five submissions', async ({ page }) => {
    const frame = await openMode(page, 'overview');
    const row = frame.locator('.formkit-overview tbody tr', { hasText: 'E2E Drawer Demo' });
    const trigger = row.locator('button:has-text("Details")');
    await trigger.click();
    const drawer = page.locator('typo3-backend-modal');
    const link = drawer.locator('[data-drawer-usage] a[data-drawer-page-link]');
    await expect(link).toHaveAttribute('href', new RegExp(`/typo3/module/web/layout\\?.*id=${pageUid}`));
    await expect(drawer.locator('[data-drawer-submission-count]')).toContainText(String(SUBMISSIONS));
    await expect(drawer.locator('[data-drawer-latest] tbody tr')).toHaveCount(5);
    await expect(drawer.locator('[data-drawer-action="edit"]')).toBeVisible();

    await page.keyboard.press('Escape');
    await expect(drawer).toHaveCount(0, { timeout: 10000 });
    await expect(trigger).toBeFocused();
  });

  test('Deleting from the submission drawer asks for confirmation, closes the drawer and refreshes the list', async ({ page }) => {
    const frame = await openMode(page, 'submissions');
    await frame.locator('.submissions-manager select').first().selectOption({ value: String(formUid) });
    const rows = frame.locator('.submissions-table tbody tr');
    const newest = submissionUids[submissionUids.length - 1];
    await expect(rows.first()).toContainText(`#${newest}`, { timeout: 10000 });

    await rows.first().locator('button:has-text("Details")').click();
    const drawer = page.locator('typo3-backend-modal');
    await drawer.locator('[data-drawer-action="delete"]').click();
    // The TYPO3 confirm opens on top of the drawer.
    await page.locator('typo3-backend-modal button[name="ok"]').click();

    await expect(page.locator('typo3-backend-modal')).toHaveCount(0, { timeout: 10000 });
    await expect(frame.locator('.submissions-table tbody')).not.toContainText(`#${newest}`, { timeout: 10000 });
    expect(fixtureCounts().tx_formstudio_domain_model_submission).toBe(before.tx_formstudio_domain_model_submission + SUBMISSIONS - 1);
  });
});
