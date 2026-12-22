import { AiConfig } from './ai-settings.service';
import { normalizeAddress, providerLabel } from './provider-presets';

export interface AiProvider {
  readonly key: string;
  readonly label: string;
  readonly apiKeyHint: string | null;
  readonly models: readonly AiConfig[];
}

export function groupByProvider(configs: readonly AiConfig[]): readonly AiProvider[] {
  const providers = new Map<string, AiProvider>();

  for (const config of configs) {
    const apiKeyHint = config.apiKeyHint || null;
    const key = JSON.stringify([normalizeAddress(config.baseUrl), apiKeyHint]);
    const provider = providers.get(key);

    providers.set(key, {
      key,
      label: provider?.label ?? providerLabel(config.baseUrl),
      apiKeyHint,
      models: [...(provider?.models ?? []), config],
    });
  }

  return [...providers.values()];
}

export function hasUnfinishedModel(provider: AiProvider): boolean {
  return provider.models.some((config) => config.model === null);
}
