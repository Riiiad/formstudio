..  _configuration-extension:

=========================
Extension configuration
=========================

The extension configuration is set in *Admin Tools > Settings > Extension
Configuration > formstudio*. These values apply to the whole installation. The
keys below come from ``ext_conf_template.txt``.

.. contents::
   :local:
   :depth: 1

Encryption settings
===================

.. confval:: encryption.key
   :type: string
   :Default: (empty)

   Dedicated secret for encrypting submissions. If empty, FormStudio uses the
   TYPO3 setting ``$GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey']``.
   Overridden by ``FORMSTUDIO_ENCRYPTION_KEY``.

.. confval:: encryption.keyId
   :type: string
   :Default: default

   Identifier of the active key. It is written into the envelope of new
   encrypted payloads (``fkenc:v2:<keyId>:...``). Change it when you rotate the
   key. Overridden by ``FORMSTUDIO_ENCRYPTION_KEY_ID``.

.. confval:: encryption.previousKeys
   :type: string
   :Default: (empty)

   Retired keys that are still needed to read older submissions. Use either a
   comma-separated list of ``keyId:secret`` pairs or a JSON object that maps key
   IDs to secrets. Overridden by ``FORMSTUDIO_ENCRYPTION_PREVIOUS_KEYS``.

Environment variables
=====================

The following environment variables are read by the extension. Values from the
environment take precedence over the extension configuration.

*   ``FORMSTUDIO_ENCRYPTION_KEY``, ``FORMSTUDIO_ENCRYPTION_KEY_ID``,
    ``FORMSTUDIO_ENCRYPTION_PREVIOUS_KEYS``

For the rotation procedure, see :ref:`security-encryption`.
