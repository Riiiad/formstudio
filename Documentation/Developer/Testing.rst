..  _developer-testing:

=======
Testing
=======

The extension ships PHP unit and functional tests and Playwright end-to-end
specs. The PHP suites run through ``Build/Scripts/runTests.sh`` in containers
(``-s unit``, ``-s functional``, ``-s phpstan``, ``-s lint``, ``-s cgl``; use
``-t 13|14`` and ``-p 8.3|8.4`` to select the TYPO3 and PHP version). The
frontend is checked with ``npm --prefix Build run typecheck``.

Functional test suites
======================

``Tests/Functional/Finisher/``
    One test class per finisher (database, e-mail, redirect, webhook,
    download) plus the finisher runner and its conditions.

``Tests/Functional/MultiStep/``
    Multi-step form submissions with nested step values, based on the job
    application template.

``Tests/Functional/`` (core security, multilingual, permissions & no-JS)
    End-to-end TYPO3 framework tests covering schema sanitization, CSRF/ALTCHA,
    native record translations, progressive enhancement (no-JS PRG flow),
    backend editor permissions, and private submission file streaming & GDPR
    export.

End-to-end specs
================

The Playwright specs in ``Tests/e2e`` run against the DDEV instance. All specs
create their data through ``Build/Scripts/e2eFixture.php`` and delete it
afterwards; see ``Tests/e2e/README.md``.
