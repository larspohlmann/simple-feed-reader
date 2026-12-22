import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { Injectable, computed, inject, signal } from '@angular/core';
import { Observable, Subscription, finalize, switchMap, tap } from 'rxjs';
import {
  AiAvailabilityService,
  RecommendationCapabilities,
} from '../../core/ai-availability.service';
import { API_BASE_URL } from '../../core/api';
import { SummaryAvailabilityService } from '../../core/summary-availability.service';
import { AiFailureScope, ScopedAiFailure, aiFailure, isPickerFailure } from './ai-failure';
import { PendingRequests } from './pending-requests';

/** An LLM writes a list with reasons; a scoring model rates each article. */
export type ModelKind = 'llm' | 'scoring';

export const MODEL_KINDS: readonly ModelKind[] = ['llm', 'scoring'];

export type ScoringFamily = 'decision' | 'reranker';

export const SCORING_FAMILIES: readonly ScoringFamily[] = ['decision', 'reranker'];

/**
 * One saved provider connection, as the multi-config endpoints report it.
 * The API key is never part of this shape — `apiKeyHint` is the last four
 * characters, which is all the settings page ever needs to show.
 */
export interface AiConfig {
  readonly id: number;
  readonly name: string | null;
  readonly baseUrl: string;
  readonly apiKeyHint: string | null;
  readonly model: string | null;
  /** The kind of the saved model; `llm` while none is saved. */
  readonly kind: ModelKind;
  readonly ready: boolean;
  readonly active: boolean;
  readonly suppressReasoning: boolean;
  readonly suppressionRefused: boolean;
  readonly batchConcurrency: number;
  readonly slowModel: boolean;
  readonly maxBatchSize: number | null;
  readonly capabilities: RecommendationCapabilities;
}

/** A model the provider offers, with what a connection could do once it saves that model. */
export interface AiModel {
  readonly id: string;
  readonly kind: ModelKind;
  readonly family: ScoringFamily | null;
  readonly capabilities: RecommendationCapabilities;
}

export interface AiConfigList {
  readonly configs: AiConfig[];
  readonly activeId: number | null;
  /** The batch-cap the packer applies when a connection leaves its own empty,
   *  from the backend's single definition so the form never hardcodes it. */
  readonly defaultMaxBatchSize: number;
}

/**
 * What the add form holds. A parameter object rather than three arguments,
 * and deliberately not a field on this service: the plaintext key goes into
 * one request body and is gone.
 */
export interface AiDraft {
  readonly name: string | null;
  readonly baseUrl: string;
  readonly apiKey: string;
}

export interface ModelPicking {
  readonly purpose: 'choose' | 'add';
  readonly configId: number;
}

/** The AI section's own state and writes, over an account that may hold
 *  several provider configurations with at most one active.
 *
 *  Every write answers with the configuration it touched, so nothing here
 *  re-reads the list. `configs` is kept in upsert form, not replaced
 *  wholesale, so a row mid-edit doesn't lose its place when a sibling changes.
 *
 *  `AiAvailabilityService` is recomputed the same way after every mutation,
 *  from whichever configuration is now active -- one bespoke update per
 *  method would be a fresh chance to forget it.
 *
 *  The typed key is a parameter, never a field: it goes into one request
 *  body and is gone, never written to storage, a URL or a log. */
@Injectable()
export class AiSettingsService {
  private readonly http = inject(HttpClient);
  private readonly base = inject(API_BASE_URL);
  private readonly availability = inject(AiAvailabilityService);
  private readonly summaryAvailability = inject(SummaryAvailabilityService);

  readonly configs = signal<readonly AiConfig[]>([]);
  readonly activeConfig = computed(() => this.configs().find((config) => config.active));
  readonly activeReady = computed(() => this.activeConfig()?.ready ?? false);
  readonly activeId = computed<number | null>(() => this.activeConfig()?.id ?? null);
  readonly models = signal<readonly AiModel[]>([]);
  /** The default batch-cap the backend reports, shown as the empty field's
   *  placeholder. Null until the list has loaded. */
  readonly defaultMaxBatchSize = signal<number | null>(null);
  readonly picking = signal<ModelPicking | null>(null);
  readonly switchingTo = signal<number | null>(null);
  private readonly modelListRequests = new PendingRequests();
  readonly loadingModels = this.modelListRequests.any;
  private readonly pending = new PendingRequests();
  readonly busy = this.pending.any;
  readonly loaded = signal(false);
  readonly failure = signal<ScopedAiFailure | null>(null);

  /** Which row's parallel-requests dropdown most recently saved -- drives a
   *  transient "Saved" confirmation there. Scoped outside the shared `run()`
   *  helper because only this field auto-saves on `change` with no submit
   *  button, so it alone needs that feedback. */
  readonly savedConcurrencyId = signal<number | null>(null);
  private savedConcurrencyTimer: ReturnType<typeof setTimeout> | null = null;

  private modelListRequest: Subscription | null = null;

  load(onLoaded?: () => void): void {
    this.run({ action: 'load' }, this.http.get<AiConfigList>(`${this.base}/api/me/ai`), (list) => {
      this.configs.set(list.configs);
      this.defaultMaxBatchSize.set(list.defaultMaxBatchSize);
      this.loaded.set(true);
      this.applyAvailability();
      onLoaded?.();
    });
  }

  /**
   * `onAdded` runs on success only. The caller owns the draft — see AiDraft —
   * so this is how it learns the values are safe to clear. A rejected add
   * leaves the form exactly as the account typed it.
   */
  add(draft: AiDraft, onAdded: (id: number) => void): void {
    this.run(
      { action: 'add' },
      this.http.post<AiConfig & { models: AiModel[] }>(`${this.base}/api/me/ai/configs`, {
        name: draft.name,
        baseUrl: draft.baseUrl,
        apiKey: draft.apiKey,
      }),
      (added) => {
        this.modelListRequest?.unsubscribe();
        const { models, ...configuration } = added;
        this.upsert(configuration);
        this.models.set(models);
        this.picking.set({ purpose: 'choose', configId: configuration.id });
        onAdded(configuration.id);
      },
    );
  }

  isPicking(purpose: ModelPicking['purpose'], configId: number): boolean {
    const picking = this.picking();

    return picking?.purpose === purpose && picking.configId === configId;
  }

  loadModels(id: number): void {
    this.fetchModels({ purpose: 'choose', configId: id }, { action: 'row', configId: id });
  }

  loadModelsToAdd(sourceId: number): void {
    this.fetchModels({ purpose: 'add', configId: sourceId }, { action: 'addModel', sourceId });
  }

  stopPicking(): void {
    this.modelListRequest?.unsubscribe();
    this.forgetPickerFailure();
    this.picking.set(null);
    this.models.set([]);
  }

  chooseModel(id: number, model: string, onChosen?: (config: AiConfig) => void): void {
    this.run({ action: 'row', configId: id }, this.putModel(id, model), (config) => {
      this.upsert(config);
      this.closePicker('choose', id);
      onChosen?.(config);
    });
  }

  /** Duplicate, clear the copied name, set the model. The list gets the copy only once the
   *  chain ends, so a half-made one never shows as an unfinished row. */
  addModel(sourceId: number, model: string, onAdded: (config: AiConfig) => void): void {
    let latestCopy: AiConfig | null = null;
    const keep = (copy: AiConfig): void => void (latestCopy = copy);

    const request = this.postDuplicate(sourceId).pipe(
      tap(keep),
      switchMap((copy) =>
        this.putName(copy.id, null).pipe(
          tap(keep),
          switchMap(() => this.putModel(copy.id, model)),
        ),
      ),
      tap({
        error: () => {
          if (!latestCopy) return;
          this.upsert(latestCopy);
          this.closePicker('add', sourceId);
        },
      }),
    );

    this.run(
      () =>
        latestCopy ? { action: 'row', configId: latestCopy.id } : { action: 'addModel', sourceId },
      request,
      (config) => {
        this.upsert(config);
        this.closePicker('add', sourceId);
        onAdded(config);
      },
    );
  }

  rename(id: number, name: string | null): void {
    this.run({ action: 'row', configId: id }, this.putName(id, name), (config) =>
      this.upsert(config),
    );
  }

  setReasoning(id: number, suppressReasoning: boolean): void {
    this.run(
      { action: 'row', configId: id },
      this.putConfig(id, 'reasoning', { suppressReasoning }),
      (config) => this.upsert(config),
    );
  }

  setSlowModel(id: number, slowModel: boolean): void {
    this.run(
      { action: 'row', configId: id },
      this.putConfig(id, 'slow-model', { slowModel }),
      (config) => this.upsert(config),
    );
  }

  setMaxBatchSize(id: number, maxBatchSize: number | null): void {
    this.run(
      { action: 'row', configId: id },
      this.putConfig(id, 'max-batch-size', { maxBatchSize }),
      (config) => this.upsert(config),
    );
  }

  setBatchConcurrency(id: number, batchConcurrency: number): void {
    if (this.savedConcurrencyTimer !== null) clearTimeout(this.savedConcurrencyTimer);
    this.savedConcurrencyId.set(null);

    this.run(
      { action: 'row', configId: id },
      this.putConfig(id, 'batch-concurrency', { batchConcurrency }),
      (config) => {
        this.upsert(config);
        this.savedConcurrencyId.set(config.id);
        this.savedConcurrencyTimer = setTimeout(() => this.savedConcurrencyId.set(null), 2500);
      },
    );
  }

  activate(id: number): void {
    this.switchingTo.set(id);
    this.run(
      { action: 'activate', configId: id },
      this.putConfig(id, 'active', {}).pipe(
        finalize(() => this.switchingTo.update((latest) => (latest === id ? null : latest))),
      ),
      (config) => this.upsert(config),
    );
  }

  duplicate(id: number): void {
    this.run({ action: 'row', configId: id }, this.postDuplicate(id), (config) =>
      this.upsert(config),
    );
  }

  remove(id: number): void {
    this.run(
      { action: 'row', configId: id },
      this.http.delete<void>(`${this.base}/api/me/ai/configs/${id}`),
      () => this.drop(id),
    );
  }

  private fetchModels(picking: ModelPicking, scope: AiFailureScope): void {
    this.modelListRequest?.unsubscribe();
    this.picking.set(picking);
    this.models.set([]);
    const release = this.modelListRequests.start();
    this.modelListRequest = this.run(
      scope,
      this.http
        .get<{ models: AiModel[] }>(`${this.base}/api/me/ai/configs/${picking.configId}/models`)
        .pipe(finalize(release)),
      (answer) => this.models.set(answer.models),
    );
  }

  private closePicker(purpose: ModelPicking['purpose'], configId: number): void {
    if (this.isPicking(purpose, configId)) this.picking.set(null);
  }

  private forgetPickerFailure(): void {
    const scope = this.failure()?.scope;
    const picking = this.picking();
    if (scope && picking && isPickerFailure(scope, picking)) this.failure.set(null);
  }

  private postDuplicate(id: number): Observable<AiConfig> {
    return this.http.post<AiConfig>(`${this.base}/api/me/ai/configs/${id}/duplicate`, {});
  }

  private putName(id: number, name: string | null): Observable<AiConfig> {
    return this.putConfig(id, 'name', { name });
  }

  private putModel(id: number, model: string): Observable<AiConfig> {
    return this.putConfig(id, 'model', { model });
  }

  private putConfig(id: number, part: string, body: object): Observable<AiConfig> {
    return this.http.put<AiConfig>(`${this.base}/api/me/ai/configs/${id}/${part}`, body);
  }

  /** Replaces the row by id when it exists, so a sibling row's write never
   *  reorders the list; otherwise appends (what `add` needs). A row reported
   *  `active` clears the flag on whichever row held it before -- mirroring the
   *  server's own guarantee of at most one active configuration per account. */
  private upsert(config: AiConfig): void {
    const current = this.configs();
    const index = current.findIndex((each) => each.id === config.id);
    const replaced =
      index === -1
        ? [...current, config]
        : current.map((each, position) => (position === index ? config : each));

    this.configs.set(
      replaced.map((each) =>
        each.id !== config.id && each.active && config.active ? { ...each, active: false } : each,
      ),
    );
    this.applyAvailability();
    this.summaryAvailability.refresh();
  }

  private drop(id: number): void {
    if (this.picking()?.configId === id) this.stopPicking();
    this.configs.set(this.configs().filter((each) => each.id !== id));
    this.applyAvailability();
    this.summaryAvailability.refresh();
  }

  private applyAvailability(): void {
    const active = this.configs().find((each) => each.active);
    this.availability.apply({
      ready: active?.ready ?? false,
      model: active?.model ?? null,
      capabilities: active?.capabilities ?? null,
    });
  }

  private run<T>(
    scope: AiFailureScope | (() => AiFailureScope),
    request: Observable<T>,
    onSuccess: (value: T) => void,
  ): Subscription {
    // Released before the callbacks, which must not see their own request as busy.
    const release = this.pending.start();
    this.failure.set(null);

    return request.pipe(finalize(release)).subscribe({
      next: (value) => {
        release();
        onSuccess(value);
      },
      error: (error: HttpErrorResponse) => {
        release();
        this.failure.set({
          failure: aiFailure(error),
          scope: typeof scope === 'function' ? scope() : scope,
        });
      },
    });
  }
}
