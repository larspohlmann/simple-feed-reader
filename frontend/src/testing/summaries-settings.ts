import { SummariesSettingsState } from '../app/settings/summaries/summaries-settings.service';

/** A summary settings state with summaries on and the active connection writing them. */
export function summariesState(over: Partial<SummariesSettingsState> = {}): SummariesSettingsState {
  return {
    enabled: true,
    connectionId: null,
    connection: {
      id: 3,
      name: 'Home LLM',
      baseUrl: 'https://llm.example.test/v1',
      model: 'qwen3-14b',
    },
    candidates: [
      { id: 3, name: 'Home LLM', baseUrl: 'https://llm.example.test/v1', model: 'qwen3-14b' },
      { id: 7, name: null, baseUrl: 'https://api.openai.com/v1', model: 'gpt-4o' },
    ],
    availability: { available: true, model: 'qwen3-14b' },
    ...over,
  };
}
