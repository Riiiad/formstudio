import { test, expect } from '@playwright/test';
import { fixtureCounts, purgeFormsAfter } from './fixtures/ddevFixture';

test.describe('FormStudio Backend Visual Builder & Options Inspector', () => {
  // The UI "delete" only soft-deletes (deleted=1). Hard-purge everything this suite created so the dev DB does not accumulate rows.
  let maxFormUidBefore = 0;
  test.beforeAll(() => {
    maxFormUidBefore = fixtureCounts().maxFormUid;
  });
  test.afterAll(() => {
    purgeFormsAfter(maxFormUidBefore);
  });

  test.beforeEach(async ({ page }) => {
    // 1. Log in to TYPO3 Backend
    await page.goto('/typo3/login');
    await page.locator('#t3-username, input[name="username"]').fill('e2e_admin');
    await page.locator('#t3-password, input[name="p_field"]').fill('E2ePassword123!');
    await page.locator('button[type="submit"]').click();

    // 2. Wait for backend dashboard to load
    await page.waitForURL(/\/typo3\//);
  });

  test('Opens FormStudio Builder, adds elements via native TYPO3 Modal, configures Finishers tab, and saves', async ({ page }) => {
    // Click "FormStudio Builder" in the backend module navigation
    await page.locator('[role="menuitem"]:has-text("FormStudio Builder"), a:has-text("FormStudio Builder")').first().click();

    // The backend module renders inside the main content iframe
    const frame = page.frameLocator('iframe');

    // Verify spacious 2-pane WYSIWYG layout (no redundant left palette or split tree; mode tabs in native TYPO3 module-docheader)
    const shell = frame.locator('.formstudio-builder-shell');
    await expect(shell).toBeVisible({ timeout: 15000 });
    await expect(frame.locator('.formstudio-pane-palette')).toHaveCount(0);
    await expect(frame.locator('.canvas-structure-list')).toHaveCount(0);
    await expect(frame.locator('.formkit-mode-switcher')).toHaveCount(0);

    const docHeaderButtons = frame.locator('.module-docheader-buttons');
    await expect(docHeaderButtons.locator('[data-formstudio-workspace-mode="builder"]')).toHaveClass(/active/);
    await expect(docHeaderButtons.locator('[data-formstudio-workspace-mode="styling"]')).toBeVisible();
    await expect(docHeaderButtons.locator('[data-formstudio-workspace-mode="finishers"]')).toBeVisible();
    await expect(docHeaderButtons.locator('[data-formstudio-workspace-mode="submissions"]')).toBeVisible();

    const canvas = frame.locator('.formstudio-pane-canvas');
    await expect(canvas).toBeVisible();

    const inspector = frame.locator('.formstudio-pane-inspector');
    await expect(inspector).toBeVisible();

    // Helper: pick an element from TYPO3's native standard modal (<typo3-backend-modal><dialog> in top window)
    const selectFromTypo3Modal = async (
      paletteType: string,
      options?: { search?: string; expectedTitle?: string }
    ) => {
      const modal = page.locator('typo3-backend-modal dialog');
      await expect(modal).toBeVisible({ timeout: 10000 });
      if (options?.expectedTitle) {
        await expect(modal).toContainText(options.expectedTitle);
      }
      if (options?.search) {
        await modal.locator('input[type="search"]').fill(options.search);
      }
      await modal.locator(`button[data-palette-type="${paletteType}"]`).click();
      await expect(page.locator('typo3-backend-modal')).toHaveCount(0, { timeout: 10000 });
    };

    // Open the pre-configured Form Template Gallery via "+ New Form"
    await frame.locator('button[data-action="form-menu"]').click();
    await frame.locator('[data-action="new-form"]').click();
    const gallery = frame.locator('[data-template-gallery="true"]');
    await expect(gallery).toBeVisible();
    await expect(gallery.locator('[data-template-card]')).toHaveCount(6);

    // Select the Lead template and verify the soft-styled interactive preview renders and toggles cleanly
    await gallery.locator('[data-template-card="lead"]').click();
    await expect(gallery.locator('[data-template-preview-panel="true"]')).toContainText('Lead Form');
    await gallery.locator('[data-template-preview-toggle="true"]').uncheck();
    await expect(gallery.locator('[data-template-preview-panel="true"]')).toHaveCount(0);
    await gallery.locator('[data-template-preview-toggle="true"]').check();
    await expect(gallery.locator('[data-template-preview-panel="true"]')).toBeVisible();

    // Start a blank form from the gallery and verify Edit Properties modal updates the title
    await gallery.locator('[data-template-start-blank="true"]').click();
    await expect(gallery).toHaveCount(0);

    await frame.locator('button[data-action="form-menu"]').click();
    await frame.locator('[data-action="edit-form-properties"]').click();
    const editModal = page.locator('typo3-backend-modal dialog');
    await expect(editModal).toBeVisible({ timeout: 10000 });
    await editModal.locator('[data-form-prop-title="true"]').fill('E2E Modal Form Updated');
    await editModal.locator('button:has-text("Apply")').click();
    await expect(page.locator('typo3-backend-modal')).toHaveCount(0, { timeout: 10000 });
    await expect(frame.locator('.formkit-active-form-title')).toHaveText('E2E Modal Form Updated');

    // Add a Select node via TYPO3 standard modal
    await canvas.locator('.canvas-topbar button:has-text("+ Add Element")').click();
    await selectFromTypo3Modal('select');

    // Verify select node renders directly in the WYSIWYG canvas and click it to inspect
    const selectCard = canvas.locator('.canvas-field-card[data-canvas-node-type="select"]').first();
    await expect(selectCard).toBeVisible();
    await selectCard.click();

    // Test direct Up-Arrow reordering right on the rendered field card
    await selectCard.locator('button[data-action="move-up"]').click();
    await expect(canvas.locator('.canvas-fields-stack > .canvas-field-card').first()).toHaveAttribute('data-canvas-node-type', 'select');

    // Inspect Choices & Options in Right Pane
    const optionsSection = inspector.locator('.inspector-options-section');
    await expect(optionsSection).toBeVisible();
    await expect(optionsSection.locator('h4')).toHaveText(/Options/);

    // Click "+ Add Option"
    const addOptionBtn = optionsSection.locator('button.btn-add-option');
    await addOptionBtn.click();

    // Fill in the new option's label and value
    const optionRows = optionsSection.locator('.option-row');
    const newRow = optionRows.last();
    const labelInput = newRow.locator('input[placeholder="Visible Label"]');
    const valueInput = newRow.locator('input[placeholder="submitted_value"]');

    await labelInput.fill('VIP Priority Service');
    await valueInput.fill('vip_service');

    // Verify the WYSIWYG field card immediately renders the new option
    const designSelect = selectCard.locator('select');
    await expect(designSelect).toBeVisible();
    await expect(designSelect.locator('option:has-text("VIP Priority Service")')).toHaveCount(1);

    // Add a Radio group node via TYPO3 standard modal
    await canvas.locator('.canvas-topbar button:has-text("+ Add Element")').click();
    await selectFromTypo3Modal('radio');

    // Select the radio card directly in the WYSIWYG canvas
    const radioCard = canvas.locator('.canvas-field-card[data-canvas-node-type="radio"]').first();
    await radioCard.click();

    // Add option to the radio group
    await addOptionBtn.click();
    const radioOptionRows = optionsSection.locator('.option-row');
    const newRadioRow = radioOptionRows.last();
    await newRadioRow.locator('input[placeholder="Visible Label"]').fill('Express Courier');
    await newRadioRow.locator('input[placeholder="submitted_value"]').fill('express');

    // Verify WYSIWYG card renders the new radio choice
    await expect(radioCard.locator('label:has-text("Express Courier")')).toBeVisible();

    // Add a conditional Text field ("VIP Notes"), configure Validation & Conditions visually
    await canvas.locator('.canvas-topbar button:has-text("+ Add Element")').click();
    await selectFromTypo3Modal('text');
    await inspector.locator('input[placeholder="e.g. Full Name"]').fill('VIP Notes');

    // Visual Validation Builder: switch to Validation tab and add a Text Length rule without typing raw syntax
    await inspector.locator('[data-inspector-tab="validation"]').click();
    const validationBuilder = inspector.locator('[data-validation-builder="true"]');
    await expect(validationBuilder).toBeVisible();
    await expect(validationBuilder.locator('[data-validation-required-toggle="true"]')).toBeChecked();
    await validationBuilder.locator('[data-validation-rule-select="true"]').selectOption('length');
    await validationBuilder.locator('[data-validation-rule-add="true"]').click();
    await expect(validationBuilder.locator('[data-validation-rule="length"]')).toBeVisible();
    await expect(inspector.locator('[data-inspector-tab="validation"] .inspector-tab-badge')).toHaveText('2');

    // Visual Condition Builder: show "VIP Notes" only when "Choose an Option" equals "VIP Priority Service"
    await inspector.locator('[data-inspector-tab="conditions"]').click();
    const conditionBuilder = inspector.locator('[data-condition-builder="true"]');
    await expect(conditionBuilder).toBeVisible();
    await conditionBuilder.locator('[data-condition-toggle="true"]').check();
    await conditionBuilder.locator('[data-condition-field-select="true"]').selectOption('selection');
    await conditionBuilder.locator('[data-condition-value-input="true"]').selectOption('vip_service');
    await expect(conditionBuilder.locator('[data-condition-summary="true"]')).toContainText('VIP Priority Service');

    // Switch to Interactive Preview mode to verify live conditional visibility
    await canvas.locator('button[data-canvas-mode="preview"]').click();
    const liveVipNotes = canvas.locator('.live-preview-box label:has-text("VIP Notes")');
    await expect(liveVipNotes).toHaveCount(0);
    await canvas.locator('.live-preview-box select').first().selectOption('vip_service');
    await expect(liveVipNotes).toBeVisible();

    // Switch back to Design & Reorder mode and Settings tab
    await canvas.locator('button[data-canvas-mode="design"]').click();
    await inspector.locator('[data-inspector-tab="settings"]').click();

    // Add a Multi-Step Container using live search inside the TYPO3 Modal and verify 3-level nesting
    await canvas.locator('.canvas-topbar button:has-text("+ Add Element")').click();
    await selectFromTypo3Modal('multi-step', { search: 'multi' });

    const multiStepCard = canvas.locator('.canvas-field-card[data-canvas-node-type="multi-step"]').first();
    await expect(multiStepCard).toBeVisible();
    await multiStepCard.locator('button.btn-add-step').first().click();

    const step3Card = multiStepCard.locator('.canvas-field-card[data-canvas-node-type="step"]:has-text("Step 3")');
    await expect(step3Card).toBeVisible();
    // Click inline "+ Field" button on Step 3 to open TYPO3 modal targeted into Step 3
    await step3Card.locator('button.btn-add-child').first().click();
    await selectFromTypo3Modal('text', { expectedTitle: 'Step 3' });
    await expect(step3Card.locator('.canvas-field-card[data-canvas-node-type="text"]')).toBeVisible();

    // Switch to Styling tab via TYPO3's native module-docheader and enable Floating Labels + Card surface
    const stylingDocHeaderBtn = docHeaderButtons.locator('[data-formstudio-workspace-mode="styling"]');
    await stylingDocHeaderBtn.click();
    await expect(stylingDocHeaderBtn).toHaveClass(/active/);
    const stylingWorkspace = frame.locator('[data-styling-workspace="true"]');
    await expect(stylingWorkspace).toBeVisible();
    await stylingWorkspace.locator('[data-styling-floating-labels="true"]').check();
    await stylingWorkspace.locator('[data-styling-surface="true"]').selectOption('card');
    await expect(stylingWorkspace.locator('.tx-formstudio-container[data-fk-surface="card"]')).toBeVisible();
    await expect(stylingWorkspace.locator('[data-floating-label="true"]').first()).toBeVisible();

    // Switch to the dedicated Finishers tab via TYPO3's native module-docheader
    const finishersDocHeaderBtn = docHeaderButtons.locator('[data-formstudio-workspace-mode="finishers"]');
    await finishersDocHeaderBtn.click();
    await expect(finishersDocHeaderBtn).toHaveClass(/active/);
    const finishersWorkspace = frame.locator('.finishers-workspace');
    await expect(finishersWorkspace).toBeVisible();

    const initialFinisherCount = await finishersWorkspace.locator('.finisher-card').count();
    await finishersWorkspace.locator('button:has-text("+ Email")').click();
    await expect(finishersWorkspace.locator('.finisher-card')).toHaveCount(initialFinisherCount + 1);
    await expect(finishersDocHeaderBtn.locator('[data-formstudio-finisher-count]')).toHaveText(String(initialFinisherCount + 1));

    // Save schema directly from the Finishers tab
    const saveBtn = frame.locator('button[data-action="save-form"]');
    await expect(saveBtn).toBeEnabled();
    await saveBtn.click();

    // Verify status badge
    const statusBadge = frame.locator('.formstudio-status-line');
    await expect(statusBadge).toContainText(/saved/i);

    // Cleanup: delete the form this test created so the dev database stays untouched.
    await frame.locator('button[data-action="form-menu"]').click();
    const deleteBtn = frame.locator('[data-action="delete-form"]');
    await expect(deleteBtn).toBeEnabled();
    await deleteBtn.click();
    await page.locator('typo3-backend-modal dialog button[name="ok"]').click();
    await expect(statusBadge).toContainText(/deleted/i);
  });

  test('Opens Submissions Manager tab, inspects submissions, and verifies CSV/JSON exports', async ({ page }) => {
    await page.locator('[role="menuitem"]:has-text("FormStudio Builder"), a:has-text("FormStudio Builder")').first().click();

    const frame = page.frameLocator('iframe');
    await expect(frame.locator('.formstudio-builder-shell')).toBeVisible({ timeout: 15000 });

    // Switch to Submissions Manager view via TYPO3's native module-docheader
    const submissionsBtn = frame.locator('.module-docheader-buttons [data-formstudio-workspace-mode="submissions"]');
    await submissionsBtn.click();
    await expect(submissionsBtn).toHaveClass(/active/);

    const manager = frame.locator('.submissions-manager');
    await expect(manager).toBeVisible();

    // Verify table loads persisted submissions
    const table = manager.locator('.submissions-table');
    await expect(table).toBeVisible({ timeout: 10000 });
    await expect(table.locator('tbody tr').first()).toBeVisible();

    // Details open in the TYPO3 drawer (no expanded table row any more)
    await table.locator('button:has-text("Details")').first().click();
    await expect(page.locator('typo3-backend-modal [data-drawer-meta]')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.locator('typo3-backend-modal')).toHaveCount(0);

    // Verify Export CSV and Export JSON endpoints return valid 200 downloads using authenticated cookies
    const csvHref = await manager.locator('a:has-text("Export CSV")').getAttribute('href');
    const jsonHref = await manager.locator('a:has-text("Export JSON")').getAttribute('href');
    expect(csvHref).toBeTruthy();
    expect(jsonHref).toBeTruthy();

    const csvResponse = await page.request.get(csvHref!);
    expect(csvResponse.status()).toBe(200);
    expect(csvResponse.headers()['content-type']).toContain('text/csv');
    const csvText = await csvResponse.text();
    expect(csvText).toContain('UID,Form,"Storage PID"');

    const jsonResponse = await page.request.get(jsonHref!);
    expect(jsonResponse.status()).toBe(200);
    expect(jsonResponse.headers()['content-type']).toContain('application/json');
    const jsonData = await jsonResponse.json();
    expect(Array.isArray(jsonData)).toBe(true);
    expect(jsonData.length).toBeGreaterThanOrEqual(1);
  });
});
