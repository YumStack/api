import { createApp } from 'vue';
import { createPinia } from 'pinia';
import App from './App.vue';
import { router } from './router';
import { i18n } from './i18n';
import {
  installStartupErrorHandlers,
  isChunkFailure,
  showStartupFailure,
} from '@/utils/startupFallback';

// Tier 1 Google Maps Platform quota & auth failure handling
window.gm_authFailure = () => {
  window.dispatchEvent(new CustomEvent('gmp-quota-exceeded'));
};

const origConsoleError = console.error;
console.error = function (...args) {
  origConsoleError.apply(console, args);
  const msg = args.map((a) => String(a)).join(' ');
  if (msg.includes('OverQuotaMapError') || msg.includes('QuotaExceededError')) {
    window.dispatchEvent(new CustomEvent('gmp-quota-exceeded'));
  }
};

let mounted = false;
installStartupErrorHandlers(() => mounted);

try {
  const app = createApp(App);
  app.config.errorHandler = (error, _instance, info) => {
    origConsoleError.call(console, error);
    if (!mounted || isChunkFailure(error) || info === 'render function') {
      showStartupFailure(error);
    }
  };
  app.use(createPinia());
  app.use(router);
  app.use(i18n);
  app.mount('#app');
  mounted = true;
} catch (error) {
  origConsoleError.call(console, error);
  showStartupFailure(error);
}
