..  _developer-events:

=====================
PSR-14 events
=====================

FormStudio dispatches four PSR-14 events. Listen to them with the TYPO3
``#[AsEventListener]`` attribute on a class that is a service of your project.

.. code-block:: php

   use Rzt\Formstudio\Event\BeforeSchemaRenderEvent;
   use TYPO3\CMS\Core\Attribute\AsEventListener;

   final class MyListener
   {
       #[AsEventListener(identifier: 'vendor-sitepackage/formstudio-my-listener')]
       public function __invoke(BeforeSchemaRenderEvent $event): void
       {
           // ...
       }
   }

The events, in the order in which they occur during a request:

``ResolveFormSchemaEvent``
    Dispatched when a schema is resolved for frontend rendering and for
    submission validation. Use it for changes that must be the same when the
    form is shown and when it is submitted, for example dynamic options.

    Methods: ``getFormRecord()``, ``getSchema()``, ``setSchema(array)``,
    ``getPageUid()``, ``getContentElementUid()``, ``getLocale()``,
    ``getRequest()``.

``BeforeSchemaRenderEvent``
    Dispatched after ``ResolveFormSchemaEvent`` and before the form is rendered in
    the content element. Use it for changes that apply only to the rendered
    output, such as prefilled values. The initial values are passed to the
    frontend form.

    Methods: ``getFormRecord()``, ``getSchema()``, ``setSchema(array)``,
    ``getOverrides()``, ``setOverrides(array)``, ``getInitialValues()``,
    ``setInitialValues(array)``, ``setInitialValue(string $fieldName, mixed $value)``,
    ``getPageUid()``, ``getContentElementUid()``, ``getLocale()``,
    ``getRequest()``, ``getContentObjectRenderer()``.

    .. note::

       A change that only exists in this event is not applied during submission
       validation. For fields that must be validated, change the schema in
       ``ResolveFormSchemaEvent``.

``BeforeFinisherExecutionEvent``
    Dispatched before the finishers of a successful submission run. Use it to
    change the payload, to change the finisher list, or to stop all finishers.

    Methods: ``getFormRecord()``, ``getPayload()``, ``setPayload(array)``,
    ``getFinishers()``, ``setFinishers(array)``, ``setAborted(bool)``,
    ``isAborted()``, ``getRequest()``.

    If the event is aborted, no finisher runs and the runner returns
    ``['aborted' => true]``.

``AfterFormSubmissionEvent``
    Dispatched after all finishers have run. Use it to read or change the
    finisher results.

    Methods: ``getFormRecord()``, ``getPayload()``, ``getFinisherResults()``,
    ``setFinisherResults(array)``, ``getRequest()``.

    The results are internal. The browser receives only the public UI keys.

Example: prefill a hidden field
===============================

.. code-block:: php

   <?php

   declare(strict_types=1);

   namespace Vendor\Sitepackage\EventListener;

   use Rzt\Formstudio\Event\BeforeSchemaRenderEvent;
   use TYPO3\CMS\Core\Attribute\AsEventListener;

   final class PrefillReferrerListener
   {
       #[AsEventListener(identifier: 'vendor-sitepackage/formstudio-prefill-referrer')]
       public function __invoke(BeforeSchemaRenderEvent $event): void
       {
           $request = $event->getRequest();
           $referrer = (string)($request->getServerParams()['HTTP_REFERER'] ?? '');

           $event->setInitialValue('referrer', substr($referrer, 0, 255));
       }
   }

The field ``referrer`` must exist in the schema, for example as a hidden field.
