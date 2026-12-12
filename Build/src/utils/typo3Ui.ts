/**
 * TYPO3 backend UI helpers for Vue components.
 *
 * - confirmDialog() opens TYPO3's native confirm modal (@typo3/backend/modal.js) and
 *   resolves true for OK and false for cancel, Esc, backdrop or close.
 * - notify.* shows TYPO3 toast notifications (@typo3/backend/notification.js).
 *
 * Both TYPO3 modules are loaded lazily and cached. Outside the TYPO3 backend the
 * helpers fall back to window.confirm and the browser console.
 */
import { createApp, type App, type Component, type InjectionKey } from 'vue';
import { t } from './i18n';
import { DRAWER_CSS } from './drawerStyles';

export type ConfirmSeverity = 'info' | 'ok' | 'warning' | 'error';

export interface ConfirmOptions {
  severity?: ConfirmSeverity;
  okLabel?: string;
  cancelLabel?: string;
}

type ModalApi = typeof import('@typo3/backend/modal.js').default;
type NotificationApi = typeof import('@typo3/backend/notification.js').default;
type NotifyLevel = 'success' | 'info' | 'warning' | 'error';

const SEVERITY_MAP: Record<ConfirmSeverity, { level: number; btnClass: string }> = {
  info: { level: -1, btnClass: 'btn-info' },
  ok: { level: 0, btnClass: 'btn-success' },
  warning: { level: 1, btnClass: 'btn-warning' },
  error: { level: 2, btnClass: 'btn-danger' },
};

let modalPromise: Promise<ModalApi | null> | undefined;
let notificationPromise: Promise<NotificationApi | null> | undefined;

function loadModal(): Promise<ModalApi | null> {
  modalPromise ??= import('@typo3/backend/modal.js')
    .then((m) => m.default)
    .catch(() => null);
  return modalPromise;
}

function loadNotification(): Promise<NotificationApi | null> {
  notificationPromise ??= import('@typo3/backend/notification.js')
    .then((m) => m.default)
    .catch(() => null);
  return notificationPromise;
}

/**
 * Shows a native TYPO3 confirm dialog. Resolves exactly once: true when OK is
 * clicked, false otherwise.
 */
export async function confirmDialog(
  title: string,
  message: string,
  options: ConfirmOptions = {},
): Promise<boolean> {
  const {
    severity = 'warning',
    okLabel = t('common.ok', 'OK'),
    cancelLabel = t('common.cancel', 'Cancel'),
  } = options;

  const Modal = await loadModal();
  if (!Modal) {
    return window.confirm(`${title}\n\n${message}`);
  }

  const { level, btnClass } = SEVERITY_MAP[severity];

  return new Promise<boolean>((resolve) => {
    let settled = false;
    const settle = (value: boolean): void => {
      if (!settled) {
        settled = true;
        resolve(value);
      }
    };

    let modal: ReturnType<ModalApi['confirm']>;
    try {
      modal = Modal.confirm(title, message, level, [
        { text: cancelLabel, active: true, btnClass: 'btn-default', name: 'cancel' },
        { text: okLabel, btnClass, name: 'ok' },
      ]);
    } catch {
      settle(window.confirm(`${title}\n\n${message}`));
      return;
    }

    modal.addEventListener('button.clicked', (event) => {
      const name = (event.target as HTMLButtonElement).name;
      settle(name === 'ok');
      modal.hideModal();
    });
    // Esc, backdrop click or the close button end up here.
    modal.addEventListener('typo3-modal-hidden', () => settle(false));
  });
}

const CONSOLE_FALLBACK: Record<NotifyLevel, (text: string) => void> = {
  success: (text) => console.info(text),
  info: (text) => console.info(text),
  warning: (text) => console.warn(text),
  error: (text) => console.error(text),
};

function emit(level: NotifyLevel, title: string, message?: string): void {
  const fallback = (): void =>
    CONSOLE_FALLBACK[level](message ? `${title}: ${message}` : title);
  void loadNotification()
    .then((Notification) => (Notification ? Notification[level](title, message) : fallback()))
    .catch(fallback);
}

/** Fire-and-forget TYPO3 toast notifications. Never throws. */
export const notify = {
  success(title: string, message?: string): void {
    emit('success', title, message);
  },
  info(title: string, message?: string): void {
    emit('info', title, message);
  },
  warning(title: string, message?: string): void {
    emit('warning', title, message);
  },
  error(title: string, message?: string): void {
    emit('error', title, message);
  },
};

// ---------------------------------------------------------------------------
// Drawer (TYPO3 v14 "sheet" modal) for read-only detail views
// ---------------------------------------------------------------------------

export interface DrawerHandle {
  close: () => void;
}

/** Injected by drawer content components to close their drawer. */
export const DRAWER_KEY: InjectionKey<DrawerHandle> = Symbol('formkitDrawer');

export interface DrawerOptions {
  title: string;
  component: Component;
  props?: Record<string, unknown>;
  /** Element that opened the drawer; receives focus again on close. Defaults to document.activeElement. */
  trigger?: HTMLElement | null;
  /** Used for focus when the trigger vanished (e.g. its row was deleted). */
  focusFallback?: () => HTMLElement | null;
  resizeIdentifier?: string;
  onClosed?: () => void;
}

type ModalModule = typeof import('@typo3/backend/modal.js');
let modalModulePromise: Promise<ModalModule | null> | undefined;

function loadModalModule(): Promise<ModalModule | null> {
  modalModulePromise ??= import('@typo3/backend/modal.js').catch(() => null);
  return modalModulePromise;
}

function openFallbackPanel(title: string, content: HTMLElement, close: () => void): () => void {
  const panel = document.createElement('aside');
  panel.className = 'formkit-drawer-panel';
  panel.setAttribute('role', 'dialog');
  panel.setAttribute('aria-modal', 'true');
  panel.setAttribute('aria-label', title);
  panel.tabIndex = -1;
  const header = document.createElement('div');
  header.className = 'formkit-drawer-panel-header';
  const heading = document.createElement('strong');
  heading.textContent = title;
  const closeButton = document.createElement('button');
  closeButton.type = 'button';
  closeButton.className = 'btn btn-default btn-sm';
  closeButton.textContent = t('common.close', 'Close');
  closeButton.addEventListener('click', close);
  header.append(heading, closeButton);
  panel.append(header, content);
  panel.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      event.stopPropagation();
      close();
    }
  });
  document.body.append(panel);
  panel.focus();
  return () => panel.remove();
}

/**
 * Opens read-only content in TYPO3's resizable sheet drawer (v14). On v13 (no Positions.sheet) it falls back to a
 * large default modal, and to an in-page panel when modal.js cannot be loaded. The content is a small Vue app that
 * is unmounted when the drawer closes. Esc closes the drawer; focus returns to the trigger.
 */
export async function openDrawer(options: DrawerOptions): Promise<DrawerHandle> {
  const trigger = options.trigger ?? (document.activeElement instanceof HTMLElement ? document.activeElement : null);

  const content = document.createElement('div');
  content.className = 'formkit-drawer';
  const style = document.createElement('style');
  style.textContent = DRAWER_CSS;
  const mountPoint = document.createElement('div');
  content.append(style, mountPoint);

  let app: App | null = null;
  let finished = false;
  let dispose: () => void = () => {};
  let requestClose: () => void = () => finish();
  const handle: DrawerHandle = { close: () => requestClose() };

  function finish(): void {
    if (finished) return;
    finished = true;
    app?.unmount();
    app = null;
    dispose();
    const target = trigger && trigger.isConnected ? trigger : (options.focusFallback?.() ?? null);
    target?.focus();
    options.onClosed?.();
  }

  app = createApp(options.component, options.props ?? {});
  app.provide(DRAWER_KEY, handle);
  app.mount(mountPoint);

  const mod = await loadModalModule();
  if (mod) {
    try {
      const { Positions, Sizes, Types } = mod;
      const sheet = Positions?.sheet;
      const modal = mod.default.advanced(
        sheet
          ? {
              type: Types.default,
              title: options.title,
              content,
              size: Sizes.expand,
              position: sheet,
              resizeIdentifier: options.resizeIdentifier ?? 'formkitDrawer',
            }
          : { type: Types.default, title: options.title, content, size: Sizes.large },
      );
      requestClose = () => modal.hideModal();
      modal.addEventListener('typo3-modal-hidden', finish);
      return handle;
    } catch {
      // fall through to the in-page panel
    }
  }

  requestClose = () => finish();
  dispose = openFallbackPanel(options.title, content, () => finish());
  return handle;
}
