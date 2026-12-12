<script setup lang="ts">
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue';
import type { FormKitFrameworkContext } from '@formkit/core';

interface AltchaChallenge {
  algorithm: string;
  challenge: string;
  maxnumber: number;
  salt: string;
  signature: string;
}

const props = defineProps<{
  context: FormKitFrameworkContext;
}>();

const widgetRef = ref<HTMLElement | null>(null);
const status = ref<'idle' | 'verifying' | 'verified' | 'error'>('idle');
const errorMessage = ref<string>('');
const elapsedMs = ref<number>(0);

const hasFieldError = computed<boolean>(() => {
  if (props.context.state?.invalid) {
    return true;
  }
  const messages = props.context.messages;
  if (!messages || typeof messages !== 'object') {
    return false;
  }
  return Object.values(messages).some(
    (msg) => msg && (msg.type === 'error' || msg.type === 'validation')
  );
});

watch(hasFieldError, (hasError) => {
  if (hasError && status.value === 'verified') {
    resetVerification();
  }
});

const i18n = computed<Record<string, string>>(() => {
  const raw = props.context.node.props?.i18n ?? props.context.attrs?.i18n;
  if (raw && typeof raw === 'object' && !Array.isArray(raw)) {
    return raw as Record<string, string>;
  }
  return {};
});

function t(key: string, fallback: string, ...args: Array<string | number>): string {
  const template = i18n.value[key] || fallback;
  if (args.length === 0) {
    return template;
  }
  let index = 0;
  return template.replace(/%s/g, () => (index < args.length ? String(args[index++]) : '%s'));
}

const isBackendPreview = computed(() => {
  return typeof window !== 'undefined' && window.location.pathname.startsWith('/typo3');
});

const challengeUrl = computed(() => {
  const raw =
    props.context.node.props?.challengeEndpoint ?? props.context.attrs?.challengeEndpoint;
  return typeof raw === 'string' && raw !== '' ? raw : '/_formstudio/challenge';
});

async function sha256Hex(input: string): Promise<string> {
  if (typeof window === 'undefined' || !window.crypto?.subtle?.digest) {
    throw new Error(
      t(
        'altcha.error_crypto',
        'Browser Web Crypto API requires HTTPS (or localhost) to complete verification.'
      )
    );
  }
  const data = new TextEncoder().encode(input);
  const hashBuffer = await window.crypto.subtle.digest('SHA-256', data);
  const bytes = new Uint8Array(hashBuffer);
  let hex = '';
  for (let i = 0; i < bytes.length; i++) {
    hex += bytes[i].toString(16).padStart(2, '0');
  }
  return hex;
}

async function solveProofOfWork(challenge: AltchaChallenge): Promise<number | null> {
  const max = Math.max(100, Number(challenge.maxnumber || 25000));
  for (let n = 0; n <= max; n++) {
    const hash = await sha256Hex(`${challenge.salt}${n}`);
    if (hash === challenge.challenge) {
      return n;
    }
    if (n % 250 === 0) {
      await new Promise((resolve) => setTimeout(resolve, 0));
    }
  }
  return null;
}

async function startVerification() {
  if (status.value === 'verifying' || (status.value === 'verified' && !hasFieldError.value)) {
    return;
  }
  if (status.value === 'verified' && hasFieldError.value) {
    resetVerification();
  }

  if (isBackendPreview.value) {
    status.value = 'verified';
    props.context.node.input('preview_altcha_verified');
    return;
  }

  status.value = 'verifying';
  errorMessage.value = '';
  const startedAt = performance.now();

  try {
    const response = await fetch(challengeUrl.value, {
      method: 'GET',
      headers: { Accept: 'application/json' },
      cache: 'no-store',
    });

    if (!response.ok) {
      throw new Error(
        t('altcha.error_http', 'Challenge endpoint returned HTTP %s', response.status)
      );
    }

    const challenge = (await response.json()) as AltchaChallenge;
    if (!challenge.challenge || !challenge.salt || !challenge.signature) {
      throw new Error(t('altcha.error_malformed', 'Malformed ALTCHA challenge payload.'));
    }

    const solution = await solveProofOfWork(challenge);
    if (solution === null) {
      throw new Error(t('altcha.error_solve', 'Could not solve Proof-of-Work challenge.'));
    }

    const encodedPayload = btoa(
      JSON.stringify({
        algorithm: challenge.algorithm,
        challenge: challenge.challenge,
        number: solution,
        salt: challenge.salt,
        signature: challenge.signature,
      })
    );

    elapsedMs.value = Math.round(performance.now() - startedAt);
    status.value = 'verified';
    props.context.node.input(encodedPayload);
  } catch (err) {
    status.value = 'error';
    errorMessage.value =
      err instanceof Error
        ? err.message
        : t('altcha.error_generic', 'Verification failed. Please retry.');
    props.context.node.input('');
  }
}

function resetVerification() {
  status.value = 'idle';
  errorMessage.value = '';
  elapsedMs.value = 0;
  props.context.node.input('');
}

function handleButtonClick() {
  if (status.value === 'error') {
    resetVerification();
    return;
  }
  void startVerification();
}

function handleExternalReset() {
  resetVerification();
}

onMounted(() => {
  widgetRef.value?.addEventListener('formkit-altcha-reset', handleExternalReset);
});

onBeforeUnmount(() => {
  widgetRef.value?.removeEventListener('formkit-altcha-reset', handleExternalReset);
});
</script>

<template>
  <div
    ref="widgetRef"
    class="tx-formstudio-altcha"
    :class="{
      'is-verifying': status === 'verifying',
      'is-verified': status === 'verified',
      'is-error': status === 'error',
    }"
    data-altcha-widget="true"
    :data-altcha-field="context.node.name"
  >
    <button
      type="button"
      class="tx-formstudio-altcha-btn"
      role="checkbox"
      :aria-checked="status === 'verified' ? 'true' : 'false'"
      :aria-busy="status === 'verifying' ? 'true' : 'false'"
      :disabled="status === 'verifying'"
      @click="handleButtonClick"
    >
      <span class="tx-formstudio-altcha-box" aria-hidden="true">
        <span v-if="status === 'verifying'" class="tx-formstudio-altcha-spinner" />
        <span v-else-if="status === 'verified'" class="tx-formstudio-altcha-check">&#10003;</span>
        <span v-else-if="status === 'error'" class="tx-formstudio-altcha-err">!</span>
      </span>

      <span class="tx-formstudio-altcha-text" aria-live="polite">
        <template v-if="status === 'idle'">{{ t('altcha.idle', 'I am not a robot') }}</template>
        <template v-else-if="status === 'verifying'">{{ t('altcha.verifying', 'Verifying Proof-of-Work\u2026') }}</template>
        <template v-else-if="status === 'verified'">
          {{ t('altcha.verified', 'Verified') }}{{ elapsedMs > 0 ? ` (${elapsedMs} ms)` : '' }}
        </template>
        <template v-else>{{ errorMessage || t('altcha.error_retry', 'Verification failed — click to retry') }}</template>
      </span>
    </button>

    <span
      class="tx-formstudio-altcha-badge"
      :title="t('altcha.badge_title', 'Privacy-friendly Proof-of-Work anti-bot verification')"
    >
      ALTCHA PoW
    </span>
  </div>
</template>
