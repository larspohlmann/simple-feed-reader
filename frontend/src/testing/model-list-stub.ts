import { signal } from '@angular/core';
import { AiFailure, ScopedAiFailure } from '../app/settings/ai/ai-failure';
import { AiConfig, AiModel, ModelPicking } from '../app/settings/ai/ai-settings.service';
import { EVERY_RECOMMENDATION_CAPABILITY } from './recommendation-capabilities';

export const offeredModel = (id: string): AiModel => ({
  id,
  kind: 'llm',
  family: null,
  capabilities: EVERY_RECOMMENDATION_CAPABILITY,
});

/** What the model rows and the provider blocks read from and ask of `AiSettingsService`. */
export function modelListStub() {
  const picking = signal<ModelPicking | null>(null);

  return {
    picking,
    isPicking: (purpose: ModelPicking['purpose'], configId: number): boolean =>
      picking()?.purpose === purpose && picking()?.configId === configId,
    models: signal<readonly AiModel[]>([]),
    loadingModels: signal(false),
    busy: signal(false),
    failure: signal<ScopedAiFailure | null>(null),
    switchingTo: signal<number | null>(null),
    defaultMaxBatchSize: signal<number | null>(null),
    savedConcurrencyId: signal<number | null>(null),
    activate: jest.fn(),
    loadModels: jest.fn(),
    loadModelsToAdd: jest.fn(),
    stopPicking: jest.fn(),
    chooseModel: jest.fn(),
    addModel: jest.fn<void, [number, string, (config: AiConfig) => void]>(),
    rename: jest.fn(),
    remove: jest.fn(),
  };
}

const refusedModel: AiFailure = {
  kind: 'provider',
  detail: 'The provider refused the model.',
  fieldErrors: [],
};

export const failedModelRow = (configId: number): ScopedAiFailure => ({
  scope: { action: 'row', configId },
  failure: refusedModel,
});

export const refusedSwitch = (configId: number): ScopedAiFailure => ({
  scope: { action: 'activate', configId },
  failure: refusedModel,
});
