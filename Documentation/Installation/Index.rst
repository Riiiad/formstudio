..  _installation:

============
Installation
============

Requirements
============

See :ref:`introduction`. In short: PHP 8.3 or newer and TYPO3 13.4 LTS or
14.0 LTS.

Install with Composer
=====================

.. code-block:: bash

   composer require rzt/formstudio

Activate the Site Set
=====================

FormStudio ships a TYPO3 Site Set named ``rzt/formstudio`` (label *FormStudio*).
It provides the TypoScript for the content element and the Site Settings
categories (``formstudio.*``).

#.  Open *Site Management > Sites* and edit your site configuration.
#.  In the *Sets* selection, add *FormStudio* (``rzt/formstudio``).
#.  Save the site configuration.

.. _installation-static-template:

Sites without Site Sets (sys_template)
======================================

Installations that still use ``sys_template`` records instead of Site Sets can
include the static TypoScript template *FormStudio* in the template of the site
root. Choose it in the *Include static (from extensions)* field of the
template record. The template is provided by the extension and contains the
same rendering definition as the Site Set.

.. important::

   **Upgrade note.** The extension no longer adds its TypoScript globally to
   every site (this change came with Phase 2). A site must either use the Site
   Set ``rzt/formstudio`` or include the static template *FormStudio*. Without one of
   them, the *FormStudio Form* content element renders TYPO3's "no rendering
   definition" message instead of the form.

Update the database schema
==========================

FormStudio adds the tables ``tx_formstudio_domain_model_form`` and
``tx_formstudio_domain_model_submission`` and some columns on ``tt_content``.
Run the database analyser after installing or updating the extension:

*   Backend: *Admin Tools > Maintenance > Analyze Database Structure*, or
*   CLI: ``vendor/bin/typo3 database:updateschema``

Extension configuration
=======================

The extension configuration (*Admin Tools > Settings > Extension
Configuration > formstudio*) holds the encryption key settings. See
:ref:`configuration-extension` for every option.

At minimum, review the encryption settings before you collect real data. If
``encryption.key`` is empty, FormStudio falls back to TYPO3's
``$GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey']``. Encryption and IP
hashing fail closed (an exception is thrown) when no key is available.

Verify the installation
=======================

After the Site Set is active and the database is updated:

#.  Open *FormStudio Builder* in the backend. The module must load without errors.
#.  Create a form and place the *FormStudio Form* content element. See
    :ref:`quickstart`.

Backend module location
=======================

The module *FormStudio Builder* is registered as ``web_formstudio``. Its place in the
backend menu depends on the TYPO3 version:

*   **TYPO3 v14**: *Content > FormStudio Builder*, after the *Content Status*
    module (``content_status``).
*   **TYPO3 v13**: *Web > FormStudio Builder*, after the *Info* module
    (``web_info``).

Backend users see the module when they have access to it.
