/**
 * Styles for the drawer content. The drawer lives in the TYPO3 top frame (outside the module iframe), so the
 * extension stylesheets are not available there; this scoped block only uses TYPO3 core variables and light-dark().
 */
export const DRAWER_CSS = `
.formkit-drawer { padding: 1rem 1.25rem 1.5rem; color: var(--typo3-text-color-base, inherit); font-size: 0.875rem; }
.formkit-drawer h3 { font-size: 0.8rem; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; margin: 1.25rem 0 .5rem; color: var(--typo3-text-color-variant, light-dark(#666, #b3b3b3)); }
.formkit-drawer h3:first-child { margin-top: 0; }
.formkit-drawer code { font-size: 0.78rem; }
.formkit-drawer .fk-d-meta { display: grid; grid-template-columns: max-content minmax(0, 1fr); gap: .3rem 1rem; margin: 0; }
.formkit-drawer .fk-d-meta dt { font-weight: 600; color: var(--typo3-text-color-variant, light-dark(#666, #b3b3b3)); }
.formkit-drawer .fk-d-meta dd { margin: 0; word-break: break-word; }
.formkit-drawer .fk-d-fields { margin: 0; border: 1px solid var(--typo3-component-border-color, light-dark(#ccc, #404040)); border-radius: 4px; }
.formkit-drawer .fk-d-row { display: grid; grid-template-columns: minmax(8rem, 36%) minmax(0, 1fr); gap: .15rem 1rem; padding: .4rem .7rem; border-top: 1px solid var(--typo3-component-border-color, light-dark(#ddd, #333)); }
.formkit-drawer .fk-d-row:first-child { border-top: 0; }
.formkit-drawer .fk-d-row:nth-child(even) { background: color-mix(in srgb, currentColor 4%, transparent); }
.formkit-drawer .fk-d-row.is-group { display: block; font-weight: 700; background: color-mix(in srgb, currentColor 8%, transparent); }
.formkit-drawer .fk-d-key { display: flex; flex-direction: column; gap: .1rem; font-weight: 600; min-width: 0; }
.formkit-drawer .fk-d-key code { font-weight: 400; color: var(--typo3-text-color-variant, light-dark(#666, #b3b3b3)); word-break: break-all; }
.formkit-drawer .fk-d-value { white-space: pre-wrap; word-break: break-word; min-width: 0; }
.formkit-drawer .fk-d-empty { opacity: .6; }
.formkit-drawer .fk-d-files { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: .25rem; }
.formkit-drawer .fk-d-files small { opacity: .75; margin-inline-start: .35rem; }
.formkit-drawer .fk-d-actions { display: flex; flex-wrap: wrap; gap: .5rem; margin-top: 1.5rem; padding-top: 1rem; border-top: 1px solid var(--typo3-component-border-color, light-dark(#ccc, #404040)); }
.formkit-drawer .fk-d-pages { list-style: none; margin: 0; padding: 0; }
.formkit-drawer .fk-d-pages li { display: flex; justify-content: space-between; gap: 1rem; padding: .35rem 0; border-top: 1px solid var(--typo3-component-border-color, light-dark(#ddd, #333)); }
.formkit-drawer .fk-d-pages li:first-child { border-top: 0; }
.formkit-drawer table { width: 100%; font-size: 0.8rem; }
.formkit-drawer .fk-d-muted { opacity: .7; }
.formkit-drawer-panel { position: fixed; inset-block: 0; inset-inline-end: 0; width: min(36rem, 100vw); z-index: 10000; overflow: auto; background: var(--typo3-surface-base, Canvas); color: CanvasText; border-inline-start: 1px solid var(--typo3-component-border-color, #888); box-shadow: -4px 0 16px rgba(0,0,0,.25); }
.formkit-drawer-panel-header { display: flex; justify-content: space-between; align-items: center; padding: .75rem 1.25rem; border-bottom: 1px solid var(--typo3-component-border-color, #888); position: sticky; top: 0; background: inherit; }
`;
