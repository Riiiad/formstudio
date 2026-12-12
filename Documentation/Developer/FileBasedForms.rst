..  _file-based-forms:

=======================
File-based forms
=======================

Forms can be stored as files in your Git repository. This suits forms that are
maintained by developers and deployed with the code. File-based forms are
read-only in the backend. An editor who needs changes clones the form to the
database first.

File format
===========

A file name ends with ``.formstudio.json``, for example
``contact.formstudio.json``. The file contains one JSON object. Its JSON Schema is
``Resources/Private/Schema/formstudio-form.schema.json`` (draft 2020-12, ID
``https://formkit.rzt.dev/schema/2020-12/formstudio-form.schema.json``). Use it
in your editor for autocompletion by adding the ``$schema`` key.

Top-level keys:

``$schema`` (string, optional)
    Reference to the JSON Schema, for IDE support.
``title`` (string, required)
    Title of the form. If empty, the identifier is used.
``identifier`` (string, optional)
    Unique slug. If it is missing, the file name without ``.formstudio.json`` is used.
``description`` (string, optional)
    Internal description for integrators.
``schema`` (array, required)
    The ordered list of FormKit schema nodes.
``finishers`` (array, optional)
    The finisher entries, each with a ``type`` and its options.
``styling`` (object, optional)
    Appearance: ``floatingLabels``, ``labelLayout``, ``density``, ``radius``,
    ``surface``, ``accentColor``, ``submitAlign``, ``submitLabel`` and
    ``customFormClass``.
``translations`` (object, optional)
    Translations per language, in the same structure as the translations overlay.
``overrides`` (object, optional)
    Defaults used when the form is rendered: ``formIdentifier``,
    ``thankYouHtml``, ``floatingLabels``, ``translationFile``, ``submitLabel``,
    and per-finisher options for ``email``, ``database``, ``redirect`` and
    ``download``.

No other top-level keys are allowed.

Example
=======

.. code-block:: json

   {
     "$schema": "https://formkit.rzt.dev/schema/2020-12/formstudio-form.schema.json",
     "title": "Newsletter sign-up",
     "identifier": "newsletter",
     "schema": [
       {
         "$formkit": "email",
         "name": "email",
         "label": "Email address",
         "validation": "required|email"
       },
       {
         "$formkit": "checkbox",
         "name": "consent",
         "label": "I agree to the privacy notice.",
         "validation": "accepted"
       }
     ],
     "finishers": [
       { "type": "database", "retentionDays": 90, "encryptPayload": true }
     ],
     "styling": { "density": "compact", "submitLabel": "Subscribe" }
   }

Where FormStudio looks for files
================================

Set the directories in the Site Setting ``formstudio.schema.fileDefinitionPaths``,
for example ``EXT:vendor_sitepackage/Configuration/Formstudio/Forms/``. Each
directory is scanned for ``*.formstudio.json`` files in its top level. Files in
subdirectories are not read. The same directories can also be set with the global
``$GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['formstudio']['schema']['fileDefinitionPaths']``.

Every file is sanitised with the same rules as a database schema. A file that
does not parse or that has no valid title or schema is skipped.

Using a file form
=================

A file form has no UID. It is referenced by its identifier:

*   In a content element, set the override ``formIdentifier`` (the FlexForm
    field of the content element, or the ``formIdentifier`` key of the legacy
    JSON overrides).
*   The frontend endpoints accept the query parameter ``formIdentifier`` for the
    schema and the field ``formIdentifier`` in the submission body.

Cloning to the database
=======================

In the backend, select the file form and use *Clone to Database*. FormStudio
copies the schema, finishers, styling and translations into a new database
record and shows the UID of the new record. The clone is editable like any
other form. The original file is not changed.

If the identifier is already used by another form, FormStudio creates a unique
identifier for the clone.

Exporting and importing JSON
============================

In the *Forms* mode of the FormStudio Builder, *Export JSON* downloads any form
(database or file form) as ``<identifier>.formstudio.json``. The file uses the
format described above. It contains ``title``, ``identifier``, ``schema`` and
``finishers``, and ``styling`` and ``translations`` when they are set. The
export does not contain ``$schema``, ``description`` or ``overrides``. Add
``$schema`` by hand if you want editor support.

To version a form in Git, save the exported file in a directory listed in
``formstudio.schema.fileDefinitionPaths``. The form then appears as a read-only
file form. The database form that was exported is not changed.

*Import JSON* in the same mode creates a database form from a file. The file
must be at most 1 MiB and contain a ``schema`` list. It is checked with the same
rules as a saved form, and its identifier is made unique if necessary. The
import goes to the page that the module is opened on. See
:ref:`editor-manual` for the steps.
