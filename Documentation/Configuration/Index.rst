..  _configuration:

=============
Configuration
=============

FormStudio can be configured in four places. Use the narrowest scope that fits:

*   :ref:`configuration-site-settings`: per site, typed settings from the Site
    Set ``rzt/formstudio`` (templates, security, no-JS, uploads, localization,
    file-based forms).
*   :ref:`configuration-tsconfig`: per page tree, backend builder options.
*   :ref:`configuration-extension`: global, for submission encryption keys.
*   Environment variables: override the encryption values at runtime
    (see :ref:`configuration-extension`).

.. toctree::
   :maxdepth: 2
   :titlesonly:

   SiteSettings
   TsConfig
   ExtensionConfiguration
   Permissions
