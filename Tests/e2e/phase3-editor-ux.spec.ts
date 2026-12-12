import { test, expect, type FrameLocator, type Page } from '@playwright/test';
import { fixtureCounts, purgeFormsAfter } from './fixtures/ddevFixture';

const SCREENSHOT_DIR = '/private/tmp/claude-502/s/574860502426/scratchpad';

async function login(page: Page): Promise<void> {
  await page.goto('/typo3/login');
  await page.locator('#t3-username, input[name="username"]').fill('e2e_admin');
  await page.locator('#t3-password, input[name="p_field"]').fill('E2ePassword123!');
  await page.locator('button[type="submit"]').click();
  await page.waitForURL(/\/typo3\//);
}

async function openBuilder(page: Page): Promise<FrameLocator> {
  await page.locator('[role="menuitem"]:has-text("FormStudio Builder"), a:has-text("FormStudio Builder")').first().click();
  const frame = page.frameLocator('iframe');
  await expect(frame.locator('.formstudio-builder-shell')).toBeVisible({ timeout: 15000 });
  return frame;
}

async function startBlankForm(frame: FrameLocator): Promise<void> {
  await frame.locator('button[data-action="form-menu"]').click();
  await frame.locator('[data-action="new-form"]').click();
  const gallery = frame.locator('[data-template-gallery="true"]');
  await expect(gallery).toBeVisible();
  await gallery.locator('[data-template-start-blank="true"]').click();
  await expect(gallery).toHaveCount(0);
}

async function addElement(page: Page, frame: FrameLocator, paletteType: string): Promise<void> {
  await frame.locator('.formstudio-pane-canvas .canvas-topbar button:has-text("+ Add Element")').click();
  const modal = page.locator('typo3-backend-modal dialog');
  await expect(modal).toBeVisible({ timeout: 10000 });
  await modal.locator(`button[data-palette-type="${paletteType}"]`).click();
  await expect(page.locator('typo3-backend-modal')).toHaveCount(0, { timeout: 10000 });
}

async function openOverview(frame: FrameLocator): Promise<void> {
  const btn = frame.locator('.module-docheader-buttons [data-formstudio-workspace-mode="overview"]');
  await btn.click();
  await expect(btn).toHaveClass(/active/);
  await expect(frame.locator('.formkit-overview')).toBeVisible();
}

async function confirmTypo3Modal(page: Page, name: 'ok' | 'cancel'): Promise<void> {
  const modal = page.locator('typo3-backend-modal dialog');
  await expect(modal).toBeVisible({ timeout: 10000 });
  await modal.locator(`button[name="${name}"]`).click();
  await expect(page.locator('typo3-backend-modal')).toHaveCount(0, { timeout: 10000 });
}

test.describe('Phase 3 editor UX', () => {
  // The UI "delete" only soft-deletes (deleted=1). Hard-purge everything this suite created so the dev DB does not accumulate rows.
  let maxFormUidBefore = 0;
  test.beforeAll(() => {
    maxFormUidBefore = fixtureCounts().maxFormUid;
  });
  test.afterAll(() => {
    purgeFormsAfter(maxFormUidBefore);
  });

  test.beforeEach(async ({ page }) => {
    await login(page);
  });

  test('Forms overview lists forms with usage column, filters by search, duplicates and deletes a copy', async ({ page }) => {
    const frame = await openBuilder(page);
    await openOverview(frame);

    const overview = frame.locator('.formkit-overview');
    await expect(overview.locator('thead th', { hasText: 'Usage' })).toBeVisible();
    const rows = overview.locator('tbody tr');
    await expect(rows.first()).toBeVisible();
    const total = await rows.count();
    expect(total).toBeGreaterThan(1);
    await expect(overview.locator('tbody tr').first()).toContainText(/Used on|Not used/);
    await page.screenshot({ path: `${SCREENSHOT_DIR}/phase3-overview.png` });

    // Search narrows the list down to matching rows only.
    const firstTitle = (await rows.first().locator('strong').first().innerText()).trim();
    const search = overview.locator('input[type="search"]');
    await search.fill(firstTitle);
    await expect(rows.first()).toContainText(firstTitle);
    const filtered = await rows.count();
    expect(filtered).toBeLessThanOrEqual(total);
    await search.fill('zzz-no-such-form-zzz');
    await expect(overview.locator('.formkit-overview-empty')).toBeVisible();
    await search.fill('');

    // Duplicate the first database form, then delete the copy again.
    const sourceRow = overview.locator('tbody tr').filter({ has: page.locator('.badge', { hasText: /^\s*DB\s*$/ }) }).first();
    const sourceTitle = (await sourceRow.locator('strong').first().innerText()).trim();
    const copyTitle = `${sourceTitle} (Copy)`;
    const copyRow = overview.locator('tbody tr').filter({ has: page.locator('strong', { hasText: copyTitle }) });
    const preexistingCopies = await copyRow.count();

    try {
      await sourceRow.locator('button:has-text("Duplicate")').click();
      await expect(copyRow).toHaveCount(preexistingCopies + 1, { timeout: 10000 });
    } finally {
      // Always remove every copy this test created.
      for (let guard = 0; guard < 5; guard++) {
        const current = await copyRow.count();
        if (current <= preexistingCopies) break;
        await copyRow.first().locator('button.btn-danger').click();
        await confirmTypo3Modal(page, 'ok');
        await expect(copyRow).toHaveCount(current - 1, { timeout: 10000 });
      }
    }
    await expect(copyRow).toHaveCount(preexistingCopies);
  });

  test('Builder undo/redo restores a deleted field and shows an unsaved-changes badge; discard modal protects switching forms', async ({ page }) => {
    const frame = await openBuilder(page);
    await startBlankForm(frame);

    const canvas = frame.locator('.formstudio-pane-canvas');
    const cards = canvas.locator('.canvas-fields-stack > .canvas-field-card[data-canvas-node-type="text"]');
    const base = await cards.count();
    await addElement(page, frame, 'text');
    await expect(cards).toHaveCount(base + 1);
    await expect(frame.locator('[data-unsaved-badge="true"]')).toBeVisible();

    // History snapshots are debounced (400 ms); let each edit settle as its own undo step.
    await page.waitForTimeout(700);

    // Delete the field, undo restores it, redo removes it again.
    await cards.last().click();
    await cards.last().locator('button[data-action="remove"]').click();
    await expect(cards).toHaveCount(base);
    await page.waitForTimeout(700);
    await frame.locator('button[data-action="undo"]').click();
    await expect(cards).toHaveCount(base + 1);
    await frame.locator('button[data-action="redo"]').click();
    await expect(cards).toHaveCount(base);
    await page.waitForTimeout(700);
    await frame.locator('button[data-action="undo"]').click();
    await expect(cards).toHaveCount(base + 1);

    // Rename the label, then undo reverts it.
    await cards.last().click();
    const labelInput = frame.locator('.inspector-form input[type="text"]').first();
    await labelInput.fill('Renamed for undo');
    await expect(cards.last()).toContainText('Renamed for undo');
    await page.waitForTimeout(700);
    await frame.locator('button[data-action="undo"]').click();
    await expect(cards.last()).not.toContainText('Renamed for undo');

    // Switching to another saved form shows the discard modal; cancel keeps the draft.
    const select = frame.locator('select.formkit-load-select');
    const options = select.locator('option:not([value="0"])');
    expect(await options.count()).toBeGreaterThan(0);
    const targetValue = await options.first().getAttribute('value');
    await select.selectOption(targetValue!);
    const modal = page.locator('typo3-backend-modal dialog');
    await expect(modal).toBeVisible({ timeout: 10000 });
    await expect(modal).toContainText(/unsaved|not been saved/i);
    await confirmTypo3Modal(page, 'cancel');
    await expect(cards).toHaveCount(base + 1);
    await expect(frame.locator('[data-unsaved-badge="true"]')).toBeVisible();
  });

  test('Duplicate field names show is-invalid feedback', async ({ page }) => {
    const frame = await openBuilder(page);
    await startBlankForm(frame);
    const cards = frame.locator('.formstudio-pane-canvas .canvas-fields-stack > .canvas-field-card[data-canvas-node-type="text"]');
    const base = await cards.count();
    await addElement(page, frame, 'text');
    await expect(cards).toHaveCount(base + 1);

    const setName = async (index: number, name: string): Promise<void> => {
      await cards.nth(index).click();
      const details = frame.locator('.advanced-disclosure');
      await details.evaluate((el) => ((el as HTMLDetailsElement).open = true));
      await details.locator('.input-with-action input').fill(name);
    };
    await setName(0, 'dup_name');
    await setName(1, 'dup_name');

    const nameInput = frame.locator('.advanced-disclosure .input-with-action input');
    await expect(nameInput).toHaveClass(/is-invalid/);
    await expect(frame.locator('#formkit-field-name-error')).toBeVisible();

    await nameInput.fill('unique_name');
    await expect(nameInput).not.toHaveClass(/is-invalid/);
  });

  test('JSON mode rejects invalid JSON and applies valid JSON', async ({ page }) => {
    const frame = await openBuilder(page);
    await startBlankForm(frame);
    await addElement(page, frame, 'text');

    await frame.locator('[data-inspector-tab="json"]').click();
    await frame.locator('#formkit-json-edit-toggle').check();

    const editor = frame.locator('textarea.formkit-json-editor');
    const apply = frame.locator('button[data-action="apply-json"]');
    await expect(editor).toBeVisible();

    await editor.fill('{ not valid json');
    await expect(frame.locator('#formkit-json-errors li').first()).toBeVisible();
    await expect(apply).toBeDisabled();

    await editor.fill(JSON.stringify([{ $formkit: 'text', name: 'json_added', label: 'Json Added Field' }]));
    await expect(frame.locator('#formkit-json-errors li')).toHaveCount(0);
    await expect(apply).toBeEnabled();
    await apply.click();

    const cards = frame.locator('.formstudio-pane-canvas .canvas-fields-stack > .canvas-field-card[data-canvas-node-type="text"]');
    await expect(cards).toHaveCount(1);
    await expect(cards.first()).toContainText('Json Added Field');
  });

  test('Submissions view offers date range inputs and pagination controls', async ({ page }) => {
    const frame = await openBuilder(page);
    const btn = frame.locator('.module-docheader-buttons [data-formstudio-workspace-mode="submissions"]');
    await btn.click();
    const manager = frame.locator('.submissions-manager');
    await expect(manager).toBeVisible();
    await expect(manager.locator('input[type="date"]')).toHaveCount(2);
    await expect(manager.locator('.submissions-table tbody tr').first()).toBeVisible({ timeout: 10000 });
    await expect(manager.locator('.submissions-pagination')).toBeVisible();
    await expect(manager.locator('.submissions-pagination .page-link').first()).toBeVisible();
    await page.screenshot({ path: `${SCREENSHOT_DIR}/phase3-submissions.png` });
  });

  test('Rich-text editor sanitizes pasted HTML without executing handlers (XSS regression) and supports dark mode', async ({ page }) => {
    const frame = await openBuilder(page);
    await startBlankForm(frame);
    await addElement(page, frame, 'html');

    const cards = frame.locator('.formstudio-pane-canvas .canvas-fields-stack > .canvas-field-card[data-canvas-node-type="html"]');
    await cards.first().click();

    const rte = frame.locator('.formkit-rte-field .formkit-rte-area').first();
    await expect(rte).toBeVisible();
    await rte.click();

    await rte.evaluate((el) => {
      (window as unknown as { __fkXss?: number }).__fkXss = undefined;
      const dt = new DataTransfer();
      dt.setData('text/html', '<p>Safe text</p><img src="x" onerror="window.__fkXss=1"><script>window.__fkXss=2</script>');
      dt.setData('text/plain', 'Safe text');
      el.dispatchEvent(new ClipboardEvent('paste', { clipboardData: dt, bubbles: true, cancelable: true }));
    });

    // Give a (hypothetical) failing image load time to fire its handler.
    await page.waitForTimeout(1000);
    await expect(rte).toContainText('Safe text');
    await expect(rte.locator('img')).toHaveCount(0);
    await expect(rte.locator('script')).toHaveCount(0);
    const flag = await frame.locator('body').evaluate(() => (window as unknown as { __fkXss?: number }).__fkXss);
    expect(flag).toBeUndefined();

    await page.screenshot({ path: `${SCREENSHOT_DIR}/phase3-builder-rte.png` });

    // Dark mode: TYPO3 marks the scheme on <html>; the builder root swaps its surface token.
    await frame.locator('html').evaluate((el) => el.setAttribute('data-color-scheme', 'dark'));
    const surface = await frame
      .locator('.formstudio-builder-root')
      .first()
      .evaluate((el) => getComputedStyle(el).getPropertyValue('--fk-surface').trim());
    expect(surface).toBe('#262626');
    await page.screenshot({ path: `${SCREENSHOT_DIR}/phase3-builder-dark.png` });
  });
});
