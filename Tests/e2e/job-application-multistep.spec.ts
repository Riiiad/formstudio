import { test, expect, type FrameLocator, type Page } from '@playwright/test';
import { MailpitClient } from './fixtures/mailpit';
import { cleanupFixture, placeForm } from './fixtures/ddevFixture';

/**
 * Reference multi-step form: the built-in "Job Application" template, created through the template gallery
 * (the real template, not a copy), saved, placed on a throw-away page and walked through on the frontend.
 */
const PDF = Buffer.from(
  '%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\n%%EOF\n',
  'utf-8',
);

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

test.describe('Job Application multi-step form (backend builder, frontend, submission)', () => {
  test.setTimeout(150000);

  test('template -> builder -> save -> frontend walk-through -> submission', async ({ page }) => {
    const unique = Math.random().toString(36).slice(2, 8);
    const applicantName = `E2E Applicant ${unique}`;
    const applicantEmail = `applicant-${unique}@example.org`;
    const formTitle = `E2E Job Application ${unique}`;
    const consoleErrors: string[] = [];
    const mailpit = new MailpitClient();
    let formUid = 0;
    let pageUid = 0;
    let mailId = '';

    page.on('pageerror', (err) => consoleErrors.push(`pageerror: ${err.message}`));
    page.on('console', (msg) => {
      if (msg.type() === 'error') consoleErrors.push(`console.error: ${msg.text()}`);
    });

    try {
      // ---- (a) Backend: create from the template gallery -------------------------------------------------
      await login(page);
      const frame = await openBuilder(page);
      await frame.locator('button[data-action="form-menu"]').click();
      await frame.locator('[data-action="new-form"]').click();
      const gallery = frame.locator('[data-template-gallery="true"]');
      await expect(gallery).toBeVisible();
      await gallery.locator('[data-template-card="job_application"]').click();
      await gallery.locator('[data-template-title-input="true"]').fill(formTitle);
      await gallery.locator('[data-template-use-btn="true"]').click();
      await expect(gallery).toHaveCount(0);

      // Design canvas: multi-step container with two steps and the expected fields.
      const canvas = frame.locator('.formstudio-pane-canvas');
      await expect(canvas.locator('[data-canvas-node-type="multi-step"]')).toHaveCount(1);
      await expect(canvas.locator('[data-canvas-node-type="step"]')).toHaveCount(2);
      for (const type of ['text', 'email', 'tel', 'select', 'date', 'file', 'textarea']) {
        await expect(canvas.locator(`[data-canvas-node-type="${type}"]`)).toHaveCount(1);
      }
      await expect(canvas).toContainText('Personal Details');
      await expect(canvas).toContainText('Role & CV');

      // Live Preview: renders the wizard (regression: a circular summary schema made it blank), tabs + review step,
      // and "Next" is blocked while required fields of the current step are empty.
      await frame.locator('[data-canvas-mode="preview"]').click();
      const preview = frame.locator('.live-preview-box');
      await expect(preview.locator('.formkit-tab')).toHaveCount(3);
      await expect(preview.locator('.formkit-tab').nth(2)).toContainText('Review & Confirm');
      const pvStep = (i: number) => preview.locator('.formkit-step').nth(i);
      await expect(pvStep(0)).toBeVisible();
      await pvStep(0).locator('button[data-next="true"]').click();
      await expect(pvStep(0)).toBeVisible();
      await expect(pvStep(1)).toBeHidden();
      await preview.locator('input[name="applicant_name"]').fill('Preview Person');
      await preview.locator('input[name="applicant_email"]').fill('preview@example.org');
      await preview.locator('input[name="applicant_phone"]').fill('12345');
      await pvStep(0).locator('button[data-next="true"]').click();
      await expect(pvStep(1)).toBeVisible();
      await pvStep(1).locator('button[data-next="true"]').click();
      await expect(pvStep(2)).toBeVisible();
      await expect(pvStep(2)).toContainText('Preview Person');
      await expect(pvStep(2)).toContainText('preview@example.org');
      await frame.locator('[data-canvas-mode="design"]').click();

      // Save and read the uid back from the status line.
      await frame.locator('button[data-action="save-form"]').click();
      const status = frame.locator('.formstudio-status-line');
      await expect(status).toContainText(/Form "[^"]+" saved \(UID \d+\)/, { timeout: 15000 });
      formUid = Number(/saved \(UID (\d+)\)/.exec((await status.textContent()) ?? '')?.[1] ?? 0);
      expect(formUid).toBeGreaterThan(0);

      // ---- (b) Place it on a throw-away page ---------------------------------------------------------------
      const placed = placeForm(formUid);
      pageUid = placed.pageUid;

      // ---- (c) Frontend walk-through ----------------------------------------------------------------------
      const feResponses: Array<{ url: string; status: number; body: string }> = [];
      page.on('response', async (res) => {
        if (res.url().includes('/_formstudio/submit')) {
          feResponses.push({ url: res.url(), status: res.status(), body: await res.text().catch(() => '') });
        }
      });
      consoleErrors.length = 0;
      await page.goto(placed.url);
      const form = page.locator('.tx-formstudio-container form');
      await expect(form).toBeVisible({ timeout: 10000 });
      const tabs = form.locator('.formkit-tab');
      await expect(tabs).toHaveCount(3);
      const step = (i: number) => form.locator('.formkit-step').nth(i);
      const next = (i: number) => step(i).locator('button[data-next="true"]');

      // Step 1: required validation blocks "Next".
      await next(0).click();
      await expect(step(0)).toBeVisible();
      await expect(step(1)).toBeHidden();
      await expect(step(0).locator('.formkit-messages .formkit-message').first()).toBeVisible();
      await form.locator('input[name="applicant_name"]').fill(applicantName);
      await form.locator('input[name="applicant_email"]').fill('not-an-email');
      await form.locator('input[name="applicant_phone"]').fill('+49 123 456789');
      await next(0).click();
      await expect(step(0)).toBeVisible(); // invalid e-mail still blocks
      await form.locator('input[name="applicant_email"]').fill(applicantEmail);
      await next(0).click();
      await expect(step(1)).toBeVisible();

      // Step 2: select, date, PDF upload, textarea.
      await form.locator('select[name="position"]').selectOption('backend');
      await form.locator('input[name="earliest_start_date"]').fill('2027-01-15');
      await form.locator('input[name="resume_pdf"]').setInputFiles({ name: 'cv-e2e.pdf', mimeType: 'application/pdf', buffer: PDF });
      await form.locator('textarea[name="cover_note"]').fill(`Cover note ${unique}`);
      await next(1).click();

      // Review step shows what was entered (live, not stale from mount time).
      await expect(step(2)).toBeVisible();
      const summary = step(2).locator('.tx-formstudio-confirmation-summary');
      await expect(summary).toContainText(applicantName);
      await expect(summary).toContainText(applicantEmail);
      await expect(summary).toContainText('+49 123 456789');
      await expect(summary).toContainText('Backend / TYPO3 Engineer');
      await expect(summary).toContainText('2027-01-15');
      await expect(summary).toContainText('cv-e2e.pdf');
      await expect(summary).toContainText(`Cover note ${unique}`);

      // Submit.
      await form.locator('button[type="submit"]').click();
      await expect(page.locator('.tx-formstudio-success-banner')).toContainText('Thank you! Your submission has been received.', { timeout: 15000 });
      expect(feResponses).toHaveLength(1);
      expect(feResponses[0].status).toBe(200);
      expect(JSON.parse(feResponses[0].body)).toMatchObject({ submitted: true });
      expect(consoleErrors, `frontend console errors:\n${consoleErrors.join('\n')}`).toEqual([]);

      // ---- (d) Submission arrived (backend list, nested values) -------------------------------------------
      await page.goto('/typo3/');
      const frame2 = await openBuilder(page);
      await frame2.locator('[data-formstudio-workspace-mode="submissions"]').click();
      const manager = frame2.locator('.submissions-manager');
      await expect(manager).toBeVisible();
      await manager.locator('select').first().selectOption({ value: String(formUid) });
      const rows = manager.locator('tbody tr');
      await expect(rows).toHaveCount(1, { timeout: 10000 });
      await rows.first().locator('button:has-text("Details")').click();
      const details = page.locator('typo3-backend-modal [data-drawer-fields]');
      await expect(details).toContainText(applicantName);
      await expect(details).toContainText('personal_info');
      await expect(details).toContainText('application_steps');
      await expect(details).toContainText(applicantEmail);
      await expect(details).toContainText('backend');
      await expect(details).toContainText('2027-01-15');
      await expect(details).toContainText(`Cover note ${unique}`);
      await expect(details).toContainText('resume_pdf');

      // Template email finisher: attachment + reply-to resolved from the nested step value.
      const mail = await mailpit.waitForMessage((m) => m.Subject === 'New Application: backend' && m.To.some((t) => t.Address === 'hr@example.org'), 15000);
      mailId = mail.ID;
      const detail = await mailpit.getMessageDetail(mail.ID);
      expect(detail.Text).toContain(applicantName);
      expect(detail.ReplyTo?.[0]?.Address).toBe(applicantEmail);
      expect((detail.Attachments ?? []).some((a) => a.FileName.startsWith('cv-e2e') && a.FileName.endsWith('.pdf'))).toBe(true);

      // Delete the submission through the UI from the open drawer (GDPR erase), as a user would.
      await page.locator('typo3-backend-modal [data-drawer-action="delete"]').click();
      await page.locator('typo3-backend-modal button[name="ok"]').click();
      await expect(page.locator('typo3-backend-modal')).toHaveCount(0, { timeout: 10000 });
      await expect(rows).toHaveCount(0, { timeout: 10000 });
    } finally {
      // ---- (e) cleanup: page, content, form (+ any submissions left) and the mail ---------------------------
      if (pageUid > 0 || formUid > 0) {
        cleanupFixture(pageUid, formUid || undefined);
      }
      if (mailId) {
        await mailpit.deleteMessages([mailId]).catch(() => undefined);
      }
    }
  });
});
