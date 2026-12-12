import { test, expect } from '@playwright/test';
import { MailpitClient } from './fixtures/mailpit';
import { cleanupFixture, importForm, placeForm } from './fixtures/ddevFixture';

test.describe('FormKit Frontend E2E with ALTCHA PoW, FAL Upload & Mailpit', () => {
  const mailpit = new MailpitClient();
  let fixture: { formUid: number; pageUid: number; url: string } | null = null;
  let mailId = '';

  // The form is imported from a committed .formstudio.json and placed on a throw-away page, so the test does not
  // depend on whatever content element the development instance currently shows on /contact.
  test.beforeEach(() => {
    const imported = importForm('Tests/e2e/fixtures/complete-showcase-form.json');
    const placed = placeForm(imported.formUid);
    fixture = { formUid: imported.formUid, pageUid: placed.pageUid, url: placed.url };
  });

  test.afterEach(async () => {
    if (fixture) {
      cleanupFixture(fixture.pageUid, fixture.formUid);
      fixture = null;
    }
    if (mailId) {
      await mailpit.deleteMessages([mailId]).catch(() => undefined);
      mailId = '';
    }
  });

  test('Mounts FormStudio form, uploads real PDF, solves ALTCHA PoW, and delivers email with attachment via Mailpit', async ({ page }) => {
    const unique = Math.random().toString(36).slice(2, 8);
    const fullName = `E2E Tester ${unique}`;
    await page.goto(fixture!.url);

    // 1. Verify page and mount container
    const mountContainer = page.locator('.tx-formstudio-frontend-mount');
    await expect(mountContainer).toBeVisible();

    // 2. Verify FormKit Vue hydration
    const formElement = page.locator('.tx-formstudio-container form');
    await expect(formElement).toBeVisible({ timeout: 10000 });

    // 3. Verify select and radio options exist in the DOM
    const deptSelect = page.locator('select[name="department"]');
    await expect(deptSelect).toBeVisible();
    await expect(deptSelect.locator('option')).toHaveCount(5);

    const radioEmail = page.locator('input[type="radio"][value="email"]');
    const radioPhone = page.locator('input[type="radio"][value="phone"]');
    await expect(radioEmail).toBeVisible();
    await expect(radioPhone).toBeVisible();

    // 4. Fill in form fields
    await page.locator('input[name="full_name"]').fill(fullName);
    await page.locator('input[name="email_address"]').fill('tester@rvu.example.org');
    await page.locator('input[name="attendees"]').fill('2');
    await deptSelect.selectOption('admissions');
    await radioEmail.check();

    await page.locator('input[name="street"], input[name$="street"]').fill('Campus Allee 100');
    await page.locator('input[name="city"], input[name$="city"]').fill('Rheintal');
    await page.locator('input[name="zip_code"], input[name$="zip_code"]').fill('55411');

    // 5. Upload a real binary PDF file
    const samplePdfBuffer = Buffer.from(
      '%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\n%%EOF\n',
      'utf-8'
    );
    await page.locator('input[type="file"][name="documents"]').setInputFiles({
      name: 'application-cv.pdf',
      mimeType: 'application/pdf',
      buffer: samplePdfBuffer,
    });

    await page
      .locator('textarea[name="message"]')
      .fill('Hello from Playwright automated E2E test verifying ALTCHA PoW, FAL upload, Mailpit and DB!');
    await page.locator('input[name="privacy_consent"]').check();

    // 6. Solve real cryptographic ALTCHA Proof-of-Work challenge in the browser
    const altchaBtn = page.locator('[data-altcha-widget="true"] button[role="checkbox"]');
    await expect(altchaBtn).toBeVisible();
    await expect(altchaBtn).toHaveAttribute('aria-checked', 'false');
    await altchaBtn.click();
    await expect(altchaBtn).toHaveAttribute('aria-checked', 'true', { timeout: 15000 });

    // 7. Submit Form
    const submitBtn = page.locator('button[type="submit"]');
    await expect(submitBtn).toBeEnabled();
    await submitBtn.click();

    // 8. Verify Frontend Success Banner
    const successBanner = page.locator('.tx-formstudio-success-banner');
    await expect(successBanner).toBeVisible({ timeout: 10000 });
    await expect(successBanner).toContainText('Thank you! Your submission has been received.');

    // 9. Verify Email received in Mailpit with all fields and PDF attachment
    const receivedEmail = await mailpit.waitForMessage(
      (msg) => msg.Subject.includes('New Complete FormKit Showcase Submission') && msg.Snippet.includes(fullName),
      15000
    );
    mailId = receivedEmail.ID;

    expect(receivedEmail).toBeDefined();
    expect(receivedEmail.To[0].Address).toBe('admissions@rvu.example.org');
    expect(receivedEmail.From.Address).toBe('noreply@rvu.example.org');

    const emailDetail = await mailpit.getMessageDetail(receivedEmail.ID);
    expect(emailDetail.Text).toContain(`Full Name (full_name): ${fullName}`);
    expect(emailDetail.Text).toContain('Email Address (email_address): tester@rvu.example.org');
    expect(emailDetail.Text).toContain('Inquiry Department (department): Admissions & Enrollment (admissions)');
    expect(emailDetail.Text).toContain('Mailing Address / Street & House Number (address.street): Campus Allee 100');
    expect(emailDetail.Text).toContain('application-cv');
    expect(emailDetail.Text).toContain('application/pdf');
    expect(emailDetail.HTML).toContain(fullName);
    expect(emailDetail.HTML).toContain('Admissions &amp; Enrollment (admissions)');

    // Verify PDF attachment was attached by EmailFinisher
    expect(emailDetail.Attachments).toBeDefined();
    expect((emailDetail.Attachments ?? []).length).toBeGreaterThanOrEqual(1);
    const pdfAttachment = (emailDetail.Attachments ?? []).find((a) =>
      a.FileName.startsWith('application-cv') && a.FileName.endsWith('.pdf')
    );
    expect(pdfAttachment).toBeDefined();
    expect(pdfAttachment?.ContentType).toBe('application/pdf');
  });
});
