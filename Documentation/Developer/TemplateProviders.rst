..  _developer-template-providers:

=======================
Template providers
=======================

``Rzt\Formstudio\Template\FormTemplateProviderInterface`` adds starter templates to
the *Start with a Template* dialog of the builder. Built-in templates are
*Contact*, *Quiz*, *Lead*, *Event*, *Job Application* and *Register*.

Interface
=========

``getTemplates(): array``
    Returns a list of templates. Each template has these keys:

    ``id`` (string)
        Unique identifier.
    ``name`` (string)
        Name shown in the dialog.
    ``description`` (string)
        Short text shown under the name.
    ``badge`` (string, optional)
        Small label, for example *Beta*.
    ``schema`` (list)
        The schema nodes, as in a ``.formstudio.json`` file.
    ``finishers`` (list)
        The finisher entries.
    ``styling`` (array, optional)
        Styling values, as in the *Styling* workspace.

Example
=======

.. code-block:: php

   <?php

   declare(strict_types=1);

   namespace Vendor\Sitepackage\Template;

   use Rzt\Formstudio\Template\FormTemplateProviderInterface;

   final readonly class ProjectTemplates implements FormTemplateProviderInterface
   {
       public function getTemplates(): array
       {
           return [
               [
                   'id' => 'site-newsletter',
                   'name' => 'Newsletter',
                   'description' => 'Email sign-up with consent.',
                   'badge' => 'Project',
                   'schema' => [
                       [
                           '$formkit' => 'email',
                           'name' => 'email',
                           'label' => 'Email address',
                           'validation' => 'required|email',
                       ],
                       [
                           '$formkit' => 'checkbox',
                           'name' => 'consent',
                           'label' => 'I agree to receive the newsletter.',
                           'validation' => 'accepted',
                       ],
                   ],
                   'finishers' => [
                       ['type' => 'database', 'retentionDays' => 365, 'encryptPayload' => true],
                   ],
                   'styling' => ['density' => 'compact'],
               ],
           ];
       }
   }

Register it with the tag ``formstudio.template_provider``:

.. code-block:: yaml

   services:
     _defaults:
       autowire: true
       autoconfigure: true
       public: false

     Vendor\Sitepackage\Template\ProjectTemplates:
       tags:
         - name: formstudio.template_provider
