..  _developer-definition-providers:

==============================
Form definition providers
==============================

Form definitions come from providers. The extension has two: the database
provider (editable records in ``tx_formstudio_domain_model_form``) and the file
provider (read-only ``*.formstudio.json`` files, see :ref:`file-based-forms`). A
project can add a provider, for example to load forms from an external source.

Interface
=========

``getSource(): string``
    A short name, for example ``database`` or ``file``. Records carry it as
    ``source``.

``isReadOnly(): bool``
    ``true`` disables editing in the backend.

``findAll(): array``
    All records of the provider.

``findByUid(int $uid): ?array``
    One record by UID, or ``null``.

``findByIdentifier(string $identifier): ?array``
    One record by its identifier, or ``null``.

A record is an array with these keys: ``uid``, ``pid``, ``title``,
``identifier``, ``schema_json``, ``finishers_json``, ``styling_json``,
``fileTranslations`` (optional array of per-locale overrides), ``hidden``,
``source`` and ``readOnly``. The three ``*_json`` values are JSON strings. Use
the same shape as the file provider.

Example
=======

.. code-block:: php

   <?php

   declare(strict_types=1);

   namespace Vendor\Sitepackage\FormDefinition;

   use Rzt\Formstudio\FormDefinition\FormDefinitionProviderInterface;

   final readonly class StaticFormProvider implements FormDefinitionProviderInterface
   {
       private const FORMS = [
           'project-feedback' => [
               'uid' => 0,
               'pid' => 0,
               'title' => 'Feedback',
               'identifier' => 'project-feedback',
               'schema_json' => '[{"$formkit":"textarea","name":"message","label":"Message","validation":"required"}]',
               'finishers_json' => '[{"type":"database","retentionDays":30}]',
               'styling_json' => '{}',
               'fileTranslations' => [],
               'hidden' => false,
               'source' => 'static',
               'readOnly' => true,
           ],
       ];

       public function getSource(): string
       {
           return 'static';
       }

       public function isReadOnly(): bool
       {
           return true;
       }

       public function findAll(): array
       {
           return array_values(self::FORMS);
       }

       public function findByUid(int $uid): ?array
       {
           return null;
       }

       public function findByIdentifier(string $identifier): ?array
       {
           return self::FORMS[$identifier] ?? null;
       }
   }

Register it with the tag ``formstudio.definition_provider``:

.. code-block:: yaml

   services:
     _defaults:
       autowire: true
       autoconfigure: true
       public: false

     Vendor\Sitepackage\FormDefinition\StaticFormProvider:
       tags:
         - name: formstudio.definition_provider

Form records are looked up by UID first, then by identifier. Records from a
read-only provider can be used in the frontend but not edited in the backend.
