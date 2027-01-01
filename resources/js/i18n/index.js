import { createI18n } from 'vue-i18n';
import en from '@/locales/en.json';
import am from '@/locales/am.json';
import ti from '@/locales/ti.json';
import { appEnv } from '@/config/env';
import { safeGet, safeSet } from '@/utils/safeStorage';

const SUPPORTED_LOCALES = ['en', 'am', 'ti'];
const savedLocale = safeGet('sessionStorage', 'yeha_locale');
const initialLocale = SUPPORTED_LOCALES.includes(savedLocale)
  ? savedLocale
  : SUPPORTED_LOCALES.includes(appEnv.defaultLanguage)
    ? appEnv.defaultLanguage
    : 'en';

export const i18n = createI18n({
  legacy: false,
  locale: initialLocale,
  fallbackLocale: 'en',
  messages: {
    en,
    am,
    ti,
  },
});

export function setAppLocale(locale) {
  if (!SUPPORTED_LOCALES.includes(locale)) return;
  i18n.global.locale.value = locale;
  if (typeof document !== 'undefined') {
    document.documentElement.lang = locale;
    document.documentElement.dir = 'ltr';
  }
  safeSet('sessionStorage', 'yeha_locale', locale);
}
