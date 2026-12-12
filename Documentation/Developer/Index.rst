..  _developer-corner:

=========
Developer
=========

This chapter describes the extension points of FormStudio for TYPO3. All examples
assume a project extension ``vendor/sitepackage`` (namespace
``Vendor\Sitepackage\``) that is loaded by TYPO3 and autoloaded by Composer.

Service definitions are shown in YAML (``Configuration/Services.yaml``). The
extension's own services use these DI tags:

=====================================  ==========================================
Interface                              DI tag
=====================================  ==========================================
``FinisherInterface``                  ``formstudio.finisher``
``ValidationRuleInterface``            ``formstudio.validation_rule``
``FormDefinitionProviderInterface``    ``formstudio.definition_provider``
``InputMetadataInterface``             ``formstudio.input_metadata``
``FormTemplateProviderInterface``      ``formstudio.template_provider``
``BackendWorkspaceProviderInterface``  ``formstudio.backend_workspace``
=====================================  ==========================================

Classes of the extension that implement these interfaces are tagged
automatically. For your own classes, add the tag in your ``Services.yaml``
(see the examples on each page).

.. toctree::
   :maxdepth: 2
   :titlesonly:

   Finishers
   ValidationRules
   CustomInputs
   TemplateProviders
   Events
   FormDefinitionProviders
   FileBasedForms
   Testing
