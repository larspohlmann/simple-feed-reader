import { parseUrl } from '../../shared/url-host';

export interface ProviderPreset {
  readonly id: string;
  readonly label: string;
  readonly baseUrl: string;
  readonly location: 'hosted' | 'local';
}

export const PROVIDER_PRESETS: readonly ProviderPreset[] = [
  { id: 'openai', label: 'OpenAI', baseUrl: 'https://api.openai.com/v1', location: 'hosted' },
  {
    id: 'anthropic',
    label: 'Anthropic',
    baseUrl: 'https://api.anthropic.com/v1',
    location: 'hosted',
  },
  {
    id: 'openrouter',
    label: 'OpenRouter',
    baseUrl: 'https://openrouter.ai/api/v1',
    location: 'hosted',
  },
  {
    id: 'gemini',
    label: 'Google Gemini',
    baseUrl: 'https://generativelanguage.googleapis.com/v1beta/openai',
    location: 'hosted',
  },
  { id: 'mistral', label: 'Mistral', baseUrl: 'https://api.mistral.ai/v1', location: 'hosted' },
  { id: 'groq', label: 'Groq', baseUrl: 'https://api.groq.com/openai/v1', location: 'hosted' },
  { id: 'deepseek', label: 'DeepSeek', baseUrl: 'https://api.deepseek.com', location: 'hosted' },
  { id: 'xai', label: 'xAI', baseUrl: 'https://api.grok.com/v1', location: 'hosted' },
  { id: 'ollama', label: 'Ollama', baseUrl: 'http://localhost:11434/v1', location: 'local' },
  { id: 'lm-studio', label: 'LM Studio', baseUrl: 'http://localhost:1234/v1', location: 'local' },
];

/** The form two spellings of one address share; an unreadable one stays as it is. */
export function normalizeAddress(baseUrl: string): string {
  return (parseUrl(baseUrl)?.href ?? baseUrl).replace(/\/$/, '');
}

export function providerLabel(baseUrl: string): string {
  const address = normalizeAddress(baseUrl);
  const preset = PROVIDER_PRESETS.find((each) => normalizeAddress(each.baseUrl) === address);

  return preset?.label ?? (parseUrl(baseUrl)?.host || baseUrl);
}
