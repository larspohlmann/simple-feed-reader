// setup-jest.ts

// Under `@jest-environment node` zone.js would patch Node's own EventTarget, which every spec
// in the worker shares, and the next spec would fail at random.
if (typeof window !== 'undefined') {
  const { setupZoneTestEnv } = require('jest-preset-angular/setup-env/zone');
  setupZoneTestEnv({
    errorOnUnknownElements: true,
    errorOnUnknownProperties: true,
  });
}

// After zone.js, which would otherwise patch the mocks.
require('./jest-global-mocks');
