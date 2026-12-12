..  _configuration-tsconfig:

=================
Page TSconfig
=================

The FormStudio backend module reads optional Page TSconfig from the ``mod.web_formstudio``
namespace of the page it is opened on. Put the configuration in the *Page TSconfig*
field of the page (or of a root page to apply it to a whole tree).

.. code-block:: typoscript

   mod.web_formstudio {
       allowedNodeTypes = input, textarea, select, checkbox, radio
       layoutPresets {
           formstudio-col-12 = Full width (100%)
           formstudio-col-6 = Half width (50%)
           formstudio-inline-choices = Inline choices (horizontal)
       }
   }

.. confval:: mod.web_formstudio.allowedNodeTypes
   :type: comma-separated list or array
   :Default: (not set, all palette elements are shown)

   Limits the element palette of the builder to the listed FormKit node types.
   Use the comma-separated form ``allowedNodeTypes = a, b, c`` or the array form
   ``allowedNodeTypes { 0 = a  1 = b }``. Empty entries are ignored.

.. confval:: mod.web_formstudio.layoutPresets
   :type: key = label pairs
   :Default: formstudio-col-12, formstudio-col-6, formstudio-inline-choices

   Replaces the list of layout classes offered in the *Layout Class* field of a
   node. Each key is a CSS class name and each value is the label shown to the
   editor. If the list is empty or not set, the built-in presets are used.

.. confval:: mod.web_formstudio.validationPresets
   :type: array
   :Default: (not set)

   Adds site-specific patterns to the *Preset* select of the "Format Pattern"
   validation rule. Either ``validationPresets.<id> = /^[0-9]{5}$/`` (the id is
   the label) or ``validationPresets.<id> { label = ...  pattern = /.../ }``.

.. confval:: mod.web_formstudio.mimePresets
   :type: array
   :Default: (not set)

   Adds a *Preset* select to the "Allowed File Types" rule that fills the MIME
   list. Use ``mimePresets.<id> { label = Office  mimes = application/pdf, image/png }``
   or the shorthand ``mimePresets.<id> = application/pdf, image/png``.

.. confval:: mod.web_formstudio.stylingDefaults
   :type: array
   :Default: (not set)

   Initial styling of new forms, e.g. ``stylingDefaults.accentColor = #aa0000``.
   Supported keys: ``floatingLabels``, ``labelLayout``, ``density``, ``radius``,
   ``surface``, ``accentColor``, ``submitAlign``, ``submitLabel``,
   ``customFormClass``. Invalid values fall back to the built-in defaults.
   Forms created from a template keep the styling defined by the template.

.. confval:: mod.web_formstudio.customFormClasses
   :type: key = label pairs
   :Default: (not set, free text input)

   When set, the *Custom Form CSS Class* field in the Styling tab becomes a select
   limited to these classes. This is an editor convenience, not a security
   boundary; class names are always restricted to ``[a-zA-Z0-9_-]`` on save.

.. note::

   The Site Setting ``formstudio.schema.allowedNodeTypes`` is combined with
   ``mod.web_formstudio.allowedNodeTypes``: if both are set the palette shows the
   intersection, if only one is set that list applies. The Site Setting is also
   enforced when forms are rendered and submitted (structural types ``multi-step``,
   ``step``, ``group``, ``submit`` and ``reset`` are always kept).
