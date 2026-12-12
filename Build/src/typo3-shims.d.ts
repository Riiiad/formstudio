declare module '@typo3/backend/modal.js' {
  export interface Typo3ModalElement extends HTMLElement {
    hideModal: () => void;
  }

  const Modal: {
    sizes?: Record<string, string>;
    types?: Record<string, string>;
    advanced: (config: Record<string, unknown>) => Typo3ModalElement;
    confirm: (
      title: string,
      content: string | HTMLElement,
      severity?: number,
      buttons?: Array<Record<string, unknown>>,
      additionalCssClasses?: string[],
    ) => Typo3ModalElement;
    dismiss: () => void;
  };
  export const Positions: Record<string, string> & { sheet?: string };
  export const Sizes: Record<string, string>;
  export const Types: Record<string, string>;
  export default Modal;
}

declare module '@typo3/backend/notification.js' {
  const Notification: {
    success: (title: string, message?: string, duration?: number) => void;
    warning: (title: string, message?: string, duration?: number) => void;
    error: (title: string, message?: string, duration?: number) => void;
    info: (title: string, message?: string, duration?: number) => void;
  };
  export default Notification;
}

interface Window {
  TYPO3?: {
    lang?: Record<string, string>;
    settings?: Record<string, unknown>;
  };
}

declare module '@typo3/backend/element/icon-element.js' {
  export class IconElement extends HTMLElement {}
}
