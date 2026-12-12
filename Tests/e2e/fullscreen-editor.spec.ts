import { test, expect, type FrameLocator, type Page } from '@playwright/test';
import { fixtureCounts, importForm, purgeFormsAfter } from './fixtures/ddevFixture';

/**
 * Full-screen editor mode, resizable/collapsible inspector, canvas zoom and the compact header.
 * Uses a long imported fixture form (20 top-level fields); everything is hard-deleted afterwards.
 *
 * Set E2E_SCREENSHOT_DIR to additionally write review screenshots (1366x768 and 1512x860, light and dark).
 */
const SCREENSHOT_DIR = process.env.E2E_SCREENSHOT_DIR ?? '';
const LONG_FORM_TITLE = 'E2E Long Form';

async function login(page: Page): Promise<void> {
  await page.goto('/typo3/login');
  await page.locator('#t3-username, input[name="username"]').fill('e2e_admin');
  await page.locator('#t3-password, input[name="p_field"]').fill('E2ePassword123!');
  await page.locator('button[type="submit"]').click();
  await page.waitForURL(/\/typo3\//);
}

async function openLongForm(page: Page, formUid: number): Promise<FrameLocator> {
  await page.locator('[role="menuitem"]:has-text("FormStudio Builder"), a:has-text("FormStudio Builder")').first().click();
  const frame = page.frameLocator('iframe');
  await expect(frame.locator('.formstudio-builder-shell')).toBeVisible({ timeout: 15000 });
  await frame.locator('.formkit-load-select').selectOption({ value: String(formUid) });
  await expect(frame.locator('.formkit-active-form-title')).toHaveText(LONG_FORM_TITLE, { timeout: 10000 });
  await expect(frame.locator('.canvas-fields-stack > .canvas-field-card').first()).toBeVisible();
  return frame;
}

function moduleFrame(page: Page) {
  return page.frames().find((f) => f !== page.mainFrame() && /formstudio/.test(f.url()))!;
}

async function sidebarExpanded(page: Page): Promise<boolean> {
  return page.evaluate(() => document.querySelector('.t3js-scaffold')?.classList.contains('scaffold-sidebar-expanded') ?? false);
}

async function browserFullscreen(page: Page): Promise<boolean> {
  return page.evaluate(() => document.fullscreenElement !== null);
}

async function shot(page: Page, name: string): Promise<void> {
  if (SCREENSHOT_DIR) await page.screenshot({ path: `${SCREENSHOT_DIR}/${name}.png` });
}

async function cardLabels(frame: FrameLocator): Promise<string[]> {
  return frame.locator('.canvas-fields-stack > .canvas-field-card[data-canvas-node-id]').evaluateAll((els) =>
    els.map((el) => (el as HTMLElement).dataset.canvasNodeId ?? ''),
  );
}

test.describe.serial('Full-screen editor, inspector and zoom', () => {
  let maxFormUidBefore = 0;
  let countsBefore = fixtureCounts();
  let formUid = 0;

  test.beforeAll(() => {
    countsBefore = fixtureCounts();
    maxFormUidBefore = countsBefore.maxFormUid;
    formUid = importForm('Tests/e2e/fixtures/forms/long-form.formstudio.json').formUid;
  });

  test.afterAll(() => {
    purgeFormsAfter(maxFormUidBefore);
    expect(fixtureCounts()).toEqual({ ...countsBefore });
  });

  test.beforeEach(async ({ page }) => {
    await page.setViewportSize({ width: 1366, height: 768 });
    await login(page);
  });

  test('Compact header: title, form select, language and Save share one row; overflow menu holds New / Properties / Delete', async ({ page }) => {
    const frame = await openLongForm(page, formUid);
    const header = frame.locator('.formstudio-builder-header');
    const height = (await header.boundingBox())!.height;
    expect(height).toBeLessThan(60);
    // One row: all primary controls share (about) the same vertical centre.
    const centres: number[] = [];
    for (const sel of ['.formkit-active-form-title', '.formkit-load-select', '[data-language-select]', 'button[data-action="save-form"]', 'button[data-action="form-menu"]']) {
      const box = (await header.locator(sel).boundingBox())!;
      centres.push(box.y + box.height / 2);
    }
    expect(Math.max(...centres) - Math.min(...centres)).toBeLessThan(8);
    await expect(header.locator('button:has-text("Save Schema")')).toHaveCount(0);
    await expect(header.locator('button[data-action="save-form"]')).toHaveText('Save');

    await expect(frame.locator('.formstudio-form-menu-list')).toHaveCount(0);
    await header.locator('button[data-action="form-menu"]').click();
    const menu = frame.locator('.formstudio-form-menu-list');
    await expect(menu.locator('[data-action="new-form"]')).toBeVisible();
    await expect(menu.locator('[data-action="edit-form-properties"]')).toBeVisible();
    await expect(menu.locator('[data-action="delete-form"]')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(menu).toHaveCount(0);
    await shot(page, 'normal-1366x768');
  });

  test('Inspector controls stay inside the pane, also when resized to the minimum', async ({ page }) => {
    const frame = await openLongForm(page, formUid);
    await frame.locator('.canvas-field-card[data-canvas-node-type="text"]').first().click();
    const resizer = frame.locator('[data-inspector-resizer]');
    await resizer.focus();
    await page.keyboard.press('Home');
    await expect(resizer).toHaveAttribute('aria-valuenow', '300');
    const overflowing = await moduleFrame(page).evaluate(() => {
      const pane = document.querySelector('.formstudio-pane-inspector') as HTMLElement;
      const rect = pane.getBoundingClientRect();
      const bad: string[] = [];
      pane.querySelectorAll<HTMLElement>('input, select, textarea, button').forEach((el) => {
        const r = el.getBoundingClientRect();
        if (r.width > 0 && (r.right > rect.right - 1 || r.left < rect.left - 1)) bad.push(`${el.tagName}:${el.textContent?.trim() || el.getAttribute('placeholder')}`);
      });
      return { bad, scroll: pane.scrollWidth - pane.clientWidth };
    });
    expect(overflowing.bad).toEqual([]);
    expect(overflowing.scroll).toBeLessThanOrEqual(0);
  });

  test('Inspector: keyboard + drag resize, persisted after reload, max 50%, collapse to rail and re-open on selection', async ({ page }) => {
    let frame = await openLongForm(page, formUid);
    const resizer = frame.locator('[data-inspector-resizer]');
    await expect(resizer).toHaveAttribute('role', 'separator');
    await resizer.focus();
    const start = Number(await resizer.getAttribute('aria-valuenow'));
    await page.keyboard.press('ArrowLeft');
    await page.keyboard.press('ArrowLeft');
    await expect(resizer).toHaveAttribute('aria-valuenow', String(start + 32));

    // Pointer drag: 80px to the left makes it 80px wider.
    const box = (await resizer.boundingBox())!;
    await page.mouse.move(box.x + box.width / 2, box.y + 200);
    await page.mouse.down();
    await page.mouse.move(box.x + box.width / 2 - 80, box.y + 200, { steps: 6 });
    await page.mouse.up();
    const dragged = Number(await resizer.getAttribute('aria-valuenow'));
    expect(Math.abs(dragged - (start + 32 + 80))).toBeLessThanOrEqual(4);

    // Max is 50% of the editor width.
    await page.keyboard.press('End');
    const max = Number(await resizer.getAttribute('aria-valuenow'));
    const panesWidth = (await frame.locator('.formstudio-builder-panes').boundingBox())!.width;
    expect(max).toBeLessThanOrEqual(Math.floor(panesWidth / 2));
    expect(max).toBeGreaterThan(dragged);
    await shot(page, 'inspector-wide-1366x768');
    await page.keyboard.press('Home');
    await page.keyboard.press('ArrowLeft');
    const persisted = String(300 + 16);
    await expect(resizer).toHaveAttribute('aria-valuenow', persisted);

    await page.reload();
    frame = page.frameLocator('iframe');
    await expect(frame.locator('.formstudio-builder-shell')).toBeVisible({ timeout: 15000 });
    await expect(frame.locator('[data-inspector-resizer]')).toHaveAttribute('aria-valuenow', persisted);

    // Collapse -> narrow rail; selecting a field opens the inspector again.
    await frame.locator('button[data-action="collapse-inspector"]').click();
    await expect(frame.locator('[data-inspector-rail]')).toBeVisible();
    await expect(frame.locator('.formstudio-pane-inspector')).toHaveCount(0);
    await frame.locator('.formkit-load-select').selectOption({ value: String(formUid) });
    await expect(frame.locator('.formkit-active-form-title')).toHaveText(LONG_FORM_TITLE, { timeout: 10000 });
    const railWidth = (await frame.locator('[data-inspector-rail]').boundingBox())!.width;
    expect(railWidth).toBeLessThan(60);
    await shot(page, 'inspector-collapsed-1366x768');
    await page.reload();
    frame = page.frameLocator('iframe');
    await expect(frame.locator('[data-inspector-rail]')).toBeVisible({ timeout: 15000 });
    await frame.locator('.formkit-load-select').selectOption({ value: String(formUid) });
    await expect(frame.locator('.formkit-active-form-title')).toHaveText(LONG_FORM_TITLE, { timeout: 10000 });
    await frame.locator('.canvas-field-card[data-canvas-node-type="text"]').first().click();
    await expect(frame.locator('.formstudio-pane-inspector')).toBeVisible();
    await expect(frame.locator('[data-inspector-rail]')).toHaveCount(0);
    await expect(frame.locator('[data-inspector-resizer]')).toHaveAttribute('aria-valuenow', persisted);
    // Reset to the default width for later tests.
    await frame.locator('[data-inspector-resizer]').focus();
    await page.keyboard.press('Home');
    for (let i = 0; i < 5; i++) await page.keyboard.press('ArrowLeft');
  });

  test('Zoom level persists across reloads and scales the canvas', async ({ page }) => {
    let frame = await openLongForm(page, formUid);
    const zoom = frame.locator('.canvas-topbar [data-canvas-zoom]');
    await zoom.selectOption('75');
    await expect(frame.locator('.canvas-design-surface')).toHaveCSS('zoom', '0.75');
    await shot(page, 'zoom-75-1366x768');
    await zoom.selectOption('fit');
    const fitFactor = Number(await frame.locator('.canvas-design-surface').evaluate((el) => getComputedStyle(el).zoom));
    expect(fitFactor).toBeGreaterThan(0.5);
    expect(fitFactor).toBeLessThanOrEqual(1);
    await shot(page, 'zoom-fit-1366x768');
    await zoom.selectOption('80');
    await page.reload();
    frame = page.frameLocator('iframe');
    await expect(frame.locator('.formstudio-builder-shell')).toBeVisible({ timeout: 15000 });
    await frame.locator('.formkit-load-select').selectOption({ value: String(formUid) });
    await expect(frame.locator('.canvas-topbar [data-canvas-zoom]')).toHaveValue('80');
    await expect(frame.locator('.canvas-design-surface')).toHaveCSS('zoom', '0.8');
    await frame.locator('.canvas-topbar [data-canvas-zoom]').selectOption('100');
  });

  test('Full screen: compact toolbar, DocHeader covered, module menu collapsed and restored, Save works, drag-and-drop at 75%', async ({ page }) => {
    const frame = await openLongForm(page, formUid);
    const expandedBefore = await sidebarExpanded(page);
    await frame.locator('.canvas-topbar button[data-action="toggle-fullscreen"]').click();

    const toolbar = frame.locator('[data-fullscreen-toolbar]');
    await expect(toolbar).toBeVisible();
    // Real browser full screen on the TOP document (granted in headless Chromium; the layer works without it).
    await expect.poll(() => browserFullscreen(page), { timeout: 3000 }).toBe(true);
    await expect(frame.locator('.formstudio-builder-header')).toHaveCount(0);
    await expect(frame.locator('.canvas-topbar')).toHaveCount(0);
    await expect(toolbar.locator('.formkit-active-form-title')).toHaveText(LONG_FORM_TITLE);
    for (const sel of ['button[data-action="undo"]', 'button[data-action="redo"]', 'button[data-action="save-form"]', 'button[data-canvas-mode="preview"]', '[data-canvas-zoom]', 'button[data-action="toggle-fullscreen"]']) {
      await expect(toolbar.locator(sel)).toBeVisible();
    }

    // The fixed layer covers the module DocHeader: at the DocHeader's position the topmost element belongs to the editor.
    const covered = await moduleFrame(page).evaluate(() => {
      const docHeader = document.querySelector('.module-docheader') as HTMLElement | null;
      if (!docHeader) return 'no-docheader';
      const r = docHeader.getBoundingClientRect();
      const top = document.elementFromPoint(r.left + r.width / 2, r.top + Math.min(r.height / 2, 10));
      return top?.closest('.formstudio-builder-shell--fullscreen') ? 'covered' : `exposed:${top?.className}`;
    });
    expect(covered).toBe('covered');
    // Fills the whole module frame (rect inside the iframe viewport).
    const shell = await moduleFrame(page).evaluate(() => {
      const r = document.querySelector('.formstudio-builder-shell')!.getBoundingClientRect();
      return { x: r.x, y: r.y, w: r.width, h: r.height, vw: window.innerWidth, vh: window.innerHeight };
    });
    expect([shell.x, shell.y, shell.w, shell.h]).toEqual([0, 0, shell.vw, shell.vh]);
    if (expandedBefore) {
      await expect.poll(() => sidebarExpanded(page)).toBe(false);
    }
    await shot(page, 'fullscreen-1366x768');

    // Drag-and-drop reorder at the smallest zoom, inside full screen.
    await toolbar.locator('[data-canvas-zoom]').selectOption('75');
    const cards = frame.locator('.canvas-fields-stack > .canvas-field-card[data-canvas-node-id]');
    const before = await cardLabels(frame);
    await cards.nth(0).locator('.canvas-field-header, .canvas-field-meta').first().dragTo(cards.nth(2), { targetPosition: { x: 40, y: 10 } });
    await expect.poll(() => cardLabels(frame)).not.toEqual(before);
    const after = await cardLabels(frame);
    expect([...after].sort()).toEqual([...before].sort());
    await expect(frame.locator('[data-unsaved-badge="true"]')).toBeVisible();
    // Selection + inline editing still work at 75%.
    await cards.nth(3).click();
    await expect(cards.nth(3)).toHaveClass(/is-selected/);
    const labelInput = frame.locator('.formstudio-pane-inspector .inspector-form input[type="text"]').first();
    await labelInput.fill('Renamed in fullscreen');
    await expect(frame.locator('.canvas-fields-stack')).toContainText('Renamed in fullscreen');
    await shot(page, 'fullscreen-zoom-75-1366x768');

    // Undo restores the moved field order's snapshot step (history keeps working).
    await expect(toolbar.locator('button[data-action="undo"]')).toBeEnabled();

    // Save inside full screen.
    await toolbar.locator('button[data-action="save-form"]').click();
    await expect(frame.locator('[data-unsaved-badge="true"]')).toHaveCount(0, { timeout: 10000 });
    await expect(page.locator('typo3-notification-message').first()).toBeVisible({ timeout: 10000 });

    // Exit: layer gone, header back, module menu state restored.
    await toolbar.locator('button[data-action="toggle-fullscreen"]').click();
    await expect(toolbar).toHaveCount(0);
    await expect.poll(() => browserFullscreen(page)).toBe(false);
    await expect(frame.locator('.formstudio-builder-header')).toBeVisible();
    await expect.poll(() => sidebarExpanded(page)).toBe(expandedBefore);
    await frame.locator('.canvas-topbar [data-canvas-zoom]').selectOption('100');
  });

  test('Full screen: keyboard shortcut toggles, Esc leaves, collapsed module menu stays collapsed on exit', async ({ page }) => {
    const frame = await openLongForm(page, formUid);
    // Collapse the module menu through its own toggle first.
    if (await sidebarExpanded(page)) {
      await page.locator('typo3-backend-sidebar-toggle').click();
      await expect.poll(() => sidebarExpanded(page)).toBe(false);
    }
    await frame.locator('.canvas-topbar').click({ position: { x: 5, y: 5 } });
    await page.keyboard.press('Alt+Shift+KeyF');
    await expect(frame.locator('[data-fullscreen-toolbar]')).toBeVisible();
    // Real browser full screen is requested on the TOP document; headless Chromium may or may not grant it.
    const browserFs = await expect.poll(() => browserFullscreen(page), { timeout: 3000 }).toBe(true).then(() => true, () => false);
    test.info().annotations.push({ type: 'browser-fullscreen', description: String(browserFs) });
    if (browserFs) {
      // Leaving real full screen (what Esc does) must leave the whole mode.
      await page.evaluate(() => document.exitFullscreen());
      await expect(frame.locator('[data-fullscreen-toolbar]')).toHaveCount(0);
    } else {
      await page.keyboard.press('Escape');
      await expect(frame.locator('[data-fullscreen-toolbar]')).toHaveCount(0);
    }
    expect(await sidebarExpanded(page)).toBe(false);
    // Put the module menu back for the following specs.
    await page.locator('typo3-backend-sidebar-toggle').click();
    await expect.poll(() => sidebarExpanded(page)).toBe(true);
  });

  test('Screenshots at 1512x860, light and dark: normal, full screen, zoom 75% and Fit', async ({ page }) => {
    for (const scheme of ['light', 'dark'] as const) {
      await page.setViewportSize({ width: 1512, height: 860 });
      await page.emulateMedia({ colorScheme: scheme });
      await page.goto('/typo3/');
      const frame = await openLongForm(page, formUid);
      await shot(page, `normal-1512x860-${scheme}`);
      await frame.locator('.canvas-topbar button[data-action="toggle-fullscreen"]').click();
      await expect(frame.locator('[data-fullscreen-toolbar]')).toBeVisible();
      await frame.locator('.canvas-field-card[data-canvas-node-type="text"]').first().click();
      await shot(page, `fullscreen-1512x860-${scheme}`);
      await frame.locator('[data-fullscreen-toolbar] [data-canvas-zoom]').selectOption('75');
      await shot(page, `fullscreen-zoom-75-1512x860-${scheme}`);
      await frame.locator('[data-fullscreen-toolbar] [data-canvas-zoom]').selectOption('fit');
      await shot(page, `fullscreen-zoom-fit-1512x860-${scheme}`);
      await frame.locator('[data-fullscreen-toolbar] [data-canvas-zoom]').selectOption('100');

      await frame.locator('[data-fullscreen-toolbar] button[data-action="toggle-fullscreen"]').click();
      await expect(frame.locator('[data-fullscreen-toolbar]')).toHaveCount(0);
    }
    await page.emulateMedia({ colorScheme: null });
  });

  test('Full screen: TYPO3 modals (Add Element) render above the layer', async ({ page }) => {
    const frame = await openLongForm(page, formUid);
    await frame.locator('.canvas-topbar button[data-action="toggle-fullscreen"]').click();
    await frame.locator('[data-fullscreen-toolbar] button:has-text("+ Add Element")').click();
    const modal = page.locator('typo3-backend-modal dialog');
    await expect(modal).toBeVisible({ timeout: 10000 });
    await modal.locator('button[data-palette-type="text"]').click();
    await expect(page.locator('typo3-backend-modal')).toHaveCount(0, { timeout: 10000 });
    await expect(frame.locator('.canvas-fields-stack > .canvas-field-card')).toHaveCount(21);
    await frame.locator('[data-fullscreen-toolbar] button[data-action="toggle-fullscreen"]').click();
  });
});
