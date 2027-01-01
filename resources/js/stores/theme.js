import { defineStore } from 'pinia';
import { ref } from 'vue';
import { safeGet, safeSet } from '@/utils/safeStorage';

export const useThemeStore = defineStore('theme', () => {
  const saved = safeGet('sessionStorage', 'yeha_theme');
  const isDark = ref(saved === 'dark');

  function applyTheme() {
    if (typeof document !== 'undefined') {
      document.documentElement.classList.toggle('dark', isDark.value);
    }
  }

  function toggleTheme() {
    isDark.value = !isDark.value;
    safeSet('sessionStorage', 'yeha_theme', isDark.value ? 'dark' : 'light');
    applyTheme();
  }

  function setDark(dark) {
    isDark.value = dark;
    safeSet('sessionStorage', 'yeha_theme', dark ? 'dark' : 'light');
    applyTheme();
  }

  applyTheme();

  return { isDark, toggleTheme, setDark, applyTheme };
});

