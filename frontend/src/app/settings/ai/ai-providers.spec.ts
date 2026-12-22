import { aiConfig, usableAiConfig } from '../../../testing/ai-config-testing';
import { groupByProvider } from './ai-providers';

const openRouter = 'https://openrouter.ai/api/v1';

describe('AI providers', () => {
  it('groups models sharing address and key hint', () => {
    const providers = groupByProvider([
      usableAiConfig({ id: 1, baseUrl: openRouter, apiKeyHint: '8d37' }),
      usableAiConfig({ id: 2, baseUrl: 'https://api.openai.com/v1', apiKeyHint: '4f2a' }),
      usableAiConfig({ id: 3, baseUrl: openRouter, apiKeyHint: '8d37' }),
    ]);

    expect(providers.map((provider) => provider.label)).toEqual(['OpenRouter', 'OpenAI']);
    expect(providers.map((provider) => provider.models.map((model) => model.id))).toEqual([
      [1, 3],
      [2],
    ]);
  });

  it('shows only the models of a provider that has one, and keeps the rest as spares', () => {
    const [provider] = groupByProvider([
      aiConfig({ id: 1 }),
      usableAiConfig({ id: 2 }),
      aiConfig({ id: 3 }),
      usableAiConfig({ id: 4 }),
    ]);

    expect(provider.models.map((model) => model.id)).toEqual([2, 4]);
    expect(provider.spares.map((spare) => spare.id)).toEqual([1, 3]);
  });

  it('shows one unfinished configuration while the provider has no model', () => {
    const [provider] = groupByProvider([aiConfig({ id: 1 }), aiConfig({ id: 2 })]);

    expect(provider.models.map((model) => model.id)).toEqual([1]);
    expect(provider.spares.map((spare) => spare.id)).toEqual([2]);
  });

  it('keeps two keys for one address apart', () => {
    const [first, second] = groupByProvider([
      aiConfig({ id: 1, apiKeyHint: '1111' }),
      aiConfig({ id: 2, apiKeyHint: '2222' }),
    ]);

    expect(first.key).not.toBe(second.key);
  });

  it('reports an empty hint as no key', () => {
    expect(groupByProvider([aiConfig({ apiKeyHint: '' })])[0].apiKeyHint).toBeNull();
  });
});
