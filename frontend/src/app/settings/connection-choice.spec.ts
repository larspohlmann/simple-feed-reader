import { connectionLabel, unusableConnectionId } from './connection-choice';

const candidate = (overrides: object = {}) => ({
  id: 7,
  name: 'Local',
  baseUrl: 'http://localhost:1234/v1',
  model: 'qwen',
  ...overrides,
});

describe('connectionLabel', () => {
  it('joins the name and the model', () => {
    expect(connectionLabel(candidate())).toBe('Local · qwen');
  });

  it('names the provider without a name of its own', () => {
    const unnamed = { name: null, baseUrl: 'https://openrouter.ai/api/v1' };

    expect(connectionLabel(candidate(unnamed))).toBe('OpenRouter · qwen');
  });

  it('falls back to the host of an unknown provider and omits a missing model', () => {
    const unknown = { name: null, baseUrl: 'http://shiva.local:1234/v1', model: null };

    expect(connectionLabel(candidate(unknown))).toBe('shiva.local:1234');
  });

  it('shows an address that is no URL as it is', () => {
    expect(connectionLabel(candidate({ name: null, baseUrl: 'not a url' }))).toBe(
      'not a url · qwen',
    );
  });
});

describe('unusableConnectionId', () => {
  it('is null without a pick', () => {
    expect(unusableConnectionId(null, [candidate()])).toBeNull();
  });

  it('is null for a pick that is a candidate', () => {
    expect(unusableConnectionId(7, [candidate()])).toBeNull();
  });

  it('is the pick when no candidate has its id', () => {
    expect(unusableConnectionId(99, [candidate()])).toBe(99);
  });
});
