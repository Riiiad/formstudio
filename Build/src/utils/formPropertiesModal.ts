import { t } from './i18n';

export interface FormPropertiesResult {
  title: string;
  identifier: string;
}

export interface FormPropertiesModalOptions {
  mode: 'create' | 'edit';
  initialTitle: string;
  initialIdentifier: string;
  onSubmit: (result: FormPropertiesResult) => void;
}

function slugifyIdentifier(raw: string): string {
  return raw
    .toLowerCase()
    .trim()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '') || 'untitled-form';
}

/**
 * Opens TYPO3's native Backend Modal (@typo3/backend/modal.js) to create a new form
 * or edit the active form's Title and Slug / Identifier without cluttering the builder toolbar.
 */
export async function openFormPropertiesModal(options: FormPropertiesModalOptions): Promise<void> {
  const modalTitle =
    options.mode === 'create'
      ? t('builder.new_form', 'Create New Form')
      : t('properties.title', 'Edit Form Properties');
  const submitLabel =
    options.mode === 'create'
      ? t('builder.new_form', 'Create Form')
      : t('common.apply', 'Apply Changes');

  try {
    const ModalModule = await import('@typo3/backend/modal.js');
    const Modal = ModalModule.default;

    let targetDoc: Document = document;
    try {
      if (window.top && window.top.document) {
        targetDoc = window.top.document;
      }
    } catch {
      targetDoc = document;
    }

    const container = targetDoc.createElement('div');
    container.className = 'formkit-properties-modal-content';
    container.setAttribute('data-formstudio-properties-modal', options.mode);

    // Title field
    const titleGroup = targetDoc.createElement('div');
    titleGroup.className = 'mb-3';
    const titleLabel = targetDoc.createElement('label');
    titleLabel.className = 'form-label fw-semibold';
    titleLabel.textContent = t('properties.form_title', 'Form Title');
    const titleInput = targetDoc.createElement('input');
    titleInput.type = 'text';
    titleInput.className = 'form-control';
    titleInput.value = options.initialTitle;
    titleInput.placeholder = 'e.g. Contact Form';
    titleInput.setAttribute('data-form-prop-title', 'true');
    titleGroup.appendChild(titleLabel);
    titleGroup.appendChild(titleInput);

    // Slug / Identifier field
    const slugGroup = targetDoc.createElement('div');
    slugGroup.className = 'mb-2';
    const slugLabel = targetDoc.createElement('label');
    slugLabel.className = 'form-label fw-semibold';
    slugLabel.textContent = t('properties.identifier', 'Slug / Identifier');
    const slugInput = targetDoc.createElement('input');
    slugInput.type = 'text';
    slugInput.className = 'form-control';
    slugInput.value = options.initialIdentifier;
    slugInput.placeholder = 'e.g. contact-form';
    slugInput.setAttribute('data-form-prop-identifier', 'true');
    const slugHelp = targetDoc.createElement('div');
    slugHelp.className = 'form-text';
    slugHelp.textContent = 'Unique machine identifier used for endpoints, exports, and FAL upload folders.';
    slugGroup.appendChild(slugLabel);
    slugGroup.appendChild(slugInput);
    slugGroup.appendChild(slugHelp);

    container.appendChild(titleGroup);
    container.appendChild(slugGroup);

    let slugManuallyEdited = options.mode === 'edit';
    slugInput.addEventListener('input', () => {
      slugManuallyEdited = true;
    });
    titleInput.addEventListener('input', () => {
      if (!slugManuallyEdited) {
        slugInput.value = slugifyIdentifier(titleInput.value);
      }
    });

    let modalRef: { hideModal: () => void } | null = null;

    const commit = () => {
      const finalTitle = titleInput.value.trim() || 'Untitled Form';
      const finalIdentifier = slugifyIdentifier(slugInput.value.trim() || finalTitle);
      options.onSubmit({
        title: finalTitle,
        identifier: finalIdentifier,
      });
      if (modalRef) {
        modalRef.hideModal();
      } else {
        Modal.dismiss();
      }
    };

    const handleEnter = (e: KeyboardEvent) => {
      if (e.key === 'Enter') {
        e.preventDefault();
        commit();
      }
    };
    titleInput.addEventListener('keydown', handleEnter);
    slugInput.addEventListener('keydown', handleEnter);

    modalRef = Modal.advanced({
      title: modalTitle,
      content: container,
      size: 'medium',
      staticBackdrop: false,
      buttons: [
        {
          text: t('common.cancel', 'Cancel'),
          btnClass: 'btn-default',
          name: 'cancel',
          trigger: (_event: Event, modal: { hideModal: () => void }) => {
            modal.hideModal();
          },
        },
        {
          text: submitLabel,
          btnClass: 'btn-primary',
          name: 'submit',
          active: true,
          trigger: () => {
            commit();
          },
        },
      ],
      callback: () => {
        setTimeout(() => {
          titleInput.focus();
          titleInput.select();
        }, 50);
      },
    });
  } catch {
    const enteredTitle = window.prompt('Form Title:', options.initialTitle);
    if (enteredTitle === null) return;
    const finalTitle = enteredTitle.trim() || 'Untitled Form';
    const enteredSlug = window.prompt('Slug / Identifier:', options.initialIdentifier || slugifyIdentifier(finalTitle));
    if (enteredSlug === null) return;
    options.onSubmit({
      title: finalTitle,
      identifier: slugifyIdentifier(enteredSlug || finalTitle),
    });
  }
}
