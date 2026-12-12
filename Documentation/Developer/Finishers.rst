..  _developer-finishers:

=================
Custom finishers
=================

A finisher is an action that runs after a successful submission. Built-in
finishers have the types ``email``, ``database``, ``redirect``, ``webhook`` and
``download``. A project can add its own type.

Interfaces
==========

``Rzt\Formstudio\Finisher\FinisherInterface``
    ``supports(string $type): bool`` tells whether the finisher handles the
    ``type`` of a finisher entry. ``execute(array $finisherConfig, array $formRecord,
    array $payload, ServerRequestInterface $request): array`` runs the action and
    returns the result array.

``Rzt\Formstudio\Finisher\FinisherMetadataInterface`` (optional)
    ``getMetadata(): array`` describes the finisher for the *Finishers* workspace
    of the builder, so editors can configure it without code changes. The
    returned array has the keys ``type``, ``label``, an optional ``description``
    and an optional list of ``fields``. Each field has ``name``, ``label``,
    ``type`` (``text``, ``url``, ``number`` or ``checkbox``), and optional
    ``placeholder`` and ``default``.

The runner calls ``execute()`` only when the entry's ``condition`` is true. If
``execute()`` throws an exception, the exception is logged and the result of
this finisher is marked as failed. The other finishers still run.

Example
=======

.. code-block:: php

   <?php

   declare(strict_types=1);

   namespace Vendor\Sitepackage\Finisher;

   use Psr\Http\Message\ServerRequestInterface;
   use Rzt\Formstudio\Finisher\FinisherInterface;
   use Rzt\Formstudio\Finisher\FinisherMetadataInterface;

   final readonly class CrmFinisher implements FinisherInterface, FinisherMetadataInterface
   {
       public function supports(string $type): bool
       {
           return $type === 'crm';
       }

       public function execute(
           array $finisherConfig,
           array $formRecord,
           array $payload,
           ServerRequestInterface $request,
       ): array {
           $queue = (string)($finisherConfig['queue'] ?? 'default');

           // Hand the payload to your system here. Keep the work short, or
           // move it to a queue.

           return ['queued' => true, 'queue' => $queue];
       }

       public function getMetadata(): array
       {
           return [
               'type' => 'crm',
               'label' => 'CRM hand-off',
               'description' => 'Sends the submission to the CRM queue.',
               'fields' => [
                   [
                       'name' => 'queue',
                       'label' => 'Queue name',
                       'type' => 'text',
                       'placeholder' => 'default',
                       'default' => 'default',
                   ],
               ],
           ];
       }
   }

Register the class in your ``Configuration/Services.yaml``:

.. code-block:: yaml

   services:
     _defaults:
       autowire: true
       autoconfigure: true
       public: false

     Vendor\Sitepackage\Finisher\CrmFinisher:
       tags:
         - name: formstudio.finisher

The result array is stored in the runner results under the key
``<type>_<index>``. It is not sent to the browser. The public response of a
submission only contains the UI keys ``submitted``, ``redirectUrl``,
``thankYouHtml`` and ``downloads``.

Notes
=====

*   Use the ``$payload`` argument as the submitted data. It has already been
    filtered to the fields of the active schema. Do not read the raw request
    body.
*   Expect that the schema may contain ``t3://`` links and ``LLL:`` labels.
    Resolve them yourself if you use them in your output.
*   Do not log personal data unless your privacy notice covers it.
