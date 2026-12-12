..  _configuration-site-settings:

=======================
Site Settings reference
=======================

FormStudio settings are *Site Settings* of the Site Set ``rzt/formstudio``. Edit them
in the settings of the site in *Site Management > Sites*. The settings are
grouped under the category *FormStudio*. Each setting key is prefixed with
``formstudio.``.

A value that is not set in the site settings uses the default listed below.

.. contents::
   :local:
   :depth: 1

Templates
=========

.. confval:: formstudio.templates.templateRootPath
   :type: string
   :Default: (empty)

   Content Element Template Root Path. Optional override path for FormstudioForm.html (e.g. EXT:my_sitepackage/Resources/Private/Templates/ContentElements/).

.. confval:: formstudio.templates.layoutRootPath
   :type: string
   :Default: (empty)

   Content Element Layout Root Path.

.. confval:: formstudio.templates.partialRootPath
   :type: string
   :Default: (empty)

   Content Element Partial Root Path.

.. confval:: formstudio.templates.emailTemplateRootPath
   :type: string
   :Default: (empty)

   Email Template Root Path. Optional override path for FormSubmission.html and FormSubmission.txt email templates.

.. confval:: formstudio.templates.emailLayoutRootPath
   :type: string
   :Default: (empty)

   Email Layout Root Path.

.. confval:: formstudio.templates.emailPartialRootPath
   :type: string
   :Default: (empty)

   Email Partial Root Path.

Security & Rate Limiting
========================

.. confval:: formstudio.security.rateLimitMax
   :type: integer
   :Default: 15

   Submission Rate Limit (Max Requests). Maximum number of submissions allowed per client IP and form within the configured window.

.. confval:: formstudio.security.rateLimitWindow
   :type: integer
   :Default: 60

   Rate Limit Window (Seconds).

.. confval:: formstudio.security.altchaMaxNumber
   :type: integer
   :Default: 25000

   ALTCHA Challenge Difficulty (Max Number).

.. confval:: formstudio.security.altchaTtl
   :type: integer
   :Default: 300

   ALTCHA Challenge TTL (Seconds).

.. confval:: formstudio.security.webhookRequireHttps
   :type: boolean
   :Default: true

   Require HTTPS for Webhooks. Reject non-HTTPS webhook target URLs to protect submission payloads in transit.

.. confval:: formstudio.security.webhookAllowedHosts
   :type: list of strings
   :Default: []

   Webhook Allowed Hostnames. Optional allowlist of hostnames permitted for WebhookFinisher requests. Leave empty to allow any public HTTPS host.

Forms without JavaScript
========================

.. confval:: formstudio.noJs.spamProtection
   :type: string
   :Default: "honeypot"

   No-JS Spam Protection Mode. Controls how submissions made without
   JavaScript are handled when ALTCHA proof of work cannot run. Allowed values:

   * ``honeypot`` (default): renders a hidden honeypot field and enforces
     per-IP rate limiting.
   * ``off``: rejects non-JavaScript submissions with a clear error message.

   See :ref:`security-nojs`.

.. confval:: formstudio.noJs.tokenTtl
   :type: integer
   :Default: 86400

   No-JS CSRF Token TTL (Seconds). Lifetime in seconds (default ``86400``, 24
   hours) for the form-scoped CSRF token embedded into server-rendered HTML
   forms. Covers TYPO3 page cache lifetimes because clients without JavaScript
   cannot refresh tokens via ``GET /_formstudio/token``.

File Uploads
============

.. confval:: formstudio.uploads.storageUid
   :type: integer
   :Default: 1

   FAL Storage UID. Target TYPO3 FAL storage UID (supports private/non-public storages for sensitive form uploads).

.. confval:: formstudio.uploads.folderPath
   :type: string
   :Default: "formstudio_uploads"

   Upload Folder Path.

.. confval:: formstudio.uploads.maxSizeBytes
   :type: integer
   :Default: 10485760

   Maximum File Size (Bytes).

.. confval:: formstudio.uploads.maxFilesPerField
   :type: integer
   :Default: 10

   Maximum Files per Upload Field.

.. confval:: formstudio.uploads.allowedMimes
   :type: list of strings
   :Default: ["application/pdf", "image/jpeg", "image/png", "image/webp", "text/plain"]

   Allowed MIME Types. The ceiling for all file fields of the site: a field's
   ``mime:`` rule can only narrow this list, never widen it, and the file picker
   offers only types within it. See :ref:`security-upload-types` for how to
   allow Word, Excel and ZIP files.

.. confval:: formstudio.uploads.deleteFilesWithSubmission
   :type: boolean
   :Default: true

   Delete Uploaded FAL Files with Submission. Automatically remove associated FAL files when a submission is deleted or purged.

Localization
============

.. confval:: formstudio.i18n.translationOverrideFile
   :type: string
   :Default: (empty)

   Default XLIFF Translation File. Optional EXT:... path to a site-wide XLIFF override file for form labels and validation messages.

.. confval:: formstudio.i18n.fallbackLocale
   :type: string
   :Default: "en"

   Fallback Locale. Passed to the frontend; used as the FormKit validation/UI
   locale when the site language's locale is not shipped by ``@formkit/i18n``.

Schema & File Definitions
=========================

.. confval:: formstudio.schema.fileDefinitionPaths
   :type: list of strings
   :Default: []

   File-Based Form Definition Directories. Directories scanned for read-only GitOps *.formstudio.json form definitions (e.g. EXT:my_sitepackage/Configuration/Formstudio/Forms/).

.. confval:: formstudio.schema.allowedNodeTypes
   :type: list of strings
   :Default: []

   Allowed $formkit Node Types. When not empty, the builder palette (intersected
   with ``mod.web_formstudio.allowedNodeTypes``), frontend rendering and submission
   handling only accept the listed types. The structural types ``multi-step``,
   ``step``, ``group``, ``submit`` and ``reset`` are always kept. Dropping a
   container also drops its children; a dropped field is neither validated nor stored.


.. confval:: formstudio.schema.allowRawHtmlNodes
   :type: boolean
   :Default: true

   Allow Sanitized HTML Notice Nodes.

