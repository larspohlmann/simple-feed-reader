import { RecommendationSettingsState } from '../app/settings/recommendations/recommendation-settings.service';

/** A loaded recommendation settings state with debug mode off. */
export function recommendationState(
  over: Partial<RecommendationSettingsState> = {},
): RecommendationSettingsState {
  return {
    guidancePrompt: null,
    defaultGuidancePrompt: 'Prefer long-form articles.',
    fixedPrompt: { role: 'role', outputContract: 'contract' },
    expertDefaults: {
      guidancePrompt: null,
      favoritesCap: 40,
      candidatePoolSize: 500,
      picksLimit: 50,
      batchSize: 'medium',
      contextWindow: null,
    },
    expertBounds: {
      favoritesCap: { min: 0, max: 500 },
      candidatePoolSize: { min: 10, max: 5000 },
      picksLimit: { min: 1, max: 500 },
      contextWindow: { min: 4096, max: 2097152 },
    },
    favoritesCap: 50,
    candidatePoolSize: 400,
    lookbackDays: 2,
    picksLimit: 20,
    batchSize: 'medium',
    contextWindow: 128000,
    contextWindowOverride: null,
    contextWindowSource: 'provider',
    debugEnabled: false,
    autoGenerateIntervalHours: null,
    workerAlive: true,
    showScoreAndReasons: false,
    ...over,
  };
}
