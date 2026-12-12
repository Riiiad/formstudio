..  _configuration-permissions:

==================
Editor permissions
==================

FormStudio registers granular backend group permissions via TYPO3's
``$GLOBALS['TYPO3_CONF_VARS']['BE']['customPermOptions']['formstudio']`` hook.
All custom options are **opt-in**: a backend group with access to the FormStudio
module starts with a safe, simplified baseline, and administrators grant
additional technical or destructive capabilities per group.

.. contents::
   :local:
   :depth: 2

Safe baseline (module access only)
==================================

When a non-admin editor is granted access to the *FormStudio Builder* module
(``web_formstudio``) without any ``formstudio`` custom permission options, they work
in **simple mode** with **read-only submissions**:

*   **Builder in simple mode:** The canvas and inspector show readable field
    type labels (such as *Text field* or *Email*) instead of machine-name
    chips. Technical fields (form identifier, field key/name, raw validation
    strings, *Technical & Accessibility* settings) are hidden. *Layout Class*
    is labelled *Width* and uses the configured layout presets. Validation is
    configured strictly through checkboxes and presets.
*   **No JSON or raw CSS:** The *JSON* inspector tab, JSON import/export in the
    overview, custom CSS class inputs, and advanced styling controls are hidden.
*   **Protected finishers:** The *Finishers* workspace (and optional add-on
    workspaces such as *AI Generator* from ``rzt/formstudio-ai``) are hidden.
*   **No deletion:** Editors can create, edit, and duplicate forms, but cannot
    delete forms.
*   **Read-only submissions:** Editors can list, filter, search, and inspect
    submissions in the table and detail drawer, without export, deletion, or
    private upload download links.

Backend admin users always receive all permissions automatically.

Custom permission options
=========================

In *Backend Users > Backend User Groups*, open the *Access Lists* tab and
scroll to **FormStudio Builder Permissions**
(``$GLOBALS['TYPO3_CONF_VARS']['BE']['customPermOptions']['formstudio']``).

.. list-table:: FormStudio custom permission options
   :header-rows: 1
   :widths: 22 28 50

   * - Option key
     - UI label
     - Granted capabilities
   * - ``expert_mode``
     - Expert mode (identifiers, raw validation, technical settings)
     - Shows form identifiers, machine field names/keys, raw FormKit
       validation strings, and the *Technical & Accessibility* section.
   * - ``json``
     - JSON schema editor, import and export
     - Enables the *JSON* inspector tab in the builder as well as *Import JSON*
       and *Export JSON* in the forms overview.
   * - ``styling_css``
     - CSS classes and advanced styling
     - Enables custom CSS class fields on forms and fields and advanced styling
       options in the *Styling* workspace.
   * - ``finishers``
     - Configure finishers
     - Enables the *Finishers* workspace (email, database storage, page/URL
       redirect, gated file download, custom finishers). Webhook finishers remain
       read-only unless ``finishers_webhook`` is also granted.
   * - ``finishers_webhook``
     - Configure webhook finishers
     - Allows adding, editing, and removing HTTP webhook finishers (requires
       ``finishers``).
   * - ``ai_generator`` *(optional add-on ``rzt/formstudio-ai``)*
     - AI form generator
     - Registered by the optional ``rzt/formstudio-ai`` companion extension.
       Enables the *AI Generator* workspace (when AI is also enabled in that
       extension's configuration).
   * - ``forms_delete``
     - Delete forms
     - Allows deleting database-stored forms from the overview and builder.
   * - ``submissions_delete``
     - Delete submissions (GDPR erasure)
     - Shows row selection checkboxes, *Delete selected*, per-row delete
       buttons, and the drawer delete action for GDPR erasure.
   * - ``submissions_export``
     - Export submissions (CSV / JSON)
     - Shows the *Export CSV* and *Export JSON* actions in the submissions
       toolbar.
   * - ``submissions_files``
     - Download private submission uploads
     - Allows downloading private or encrypted uploaded files from stored
       submissions.

Recommended backend group recipes
=================================

Standard Editor
---------------

Intended for content editors who build everyday contact or registration forms
and review incoming submissions without touching technical internals or
deleting data.

*   **Modules:** Enable ``FormStudio Builder`` (``web_formstudio``).
*   **Tables (Listing):** ``Form`` (``tx_formstudio_domain_model_form``),
    ``Submission`` (``tx_formstudio_domain_model_submission``).
*   **Tables (Modify):** ``Form`` (``tx_formstudio_domain_model_form``).
*   **DB Mounts:** Include the storage folder(s) for forms/submissions and the
    target content pages.
*   **FormStudio Builder Permissions:** Leave all options **unchecked**.

Power Editor
------------

Intended for trusted editors or form coordinators who configure notification
recipients, export submissions for downstream processing, and retrieve uploaded
documents.

*   Start from the **Standard Editor** setup (or inherit it as a subgroup).
*   **FormStudio Builder Permissions:** Enable:

    *   ``finishers`` (*Configure finishers*)
    *   ``submissions_export`` (*Export submissions (CSV / JSON)*)
    *   ``submissions_files`` (*Download private submission uploads*)

Keep ``finishers_webhook``, ``json``, ``styling_css``, ``forms_delete``, and
``submissions_delete`` restricted to administrators or dedicated site
maintainers.

User TSconfig
=============

Users who have the ``expert_mode`` permission (including admins) can choose
which builder interface mode opens by default using User TSconfig:

.. code-block:: typoscript

   options.formstudio.defaultMode = simple

.. confval:: options.formstudio.defaultMode
   :type: string (``simple`` | ``expert``)
   :Default: ``expert`` (when ``expert_mode`` is granted), ``simple`` otherwise

   Sets the initial editor mode for users who hold ``expert_mode``. Setting
   ``simple`` opens the builder in the cleaner simple view while keeping
   expert features available on demand. Users without ``expert_mode`` are
   always locked to ``simple``.

Server-side enforcement
=======================

Hiding controls in the Vue UI is backed by strict server-side checks in
``FormBuilderAjaxController``:

*   **Endpoint authorization (HTTP 403):** Every AJAX endpoint checks the
    corresponding custom permission (for example ``json`` for import/export,
    ``forms_delete`` for form deletion, and ``submissions_export`` /
    ``submissions_delete`` / ``submissions_files`` for submission actions;
    optional companion extensions such as ``rzt/formstudio-ai`` enforce their
    own keys such as ``ai_generator``). Requests without the
    required right fail with HTTP ``403`` and a translated permission error.
*   **Protected-key merge on save:** When saving a form without
    ``expert_mode``, ``styling_css``, ``finishers``, or ``finishers_webhook``,
    the controller loads the existing database record and preserves protected
    fields (such as form/field identifiers, technical attributes, custom CSS
    classes and styling settings, finisher configurations, or existing webhook
    finishers) from the stored record. Crafted requests cannot modify hidden
    properties.
*   **Automatic field names:** When new fields are added without
    ``expert_mode``, unique ``snake_case`` field names are generated
    automatically from their labels.
