import { AiConfig, AiModel } from '../app/settings/ai/ai-settings.service';
import { EVERY_RECOMMENDATION_CAPABILITY } from './recommendation-capabilities';

export const aiConfig = (over: Partial<AiConfig> = {}): AiConfig => ({
  id: 1,
  name: null,
  baseUrl: 'https://api.example.test/v1',
  apiKeyHint: '1234',
  model: null,
  kind: 'llm',
  ready: false,
  active: false,
  suppressReasoning: true,
  suppressionRefused: false,
  batchConcurrency: 1,
  slowModel: false,
  maxBatchSize: null,
  capabilities: EVERY_RECOMMENDATION_CAPABILITY,
  ...over,
});

export const usableAiConfig = (over: Partial<AiConfig> = {}): AiConfig =>
  aiConfig({ model: 'gpt-4o', ready: true, ...over });

export const offeredModel = (id: string, over: Partial<AiModel> = {}): AiModel => ({
  id,
  kind: 'llm',
  family: null,
  capabilities: EVERY_RECOMMENDATION_CAPABILITY,
  ...over,
});
