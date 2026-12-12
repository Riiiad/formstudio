..  _introduction:

============
Introduction
============

FormStudio for TYPO3 is a form framework built on `FormKit <https://formkit.com/>`__
(a Vue-based form library). It replaces hand-written form markup with schemas:
a form is an ordered list of FormKit nodes plus a list of finishers that run
after a successful submission.

..  figure:: /Images/backend-builder-light.png
    :alt: FormStudio visual form builder in the TYPO3 backend
    :class: with-shadow

    The FormStudio Builder workspace in the TYPO3 backend with canvas, inspector,
    and WCAG 2.2 AA accessibility guardrails.

The extension provides:

*   A **visual form builder** in the TYPO3 backend (module *FormStudio Builder*,
    under *Content* in TYPO3 v14 and *Web* in TYPO3 v13) with a forms overview
    (search, usage counts, duplicate, JSON import and export), a canvas, an
    inspector with an optional JSON editor, undo and redo, a styling workspace,
    a finishers workspace and a submissions workspace.
*   A **FormStudio content element** (CType ``formstudio_form``) that renders a stored
    form on any page, including progressive enhancement for visitors without
    JavaScript.
*   **Finishers** that run after a submission: email notification, database
    storage (GDPR retention), redirect, gated file download and HTTP webhook.
*   **Validation** with built-in rules (required, email, length, regex, date,
    options, file MIME types, confirmation fields, accepted checkboxes) and
    conditional visibility.
*   **Spam protection** with ALTCHA proof-of-work challenges, CSRF tokens and
    rate limiting.
*   **Encrypted submissions** with key-versioned envelopes (``fkenc:v2``) and
    key rotation.
*   **Private file uploads** in non-public FAL storages, delivered through
    HMAC-signed download links.
*   **Multilingual forms** with native TYPO3 record translations, site languages,
    XLIFF overrides, ``LLL:`` labels and ``t3://`` links.
*   **Site Settings** (Site Sets ``rzt/formstudio``) for rate limits, uploads,
    security, templates and schema directories.
*   **File-based forms** (``*.formstudio.json``) for GitOps workflows, read-only in
    the backend and clonable into the database.
*   **Extension points** for custom finishers, validation rules, input types,
    starter templates, form definition providers, backend workspaces and PSR-14
    events.
*   An optional **AI Form Generator** available as the separate companion
    extension ``rzt/formstudio-ai``.

Requirements
============

*   PHP ``^8.3``
*   TYPO3 ``^13.4`` or ``^14.0`` (``typo3/cms-core``, ``-backend``,
    ``-extbase``, ``-fluid`` and ``-frontend``)

Status
======

The extension is at version ``0.1.0`` (beta). All Phase 0–4 features
(security hardening, multilingual support, core alignment, editor UX, native
translations, progressive enhancement, editor permissions, and private
submission access) and the documentation described here are implemented. The
stable ``1.0.0`` release still depends on the release candidate and clean-install
tests. See :ref:`changelog` for the roadmap to ``1.0.0``.

Where to go next
================

*   :ref:`installation` explains how to install the package and the Site Set.
*   :ref:`quickstart` walks through a first form.
*   :ref:`editor-manual` is for content editors.
*   :ref:`developer-corner` is for integrators and developers.
