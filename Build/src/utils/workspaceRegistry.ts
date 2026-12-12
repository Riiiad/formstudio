import type { FinisherItem, FormKitSchemaNode, FormStylingConfig } from '../stores/schemaStore';

export interface ExtraWorkspaceDescriptor {
  id: string;
  title: string;
  icon: string;
  config: Record<string, unknown>;
}

export interface WorkspaceApplyNewFormPayload {
  title: string;
  identifier: string;
  schema: FormKitSchemaNode[];
  styling?: Partial<FormStylingConfig>;
  finishers?: FinisherItem[];
  statusMessage?: string;
}

export interface WorkspaceApplyCurrentFormPayload {
  schema: FormKitSchemaNode[];
  styling?: Partial<FormStylingConfig>;
  statusMessage?: string;
}

export interface WorkspaceHostContext {
  config: Record<string, unknown>;
  pageId: number;
  applyAsNewForm: (payload: WorkspaceApplyNewFormPayload) => void;
  applyToCurrentForm: (payload: WorkspaceApplyCurrentFormPayload) => void;
  getCurrentForm: () => {
    uid: number;
    title: string;
    identifier: string;
    schema: FormKitSchemaNode[];
    finishers: FinisherItem[];
    styling: FormStylingConfig;
  };
  switchMode: (mode: string) => void;
}

export interface RegisteredWorkspaceHandler {
  mount: (container: HTMLElement, context: WorkspaceHostContext) => (() => void) | void;
}

declare global {
  interface Window {
    __FORMSTUDIO_WORKSPACES__?: Record<string, RegisteredWorkspaceHandler>;
  }
}

export function registerBackendWorkspace(id: string, handler: RegisteredWorkspaceHandler): void {
  if (!window.__FORMSTUDIO_WORKSPACES__) {
    window.__FORMSTUDIO_WORKSPACES__ = {};
  }
  window.__FORMSTUDIO_WORKSPACES__[id] = handler;
  window.dispatchEvent(new CustomEvent('formstudio:workspace-registered', { detail: { id } }));
}

export function getRegisteredBackendWorkspace(id: string): RegisteredWorkspaceHandler | undefined {
  return window.__FORMSTUDIO_WORKSPACES__?.[id];
}
