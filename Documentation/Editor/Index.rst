..  _editor-manual:

=============
Editor manual
=============

This manual is for content editors who build and maintain forms in the
TYPO3 backend. All work happens in the *FormStudio Builder* module. In TYPO3 v14
it is under *Content > FormStudio Builder*; in TYPO3 v13 it is under
*Web > FormStudio Builder*.

The module has these workspaces, selected with the mode buttons in the
document header:

*   **Forms**: the list of all forms, with search, filters and import and
    export.
*   **Builder**: create and edit form schemas.
*   **Styling**: appearance of the selected form.
*   **Finishers**: what happens after a successful submission.
*   **Submissions**: stored responses.
*   **Additional workspaces**: companion extensions (such as the optional
    ``rzt/formstudio-ai`` AI Form Generator) can register extra workspaces here.

.. contents::
   :local:
   :depth: 2

Forms overview
==============

..  figure:: /Images/backend-overview-light.png
    :alt: FormStudio Forms overview table in the TYPO3 backend
    :class: with-shadow

    The Forms overview with search, source/status badges, page usage counts, and
    quick actions.

The *Forms* mode lists all forms that the current backend user may see. The
list shows, for each form:

*   the title and the identifier,
*   a source badge: *DB* for a form stored in the database, *File* for a
    read-only ``.formstudio.json`` file,
*   a *Hidden* badge for disabled forms,
*   *Used on N page(s)*: the number of pages with a content element that uses
    the form. Hover over the count to see the page titles (up to 20, then
    *+N more*),
*   the number of stored submissions.

Use the search field to filter by title or identifier, and the filter menu to
show *All*, *Database*, *File* or *Hidden* forms. Click the *Title* or *Usage*
column header to sort. Sorting by usage starts with the most used form.

Each row has these actions:

*   **Edit** opens the form in the Builder. File forms open read-only; use
    *Clone to Database* to edit a copy (see :ref:`file-based-forms`).
*   **Duplicate** creates an editable database copy of the form. A file form is
    copied to the database as well. The notification shows the title of the
    copy.
*   **Export JSON** downloads the form as ``<identifier>.formstudio.json``.
*   **Delete** asks for confirmation. If the form is used on pages, the dialog
    warns that those content elements will stop rendering.

Import JSON
-----------

Use *Import JSON* to create a form from a JSON file of at most 1 MiB. The file
must contain a ``schema`` list. It is checked with the same rules as a saved
form, including the duplicate field name check. The form is created on the
page that the module is opened on. If the identifier is already used, FormStudio
adds a suffix to make it unique. After the import, the new form opens in the
Builder.

The export and import format is the file-based definition format described in
:ref:`file-based-forms`. An exported file can therefore be copied into a
directory listed in ``formstudio.schema.fileDefinitionPaths``.

Builder canvas
==============

..  figure:: /Images/backend-builder-light.png
    :alt: FormStudio Builder canvas and field inspector
    :class: with-shadow

    Direct-manipulation canvas with drag-and-drop ordering, undo/redo, live
    preview, and the right-hand inspector.

..  figure:: /Images/builder-walkthrough.gif
    :alt: Interactive walkthrough of the FormStudio Builder (overview, field editing, undo/redo, preview, fullscreen, styling and finishers)
    :class: with-shadow

    Interactive Builder walkthrough: opening a form, editing field settings,
    undo/redo, validation and conditions tabs, live preview, fullscreen mode,
    styling, and finishers. (A full-resolution WebM recording is also included
    at ``Documentation/Images/builder-walkthrough.webm``.)

The canvas shows the form as it will look to visitors. Each node is a field,
a structure element or a notice. Click a node to select it. Use *Add Element*
to open the element palette. The preview follows the colour scheme of the
backend (light, dark or automatic).

The palette groups the following building blocks:

*   **Fields**: text, email, phone, hidden, country, number, textarea, select,
    checkbox, radio, date, file upload and a group (address block).
*   **Structure**: *Wizard Step* and multi-step container, notice / HTML block,
    embedded TYPO3 content element, conditional submit button and reset button.
*   **Security**: *ALTCHA Proof-of-Work*.

The administrator can restrict the palette. Custom input types can add
their own entries (see :ref:`developer-custom-inputs`).

Inspector tabs
==============

When a node is selected, the inspector shows these tabs:

*   **Settings**: label, field name (key), placeholder, help text, options,
    layout class and, for notice blocks, the HTML content.
*   **Validation**: required flag and rules (see below).
*   **Conditions**: show or hide a field depending on other values.
*   **JSON**: the raw JSON definition of the selected node. See
    :ref:`editor-json-mode`.
*   **Language**: per-language overrides (see :ref:`translations-overlay`).

Validation rules
----------------

Rules are added in the *Validation* tab and stored as a pipe-separated string
(for example ``required|email``). The built-in rules are:

*   ``required``, ``accepted`` (checkbox must be ticked)
*   ``email``
*   ``length``, ``min``, ``max``, ``between`` for text length
*   ``matches``, ``regex``, ``alpha``, ``alphanumeric``, ``number``, ``url``
*   ``in``, ``options_in`` (value must be one of the options)
*   ``confirm`` (must equal another field)
*   ``date_before``, ``date_after``, ``date_between``
*   ``mime``, ``file_mime`` (file uploads)
*   ``altcha`` (proof-of-work verification)

The *Format Pattern* rule can use a preset from the administrator's Page
TSconfig, and *Allowed File Types* can use MIME presets. The site setting
``formstudio.uploads.allowedMimes`` is the ceiling for file types: *Allowed File
Types* only offers types within it and marks the others as not allowed on this
site, and a file field that lists other types shows a warning. See
:ref:`security-upload-types`. Developers can add rules, see
:ref:`developer-validation-rules`.

Conditional visibility
----------------------

Use *Conditions* to show a node only when an expression is true, for example
when a select field has a given value. A finisher can also have a condition,
so an email is only sent for some answers.

.. _editor-duplicate-names:

Duplicate field names
---------------------

The inspector flags a field name that is already used in the same scope, and
the canvas shows a badge on the affected node. Saving is blocked until the
names are unique. The server enforces the same rule and rejects a duplicate
with an error that lists the names.

Field names must be unique because they become the keys of the stored
payload. The following nodes open a new scope, so the same name may be used in
different scopes: named *group*, *multi-step*, *step* and *repeater* nodes.
Submit, reset, HTML, content element and form summary nodes do not store a
value and are ignored by the check.

Multi-step forms and confirmation step
======================================

To split a form into pages, add a *Multi-Step Wizard* node and put one or more
*Wizard Step* nodes inside it. Each step has its own *Next* and *Previous*
button labels.

Enable *Show confirmation step* on the wizard to add a final step named
*Review & Confirm* (German: *Prüfen & Absenden*, French: *Vérifier et
confirmer*). It lists the answers of all earlier steps. Fields of these types
are left out of the summary: hidden fields, ALTCHA, dropzones, submit and reset
buttons, notice blocks and embedded content elements.

.. _editor-rich-text:

Rich text in notices and confirmation messages
==============================================

Checkbox labels that contain HTML, HTML notice blocks and the messages of the
*Gated File Download* finisher have a formatting toolbar. The toolbar offers:

*   Bold, italic and clear formatting,
*   a link button (*Insert link*, *Unlink*),
*   bulleted and numbered lists, and a paragraph style,
*   *HTML source* for editing the markup directly.

Checkbox labels use the inline variant, which only allows inline formatting.
Notice blocks and download messages use the block variant. Links must be
``http://``, ``https://`` or relative paths (for example ``/datenschutz``).
Links to pages or files can also use ``t3://`` references (see
:ref:`multilingual-links`).

The server sanitises the stored HTML again on save, so markup that is not
allowed is removed.

Undo, redo and unsaved changes
==============================

The builder keeps an undo history of up to 50 schema edits.

*   Toolbar buttons *Undo* and *Redo*.
*   Keyboard: ``Ctrl+Z`` (``Cmd+Z`` on macOS) for undo, and ``Ctrl+Shift+Z``
    or ``Ctrl+Y`` (``Cmd+Shift+Z`` on macOS) for redo. The shortcuts do not
    apply while the cursor is in a text field, so text editing keeps its own
    undo.

A form with unsaved changes shows an *Unsaved changes* badge. If you leave the
page, the browser asks for confirmation. If you switch to another form or
create a new one, the builder asks whether to discard the changes.

.. _editor-json-mode:

Editable JSON mode
==================

The JSON tab of the inspector has an *Edit JSON (advanced)* switch. When it is
on, the tab shows an editor for the JSON of the selected node. Use it for bulk
changes or for settings that the visual inspector does not show.

The JSON is validated while you type. Errors appear below the editor, and the
node is not changed until you choose *Apply JSON*. *Revert* discards the text
and restores the JSON that was last loaded or applied. The validation checks
the node types, rejects keys that are not allowed, and reports duplicate field
names.

Styling workspace
=================

..  figure:: /Images/backend-styling-light.png
    :alt: FormStudio Styling workspace with live preview
    :class: with-shadow

    Per-form styling controls (layout, density, corner radius, surface, and
    accent color) with live preview.

The *Styling* mode controls the look of one form. Settings are stored with the
form and sent to the frontend as CSS classes:

*   **Floating labels** on or off.
*   **Label layout**: stacked or horizontal.
*   **Density**: compact, comfortable or spacious.
*   **Corner radius**: sharp, rounded or pill.
*   **Surface**: clean, card or tinted.
*   **Accent colour** (a hex colour, default ``#2563eb``).
*   **Submit button alignment** (left, full width or right) and label.
*   **Custom form class**: an extra CSS class, sanitised by the server. The
    administrator can limit the choice to a list of classes.

Finishers workspace
===================

..  figure:: /Images/backend-finishers-light.png
    :alt: FormStudio Finishers workspace
    :class: with-shadow

    Ordered finisher pipeline with conditional execution per finisher.

The *Finishers* mode lists the actions that run in order after a successful
submission. Add a finisher with *Add Finisher*. Each finisher can have its own
condition.

*   **Email Notification**: recipient, sender, reply-to, subject, optional
    copies, and whether uploaded files are attached. Placeholders such as the
    submitted field values can be used in the subject.
*   **Database Storage (GDPR)**: stores the submission in the database. Options:
    storage folder (PID), retention in days (default 30), encrypted payload and
    disabling IP logging.
*   **Page / URL Redirect**: send the visitor to a page or URL after
    submission. Only relative paths, ``t3://page`` links and ``https://`` or
    ``http://`` URLs are accepted.
*   **Webhook (HTTP POST)**: sends the submission as JSON to an HTTPS endpoint
    (see :ref:`security-webhooks`).
*   **Gated File Download**: shows a download button in the confirmation
    message. The download link is time-limited. Its message supports rich text
    (see :ref:`editor-rich-text`).

Submissions workspace
=====================

..  figure:: /Images/backend-submissions-light.png
    :alt: FormStudio Submissions workspace
    :class: with-shadow

    Stored submissions table with search, date filtering, GDPR erasure, and
    exports.

The *Submissions* mode lists the stored responses for the selected form (or
all forms). Payloads are decrypted for backend users who may read submissions.
Records that cannot be decrypted show *Unable to decrypt payload*.

*   **Search** filters the list. The search looks at the newest 5000
    submissions in the selected date range; narrow the date range if a search
    reports that only the newest submissions are covered.
*   **Date range**: *From* and *To* limit the list. The exports use the same
    date range.
*   **Pagination**: choose 25, 50 or 100 rows per page.
*   **Export CSV** and **Export JSON** download the listed submissions. Formula
    characters are escaped in CSV exports. Opening a submission in the detail
    drawer also provides per-submission GDPR Art. 15 exports (JSON, CSV, and
    optional ZIP with uploaded files) and authenticated private file download
    links (subject to permissions, see :ref:`configuration-permissions`).
*   **Delete** removes a single submission after confirmation and also removes
    uploaded files that belong to it, if the administrator enabled this.
*   **Bulk delete**: select several rows and choose *Delete selected*. A
    confirmation dialog explains that this is a permanent GDPR erasure that also
    removes uploaded files. Rows that could not be deleted are listed by UID.

Templates gallery
=================

When you create a new form, *Start with a Template* offers:

*   **Blank Form**
*   **Contact**: name, email, topic, message, privacy consent and ALTCHA.
*   **Quiz**: a multi-step quiz with a results contact step.
*   **Lead**: company and budget qualification.
*   **Event**: attendee registration with seats and dietary preference.
*   **Job Application**: a multi-step application with CV upload and
    encrypted storage.
*   **Register**: a registration form.

Developers can add templates, see :ref:`developer-template-providers`.

.. _translations-overlay:

Translating forms
=================

Use the language switcher in the builder to translate a form for any TYPO3 site
language you have access to:

*   In translation mode, the form structure (fields, order, validation rules,
    and conditions) is locked to the default language.
*   If no translation record exists yet for the selected language, click
    *Create translation* to create a native TYPO3 localized record.
*   Translate the form title, submit button label, field labels, placeholders,
    help texts, option labels, HTML blocks, and finisher texts. Untranslated
    fields are marked, and *Copy texts from default* pre-fills empty fields from
    the base language.

Leave a field empty to fall back to the default-language text. For full details
on native record translations, fallback modes, and file-based forms, see
:ref:`multilingual`.

Accessibility guardrails
========================

The builder checks the form against WCAG 2.2 AA rules while you edit:

*   An input without a visible label or ``aria-label`` is reported as an error.
*   An input that uses only placeholder text is reported as a warning.

The *WCAG 2.2 AA Ready* indicator shows the number of errors and warnings. Fix
the errors before you publish a form.
