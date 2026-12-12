<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { t } from '../utils/i18n';
import { isSafeNavigationUrl, sanitizeBlockHtml, sanitizeInlineHtml } from '../utils/htmlSanitizer';

const props = withDefaults(
  defineProps<{
    modelValue: string;
    mode?: 'inline' | 'block';
    placeholder?: string;
    ariaLabel?: string;
    id?: string;
    readonly?: boolean;
  }>(),
  { mode: 'block', placeholder: '', ariaLabel: '', id: undefined, readonly: false },
);

const emit = defineEmits<{ (e: 'update:modelValue', html: string): void }>();

const editor = ref<HTMLDivElement | null>(null);
const linkInput = ref<HTMLInputElement | null>(null);
const sourceMode = ref(false);
const sourceText = ref('');
const linkOpen = ref(false);
const linkUrl = ref('');
const linkError = ref('');
const active = ref<Record<string, boolean>>({});
const isEmpty = ref(!props.modelValue);

let lastEmitted: string | null = null;
let savedRange: Range | null = null;

function sanitize(html: string): string {
  return props.mode === 'inline' ? sanitizeInlineHtml(html) : sanitizeBlockHtml(html);
}

function escapeHtml(text: string): string {
  return text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
}

function emitValue(html: string): void {
  const clean = sanitize(html);
  lastEmitted = clean;
  emit('update:modelValue', clean);
}

function syncEditorFromModel(): void {
  if (editor.value && editor.value.innerHTML !== props.modelValue) {
    editor.value.innerHTML = sanitize(props.modelValue ?? '');
  }
  isEmpty.value = (editor.value?.textContent ?? '').trim() === '' && !editor.value?.querySelector('li, hr');
}

function onInput(): void {
  if (!editor.value) return;
  isEmpty.value = (editor.value.textContent ?? '').trim() === '' && !editor.value.querySelector('li, hr');
  emitValue(isEmpty.value ? '' : editor.value.innerHTML);
}

watch(
  () => props.modelValue,
  (value) => {
    if (value === lastEmitted) return;
    lastEmitted = null;
    if (sourceMode.value) {
      sourceText.value = value ?? '';
    } else {
      syncEditorFromModel();
    }
  },
);

onMounted(syncEditorFromModel);

function selectionInside(): boolean {
  const sel = window.getSelection();
  return !!(sel && sel.rangeCount > 0 && editor.value && editor.value.contains(sel.anchorNode));
}

function saveSelection(): void {
  if (selectionInside()) savedRange = window.getSelection()!.getRangeAt(0).cloneRange();
}

function restoreSelection(): void {
  editor.value?.focus();
  if (savedRange) {
    const sel = window.getSelection();
    sel?.removeAllRanges();
    sel?.addRange(savedRange);
  }
}

function exec(command: string, value?: string): void {
  if (props.readonly || sourceMode.value) return;
  if (!selectionInside()) restoreSelection();
  document.execCommand(command, false, value);
  onInput();
  updateActive();
}

function updateActive(): void {
  if (!editor.value || document.activeElement !== editor.value) return;
  const state = (cmd: string): boolean => {
    try {
      return document.queryCommandState(cmd);
    } catch {
      return false;
    }
  };
  let inLink = false;
  const sel = window.getSelection();
  let node: Node | null = sel?.anchorNode ?? null;
  while (node && node !== editor.value) {
    if (node.nodeName === 'A') inLink = true;
    node = node.parentNode;
  }
  active.value = {
    bold: state('bold'),
    italic: state('italic'),
    ul: state('insertUnorderedList'),
    ol: state('insertOrderedList'),
    link: inLink,
  };
}

function onSelectionChange(): void {
  updateActive();
  if (document.activeElement === editor.value) saveSelection();
}

onMounted(() => document.addEventListener('selectionchange', onSelectionChange));
onBeforeUnmount(() => document.removeEventListener('selectionchange', onSelectionChange));

function onKeydown(event: KeyboardEvent): void {
  if (props.mode === 'inline' && event.key === 'Enter') {
    event.preventDefault();
  }
}

function onPaste(event: ClipboardEvent): void {
  event.preventDefault();
  if (props.readonly) return;
  const html = event.clipboardData?.getData('text/html') ?? '';
  const text = event.clipboardData?.getData('text/plain') ?? '';
  const insert = html !== '' ? sanitize(html) : escapeHtml(text).replace(/\r?\n/g, props.mode === 'inline' ? ' ' : '<br>');
  document.execCommand('insertHTML', false, insert);
  onInput();
}

function applyParagraph(): void {
  exec('formatBlock', 'p');
}

function openLink(): void {
  if (props.readonly) return;
  saveSelection();
  linkError.value = '';
  linkUrl.value = '';
  linkOpen.value = true;
  void nextTick(() => linkInput.value?.focus());
}

function applyLink(): void {
  const url = linkUrl.value.trim();
  if (!isSafeNavigationUrl(url)) {
    linkError.value = t('rte.link_invalid', 'Enter a valid http(s):// or relative (/path) URL.');
    return;
  }
  linkOpen.value = false;
  linkError.value = '';
  restoreSelection();
  exec('createLink', url);
}

function cancelLink(): void {
  linkOpen.value = false;
  linkError.value = '';
  restoreSelection();
}

function clearFormatting(): void {
  exec('removeFormat');
  exec('unlink');
}

function toggleSource(): void {
  if (props.readonly) return;
  if (!sourceMode.value) {
    sourceText.value = sanitize(editor.value?.innerHTML ?? props.modelValue ?? '');
    sourceMode.value = true;
  } else {
    const clean = sanitize(sourceText.value);
    sourceMode.value = false;
    void nextTick(() => {
      if (editor.value) editor.value.innerHTML = clean;
      isEmpty.value = (editor.value?.textContent ?? '').trim() === '' && !editor.value?.querySelector('li, hr');
      emitValue(clean);
    });
  }
}

function onSourceInput(): void {
  emitValue(sourceText.value);
}
</script>

<template>
  <div class="formkit-rte" :class="{ 'is-readonly': readonly }">
    <div class="formkit-rte-toolbar btn-toolbar" role="toolbar" :aria-label="t('rte.toolbar', 'Text formatting')">
      <div class="btn-group btn-group-sm" role="group">
        <button type="button" class="btn btn-default" :disabled="readonly || sourceMode" :aria-pressed="!!active.bold" :aria-label="t('rte.bold', 'Bold')" :title="t('rte.bold', 'Bold')" @mousedown.prevent @click="exec('bold')"><strong aria-hidden="true">B</strong></button>
        <button type="button" class="btn btn-default" :disabled="readonly || sourceMode" :aria-pressed="!!active.italic" :aria-label="t('rte.italic', 'Italic')" :title="t('rte.italic', 'Italic')" @mousedown.prevent @click="exec('italic')"><em aria-hidden="true">I</em></button>
        <button type="button" class="btn btn-default" :disabled="readonly || sourceMode" :aria-pressed="!!active.link" :aria-expanded="linkOpen" :aria-label="t('rte.link', 'Link')" :title="t('rte.link', 'Link')" @mousedown.prevent @click="openLink">{{ t('rte.link', 'Link') }}</button>
        <button type="button" class="btn btn-default" :disabled="readonly || sourceMode" :aria-label="t('rte.unlink', 'Unlink')" :title="t('rte.unlink', 'Unlink')" @mousedown.prevent @click="exec('unlink')">{{ t('rte.unlink', 'Unlink') }}</button>
      </div>
      <div v-if="mode === 'block'" class="btn-group btn-group-sm" role="group">
        <button type="button" class="btn btn-default" :disabled="readonly || sourceMode" :aria-pressed="!!active.ul" :aria-label="t('rte.ul', 'Bulleted list')" :title="t('rte.ul', 'Bulleted list')" @mousedown.prevent @click="exec('insertUnorderedList')">{{ t('rte.ul_short', 'List') }}</button>
        <button type="button" class="btn btn-default" :disabled="readonly || sourceMode" :aria-pressed="!!active.ol" :aria-label="t('rte.ol', 'Numbered list')" :title="t('rte.ol', 'Numbered list')" @mousedown.prevent @click="exec('insertOrderedList')">{{ t('rte.ol_short', '1.2.3.') }}</button>
        <button type="button" class="btn btn-default" :disabled="readonly || sourceMode" :aria-label="t('rte.paragraph', 'Paragraph')" :title="t('rte.paragraph', 'Paragraph')" @mousedown.prevent @click="applyParagraph">¶</button>
      </div>
      <div class="btn-group btn-group-sm" role="group">
        <button type="button" class="btn btn-default" :disabled="readonly || sourceMode" :aria-label="t('rte.clear', 'Clear formatting')" :title="t('rte.clear', 'Clear formatting')" @mousedown.prevent @click="clearFormatting">{{ t('rte.clear', 'Clear formatting') }}</button>
        <button type="button" class="btn btn-default" :disabled="readonly" :aria-pressed="sourceMode" :aria-label="t('rte.source', 'HTML source')" :title="t('rte.source', 'HTML source')" @click="toggleSource">&lt;/&gt;</button>
      </div>
    </div>

    <div v-if="linkOpen" class="formkit-rte-link input-group input-group-sm" role="group" :aria-label="t('rte.link_group', 'Insert link')">
      <input
        ref="linkInput"
        v-model="linkUrl"
        type="text"
        class="form-control"
        inputmode="url"
        placeholder="https://"
        :aria-label="t('rte.link_url', 'Link URL')"
        :aria-invalid="linkError !== ''"
        @keydown.enter.prevent="applyLink"
        @keydown.esc.prevent="cancelLink"
      />
      <button type="button" class="btn btn-primary" @click="applyLink">{{ t('rte.link_apply', 'Apply') }}</button>
      <button type="button" class="btn btn-default" @click="cancelLink">{{ t('common.cancel', 'Cancel') }}</button>
    </div>
    <div v-if="linkOpen" class="text-danger small" role="alert" aria-live="assertive">{{ linkError }}</div>

    <textarea
      v-if="sourceMode"
      :id="id"
      v-model="sourceText"
      class="form-control formkit-rte-source"
      rows="6"
      spellcheck="false"
      :readonly="readonly"
      :aria-label="ariaLabel || t('rte.source', 'HTML source')"
      @input="onSourceInput"
    ></textarea>
    <div
      v-show="!sourceMode"
      :id="sourceMode ? undefined : id"
      ref="editor"
      class="form-control formkit-rte-area"
      :class="{ 'is-empty': isEmpty }"
      :contenteditable="readonly ? 'false' : 'true'"
      role="textbox"
      :aria-multiline="mode === 'block' ? 'true' : 'false'"
      :aria-label="ariaLabel || undefined"
      :aria-readonly="readonly ? 'true' : undefined"
      :data-placeholder="placeholder"
      @input="onInput"
      @keydown="onKeydown"
      @paste="onPaste"
      @blur="saveSelection"
    ></div>
  </div>
</template>
