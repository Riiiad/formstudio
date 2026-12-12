import { PALETTE_ITEMS, type PaletteItem } from '../stores/schemaStore';
import { t } from './i18n';

const CATEGORY_LABELS: Record<PaletteItem['category'], string> = {
  input: 'Input Fields',
  structure: 'Structure & Layout',
  security: 'Security & Anti-Bot',
};

const CATEGORY_ORDER: Array<PaletteItem['category']> = ['input', 'structure', 'security'];

function buildPaletteItems(
  extraItems?: PaletteItem[],
  allowedTypes?: string[]
): PaletteItem[] {
  const merged = new Map<string, PaletteItem>();
  for (const item of PALETTE_ITEMS) {
    merged.set(item.type, item);
  }
  if (Array.isArray(extraItems)) {
    for (const item of extraItems) {
      if (item && typeof item.type === 'string' && item.type.trim() !== '') {
        merged.set(item.type, item);
      }
    }
  }
  const items = Array.from(merged.values());
  if (Array.isArray(allowedTypes) && allowedTypes.length > 0) {
    const allowedSet = new Set(allowedTypes);
    return items.filter((item) => allowedSet.has(item.type));
  }
  return items;
}

/**
 * Opens TYPO3's native Backend Modal (@typo3/backend/modal.js) displaying the categorized
 * FormKit Node Palette with instant search filtering.
 */
export async function openNodePaletteModal(
  onSelect: (item: PaletteItem) => void,
  targetLabel?: string,
  extraItems?: PaletteItem[],
  allowedTypes?: string[]
): Promise<void> {
  const availableItems = buildPaletteItems(extraItems, allowedTypes);
  const modalTitle = targetLabel
    ? `${t('palette.title', 'Add FormKit Element')} — "${targetLabel}"`
    : t('palette.title', 'Add FormKit Element');

  try {
    const ModalModule = await import('@typo3/backend/modal.js');
    const Modal = ModalModule.default;

    // TYPO3 Modal renders inside the top backend document when called from a module iframe.
    let targetDoc: Document = document;
    try {
      if (window.top && window.top.document) {
        targetDoc = window.top.document;
      }
    } catch {
      targetDoc = document;
    }

    const container = targetDoc.createElement('div');
    container.className = 'formstudio-palette-modal-content';
    container.setAttribute('data-formstudio-palette-modal', 'true');

    // Search filter bar
    const searchWrap = targetDoc.createElement('div');
    searchWrap.className = 'mb-3';
    const searchInput = targetDoc.createElement('input');
    searchInput.type = 'search';
    searchInput.className = 'form-control';
    searchInput.placeholder = t(
      'palette.search',
      'Search FormKit elements (e.g. text, select, radio, multi-step, altcha)...'
    );
    searchInput.setAttribute('aria-label', t('palette.search', 'Filter FormKit elements'));
    searchWrap.appendChild(searchInput);
    container.appendChild(searchWrap);

    const sectionsWrap = targetDoc.createElement('div');
    container.appendChild(sectionsWrap);

    let modalRef: { hideModal: () => void } | null = null;

    const renderCategories = (query: string) => {
      sectionsWrap.innerHTML = '';
      const q = query.trim().toLowerCase();
      let totalMatches = 0;

      for (const category of CATEGORY_ORDER) {
        const items = availableItems.filter((item) => {
          if (item.category !== category) return false;
          if (!q) return true;
          return (
            item.title.toLowerCase().includes(q) ||
            item.type.toLowerCase().includes(q) ||
            item.category.toLowerCase().includes(q)
          );
        });

        if (items.length === 0) continue;
        totalMatches += items.length;

        const heading = targetDoc.createElement('h4');
        heading.className = 'h6 text-uppercase text-body-secondary mt-3 mb-2';
        heading.textContent = CATEGORY_LABELS[category];
        sectionsWrap.appendChild(heading);

        const row = targetDoc.createElement('div');
        row.className = 'row g-2';

        for (const item of items) {
          const col = targetDoc.createElement('div');
          col.className = 'col-12 col-sm-6 col-md-4';

          const btn = targetDoc.createElement('button');
          btn.type = 'button';
          btn.className = 'btn btn-default w-100 text-start p-3 d-flex flex-column align-items-start gap-1';
          btn.setAttribute('data-palette-type', item.type);

          const badge = targetDoc.createElement('span');
          badge.className = 'badge text-bg-secondary text-uppercase';
          badge.style.fontSize = '0.68rem';
          badge.textContent = item.type;

          const titleEl = targetDoc.createElement('strong');
          titleEl.textContent = item.title;

          btn.appendChild(badge);
          btn.appendChild(titleEl);

          btn.addEventListener('click', () => {
            onSelect(item);
            if (modalRef) {
              modalRef.hideModal();
            } else {
              Modal.dismiss();
            }
          });

          col.appendChild(btn);
          row.appendChild(col);
        }

        sectionsWrap.appendChild(row);
      }

      if (totalMatches === 0) {
        const empty = targetDoc.createElement('p');
        empty.className = 'text-body-secondary text-center py-4 mb-0';
        empty.textContent = 'No matching FormKit elements found.';
        sectionsWrap.appendChild(empty);
      }
    };

    renderCategories('');
    searchInput.addEventListener('input', () => {
      renderCategories(searchInput.value);
    });

    modalRef = Modal.advanced({
      title: modalTitle,
      content: container,
      size: 'large',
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
      ],
      callback: () => {
        setTimeout(() => searchInput.focus(), 50);
      },
    });
  } catch {
    // Graceful fallback if opened outside TYPO3 Backend
    const fallbackType = window.prompt(
      `Enter element type (${availableItems.map((i) => i.type).join(', ')}):`,
      availableItems[0]?.type ?? 'text'
    );
    const match = availableItems.find((i) => i.type === fallbackType);
    if (match) {
      onSelect(match);
    }
  }
}
