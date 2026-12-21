import { signal } from '@angular/core';
import { AiConfig } from '../app/settings/ai/ai-settings.service';
import { ScopedAiFailure } from '../app/settings/ai/ai-failure';

export function aiSettingsStub() {
  const configs = signal<readonly AiConfig[]>([]);
  return {
    configs,
    load: jest.fn(),
    loaded: signal(true),
    failure: signal<ScopedAiFailure | null>(null),
    activeReady: () => configs().find((each) => each.active)?.ready ?? false,
  };
}
