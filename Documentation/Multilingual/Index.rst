..  _multilingual:

=============
Multilingual
=============

FormStudio uses the TYPO3 site languages. The language of a form is the language
of the page where it is rendered, and every frontend endpoint is language
aware.

.. contents::
   :local:
   :depth: 2

Language-aware endpoints
========================

The frontend endpoints are built from the base URL of the active site language.
For a site with German and French languages, the endpoints are, for example:

*   ``/de/_formstudio/submit`` and ``/fr/_formstudio/submit``
*   ``/de/_formstudio/schema``, ``/de/_formstudio/token`` and so on

The server uses the site language that TYPO3 resolved for the request. It does
not trust a language code sent by the browser. This applies to validation
messages, the email templates and the redirect target. Subdirectory installs are
supported.

Validation and interface texts
==============================

The browser interface and the validation messages come from XLIFF files in
``EXT:formstudio/Resources/Private/Language/``. The shipped translations are English,
German and French. The language of the frontend interface is set from the site
language. If a language is not available, the English text is used.

To override a text in your own project, use the TYPO3 resource override
mechanism in your site package, for example:

.. code-block:: php

   // config/system/additional.php or a project ext_localconf.php
   $GLOBALS['TYPO3_CONF_VARS']['LANG']['resourceOverrides']['de']
       ['EXT:formstudio/Resources/Private/Language/locallang_frontend.xlf'][]
       = 'EXT:my_sitepackage/Resources/Private/Language/formstudio/de.locallang_frontend.xlf';

The override file is a normal XLIFF file that uses the same trans-unit IDs as
``locallang_frontend.xlf``.

The site setting ``formstudio.i18n.translationOverrideFile`` points to one XLIFF
file that holds the labels of your forms and is read for all forms of the site.
See :ref:`configuration-site-settings`.

``LLL:`` labels in schemas
==========================

Labels, placeholders, help texts, option labels and finisher texts can refer to
an XLIFF key instead of containing text:

.. code-block:: json

   {
     "$formkit": "text",
     "name": "full_name",
     "label": "LLL:EXT:my_sitepackage/Resources/Private/Language/locallang_form.xlf:field.full_name"
   }

FormStudio resolves the reference for the active language in both the frontend
rendering and the submission validation.

.. _translations-overlay-multilingual:

Native TYPO3 record translations
==================================

Database-stored forms (``tx_formstudio_domain_model_form``) use native TYPO3 record
localization with ``sys_language_uid``, ``l10n_parent``, ``l10n_source``, and
``l10n_diffsource``.

*   **Shared structure:** Structural fields (``identifier``, ``schema_json``,
    ``finishers_json``, and ``styling_json``) use ``l10n_mode => 'exclude'``.
    The form fields, validation rules, conditional visibility, styling layout,
    and finisher mechanics always come from the default-language record.
*   **Per-language texts:** Each localized record stores only the translated
    ``title``, its own ``hidden`` flag, and ``translation_overlay_json`` (the
    submit button label, field labels, placeholders, help texts, option labels,
    HTML blocks, and email/download finisher texts). Empty overlay texts fall
    back to the default-language text, and all overlay values are sanitized on
    save.

Builder translation mode
------------------------

When an editor selects a site language in the FormStudio backend builder:

#.  **Structure is locked:** Adding, moving, dragging, or deleting fields, as
    well as editing validation rules, conditional visibility, or raw JSON
    structure, is disabled.
#.  **Create translation:** If no localized record exists yet for the selected
    language, the builder offers a **Create translation** button (available once
    the default-language form has been saved), which invokes TYPO3 DataHandler
    ``localize`` to create the child record.
#.  **Edit texts & copy defaults:** Once the translation record exists, editors
    can translate the form title, submit button, fields (untranslated fields are
    marked), and finisher texts, toggle the translation's ``hidden`` state, or
    click **Copy texts from default** to pre-fill empty entries from the base
    language before saving.

Editors can also localize form records directly in the TYPO3 **List** module
using the standard *Translate* workflow.

Per-language backend permissions
--------------------------------

FormStudio respects TYPO3 backend user group language restrictions
(``be_groups.allowed_languages``):

*   The builder language switcher only lists site languages the current editor
    is permitted to access.
*   All backend AJAX endpoints that create or update localized form records
    enforce ``BackendUserAuthentication::checkLanguageAccess()`` and reject
    unauthorized languages with HTTP 403.

Site language fallback types
----------------------------

Frontend rendering and submission processing resolve the localized form record
via ``PageRepository::getLanguageOverlay()``, honoring the site configuration's
``fallbackType`` for the active site language:

*   ``strict``: only a published, non-hidden translation for the requested
    language is rendered; if missing or hidden, the form is not shown.
*   ``fallback``: walks the configured ``fallbacks`` chain and falls back to the
    default language if no translation is available.
*   ``free``: displays the translation for the active language when present, or
    renders the record according to TYPO3's free-mode overlay rules.

File-based form translations
----------------------------

Forms provided by files (``.formstudio.json`` via ``FileFormProvider``) have no
database records to localize. They keep their in-file ``translations`` map and
optional ``translationFile`` / ``LLL:`` references and are displayed read-only in
the builder's translation mode.

.. _multilingual-links:

``t3://`` links
===============

Rich text fields accept TYPO3 link references. FormStudio resolves them on the
server before the HTML is sent to the browser, and it keeps the active site
language in the generated URL.

Supported in:

*   ``help`` texts,
*   ``labelHtml`` and notice (``innerHtml``) blocks,
*   the confirmation message of the download finisher (``messageHtml``) and the
    ``thankYouHtml`` override.

Examples:

.. code-block:: text

   <a href="t3://page?uid=42">Our privacy notice</a>
   <a href="t3://file?uid=123">Download the brochure</a>

The redirect finisher also accepts ``t3://page?uid=...`` as target.

Testing multilingual forms
==========================

#.  Open the page in each language (for example ``/`` and ``/de/``).
#.  Submit with an empty required field and check the validation message language.
#.  Submit a valid form and check the language of the confirmation text and the
    email.
