..  _changelog:

=========
Changelog
=========

This page summarises the development phases and release history of FormStudio
for TYPO3.

Version 0.1.0 (current, beta)
=============================

The first beta release. It contains the visual builder, the FormStudio content
element, finishers, submissions, ALTCHA and encryption. All development phases
listed below are completed.

Phase 0: Security hardening (completed)
---------------------------------------

*   Schema sanitising on save, AI output and rendering.
*   Upload hardening: MIME and extension denylist, bounded reads, file count
    limit.
*   Backend authorisation per table, page and submission permission.
*   Frontend endpoints return only public keys.
*   Webhook SSRF protection, email recipient safeguards.
*   Fail-closed key handling for ALTCHA, encryption and database finisher.
*   Fixes for multi-step validation, regex rule parsing, condition evaluation
    and the ALTCHA retry.

Phase 1: Multilingual architecture (completed)
----------------------------------------------

*   Language-aware endpoints and page-cache-safe CSRF tokens (``/_formstudio/token``).
*   Full XLIFF migration (English, German, French) with resource overrides.
*   Translations overlay (``translations_json``), ``LLL:`` labels and ``t3://``
    links.
*   Cache tags per form.

Phase 2: Core alignment and configurability (completed)
-------------------------------------------------------

*   File-based forms (``*.formstudio.json``) with JSON Schema and cloning to the
    database.
*   Extension points: finisher, validation rule, input and template providers,
    definition providers and PSR-14 events.
*   Site Settings for security, uploads, i18n and schema.
*   TYPO3 DataHandler integration, structured FlexForm overrides.
*   Private FAL storage for uploads with signed downloads.
*   Key-versioned encryption (``fkenc:v2``) and key rotation.
*   Smaller frontend bundle (JavaScript reduced to about 0.5 MB).
*   The extension no longer adds TypoScript globally. Sites must use the Site
    Set ``rzt/formstudio``.

Phase 2 gap closure (found during the Phase 3 review)
-----------------------------------------------------

*   Custom input types registered with ``InputMetadataInterface`` are accepted
    by the schema sanitiser (see :ref:`developer-custom-inputs`).
*   The Site Setting ``formstudio.schema.allowedNodeTypes`` is applied to the
    builder palette (combined with ``mod.web_formstudio.allowedNodeTypes``), to
    frontend rendering and to submission handling.
*   The Site Setting ``formstudio.i18n.fallbackLocale`` is used for the frontend
    FormKit locale.
*   The TSconfig presets ``validationPresets``, ``mimePresets``,
    ``stylingDefaults`` and ``customFormClasses`` are used by the builder.
*   New console command ``formstudio:submissions:reencrypt`` for key rotation (see
    :ref:`security-encryption`).
*   Static TypoScript template *FormStudio* for ``sys_template`` installations
    that do not use the Site Set (see :ref:`installation-static-template`).

Phase 3: Editor UX, CI and documentation (completed)
----------------------------------------------------

*   Forms overview with search, source and hidden badges, usage counts,
    submission counts, duplicate, delete with confirmation, and JSON export and
    import.
*   Native TYPO3 notifications and confirmation dialogs.
*   Undo and redo (50 steps), unsaved-changes protection, and duplicate field
    name validation in the inspector, on the canvas and on the server.
*   Editable JSON mode in the inspector, with live validation.
*   Submissions: pagination, date-range filter and bulk GDPR delete.
*   Rich text toolbar for HTML checkbox labels, HTML notice blocks and download
    messages, with sanitised output.
*   Dark mode support for the backend preview surfaces.
*   The module is placed under *Content* in TYPO3 v14 and under *Web* in
    TYPO3 v13.
*   Continuous integration for PHP 8.3 and 8.4 with TYPO3 13 and 14, code style
    checks, frontend type check and build, and Playwright end-to-end tests.
*   This documentation.

Phase 4: Native translations, no-JS, permissions & private files (completed)
----------------------------------------------------------------------------

*   Native TYPO3 record translations (``sys_language_uid``, ``l10n_parent``,
    ``l10n_diffsource``, ``l10n_source``, ``translation_overlay_json``) with
    DataHandler ``localize``, locked-structure Builder translation mode,
    ``be_groups.allowed_languages`` enforcement, and ``PageRepository`` overlay
    fallbacks (``strict`` / ``fallback`` / ``free``).
*   Progressive enhancement / forms without JavaScript: server-side HTML
    rendering (``SchemaHtmlRenderer``), PRG ``303`` flow, encrypted 15-minute
    error state, ``COA_INT`` switching, and ``formstudio.noJs.*`` Site Settings.
*   Granular editor permissions (``customPermOptions['formstudio']``), Simple
    Mode vs. Expert Mode, User TSconfig ``options.formstudio.defaultMode``, and
    server-side HTTP 403 / protected-key merge enforcement.
*   Authenticated private submission file streaming
    (``formstudio_submission_file`` with ``sys_log`` audit) and per-submission
    GDPR Art. 15 export (``json``, ``csv``, optional ``zip``).
*   Renamed extension from ``formkit`` to ``formstudio`` (``rzt/formstudio``)
    and extracted the optional AI Form Generator into the companion package
    ``rzt/formstudio-ai`` via ``BackendWorkspaceProviderInterface``.

Roadmap to 1.0.0
================

*   ``1.0.0-rc1``: final security review, tag and clean Composer installs on
    TYPO3 13.4 and 14.
*   ``1.0.0``: stable release.
