import { AiConfig } from './ai-settings.service';
import { normalizeAddress, providerLabel } from './provider-presets';

export interface AiProvider {
  readonly key: string;
  readonly label: string;
  readonly apiKeyHint: string | null;
  /** The rows shown: every configuration with a model, or one unfinished while none has a model. */
  readonly models: readonly AiConfig[];
  /** Configurations without a model that stay unseen; the next added model fills one. */
  readonly spares: readonly AiConfig[];
}

export function groupByProvider(configs: readonly AiConfig[]): readonly AiProvider[] {
  const groups = new Map<string, AiConfig[]>();

  for (const config of configs) {
    const key = JSON.stringify([normalizeAddress(config.baseUrl), config.apiKeyHint || null]);
    groups.set(key, [...(groups.get(key) ?? []), config]);
  }

  return [...groups].map(([key, group]) => ({
    key,
    label: providerLabel(group[0].baseUrl),
    apiKeyHint: group[0].apiKeyHint || null,
    ...splitShown(group),
  }));
}

function splitShown(group: readonly AiConfig[]): Pick<AiProvider, 'models' | 'spares'> {
  const finished = group.filter((config) => config.model !== null);
  if (finished.length === 0) return { models: group.slice(0, 1), spares: group.slice(1) };

  return { models: finished, spares: group.filter((config) => config.model === null) };
}
