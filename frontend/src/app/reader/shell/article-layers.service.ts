import { Injectable, Signal, computed, inject, linkedSignal, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { onIdentityChange } from '../../core/auth/session-identity';
import { ToastService } from '../../shared/toast/toast.service';
import { ArticleReturn } from '../article/article-page/article-page.component';
import {
  RelatedTrail,
  TrailStop,
  collectEntryIds,
} from '../article/related-articles/related-trail';
import { LinkCardDto } from '../link-card/link-card';
import { EntryDto } from '../models';
import { SignedUrl, signedUrlFromParam } from '../query/link-param';
import { entryIdFromParam } from '../query/slug';
import { EntryStateActions } from './entry-state-actions.service';
import { injectListOnScreen } from './list-cover';
import { ReaderRouteState, UnavailableEntry } from './reader-route-state.service';
import { ShareRequest } from './share-request.service';
import { UrlOpener } from './url-opener.service';

interface LayerBase {
  /** The stop's place in the chain. */
  readonly depth: number;
  /** The page's place among all open pages, so an article replacing its link page keeps the layer. */
  readonly key: string;
  readonly returnsTo: ArticleReturn;
  /** Takes over a pending layer's place, so it appears without the slide-in. */
  readonly entersStill: boolean;
}

type EntryLayer = LayerBase & { readonly kind: 'entry'; readonly entry: EntryDto };
type LinkLayer = LayerBase & {
  readonly kind: 'link';
  readonly target: SignedUrl;
  readonly card: LinkCardDto | null;
};
type PendingLayer = LayerBase & { readonly kind: 'pending' };
export type ArticleLayer = EntryLayer | LinkLayer | PendingLayer;

const PENDING_LAYER: PendingLayer = {
  kind: 'pending',
  depth: 0,
  key: '0',
  returnsTo: 'list',
  entersStill: true,
};

interface StackSource {
  readonly stack: readonly ArticleLayer[];
  readonly firstPageAwaited: boolean;
}

interface ShownStop {
  readonly shown: readonly ArticleLayer[];
  readonly depth: number;
}

interface PlacedStop {
  readonly stop: TrailStop;
  readonly depth: number;
  /** How many pages are open beneath the stop. */
  readonly place: number;
}

type EntriesById = ReadonlyMap<number, EntryDto>;

/** The open chain as page layers. Read off it alone: the route names the next article before the chain does. */
@Injectable()
export class ArticleLayers {
  private readonly trail = inject(RelatedTrail);
  private readonly routeState = inject(ReaderRouteState);
  private readonly entryActions = inject(EntryStateActions);
  private readonly list = injectListOnScreen();
  private readonly toast = inject(ToastService);
  private readonly share = inject(ShareRequest);
  private readonly opener = inject(UrlOpener);
  private readonly unavailableFirstStop = signal<TrailStop | null>(null);

  /** The chain's entries; one the list drops keeps its last known version. */
  private readonly entries = linkedSignal<ReadonlyMap<number, EntryDto | null>, EntriesById>({
    source: () => this.findChainEntries(),
    computation: (found, previous) => withLastKnown(found, previous?.value),
    equal: sameEntries,
  });
  private readonly stack = computed(() => this.buildStack());

  private readonly firstPageAwaited = computed(() => {
    const first = this.trail.chain().at(0);
    return entryIdOf(first) !== null && first !== this.unavailableFirstStop();
  });

  readonly layers: Signal<readonly ArticleLayer[]> = linkedSignal<
    StackSource,
    readonly ArticleLayer[]
  >({
    source: () => ({ stack: this.stack(), firstPageAwaited: this.firstPageAwaited() }),
    computation: (source, previous) => buildShownLayers(source, previous?.value ?? []),
  }).asReadonly();

  /** The current stop's own layers, for the split view, which stacks none. */
  readonly currentEntry = computed(() => this.currentStop().find(isEntryLayer));
  /** Enters still only when it replaces the pending layer; it keeps that until the split pane's link overlay closes. */
  readonly currentLink = linkedSignal<ShownStop, LinkLayer | undefined>({
    source: () => ({ shown: this.layers(), depth: this.trail.depth() }),
    computation: (stop, previous) => buildCurrentLink(stop, previous),
  }).asReadonly();
  readonly currentPending = computed(() => this.layers().find(isPendingLayer));
  private readonly currentStop = computed(() =>
    this.stack().filter((layer) => layer.depth === this.trail.depth()),
  );

  constructor() {
    onIdentityChange(() => this.entries.set(new Map()));
    this.routeState.entryUnavailable$
      .pipe(takeUntilDestroyed())
      .subscribe((unavailable) => this.leaveUnavailable(unavailable));
  }

  /** Leaves the layer back was pressed on, which is not the current stop while the next one loads. */
  back(layer: ArticleLayer): void {
    if (layer.kind === 'pending') {
      this.leavePending();
    } else if (layer.kind === 'link' && entryIdOf(this.trail.chain()[layer.depth]) !== null) {
      this.trail.closeLinkAt(layer.depth);
    } else if (!this.trail.stepBackFrom(layer.depth)) {
      this.entryActions.closeEntry();
    }
  }

  /** One navigation: a second one in the same task would supersede the first. */
  private leavePending(): void {
    if (entryIdOf(this.trail.chain().at(0)) !== null) {
      this.entryActions.closeEntry();
    } else if (this.share.pending()) {
      this.share.dropShare();
    } else {
      this.opener.dropRequest();
    }
  }

  /** Back to the article still on screen, so the URL names it and its card can ask for the next one again. */
  private leaveUnavailable({ id, problem }: UnavailableEntry): void {
    const first = this.trail.chain().at(0);
    if (entryIdOf(first) === id) this.unavailableFirstStop.set(first ?? null);
    const isCurrent = entryIdOf(this.trail.chain().at(-1)) === id;
    if (!isCurrent || this.trail.depth() === 0 || this.currentStop().length > 0) return;
    this.toast.showProblem(problem);
    this.trail.stepBack();
  }

  private findChainEntries(): ReadonlyMap<number, EntryDto | null> {
    const { entries } = this.list();
    return new Map(collectEntryIds(this.trail.chain()).map((id) => [id, entries.entry(id)]));
  }

  private buildStack(): readonly ArticleLayer[] {
    const chainLayers = this.buildChainLayers();
    if (chainLayers.length > 0) return chainLayers;
    return this.share.pending() || this.opener.requesting() ? [PENDING_LAYER] : [];
  }

  private buildChainLayers(): readonly ArticleLayer[] {
    const entries = this.entries();
    let place = 0;
    return this.trail.chain().flatMap((stop, depth) => {
      const layers = this.buildStopLayers({ stop, depth, place }, entries);
      place += countPages(stop);
      return layers;
    });
  }

  private buildStopLayers(
    { stop, depth, place }: PlacedStop,
    entries: EntriesById,
  ): ArticleLayer[] {
    const id = entryIdOf(stop);
    const entry = id === null ? null : (entries.get(id) ?? null);
    const target = signedUrlFromParam(stop.link);
    const layers: ArticleLayer[] = [];
    if (entry !== null) {
      layers.push({
        kind: 'entry',
        depth,
        key: String(place),
        returnsTo: depth === 0 ? 'list' : 'article',
        entersStill: false,
        entry,
      });
    }
    if (target !== null) {
      layers.push({
        kind: 'link',
        depth,
        key: String(place + countPages(stop) - 1),
        returnsTo: depth === 0 && id === null ? 'list' : 'article',
        entersStill: false,
        target,
        card: this.routeState.findLinkCard(target, entry),
      });
    }
    return layers;
  }
}

function buildCurrentLink(
  { shown, depth }: ShownStop,
  previous: { source: ShownStop; value: LinkLayer | undefined } | undefined,
): LinkLayer | undefined {
  const link = shown.filter(isLinkLayer).find((layer) => layer.depth === depth);
  if (link === undefined) return undefined;
  const entersStill =
    previous?.value?.entersStill ?? previous?.source.shown.some(isPendingLayer) ?? false;
  return link.entersStill === entersStill ? link : { ...link, entersStill };
}

function isEntryLayer(layer: ArticleLayer): layer is EntryLayer {
  return layer.kind === 'entry';
}

function isLinkLayer(layer: ArticleLayer): layer is LinkLayer {
  return layer.kind === 'link';
}

function isPendingLayer(layer: ArticleLayer): layer is PendingLayer {
  return layer.kind === 'pending';
}

function countPages(stop: TrailStop): number {
  return Number(entryIdOf(stop) !== null) + Number(stop.link !== null);
}

function entryIdOf(stop: TrailStop | undefined): number | null {
  return entryIdFromParam(stop?.entry ?? null);
}

function withLastKnown(
  found: ReadonlyMap<number, EntryDto | null>,
  known: EntriesById | undefined,
): EntriesById {
  const entries = new Map<number, EntryDto>();
  for (const [id, entry] of found) {
    const shown = entry ?? known?.get(id);
    if (shown !== undefined) entries.set(id, shown);
  }
  return entries;
}

function sameEntries(left: EntriesById, right: EntriesById): boolean {
  return left.size === right.size && [...left].every(([id, entry]) => right.get(id) === entry);
}

/** `PageScrollOwner` puts every new layer on top, so one that loads beneath a layer already up waits for it to go. */
function withoutLateLayers(
  stack: readonly ArticleLayer[],
  shown: readonly ArticleLayer[],
): readonly ArticleLayer[] {
  const shownKeys = new Set(shown.map((layer) => layer.key));
  return stack.filter(
    (layer, index) =>
      shownKeys.has(layer.key) || !stack.slice(index + 1).some((above) => shownKeys.has(above.key)),
  );
}

function buildShownLayers(
  { stack, firstPageAwaited }: StackSource,
  shown: readonly ArticleLayer[],
): readonly ArticleLayer[] {
  if (stack.length === 0 && firstPageAwaited && isOnlyPending(shown)) return shown;
  return keepingEntersStill(withoutLateLayers(stack, shown), shown);
}

function isOnlyPending(shown: readonly ArticleLayer[]): boolean {
  return shown.length === 1 && shown[0].kind === 'pending';
}

function keepingEntersStill(
  stack: readonly ArticleLayer[],
  shown: readonly ArticleLayer[],
): readonly ArticleLayer[] {
  const shownByKey = new Map(shown.map((layer) => [layer.key, layer]));
  return stack.map((layer) => {
    const entersStill = shownByKey.get(layer.key)?.entersStill ?? layer.entersStill;
    return entersStill === layer.entersStill ? layer : { ...layer, entersStill };
  });
}
