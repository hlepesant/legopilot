import { computed, ref } from 'vue'

const THEME_KEY = 'lego.theme'

function initialTheme() {
  // Set early (before first paint) by the inline script in index.html.
  const applied = document.documentElement.dataset.theme
  if (applied === 'dark' || applied === 'light') {
    return applied
  }
  try {
    const saved = localStorage.getItem(THEME_KEY)
    if (saved === 'dark' || saved === 'light') {
      return saved
    }
  } catch {
    // Fall through to the OS preference.
  }
  return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'
}

const theme = ref(initialTheme())

export const isDark = computed(() => theme.value === 'dark')

function applyTheme() {
  document.documentElement.dataset.theme = theme.value
}

applyTheme()

export function toggleTheme() {
  theme.value = isDark.value ? 'light' : 'dark'
  applyTheme()
  try {
    localStorage.setItem(THEME_KEY, theme.value)
  } catch {
    // Storage unavailable: the theme only applies to this session.
  }
}
