import { defineConfig, devices } from '@playwright/test';

const hasCustomBaseUrl = Boolean(process.env.BASE_URL);
const baseURL = process.env.BASE_URL || 'http://127.0.0.1:8099';

if (process.argv.some((arg) => arg.includes('legacy') && !arg.includes('app-legacy'))) {
  process.env.PW_ENABLE_LEGACY = '1';
}
const isLegacyRequested = Boolean(process.env.PW_ENABLE_LEGACY);

if (process.argv.some((arg) => arg.includes('app-api'))) {
  process.env.UPLOADS_DRIVER_HEIC_TO_PDF = 'api';
  process.env.UPLOADS_DRIVER_JPG_TO_PDF = 'api';
  process.env.UPLOADS_DRIVER_MERGE_PDF = 'api';
} else if (process.argv.some((arg) => arg.includes('app-legacy'))) {
  process.env.UPLOADS_DRIVER_HEIC_TO_PDF = 'livewire';
  process.env.UPLOADS_DRIVER_JPG_TO_PDF = 'livewire';
  process.env.UPLOADS_DRIVER_MERGE_PDF = 'livewire';
}

export default defineConfig({
  testDir: './tests/e2e',
  testIgnore: ['**/known-invalid/**'],
  timeout: 60000,
  expect: {
    timeout: 15000,
  },
  fullyParallel: false,
  workers: 1,
  reporter: [['list'], ['html', { open: 'never' }]],
  globalSetup: hasCustomBaseUrl ? undefined : './tests/e2e/global-setup.js',
  globalTeardown: hasCustomBaseUrl ? undefined : './tests/e2e/global-teardown.js',
  use: {
    baseURL,
    trace: 'on-first-retry',
  },
  projects: [
    {
      name: 'chromium',
      use: { ...devices['Desktop Chrome'] },
    },
    {
      name: 'firefox',
      use: { ...devices['Desktop Firefox'] },
      testMatch: /.*(s1|s4|s5|s7|s9|r1|r4|r5|r7|r9)-.*\.spec\.js/,
    },
    {
      name: 'webkit',
      use: { ...devices['Desktop Safari'] },
      testMatch: /.*(s1|s4|s5|s7|s9|r1|r4|r5|r7|r9)-.*\.spec\.js/,
    },
    {
      name: 'app-api',
      use: { ...devices['Desktop Chrome'] },
      testDir: './tests/e2e-app',
      testMatch: /[abcms][1-9].*\.spec\.js/,
      testIgnore: ['**/a10-*.spec.js'],
    },
    {
      name: 'app-api-firefox',
      use: { ...devices['Desktop Firefox'] },
      testDir: './tests/e2e-app',
      testMatch: /.*a1-.*\.spec\.js/,
    },
    {
      name: 'app-api-webkit',
      use: { ...devices['Desktop Safari'] },
      testDir: './tests/e2e-app',
      testMatch: /.*a1-.*\.spec\.js/,
    },
    {
      name: 'app-legacy',
      use: { ...devices['Desktop Chrome'] },
      testDir: './tests/e2e-app',
      testMatch: /.*a10-.*\.spec\.js/,
    },
    ...(isLegacyRequested
      ? [
          {
            name: 'legacy',
            testDir: './tests/e2e-legacy',
            use: { ...devices['Desktop Chrome'] },
          },
        ]
      : []),
  ],
});
