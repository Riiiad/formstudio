import { test, expect, type Page, type TestInfo } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { cleanupFixture, fixtureCounts, importForm, placeForm } from './fixtures/ddevFixture';

const REPO_ROOT = path.resolve(__dirname, '../..');
const DOCS_IMAGES_DIR = path.join(REPO_ROOT, 'Documentation/Images');
const UPDATE_DOCS_SCREENSHOTS = process.env.UPDATE_DOCS_SCREENSHOTS === '1';

async function forceLightMode(page: Page): Promise<void> {
  await page.emulateMedia({ colorScheme: 'light' });
  await page.evaluate(() => {
    document.documentElement.dataset.colorScheme = 'light';
    document.documentElement.dataset.theme = 'fresh';
    document.documentElement.style.colorScheme = 'light';
    const iframe = document.querySelector('iframe');
    if (iframe?.contentDocument?.documentElement) {
      iframe.contentDocument.documentElement.dataset.colorScheme = 'light';
      iframe.contentDocument.documentElement.style.colorScheme = 'light';
    }
  });
}

async function captureScreen(
  page: Page,
  testInfo: TestInfo,
  filename: string,
  options: { fullPage?: boolean } = {},
): Promise<void> {
  const buffer = await page.screenshot({ fullPage: options.fullPage ?? false });
  await testInfo.attach(filename, { body: buffer, contentType: 'image/png' });
  if (UPDATE_DOCS_SCREENSHOTS) {
    fs.mkdirSync(DOCS_IMAGES_DIR, { recursive: true });
    fs.writeFileSync(path.join(DOCS_IMAGES_DIR, filename), buffer);
  }
}

test.describe('FormStudio All Screens & Workspace Tabs Coverage (TYPO3 13 & 14)', () => {
  test.use({
    viewport: { width: 1440, height: 900 },
    colorScheme: 'light',
  });

  let fixture: { formUid: number; pageUid: number; url: string } | null = null;
  let countsBefore: ReturnType<typeof fixtureCounts> | null = null;

  test.beforeEach(() => {
    countsBefore = fixtureCounts();
    const imported = importForm('Tests/e2e/fixtures/forms/contact-demo.formstudio.json');
    const placed = placeForm(imported.formUid);
    fixture = { formUid: imported.formUid, pageUid: placed.pageUid, url: placed.url };
  });

  test.afterEach(() => {
    if (fixture) {
      cleanupFixture(fixture.pageUid, fixture.formUid);
      fixture = null;
    }
    if (countsBefore) {
      const after = fixtureCounts();
      expect(after.pages).toBe(countsBefore.pages);
      expect(after.tt_content).toBe(countsBefore.tt_content);
      expect(after.tx_formstudio_domain_model_form).toBe(countsBefore.tx_formstudio_domain_model_form);
      countsBefore = null;
    }
  });

  test('Covers frontend form, overview, builder tabs, preview, fullscreen, styling, finishers and submissions', async ({ page }, testInfo) => {
    test.setTimeout(90000);

    const pageErrors: string[] = [];
    page.on('pageerror', (err) => pageErrors.push(err.message));

    // 1. Frontend form screen
    await page.goto(fixture!.url, { waitUntil: 'networkidle' });
    await forceLightMode(page);

    const frontendForm = page.locator('.tx-formstudio-container form').first();
    await expect(frontendForm).toBeVisible({ timeout: 15000 });
    await expect(frontendForm.locator('input[name="full_name"]')).toBeVisible();
    await expect(frontendForm.locator('input[name="email"]')).toBeVisible();
    await expect(frontendForm.locator('select[name="topic"]')).toBeVisible();
    await expect(frontendForm.locator('textarea[name="message"]')).toBeVisible();
    await expect(frontendForm.locator('input[name="consent"]')).toBeVisible();
    await captureScreen(page, testInfo, 'frontend-form-light.png', { fullPage: true });

    // 2. Backend login & open FormStudio Builder module
    await page.goto('/typo3/login', { waitUntil: 'networkidle' });
    await forceLightMode(page);
    await page.locator('#t3-username, input[name="username"]').fill(process.env.BE_USER || 'e2e_admin');
    await page.locator('#t3-password, input[name="p_field"]').fill(process.env.BE_PASS || 'E2ePassword123!');
    await page.locator('button[type="submit"]').click();
    await page.waitForURL(/\/typo3\//, { timeout: 20000 });
    await page.waitForLoadState('networkidle');
    await forceLightMode(page);

    const menuItem = page
      .locator('[role="menuitem"]:has-text("FormStudio Builder"), a:has-text("FormStudio Builder")')
      .first();
    await expect(menuItem).toBeVisible({ timeout: 15000 });
    await menuItem.click();

    const frame = page.frameLocator('iframe');
    await expect(frame.locator('.formstudio-builder-shell')).toBeVisible({ timeout: 20000 });
    await forceLightMode(page);

    // 3. Overview workspace
    const overviewBtn = frame.locator('[data-formstudio-workspace-mode="overview"]');
    await expect(overviewBtn).toBeVisible();
    await overviewBtn.click();
    await expect(frame.locator('.formkit-overview')).toBeVisible({ timeout: 10000 });
    await expect(frame.locator('.formkit-overview tbody tr').first()).toBeVisible();
    await forceLightMode(page);
    await captureScreen(page, testInfo, 'backend-overview-light.png');

    // 4. Builder workspace + field selection + inspector tabs + undo/redo + preview + fullscreen
    const editBtn = frame.locator('.formkit-overview tbody tr button:has-text("Edit")').first();
    await expect(editBtn).toBeVisible();
    await editBtn.click();

    const firstFieldCard = frame.locator('.canvas-field-card').first();
    await expect(firstFieldCard).toBeVisible({ timeout: 15000 });
    await firstFieldCard.click();
    await forceLightMode(page);
    await captureScreen(page, testInfo, 'backend-builder-light.png');

    // Inspector tabs: Validation -> Conditions -> Settings
    const validationTab = frame.locator('[data-inspector-tab="validation"]');
    await expect(validationTab).toBeVisible();
    await validationTab.click();
    await expect(validationTab).toHaveAttribute('aria-selected', 'true');

    const conditionsTab = frame.locator('[data-inspector-tab="conditions"]');
    await expect(conditionsTab).toBeVisible();
    await conditionsTab.click();
    await expect(conditionsTab).toHaveAttribute('aria-selected', 'true');

    const settingsTab = frame.locator('[data-inspector-tab="settings"]');
    await settingsTab.click();
    await expect(settingsTab).toHaveAttribute('aria-selected', 'true');

    // Undo / Redo check
    const labelInput = frame.locator('.inspector-form input[type="text"]').first();
    await expect(labelInput).toBeVisible();
    const originalLabel = await labelInput.inputValue();
    await labelInput.fill(`${originalLabel} (Edited)`);

    const undoBtn = frame.locator('[data-action="undo"]');
    const redoBtn = frame.locator('[data-action="redo"]');
    await expect(undoBtn).toBeEnabled();
    await undoBtn.click();
    await expect(labelInput).toHaveValue(originalLabel);
    await expect(redoBtn).toBeEnabled();
    await redoBtn.click();
    await expect(labelInput).toHaveValue(`${originalLabel} (Edited)`);
    await undoBtn.click();
    await expect(labelInput).toHaveValue(originalLabel);

    // Canvas mode toggle: Live Preview -> Design
    await frame.locator('[data-canvas-mode="preview"]').click();
    await expect(frame.locator('[data-canvas-mode="preview"]')).toHaveAttribute('aria-selected', 'true');
    await frame.locator('[data-canvas-mode="design"]').click();
    await expect(frame.locator('[data-canvas-mode="design"]')).toHaveAttribute('aria-selected', 'true');

    // Fullscreen toggle on/off
    const fsBtn = frame.locator('[data-action="toggle-fullscreen"]').first();
    if (await fsBtn.count()) {
      await fsBtn.click();
      await expect(frame.locator('.formstudio-builder-shell--fullscreen')).toBeVisible();
      await frame.locator('[data-action="toggle-fullscreen"]').first().click();
      await expect(frame.locator('.formstudio-builder-shell--fullscreen')).toHaveCount(0);
    }

    // 5. Styling workspace
    const stylingBtn = frame.locator('[data-formstudio-workspace-mode="styling"]');
    await expect(stylingBtn).toBeVisible();
    await stylingBtn.click();
    await expect(frame.locator('.styling-workspace')).toBeVisible({ timeout: 10000 });
    await forceLightMode(page);
    await captureScreen(page, testInfo, 'backend-styling-light.png');

    // 6. Finishers workspace
    const finishersBtn = frame.locator('[data-formstudio-workspace-mode="finishers"]');
    await expect(finishersBtn).toBeVisible();
    await finishersBtn.click();
    await expect(frame.locator('.finishers-workspace').first()).toBeVisible({ timeout: 10000 });
    await forceLightMode(page);
    await captureScreen(page, testInfo, 'backend-finishers-light.png');

    // 7. Submissions workspace
    const submissionsBtn = frame.locator('[data-formstudio-workspace-mode="submissions"]');
    await expect(submissionsBtn).toBeVisible();
    await submissionsBtn.click();
    await expect(frame.locator('.submissions-manager')).toBeVisible({ timeout: 10000 });
    await forceLightMode(page);
    await captureScreen(page, testInfo, 'backend-submissions-light.png');

    expect(pageErrors, `Unexpected uncaught page errors: ${pageErrors.join('; ')}`).toEqual([]);
  });
});
