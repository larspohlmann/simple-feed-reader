// @ts-check
const eslint = require('@eslint/js');
const { defineConfig } = require('eslint/config');
const tseslint = require('typescript-eslint');
const angular = require('angular-eslint');
const prettier = require('eslint-config-prettier');
const boundaries = require('eslint-plugin-boundaries');
const unicorn = require('eslint-plugin-unicorn').default;
const sonarjs = require('eslint-plugin-sonarjs');

const HTML_SINK_MESSAGE = 'Render server HTML through [appServerHtml] (#2711).';

const DOM_SANITIZER_PATH = {
  name: '@angular/platform-browser',
  importNames: ['DomSanitizer'],
  message: HTML_SINK_MESSAGE,
};

const HTML_SINK_SELECTORS = [
  'AssignmentExpression > MemberExpression.left[property.name=/^(innerHTML|outerHTML)$/]',
  "CallExpression[callee.property.name='insertAdjacentHTML']",
  "CallExpression[callee.property.name='setProperty'][arguments.1.value=/^(innerHTML|outerHTML)$/]",
  'Property[key.value=/^\\[(innerHTML|outerHTML)\\]$/i]',
  "Decorator[expression.callee.name='HostBinding'][expression.arguments.0.value=/^(innerHTML|outerHTML)$/i]",
  'AssignmentExpression > MemberExpression.left[computed=true][property.value=/^(innerHTML|outerHTML)$/]',
  "AssignmentExpression > MemberExpression.left[property.name='srcdoc']",
  'CallExpression[callee.property.name=/^(setHTMLUnsafe|createContextualFragment)$/]',
  "CallExpression[callee.object.name='document'][callee.property.name=/^(write|writeln)$/]",
];

const HTML_SERVER_SINK_FILES = [
  'src/app/shared/server-html/server-html.directive.ts',
  'src/app/reader/article/decorators/code-highlight.ts',
  'src/app/reader/article/post-media/article-post-media.ts',
];

const FEATURE_IMPORTS = {
  core: ['core', 'theme'],
  shared: ['core', 'shared', 'theme'],
  theme: ['theme'],
  reader: ['core', 'shared', 'theme', 'reader'],
  settings: ['core', 'shared', 'theme', 'settings', 'reader', 'admin'],
  admin: ['core', 'shared', 'theme', 'admin', 'reader'],
  discover: ['core', 'shared', 'theme', 'discover', 'reader'],
  auth: ['core', 'shared', 'theme', 'auth'],
  setup: ['core', 'shared', 'theme', 'setup', 'auth'],
};

module.exports = defineConfig([
  {
    files: ['**/*.ts'],
    extends: [
      eslint.configs.recommended,
      tseslint.configs.recommended,
      tseslint.configs.stylistic,
      angular.configs.tsRecommended,
      prettier,
    ],
    processor: angular.processInlineTemplates,
    plugins: { boundaries, unicorn, sonarjs },
    settings: {
      'import/resolver': { node: { extensions: ['.ts', '.js'] } },
      'boundaries/elements': Object.keys(FEATURE_IMPORTS).map((type) => ({
        type,
        pattern: `src/app/${type}`,
      })),
    },
    rules: {
      'no-restricted-imports': ['error', { paths: [DOM_SANITIZER_PATH] }],
      'no-restricted-syntax': [
        'error',
        ...HTML_SINK_SELECTORS.map((selector) => ({ selector, message: HTML_SINK_MESSAGE })),
      ],
      '@angular-eslint/directive-selector': [
        'error',
        { type: 'attribute', prefix: 'app', style: 'camelCase' },
      ],
      '@angular-eslint/component-selector': [
        'error',
        { type: 'element', prefix: 'app', style: 'kebab-case' },
      ],
      // Off while the components the Angular 22 migration pinned to Eager still await their OnPush move.
      '@angular-eslint/prefer-on-push-component-change-detection': 'off',
      '@typescript-eslint/no-unused-vars': ['error', { argsIgnorePattern: '^_' }],
      'boundaries/dependencies': [
        'error',
        {
          default: 'disallow',
          policies: Object.entries(FEATURE_IMPORTS).map(([from, to]) => ({
            from: { element: { type: from } },
            allow: { to: { element: { types: { anyOf: to } } } },
          })),
        },
      ],
      'max-lines': ['error', { max: 300, skipBlankLines: true, skipComments: true }],
      'max-lines-per-function': ['error', { max: 60, skipBlankLines: true, skipComments: true }],
      complexity: ['error', 10],
      '@typescript-eslint/max-params': ['error', { max: 3 }],
      'sonarjs/cognitive-complexity': ['error', 15],
      'sonarjs/no-identical-functions': 'error',
      'id-length': ['error', { min: 2, exceptions: ['x', 'y', '_'], properties: 'never' }],
      'unicorn/name-replacements': [
        'error',
        {
          checkFilenames: false,
          checkProperties: false,
          replacements: {
            svc: { service: true },
            recs: { recommendations: true },
            subs: { subscriptions: true },
            hdr: { header: true },
            grp: { group: true },
            ref: false,
            params: false,
            param: false,
            configuration: false,
          },
        },
      ],
    },
  },
  {
    files: ['src/app/**/*.component.ts', 'src/app/**/*.store.ts'],
    rules: {
      'no-restricted-imports': [
        'error',
        {
          paths: [
            {
              name: '@angular/common/http',
              importNames: ['HttpClient'],
              message: "Call HTTP through the feature's *-api.ts file (#1300).",
            },
            DOM_SANITIZER_PATH,
          ],
        },
      ],
    },
  },
  {
    files: ['**/*.spec.ts'],
    rules: {
      'boundaries/dependencies': 'off',
      'max-lines': 'off',
      'max-lines-per-function': 'off',
      'sonarjs/no-identical-functions': 'off',
      'unicorn/name-replacements': [
        'error',
        {
          checkFilenames: false,
          checkProperties: false,
          replacements: {
            svc: { service: true },
            recs: { recommendations: true },
            subs: { subscriptions: true },
            hdr: { header: true },
            grp: { group: true },
            ref: false,
            params: false,
            param: false,
            configuration: false,
            req: { request: false, testRequest: true },
            f: { fixture: true },
          },
        },
      ],
    },
  },
  {
    files: ['**/*.spec.ts', 'src/testing/**/*.ts', ...HTML_SERVER_SINK_FILES],
    rules: { 'no-restricted-syntax': 'off' },
  },
  {
    files: ['**/*.html'],
    extends: [angular.configs.templateRecommended, angular.configs.templateAccessibility],
    rules: {
      'no-restricted-syntax': [
        'error',
        {
          selector: 'BoundAttribute[name=/^(innerHTML|outerHTML)$/i]',
          message: HTML_SINK_MESSAGE,
        },
      ],
      '@angular-eslint/template/cyclomatic-complexity': ['error', { maxComplexity: 25 }],
    },
  },
]);
