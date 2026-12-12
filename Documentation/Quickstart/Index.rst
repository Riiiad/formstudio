..  _quickstart:

==========
Quickstart
==========

This chapter creates a small contact form, places it on a page and tests a
submission. It assumes the extension is installed and the Site Set is active
(see :ref:`installation`).

Create a form
=============

#.  Open *FormStudio Builder* (*Content* in TYPO3 v14, *Web* in TYPO3 v13) and
    select the page where the form will live.
#.  In the *Forms* mode, choose *New form*. In the template gallery, choose
    *Blank Form* (or a template) to open the new form in the *Builder* mode.
#.  Enter a *Form Title* and keep or change the generated *Unique Identifier*.
#.  Click *Add Element* and add a *Text Field*, an *Email Address* and a
    *Message* (textarea).
#.  Select each field on the canvas and set its *Label* in the *Settings* tab.
#.  Mark the email field as required in the *Validation* tab.
#.  Open the *Finishers* mode and add a *Database Storage (GDPR)* finisher, so
    submissions are stored, and optionally an *Email Notification* finisher.
#.  Click *Save*.

Place the content element
=========================

#.  Edit a page in the TYPO3 page module (*Web > Page*).
#.  Create a new content element of type *FormStudio Form*.
#.  In the *FormKit Schema Record* field, select the form you saved.
#.  Save and view the page.

Test a submission
=================

..  figure:: /Images/frontend-form-light.png
    :alt: FormStudio form rendered on a TYPO3 frontend page
    :class: with-shadow

    A FormStudio form rendered on the frontend with validation and ALTCHA spam
    protection.

#.  Open the page in a browser and fill in the form.
#.  Submit the form. A confirmation message or your configured redirect should
    appear.
#.  Back in the backend, open *FormStudio Builder*, select the form and switch to
    *Submissions*. The new record is listed. Payloads are decrypted for backend users with access
    to submissions.

If the submission is rejected, check the following:

*   If the form contains an *ALTCHA Proof-of-Work* element, its challenge must
    complete before submitting.
*   The form has at least one finisher. Finishers run after validation.
*   The TYPO3 encryption key is set when the database finisher is used.
