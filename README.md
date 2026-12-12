# FormStudio for TYPO3

FormKit integration for TYPO3 CMS (v13 LTS and v14 LTS). Forms are built in a
visual backend builder and rendered with a content element.

Documentation: [`Documentation/`](Documentation/Index.rst) (TYPO3 RST, rendered with
the TYPO3 render-guides tool).

## Features

- Visual form builder in the backend (FormStudio Builder, under Content in TYPO3 v14
  and Web in TYPO3 v13) with a forms overview, inspector, undo/redo, optional
  JSON editor, styling, finishers, submissions and templates
- Forms overview with search, usage counts, duplicate, and JSON import and export
  (`.formstudio.json` format)
- Duplicate field name checks, submissions pagination, date-range filter and bulk
  GDPR delete
- FormKit content element with multi-step forms and a confirmation step
- Finishers: email, database storage (GDPR retention), redirect, webhook, gated download
- ALTCHA proof-of-work, CSRF tokens and rate limiting
- Encrypted submissions with key rotation (`fkenc:v2`) and a re-encryption command
  (`formstudio:submissions:reencrypt`)
- Private FAL storage for uploads with signed downloads
- Multilingual forms (XLIFF, `LLL:` labels, translations overlay, `t3://` links)
- Site Settings (Site Set `rzt/formstudio`) and Page TSconfig
- File-based forms (`*.formstudio.json`), read-only in the backend
- Extension points: finishers, validation rules, inputs, templates, definition
  providers and PSR-14 events
- Optional AI Form Generator (OpenAI-compatible endpoint or opt-in on-device)

## Requirements

- PHP ^8.3
- TYPO3 ^13.4 || ^14.0

## Installation

```bash
composer require rzt/formstudio
```

Then add the Site Set *FormKit Schema Engine* (`rzt/formstudio`) to your site and
update the database schema. Installations that use `sys_template` records instead
of Site Sets include the static TypoScript template *FormKit*. The extension does
not add TypoScript globally, so one of the two is required. See the documentation
for details.

## Development

The repository contains two local TYPO3 instances, `core-13/` and `core-14/`,
for DDEV. The `core-14/` instance runs TYPO3 14 with PHP 8.4:

```bash
cd core-14
ddev start
```

Test and quality commands use the container test runner:

```bash
Build/Scripts/runTests.sh -s unit        # PHP unit tests
Build/Scripts/runTests.sh -s functional  # PHP functional tests
Build/Scripts/runTests.sh -s phpstan     # PHPStan level 8
Build/Scripts/runTests.sh -s lint        # php -l over the extension
Build/Scripts/runTests.sh -s cgl         # PHP-CS-Fixer (dry run, add -f to fix)
```

Use `-t 13` or `-t 14` with `-s composerUpdate` to pin the TYPO3 major version
for the test run, and `-p 8.3|8.4|8.5` to choose the PHP version.

Code style uses PHP-CS-Fixer with the TYPO3 coding standards
(`Build/php-cs-fixer.php`). Apply the fixes with `-s cgl -f`. The frontend is
checked and built with npm in `Build/`:

```bash
npm --prefix Build run typecheck   # vue-tsc
npm --prefix Build run build       # Vite build of the backend and frontend bundles
BASE_URL=https://<your-site> npm --prefix Build run test:e2e   # Playwright; defaults to the core-14 DDEV site
```

### Continuous integration

`.github/workflows/ci.yml` runs on every pull request and on pushes to `main`:

*   PHP 8.3 and 8.4 with TYPO3 13 and 14: lint, PHPStan (level 8), unit tests and
    functional tests on SQLite.
*   Code style (PHP-CS-Fixer, dry run) and functional tests on MariaDB, PHP 8.4
    with TYPO3 14.
*   Frontend: type check, Vite build and a size limit of 1 MiB for
    `Resources/Public/JavaScript/`.
*   End-to-end tests with Playwright on a DDEV instance (`core-14/`).

## Directory structure

- `Classes/`: extension PHP source (`Rzt\Formstudio\`)
- `Configuration/`: Services, backend routes, TCA, Site Set, FlexForms
- `Resources/`: templates, XLIFF language files, JSON Schema, public assets
- `Build/`: frontend sources (Vue/TypeScript), test runner and PHPUnit configuration
- `Tests/`: unit and functional test suites
- `Documentation/`: TYPO3 documentation (RST)
- `core-13/`, `core-14/`: local TYPO3 development instances
