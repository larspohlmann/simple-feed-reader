import { aiConfig } from '../../../testing/ai-config-testing';
import { groupByProvider, hasUnfinishedModel } from './ai-providers';

const openRouter = 'https://openrouter.ai/api/v1';

describe('AI providers', () => {
  it('groups models sharing address and key hint', () => {
    const providers = groupByProvider([
      aiConfig({ id: 1, baseUrl: openRouter, apiKeyHint: '8d37' }),
      aiConfig({ id: 2, baseUrl: 'https://api.openai.com/v1', apiKeyHint: '4f2a' }),
      aiConfig({ id: 3, baseUrl: openRouter, apiKeyHint: '8d37' }),
    ]);

    expect(providers.map((provider) => provider.label)).toEqual(['OpenRouter', 'OpenAI']);
    expect(providers.map((provider) => provider.models.map((model) => model.id))).toEqual([
      [1, 3],
      [2],
    ]);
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

  it('knows an unfinished model', () => {
    const [finished] = groupByProvider([aiConfig({ model: 'gpt-4o' })]);
    const [unfinished] = groupByProvider([
      aiConfig({ id: 1, model: 'gpt-4o' }),
      aiConfig({ id: 2, model: null }),
    ]);

    expect(hasUnfinishedModel(finished)).toBe(false);
    expect(hasUnfinishedModel(unfinished)).toBe(true);
  });
});
