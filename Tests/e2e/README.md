# E2E tests (Playwright)

Run against the DDEV TYPO3 v14 instance in `core-14/` (`https://core14-formstudio.ddev.site`, Mailpit on port 8025).
Backend specs log in as `e2e_admin`.

```bash
# from the repository root
npx --prefix Build playwright test -c Build/playwright.config.ts            # everything
npm --prefix Build run test:e2e                                             # via npm script
```

`BASE_URL` overrides the frontend URL. See also `Tests/Functional/Finisher/`, `Tests/Functional/MultiStep/`, and `Documentation/Developer/Testing.rst`.

## Fixture tool

Specs never touch existing forms/pages. They import a form from a `.formstudio.json`, place it on a throw-away page and
hard-delete everything afterwards (`afterAll` / `finally`). The work is done by `Build/Scripts/e2eFixture.php`, called
through `Tests/e2e/fixtures/ddevFixture.ts` (`importForm`, `placeForm`, `cleanupFixture`, `fixtureCounts`,
`purgeFormsAfter`); mails are removed through `fixtures/mailpit.ts` / `fixtures/mtgHelpers.ts`.

```bash
cd core-14
ddev exec 'cd /var/www/html && php ../Build/Scripts/e2eFixture.php <command>'
```

| command | purpose |
| --- | --- |
| `import <json> [--redirect-page=<uid>]` | create a form (same pipeline as the backend import); optionally point `t3://page` redirect finishers at a page |
| `place <formUid>` | create a hidden page + `formstudio_form` content element for it |
| `cleanup <pageUid> [<formUid>]` | hard-delete page, content, form (also soft-deleted), its submissions and uploads |
| `purge-form <formUid>` | hard-delete one form incl. submissions/uploads |
| `purge-forms-after <uid>` | hard-delete every form with a higher uid (used by specs that create forms through the UI, whose delete only soft-deletes) |
| `counts` | row counts incl. deleted rows (pages, tt_content, forms, submissions, sys_file) + highest form uid, to prove nothing leaks |
| `export <formUid> <file>` | export a form in the backend export format |
| `purge-uploads <identifier>` | remove the uploads of a form identifier |
