..  _developer-validation-rules:

===========================
Custom validation rules
===========================

``Rzt\Formstudio\Validation\Rules\ValidationRuleInterface`` adds a rule that can be
used in the ``validation`` string of a field, for example ``required|slug``.

Interface
=========

``supports(string $ruleName): bool``
    Returns true for the rule name(s) the class handles. The first rule that
    supports a name is used, so pick a name that no built-in rule uses (see
    :ref:`editor-manual`).

``validate(string $fieldName, mixed $value, array $arguments, array $node = [], array $fullPayload = []): ?string``
    Returns an error message, or ``null`` when the value is valid.
    ``$arguments`` contains the arguments after the colon (``length:5,120``
    gives ``['5', '120']``). ``$node`` contains the field definition and the key
    ``_locale``, the locale of the request, which you should use for the message.
    Built-in rules such as ``length`` return ``null`` for empty values, so
    that ``required`` is the only rule that reports them. Follow the same pattern.

Example
=======

.. code-block:: php

   <?php

   declare(strict_types=1);

   namespace Vendor\Sitepackage\Validation;

   use Rzt\Formstudio\Validation\Rules\ValidationRuleInterface;

   final class SlugRule implements ValidationRuleInterface
   {
       public function supports(string $ruleName): bool
       {
           return $ruleName === 'slug';
       }

       public function validate(
           string $fieldName,
           mixed $value,
           array $arguments,
           array $node = [],
           array $fullPayload = [],
       ): ?string {
           if ($value === null || $value === '') {
               return null;
           }

           if (!is_string($value) || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $value) !== 1) {
               return 'Please use lowercase letters, digits and hyphens only.';
           }

           return null;
       }
   }

Register the rule with the tag ``formstudio.validation_rule``:

.. code-block:: yaml

   services:
     _defaults:
       autowire: true
       autoconfigure: true
       public: false

     Vendor\Sitepackage\Validation\SlugRule:
       tags:
         - name: formstudio.validation_rule

Use it in a field:

.. code-block:: json

   {
     "$formkit": "text",
     "name": "slug",
     "label": "Slug",
     "validation": "required|slug"
   }

The error message above is English only. For a multilingual site, translate
the message using ``$node['_locale']`` and your own XLIFF file.
