// playwright.config.ts
import { defineConfig } from '@playwright/test';

export default defineConfig({
  testDir: './e2e',
  globalSetup: './e2e/global-setup.ts',
  timeout: 30_000,
  // Five browsers outrun the dev stack's 20 PHP workers and specs time out at random (#2789).
  workers: 3,
  use: { baseURL: 'http://localhost:4200', ignoreHTTPSErrors: true },
  webServer: {
    command: 'npm start -- --host localhost --port 4200',
    url: 'http://localhost:4200',
    reuseExistingServer: true,
    timeout: 120_000,
  },
});
