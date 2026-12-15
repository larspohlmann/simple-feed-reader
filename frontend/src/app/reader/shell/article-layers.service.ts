import { Injectable, Signal, computed, inject, linkedSignal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { onIdentityChange } from '../../core/auth/session-identity';
import { ToastService } from '../../shared/toast/toast.service';
import { ArticleReturn } from '../article/article-page/article-page.component';
import { RelatedTrail, TrailStop } from '../article/related-articles/related-trail';
import { LinkCardDto } from '../link-card/link-card';
import { EntryDto } from '../models';
import { SignedUrl, signedUrlFromParam } from '../query/link-param';
import { entryIdFromParam } from '../query/slug';
import { EntryStateActions } from './entry-state-actions.service';
import { injectListOnScreen } from './list-cover';
import { ReaderRouteState, UnavailableEntry } from './reader-route-state.service';

interface LayerBase {
  /** The stop's place in the chain. */
  readonly depth: number;
  /** `${depth}:entry` or `${depth}:link`; stable while the stop is in the chain. */
  readonly key: string;
  readonly covered: boolean;
  readonly returnsTo: ArticleReturn;
}

export type EntryLayer = LayerBase & { readonly kind: 'entry'; readonly entry: EntryDto };
export type LinkLayer = LayerBase & {
  readonly kind: 'link';
  readonly target: SignedUrl;
  readonly card: LinkCardDto | null;
};
export type ArticleLayer = EntryLayer | LinkLayer;

type EntriesById = ReadonlyMap<number, EntryDto>;

/** The open chain as page layers, one per article and link reader, the one on top last (#2969). Read off the
 *  chain alone: the route names the next article first, which would load it into the layer of the one left. */
@Injectable()
export class ArticleLayers {
  private readonly trail = inject(RelatedTrail);
  private readonly routeState = inject(ReaderRouteState);
  private readonly entryActions = inject(EntryStateActions);
  private readonly list = injectListOnScreen();
  private readonly toast = inject(ToastService);

  /** The chain's entries; one the list drops keeps its last known version. */
  private readonly entries = linkedSignal<ReadonlyMap<number, EntryDto | null>, EntriesById>({
    source: () => this.findChainEntries(),
    computation: (found, previous) => withLastKnown(found, previous?.value),
  });
  private readonly stack = computed(() => this.buildStack());

  readonly layers: Signal<readonly ArticleLayer[]> = linkedSignal<
    readonly ArticleLayer[],
    readonly ArticleLayer[]
  >({
    source: this.stack,
    computation: (stack, previous) => withoutLateLayers(stack, previous?.value ?? []),
  }).asReadonly();

  /** The current stop's own layers, for the split view, which stacks none. */
  readonly currentEntry = computed(() =>
    this.currentStop().find((layer) => layer.kind === 'entry'),
  );
  readonly currentLink = computed(() => this.currentStop().find((layer) => layer.kind === 'link'));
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
    if (layer.kind === 'link' && entryIdOf(this.trail.chain()[layer.depth]) !== null) {
      this.trail.closeLinkAt(layer.depth);
    } else if (!this.trail.stepBackFrom(layer.depth)) {
      this.entryActions.closeEntry();
    }
  }

  /** Back to the article still on screen, so the URL names it and its card can ask for the next one again. */
  private leaveUnavailable({ id, problem }: UnavailableEntry): void {
    const isCurrent = entryIdOf(this.trail.chain().at(-1)) === id;
    if (!isCurrent || this.trail.depth() === 0 || this.currentStop().length > 0) return;
    this.toast.showProblem(problem);
    this.trail.stepBack();
  }

  private findChainEntries(): ReadonlyMap<number, EntryDto | null> {
    const { entries } = this.list();
    const ids = this.trail.chain().flatMap((stop) => entryIdOf(stop) ?? []);
    return new Map(ids.map((id) => [id, entries.entry(id)]));
  }

  private buildStack(): readonly ArticleLayer[] {
    const entries = this.entries();
    const layers = this.trail
      .chain()
      .flatMap((stop, depth) => this.buildStopLayers(stop, depth, entries));
    return layers.map((layer, index) => ({ ...layer, covered: index < layers.length - 1 }));
  }

  private buildStopLayers(stop: TrailStop, depth: number, entries: EntriesById): ArticleLayer[] {
    const id = entryIdOf(stop);
    const entry = id === null ? null : (entries.get(id) ?? null);
    const target = signedUrlFromParam(stop.link);
    const layers: ArticleLayer[] = [];
    if (entry !== null) {
      layers.push({
        kind: 'entry',
        depth,
        key: `${depth}:entry`,
        covered: false,
        returnsTo: depth === 0 ? 'list' : 'article',
        entry,
      });
    }
    if (target !== null) {
      layers.push({
        kind: 'link',
        depth,
        key: `${depth}:link`,
        covered: false,
        returnsTo: depth === 0 && id === null ? 'list' : 'article',
        target,
        card: this.routeState.findLinkCard(target, entry),
      });
    }
    return layers;
  }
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
