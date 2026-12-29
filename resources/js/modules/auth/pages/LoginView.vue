<script setup>
import { ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { Eye, EyeOff, Lock, Mail, Moon, ShieldCheck, Sun, X } from 'lucide-vue-next';
import AppBrandLogo from '@/components/common/AppBrandLogo.vue';
import { setAppLocale } from '@/i18n';
import { authService } from '@/services/auth';
import { useAuthStore } from '@/stores/auth';
import { useTenantStore } from '@/stores/app';
import { useThemeStore } from '@/stores/theme';

const router = useRouter();
const { t, locale } = useI18n();
const authStore = useAuthStore();
const tenantStore = useTenantStore();
const themeStore = useThemeStore();

const identifier = ref('');
const password = ref('');
const rememberMe = ref(false);
const showPassword = ref(false);
const errorMessage = ref('');

const showForgotModal = ref(false);
const resetIdentifier = ref('');
const resetSent = ref(false);
const resetLoading = ref(false);

function handleLocaleChange(event) {
  setAppLocale(event.target.value);
}

async function handleLogin() {
  errorMessage.value = '';
  const id = identifier.value.trim();
  const pw = password.value;
  if (!id || !pw) {
    errorMessage.value = t('auth.invalidCredentials');
    return;
  }
  try {
    const targetRoute = await authStore.login({
      identifier: id,
      password: pw,
      rememberMe: rememberMe.value,
    });
    await router.push(targetRoute);
  } catch (err) {
    if (err?.message === 'account_locked') {
      errorMessage.value = t('auth.accountLocked');
    } else {
      errorMessage.value = t('auth.invalidCredentials');
    }
  }
}

async function handleForgotSubmit() {
  const value = resetIdentifier.value.trim();
  if (!value || resetLoading.value) return;
  resetLoading.value = true;
  try {
    await authService.requestPasswordReset(value);
  } catch {
    // Intentionally do not reveal account existence.
  } finally {
    resetSent.value = true;
    resetLoading.value = false;
  }
}
</script>

<template>
  <div class="relative flex min-h-screen items-center justify-center bg-neutral-100 px-4 py-10 dark:bg-neutral-950">
    <!-- Top-right controls -->
    <div class="absolute right-4 top-4 flex items-center gap-2">
      <select
        :value="locale"
        @change="handleLocaleChange"
        aria-label="Language"
        class="rounded-lg border border-neutral-200 bg-white px-2.5 py-1.5 text-xs font-medium text-neutral-800 focus:border-amber-500 focus:outline-none dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-200"
      >
        <option value="en">English</option>
        <option value="am">Amharic</option>
        <option value="ti">Tigrinya</option>
      </select>
      <button
        type="button"
        @click="themeStore.toggleTheme()"
        class="inline-flex h-9 w-9 items-center justify-center rounded-lg border border-neutral-200 bg-white text-neutral-700 hover:bg-neutral-100 dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-200 dark:hover:bg-neutral-800"
        :title="themeStore.isDark ? t('app.lightTheme') : t('app.darkTheme')"
      >
        <Sun v-if="themeStore.isDark" class="h-4 w-4 text-amber-400" />
        <Moon v-else class="h-4 w-4" />
      </button>
    </div>

    <!-- Login card -->
    <div class="w-full max-w-md rounded-2xl border border-neutral-200 bg-white p-6 shadow-sm sm:p-8 dark:border-neutral-800 dark:bg-neutral-900">
      <div class="mb-6 flex justify-center">
        <AppBrandLogo />
      </div>

      <div class="mb-2 flex justify-center">
        <span class="inline-flex items-center gap-1.5 rounded-full border border-emerald-200 bg-emerald-50 px-3 py-1 text-[11px] font-semibold text-emerald-800 dark:border-emerald-900/60 dark:bg-emerald-950/30 dark:text-emerald-300">
          <ShieldCheck class="h-3.5 w-3.5" />
          Secure admin access
        </span>
      </div>

      <h1 class="text-center font-display text-2xl font-bold tracking-tight text-neutral-950 dark:text-white [text-wrap:balance]">
        {{ t('auth.welcomeBack') }}
      </h1>
      <p class="mt-2 text-center text-xs text-neutral-600 dark:text-neutral-300">
        Sign in with your authorized username and password.
      </p>

      <div v-if="authStore.sessionExpiredMessage" class="mt-4 rounded-lg border border-amber-400 bg-amber-50 px-4 py-2.5 text-xs font-medium text-amber-950 dark:border-amber-700 dark:bg-amber-950/60 dark:text-amber-200">
        {{ t('auth.sessionExpired') }}
      </div>

      <div v-if="errorMessage" class="mt-4 rounded-lg border border-red-400 bg-red-50 px-4 py-2.5 text-xs font-medium text-red-900 dark:border-red-700 dark:bg-red-950/60 dark:text-red-200">
        {{ errorMessage }}
      </div>

      <form class="mt-6 space-y-4" @submit.prevent="handleLogin" novalidate>
        <div>
          <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">
            Username or email
          </label>
          <div class="relative mt-1.5">
            <Mail class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-700 dark:text-neutral-300" />
            <input
              v-model="identifier"
              type="text"
              autocomplete="username"
              autocapitalize="off"
              spellcheck="false"
              placeholder="Enter your username or email"
              class="w-full rounded-lg border border-neutral-300 bg-neutral-50 py-2.5 pl-10 pr-3 text-sm text-neutral-950 placeholder:text-neutral-500 focus:border-amber-500 focus:bg-white focus:outline-none dark:border-neutral-700 dark:bg-neutral-900 dark:text-white dark:placeholder:text-neutral-400 dark:focus:border-amber-400"
            />
          </div>
        </div>

        <div>
          <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">
            Password
          </label>
          <div class="relative mt-1.5">
            <Lock class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-700 dark:text-neutral-300" />
            <input
              v-model="password"
              :type="showPassword ? 'text' : 'password'"
              autocomplete="current-password"
              placeholder="Enter your password"
              class="w-full rounded-lg border border-neutral-300 bg-neutral-50 py-2.5 pl-10 pr-10 text-sm text-neutral-950 placeholder:text-neutral-500 focus:border-amber-500 focus:bg-white focus:outline-none dark:border-neutral-700 dark:bg-neutral-900 dark:text-white dark:placeholder:text-neutral-400 dark:focus:border-amber-400"
            />
            <button
              type="button"
              @click="showPassword = !showPassword"
              class="absolute right-3 top-1/2 -translate-y-1/2 text-neutral-700 hover:text-neutral-950 dark:text-neutral-300 dark:hover:text-white"
              :aria-label="showPassword ? 'Hide password' : 'Show password'"
            >
              <EyeOff v-if="showPassword" class="h-4 w-4" />
              <Eye v-else class="h-4 w-4" />
            </button>
          </div>
        </div>

        <div class="flex items-start justify-between gap-4 text-xs">
          <label class="flex items-start gap-2 font-medium text-neutral-800 dark:text-neutral-200 cursor-pointer">
            <input v-model="rememberMe" type="checkbox" class="mt-0.5 rounded border-neutral-400 text-amber-600 focus:ring-amber-500" />
            <span>
              <span class="block font-semibold text-neutral-900 dark:text-neutral-100">Keep me signed in on this terminal</span>
              <span class="block text-[11px] text-neutral-500 dark:text-neutral-400">Remember me for faster access on this trusted device.</span>
            </span>
          </label>
          <button
            type="button"
            @click="showForgotModal = true; resetSent = false; resetIdentifier = identifier"
            class="shrink-0 pt-0.5 font-bold text-amber-800 hover:underline dark:text-amber-300"
          >
            {{ t('auth.forgotPassword') }}
          </button>
        </div>

        <button
          type="submit"
          :disabled="authStore.loading"
          class="w-full rounded-lg bg-neutral-950 py-2.5 text-sm font-bold text-amber-300 transition-colors hover:bg-neutral-800 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-amber-400 dark:text-neutral-950 dark:hover:bg-amber-300"
        >
          {{ authStore.loading ? t('auth.signingIn') : t('auth.signIn') }}
        </button>
      </form>

      <p class="mt-6 text-center text-[11px] leading-relaxed text-neutral-500 dark:text-neutral-400">
        Authorized personnel only. Activity may be monitored for security and audit purposes.
      </p>
    </div>

    <!-- Forgot Password Modal -->
    <div v-if="showForgotModal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/55 p-4">
      <div class="w-full max-w-md rounded-xl border border-neutral-200 bg-white p-6 shadow-xl dark:border-neutral-800 dark:bg-neutral-900">
        <div class="flex items-center justify-between">
          <h3 class="font-display text-base font-bold text-neutral-950 dark:text-white">{{ t('auth.resetTitle') }}</h3>
          <button type="button" @click="showForgotModal = false" class="text-neutral-700 hover:text-neutral-950 dark:text-neutral-200">
            <X class="h-4 w-4" />
          </button>
        </div>
        <p class="mt-2 text-xs font-medium text-neutral-700 dark:text-neutral-200">
          Enter your username or email. If the account is eligible for reset, instructions will be sent.
        </p>
        <div v-if="resetSent" class="mt-4 rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-xs text-emerald-800 dark:border-emerald-900/60 dark:bg-emerald-950/40 dark:text-emerald-300">
          If an eligible account was found, password reset instructions have been sent.
        </div>
        <form v-else class="mt-4 space-y-3" @submit.prevent="handleForgotSubmit">
          <input
            v-model="resetIdentifier"
            type="text"
            autocomplete="username"
            placeholder="Username or email"
            class="w-full rounded-lg border border-neutral-200 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white"
          />
          <div class="flex justify-end gap-2">
            <button type="button" @click="showForgotModal = false" class="rounded-lg border border-neutral-200 px-4 py-2 text-xs font-medium dark:border-neutral-700 dark:text-neutral-200">
              {{ t('app.cancel') }}
            </button>
            <button type="submit" :disabled="resetLoading" class="rounded-lg bg-neutral-950 px-4 py-2 text-xs font-semibold text-amber-400 disabled:opacity-60 dark:bg-amber-400 dark:text-neutral-950">
              {{ resetLoading ? 'Sending...' : t('auth.sendReset') }}
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>
</template>
