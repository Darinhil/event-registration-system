import js from '@eslint/js'
import pluginVue from 'eslint-plugin-vue'
import globals from 'globals'

// Catches real mistakes (undefined names, unused code, broken Vue templates); formatting is left to the authors.
export default [
  { ignores: ['dist/**', 'node_modules/**', 'test-results/**', 'playwright-report/**'] },
  js.configs.recommended,
  ...pluginVue.configs['flat/essential'],
  {
    files: ['**/*.{js,vue}'],
    languageOptions: {
      ecmaVersion: 'latest',
      sourceType: 'module',
      globals: { ...globals.browser },
    },
    rules: {
      // `_name` marks a value left out on purpose: `const { add: _add, ...rest } = query`.
      'no-unused-vars': ['error', { argsIgnorePattern: '^_', varsIgnorePattern: '^_', caughtErrors: 'none' }],
      // Pages are named by their route (DashboardView, AuthView); single words are fine.
      'vue/multi-word-component-names': 'off',
    },
  },
  {
    files: ['eslint.config.js', 'vite.config.js', 'playwright.config.js', 'tests/**/*.js'],
    languageOptions: { globals: { ...globals.node } },
  },
]
