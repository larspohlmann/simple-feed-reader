import { PROVIDER_PRESETS, providerLabel } from './provider-presets';

describe('provider presets', () => {
  it('holds exactly these addresses', () => {
    expect(
      PROVIDER_PRESETS.map(({ label, baseUrl, location }) => [label, baseUrl, location]),
    ).toEqual([
      ['OpenAI', 'https://api.openai.com/v1', 'hosted'],
      ['Anthropic', 'https://api.anthropic.com/v1', 'hosted'],
      ['OpenRouter', 'https://openrouter.ai/api/v1', 'hosted'],
      ['Google Gemini', 'https://generativelanguage.googleapis.com/v1beta/openai', 'hosted'],
      ['Mistral', 'https://api.mistral.ai/v1', 'hosted'],
      ['Groq', 'https://api.groq.com/openai/v1', 'hosted'],
      ['DeepSeek', 'https://api.deepseek.com', 'hosted'],
      ['xAI', 'https://api.grok.com/v1', 'hosted'],
      ['Ollama', 'http://localhost:11434/v1', 'local'],
      ['LM Studio', 'http://localhost:1234/v1', 'local'],
    ]);
  });

  it('names a preset by its label', () => {
    expect(providerLabel('https://openrouter.ai/api/v1')).toBe('OpenRouter');
    expect(providerLabel('https://OpenRouter.ai/api/v1/')).toBe('OpenRouter');
  });

  it('names any other address by its host and port', () => {
    expect(providerLabel('http://shiva.local:1234/v1')).toBe('shiva.local:1234');
  });

  it('gives back an address it cannot read', () => {
    expect(providerLabel('not a url')).toBe('not a url');
  });
});
