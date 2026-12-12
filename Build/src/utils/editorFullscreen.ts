/**
 * Full-screen helpers for the form editor.
 *
 * The editor itself fills the module iframe with a fixed-position layer (CSS class on the shell).
 * On top of that this module
 *  - collapses TYPO3's module menu (sidebar) of the TOP document and restores its previous state, and
 *  - asks the browser for real full screen on the TOP document, so TYPO3 modals and notifications
 *    (which live in the top document) stay visible. The module iframe itself is never made fullscreen.
 *
 * Every step is feature-detected and failure-tolerant: when a step is not available the others still work.
 *
 * Module menu: TYPO3's ModuleMenu API (module-menu.js) only knows about groups, the sidebar state lives in
 * `ScaffoldState` (@typo3/backend/viewport/scaffold-state.js). That module is bound to the document it is
 * imported in, so importing it from the module iframe would act on the wrong document. The public handle in the
 * top document is the `<typo3-backend-sidebar-toggle>` custom element; its `buttonActivated()` method runs
 * `ScaffoldState.toggleSidebar()` in the top realm (state classes, events and persistence included).
 */

const SIDEBAR_EXPANDED_CLASS = 'scaffold-sidebar-expanded';

interface SidebarToggleElement extends HTMLElement {
  buttonActivated?: () => void;
}

function topDocument(): Document | null {
  try {
    const doc = window.top?.document ?? null;
    // Touch a property to make sure the cross-frame access is really allowed.
    void doc?.documentElement;
    return doc;
  } catch {
    return null;
  }
}

function sidebarParts(): { scaffold: Element; toggle: SidebarToggleElement } | null {
  const doc = topDocument();
  const scaffold = doc?.querySelector('.t3js-scaffold');
  const toggle = doc?.querySelector<SidebarToggleElement>('typo3-backend-sidebar-toggle');
  if (!scaffold || !toggle || typeof toggle.buttonActivated !== 'function') {
    return null;
  }
  return { scaffold, toggle };
}

function isLargeScreen(): boolean {
  try {
    return window.top?.matchMedia('(min-width: 992px)').matches ?? false;
  } catch {
    return false;
  }
}

/** True when a usable module menu API exists (TYPO3 v14 sidebar on a large screen). */
export function canCollapseModuleMenu(): boolean {
  return sidebarParts() !== null && isLargeScreen();
}

/** Collapses the module menu when it is expanded. Returns true when it was expanded (and must be restored). */
export function collapseModuleMenu(): boolean {
  const parts = sidebarParts();
  if (!parts || !isLargeScreen()) return false;
  if (!parts.scaffold.classList.contains(SIDEBAR_EXPANDED_CLASS)) return false;
  parts.toggle.buttonActivated?.();
  return true;
}

/** Expands the module menu again, but only if it is currently collapsed. */
export function restoreModuleMenu(): void {
  const parts = sidebarParts();
  if (!parts || !isLargeScreen()) return;
  if (!parts.scaffold.classList.contains(SIDEBAR_EXPANDED_CLASS)) {
    parts.toggle.buttonActivated?.();
  }
}

/** Requests browser full screen on the top document. Resolves false when rejected or unsupported. */
export async function enterBrowserFullscreen(): Promise<boolean> {
  const doc = topDocument();
  const root = doc?.documentElement;
  if (!doc || !root || typeof root.requestFullscreen !== 'function' || doc.fullscreenEnabled === false) {
    return false;
  }
  try {
    await root.requestFullscreen();
    return doc.fullscreenElement !== null;
  } catch {
    return false;
  }
}

export async function exitBrowserFullscreen(): Promise<void> {
  const doc = topDocument();
  if (doc?.fullscreenElement && typeof doc.exitFullscreen === 'function') {
    try {
      await doc.exitFullscreen();
    } catch {
      // ignore
    }
  }
}

export function isBrowserFullscreen(): boolean {
  return topDocument()?.fullscreenElement != null;
}

/** Subscribes to fullscreenchange on the top document. Returns an unsubscribe function. */
export function onBrowserFullscreenChange(handler: () => void): () => void {
  const doc = topDocument();
  if (!doc) return () => undefined;
  doc.addEventListener('fullscreenchange', handler);
  return () => doc.removeEventListener('fullscreenchange', handler);
}
