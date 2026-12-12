..  _developer-custom-inputs:

=======================
Custom input types
=======================

``Rzt\Formstudio\Input\InputMetadataInterface`` adds an entry to the element palette
of the builder. An entry is a preset: a ready-made node that the editor drops
onto the canvas.

Interface
=========

``getType(): string``
    The identifier of the input type.

``getMetadata(): array``
    Returns the keys ``type``, ``title``, ``category`` and ``defaultNode``.

    ``category``
        One of ``input``, ``structure`` or ``security``. The palette groups the
        entries by category.
    ``defaultNode``
        The node that is inserted. Its ``$formkit`` value must be a built-in
        node type or a registered custom input type. The built-in types are
        ``text``, ``email``, ``tel``, ``number``, ``textarea``, ``select``,
        ``checkbox``, ``radio``, ``date``, ``file``, ``hidden``, ``altcha``,
        ``group``, ``multi-step``, ``step``, ``html``, ``contentElement``,
        ``submit``, ``reset`` and ``formkit_summary``.

Accepted custom type names
==========================

The schema sanitiser (``Rzt\Formstudio\Security\SchemaSanitizer``) accepts a custom
input type when all of these rules are met:

*   The name matches ``^[a-z][a-z0-9_-]{1,63}$``: lowercase letters, digits,
    ``_`` and ``-``, 2 to 64 characters, starting with a letter.
*   The name is not a built-in node type. A custom type cannot shadow a
    built-in type; such an entry is ignored.
*   The service is tagged ``formstudio.input_metadata``. Services that do not
    implement ``InputMetadataInterface`` are ignored.

The sanitiser accepts such a node when a schema is saved, generated or loaded
from a file-based definition. The restrictions of the site setting
``formstudio.schema.allowedNodeTypes`` and of the Page TSconfig
``mod.web_formstudio.allowedNodeTypes`` apply to custom types in the same way as to
built-in types: when a list is set, the custom type must be on it to appear in
the palette and to be rendered and stored.

Rendering in the frontend
-------------------------

The server side only accepts the node. FormKit must also know how to render the
type in the browser. The frontend bundle exports ``registerFormstudioInput(name,
definition)``, which stores a FormKit input definition in
``window.__FORMSTUDIO_CUSTOM_INPUTS__``. The definitions in that object are added
to the FormKit configuration when a form is initialised. Register them in a
script that runs before the form is mounted, for example through the TYPO3
ImportMap.

Example
=======

.. code-block:: php

   <?php

   declare(strict_types=1);

   namespace Vendor\Sitepackage\Input;

   use Rzt\Formstudio\Input\InputMetadataInterface;

   final readonly class PostalCodeInput implements InputMetadataInterface
   {
       public function getType(): string
       {
           return 'postal-code';
       }

       public function getMetadata(): array
       {
           return [
               'type' => 'postal-code',
               'title' => 'Postal code (DE)',
               'category' => 'input',
               'defaultNode' => [
                   '$formkit' => 'text',
                   'name' => 'postal_code',
                   'label' => 'Postal code',
                   'validation' => 'required|matches:/^[0-9]{5}$/',
               ],
           ];
       }
   }

Register it with the tag ``formstudio.input_metadata``:

.. code-block:: yaml

   services:
     _defaults:
       autowire: true
       autoconfigure: true
       public: false

     Vendor\Sitepackage\Input\PostalCodeInput:
       tags:
         - name: formstudio.input_metadata

Page TSconfig can restrict the palette to some node types with
``mod.web_formstudio.allowedNodeTypes``. See :ref:`configuration-tsconfig`.
