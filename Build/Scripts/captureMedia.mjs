#!/usr/bin/env node
/**
 * Captures light-mode Backend & Frontend screenshots and a Builder screencast
 * into Documentation/Images/ using Playwright against the local DDEV instance.
 *
 * Usage (from repository root):
 *   npm --prefix Build run media:capture
 *
 * Optional env vars:
 *   BASE_URL=https://core14-formstudio.ddev.site
 *   BE_USER=e2e_admin
 *   BE_PASS=E2ePassword123!
 *   FRONTEND_PATH=/        (optional; defaults to auto-placing a temporary contact form)
 */

import { chromium } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const REPO_ROOT = path.resolve(__dirname, '../..');
const DDEV_DIR = path.join(REPO_ROOT, 'core-14');
const OUT_DIR = path.join(REPO_ROOT, 'Documentation/Images');
const VIDEO_TMP_DIR = path.join(OUT_DIR, '.video-tmp');

const BASE_URL = (process.env.BASE_URL || 'https://core14-formstudio.ddev.site').replace(/\/$/, '');
const BE_USER = process.env.BE_USER || 'e2e_admin';
const BE_PASS = process.env.BE_PASS || 'E2ePassword123!';
const FRONTEND_PATH = process.env.FRONTEND_PATH || '';

fs.mkdirSync(OUT_DIR, { recursive: true });
fs.mkdirSync(VIDEO_TMP_DIR, { recursive: true });

function runFixture(args) {
  const quoted = args.map((a) => `'${String(a).replace(/'/g, `'\\''`)}'`).join(' ');
  const out = execFileSync(
    'ddev',
    ['exec', `cd /var/www/html && php ../Build/Scripts/e2eFixture.php ${quoted}`],
    { cwd: DDEV_DIR, encoding: 'utf-8' },
  );
  const line = out.trim().split('\n').filter((l) => l.startsWith('{')).pop();
  if (!line) {
    throw new Error(`e2eFixture produced no JSON: ${out}`);
  }
  return JSON.parse(line);
}

async function forceLightMode(page) {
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

async function loginBackend(page) {
  await page.goto(`${BASE_URL}/typo3/login`, { waitUntil: 'networkidle' });
  await forceLightMode(page);
  await page.locator('#t3-username, input[name="username"]').fill(BE_USER);
  await page.locator('#t3-password, input[name="p_field"]').fill(BE_PASS);
  await page.locator('button[type="submit"]').click();
  await page.waitForURL(/\/typo3\//, { timeout: 20000 });
  await page.waitForLoadState('networkidle');
  await forceLightMode(page);
}

async function openFormStudioModule(page) {
  const menuItem = page
    .locator('[role="menuitem"]:has-text("FormStudio Builder"), a:has-text("FormStudio Builder")')
    .first();
  await menuItem.waitFor({ state: 'visible', timeout: 15000 });
  await menuItem.click();
  const frame = page.frameLocator('iframe');
  await frame.locator('.formstudio-builder-shell').waitFor({ state: 'visible', timeout: 20000 });
  await page.waitForTimeout(600);
  await forceLightMode(page);
  return frame;
}

async function pause(ms = 900) {
  await new Promise((r) => setTimeout(r, ms));
}

async function captureScreenshots(browser, frontendUrl) {
  console.log('Capturing light-mode screenshots...');
  const context = await browser.newContext({
    viewport: { width: 1440, height: 900 },
    deviceScaleFactor: 2,
    colorScheme: 'light',
    ignoreHTTPSErrors: true,
  });
  const page = await context.newPage();

  // 1. Frontend form screenshot (light mode)
  await page.goto(frontendUrl, { waitUntil: 'networkidle' });
  await forceLightMode(page);
  await page.locator('.tx-formstudio-container form').first().waitFor({ state: 'visible', timeout: 15000 });
  await pause(500);
  const frontendOut = path.join(OUT_DIR, 'frontend-form-light.png');
  await page.screenshot({ path: frontendOut, fullPage: true });
  console.log(`  Saved ${path.relative(REPO_ROOT, frontendOut)}`);

  // 2. Backend screenshots (light mode)
  await loginBackend(page);
  const frame = await openFormStudioModule(page);

  // Overview workspace
  const overviewBtn = frame.locator('[data-formstudio-workspace-mode="overview"]');
  if (await overviewBtn.count()) {
    await overviewBtn.click();
    await frame.locator('.formkit-overview').waitFor({ state: 'visible', timeout: 10000 });
    await pause(500);
    await forceLightMode(page);
    const out = path.join(OUT_DIR, 'backend-overview-light.png');
    await page.screenshot({ path: out });
    console.log(`  Saved ${path.relative(REPO_ROOT, out)}`);
  }

  // Builder workspace (click Edit on first form or switch to builder tab)
  const firstEditBtn = frame.locator('.formkit-overview tbody tr button:has-text("Edit")').first();
  if (await firstEditBtn.count()) {
    await firstEditBtn.click();
  } else {
    await frame.locator('[data-formstudio-workspace-mode="builder"]').click();
  }
  await frame.locator('.canvas-field-card').first().waitFor({ state: 'visible', timeout: 15000 });
  await frame.locator('.canvas-field-card').first().click();
  await pause(600);
  await forceLightMode(page);
  await page.screenshot({ path: path.join(OUT_DIR, 'backend-builder-light.png') });
  console.log(`  Saved Documentation/Images/backend-builder-light.png`);

  // Styling workspace
  const stylingBtn = frame.locator('[data-formstudio-workspace-mode="styling"]');
  if (await stylingBtn.count()) {
    await stylingBtn.click();
    await frame.locator('.styling-workspace').waitFor({ state: 'visible', timeout: 10000 });
    await pause(500);
    await forceLightMode(page);
    await page.screenshot({ path: path.join(OUT_DIR, 'backend-styling-light.png') });
    console.log(`  Saved Documentation/Images/backend-styling-light.png`);
  }

  // Finishers workspace
  const finishersBtn = frame.locator('[data-formstudio-workspace-mode="finishers"]');
  if (await finishersBtn.count()) {
    await finishersBtn.click();
    await frame.locator('.finishers-workspace').first().waitFor({ state: 'visible', timeout: 10000 });
    await pause(500);
    await forceLightMode(page);
    await page.screenshot({ path: path.join(OUT_DIR, 'backend-finishers-light.png') });
    console.log(`  Saved Documentation/Images/backend-finishers-light.png`);
  }

  // Submissions workspace
  const submissionsBtn = frame.locator('[data-formstudio-workspace-mode="submissions"]');
  if (await submissionsBtn.count()) {
    await submissionsBtn.click();
    await frame.locator('.submissions-manager').waitFor({ state: 'visible', timeout: 10000 });
    await pause(600);
    await forceLightMode(page);
    await page.screenshot({ path: path.join(OUT_DIR, 'backend-submissions-light.png') });
    console.log(`  Saved Documentation/Images/backend-submissions-light.png`);
  }

  await context.close();
}

async function captureScreencast(browser) {
  console.log('Recording builder screencast...');
  const context = await browser.newContext({
    viewport: { width: 1280, height: 760 },
    colorScheme: 'light',
    ignoreHTTPSErrors: true,
    recordVideo: {
      dir: VIDEO_TMP_DIR,
      size: { width: 1280, height: 760 },
    },
  });
  const page = await context.newPage();
  const video = page.video();

  await loginBackend(page);
  const frame = await openFormStudioModule(page);
  await pause(900);

  // Switch to overview then open the first form in Builder
  const overviewBtn = frame.locator('[data-formstudio-workspace-mode="overview"]');
  if (await overviewBtn.count()) {
    await overviewBtn.click();
    await pause(1000);
    const editBtn = frame.locator('.formkit-overview tbody tr button:has-text("Edit")').first();
    if (await editBtn.count()) {
      await editBtn.click();
    } else {
      await frame.locator('[data-formstudio-workspace-mode="builder"]').click();
    }
  }

  await frame.locator('.canvas-field-card').first().waitFor({ state: 'visible', timeout: 15000 });
  await pause(900);

  // Select first field & highlight inspector tabs
  await frame.locator('.canvas-field-card').first().click();
  await pause(800);

  // Edit label, then demonstrate Undo & Redo
  const labelInput = frame.locator('.inspector-form input[type="text"]').first();
  if (await labelInput.count()) {
    const original = await labelInput.inputValue();
    await labelInput.fill(`${original} (Updated)`);
    await pause(900);
    const undoBtn = frame.locator('[data-action="undo"]');
    if (await undoBtn.isEnabled()) {
      await undoBtn.click();
      await pause(800);
    }
    const redoBtn = frame.locator('[data-action="redo"]');
    if (await redoBtn.isEnabled()) {
      await redoBtn.click();
      await pause(800);
      await undoBtn.click();
      await pause(600);
    }
  }

  // Visit Validation & Conditions tabs
  const validationTab = frame.locator('[data-inspector-tab="validation"]');
  if (await validationTab.count()) {
    await validationTab.click();
    await pause(1000);
  }
  const conditionsTab = frame.locator('[data-inspector-tab="conditions"]');
  if (await conditionsTab.count()) {
    await conditionsTab.click();
    await pause(1000);
  }
  await frame.locator('[data-inspector-tab="settings"]').click();
  await pause(600);

  // Switch to Interactive Preview
  await frame.locator('[data-canvas-mode="preview"]').click();
  await pause(1400);
  await frame.locator('[data-canvas-mode="design"]').click();
  await pause(800);

  // Brief peek at Full screen mode
  const fsBtn = frame.locator('[data-action="toggle-fullscreen"]').first();
  if (await fsBtn.count()) {
    await fsBtn.click();
    await pause(1200);
    await frame.locator('[data-action="toggle-fullscreen"]').first().click();
    await pause(700);
  }

  // Switch to Styling & Finishers
  const stylingBtn = frame.locator('[data-formstudio-workspace-mode="styling"]');
  if (await stylingBtn.count()) {
    await stylingBtn.click();
    await pause(1200);
  }
  const finishersBtn = frame.locator('[data-formstudio-workspace-mode="finishers"]');
  if (await finishersBtn.count()) {
    await finishersBtn.click();
    await pause(1200);
  }

  await context.close();

  const recordedPath = await video.path();
  const targetWebm = path.join(OUT_DIR, 'builder-walkthrough.webm');
  fs.renameSync(recordedPath, targetWebm);
  fs.rmSync(VIDEO_TMP_DIR, { recursive: true, force: true });
  console.log(`  Saved ${path.relative(REPO_ROOT, targetWebm)}`);

  // Also convert to animated GIF so TYPO3 render-guides embeds it inline via .. figure::
  const targetGif = path.join(OUT_DIR, 'builder-walkthrough.gif');
  try {
    execFileSync(
      'ffmpeg',
      [
        '-y',
        '-i',
        targetWebm,
        '-vf',
        'fps=8,scale=1024:-1:flags=lanczos,split[s0][s1];[s0]palettegen=max_colors=128:stats_mode=diff[p];[s1][p]paletteuse=dither=bayer:bayer_scale=3:diff_mode=rectangle',
        '-loop',
        '0',
        targetGif,
      ],
      { stdio: 'ignore' },
    );
    console.log(`  Saved ${path.relative(REPO_ROOT, targetGif)}`);
  } catch {
    console.warn('  Skipped GIF conversion (ffmpeg not found or failed).');
  }
}

async function main() {
  let tempFixture = null;
  let frontendUrl = FRONTEND_PATH ? `${BASE_URL}${FRONTEND_PATH}` : '';

  if (!frontendUrl) {
    console.log('Creating temporary showcase form via e2eFixture...');
    const imported = runFixture([
      'import',
      '/var/www/Tests/e2e/fixtures/forms/contact-demo.formstudio.json',
    ]);
    const placed = runFixture(['place', String(imported.formUid)]);
    tempFixture = { formUid: imported.formUid, pageUid: placed.pageUid };
    const placedPath = /^https?:\/\//i.test(placed.url)
      ? new URL(placed.url).pathname
      : placed.url;
    frontendUrl = `${BASE_URL}${placedPath}`;
  }

  const browser = await chromium.launch({ headless: true });
  try {
    await captureScreenshots(browser, frontendUrl);
    await captureScreencast(browser);
  } finally {
    await browser.close();
    if (tempFixture) {
      console.log('Cleaning up temporary showcase form...');
      runFixture(['cleanup', String(tempFixture.pageUid), String(tempFixture.formUid)]);
    }
  }

  console.log('\nDone! Media files written to Documentation/Images/');
}

main().catch((err) => {
  console.error(err);
  process.exit(1);
});
