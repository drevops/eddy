import js from '@eslint/js';
import { defineConfig } from 'eslint/config';
import { importX } from 'eslint-plugin-import-x';
import jsdoc from 'eslint-plugin-jsdoc';
import prettierConfig from 'eslint-plugin-prettier/recommended';
import yml from 'eslint-plugin-yml';
import globals from 'globals';

export default defineConfig(
  {
    ignores: [
      '**/node_modules/**',
      '**/vendor/**',
      '**/build/**',
      '**/*.min.js',
    ],
  },
  js.configs.recommended,
  importX.flatConfigs.recommended,
  prettierConfig,
  yml.configs.recommended,
  {
    plugins: {
      jsdoc,
    },
    languageOptions: {
      ecmaVersion: 2020,
      globals: {
        ...globals.browser,
        ...globals.node,
        _: 'readonly',
        Backbone: 'readonly',
        bodyScrollLock: 'readonly',
        CKEditor5: 'readonly',
        Cookies: 'readonly',
        Drupal: 'readonly',
        drupalSettings: 'readonly',
        drupalTranslations: 'readonly',
        FloatingUIDOM: 'readonly',
        htmx: 'readonly',
        jQuery: 'readonly',
        loadjs: 'readonly',
        once: 'readonly',
        Shepherd: 'readonly',
        Sortable: 'readonly',
        tabbable: 'readonly',
        transliterate: 'readonly',
      },
    },
    rules: {
      'prettier/prettier': 'error',
      'consistent-return': ['off'],
      'no-underscore-dangle': ['off'],
      'max-nested-callbacks': ['warn', 3],
      'import-x/no-mutable-exports': ['warn'],
      'no-plusplus': ['warn', { allowForLoopAfterthoughts: true }],
      'no-param-reassign': ['off'],
      'no-prototype-builtins': ['off'],
      'jsdoc/require-returns': ['off'],
      'jsdoc/require-returns-type': ['warn'],
      'jsdoc/require-returns-description': ['warn'],
      'jsdoc/require-returns-check': ['warn'],
      'jsdoc/require-param': ['warn'],
      'jsdoc/require-param-type': ['warn'],
      'jsdoc/require-param-description': ['warn'],
      'jsdoc/check-param-names': ['warn'],
      'jsdoc/valid-types': ['warn'],
      'jsdoc/require-param-name': ['warn'],
      'jsdoc/check-tag-names': ['warn'],
      'no-unused-vars': ['warn'],
      'operator-linebreak': [
        'error',
        'after',
        { overrides: { '?': 'ignore', ':': 'ignore' } },
      ],
      'yml/indent': ['error', 2],
    },
    settings: {
      jsdoc: {
        tagNamePreference: {
          returns: 'return',
          property: 'prop',
        },
      },
    },
  },
  {
    files: ['**/*.test.js'],
    languageOptions: {
      globals: {
        ...globals.jest,
      },
    },
    rules: {
      'max-nested-callbacks': ['warn', 5],
    },
  },
);
