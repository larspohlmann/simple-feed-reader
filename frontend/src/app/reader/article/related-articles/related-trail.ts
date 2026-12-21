import { Injectable, Signal, computed, effect, inject, signal, untracked } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import {
  ActivatedRoute,
  NavigationBehaviorOptions,
  NavigationCancel,
  NavigationCancellationCode,
  NavigationError,
  NavigationSkipped,
  Router,
  Event as RouterEvent,
} from '@angular/router';
import { injectQueryParameters } from '../../query/inject-query-parameters';
import { entryIdFromParam } from '../../query/slug';

/** An open article as its raw query params name it; `link` is the link reader over it. */
export interface TrailStop {
  readonly entry: string | null;
  readonly link: string | null;
}

interface ExpectedReturn {
  readonly stop: TrailStop;
  readonly kept: readonly TrailStop[];
}

/** The articles a reader jumped through by related cards, so back steps through them. */
@Injectable()
export class RelatedTrail {
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);
  private readonly queryParameters = injectQueryParameters();
  private readonly current = computed(
    (): TrailStop => ({
      entry: this.queryParameters().get('entry'),
      link: this.queryParameters().get('link'),
    }),
    { equal: sameStop },
  );
  private readonly openChain = signal<readonly TrailStop[]>([this.current()]);
  /** The route change this trail caused itself: `'jump'` accepts any, a return only that stop. */
  private expected: ExpectedReturn | 'jump' | null = null;
  private returnedTo: TrailStop | null = null;

  readonly chain: Signal<readonly TrailStop[]> = this.openChain.asReadonly();
  readonly depth: Signal<number> = computed(() => this.chain().length - 1);

  constructor() {
    effect(() => {
      const current = this.current();
      untracked(() => this.follow(current));
    });
    this.router.events.pipe(takeUntilDestroyed()).subscribe((event) => {
      if (leavesRouteUnchanged(event)) this.expected = null;
    });
  }

  record(): void {
    this.expected = 'jump';
  }

  /** Whether the open article is the one back just stepped to; true once, for the first to ask. */
  takeReturn(): boolean {
    const returned = this.returnedTo !== null && sameStop(this.returnedTo, this.current());
    this.returnedTo = null;
    return returned;
  }

  stepBack(): boolean {
    return this.stepBackFrom(this.depth());
  }

  stepBackFrom(depth: number): boolean {
    const previous = this.chain()[depth - 1];
    if (depth < 1 || previous === undefined) return false;
    const kept = this.chain().slice(0, depth - 1);
    if (!sameStop(previous, this.current())) this.returnedTo = previous;
    this.reopen(previous, kept);
    return true;
  }

  /** Puts `stop` where the topmost page is; an article beneath its link stays open beneath `stop`. */
  replaceTop(stop: TrailStop): void {
    const top = this.chain().at(-1);
    const beneath = this.chain().slice(0, -1);
    const isLinkOverArticle = top !== undefined && top.entry !== null && top.link !== null;
    this.reopen(
      stop,
      isLinkOverArticle ? [...beneath, { entry: top.entry, link: null }] : beneath,
      { replaceUrl: true },
    );
  }

  closeLinkAt(depth: number): void {
    const stop = this.chain()[depth];
    if (stop === undefined) return;
    this.reopen({ entry: stop.entry, link: null }, this.chain().slice(0, depth));
  }

  /** With the route already at `stop` there is nothing to navigate to, and no route change to follow. */
  private reopen(
    stop: TrailStop,
    kept: readonly TrailStop[],
    history: NavigationBehaviorOptions = {},
  ): void {
    if (sameStop(stop, this.current())) {
      this.openChain.set([...kept, stop]);
      return;
    }
    this.expected = { stop, kept };
    this.navigateTo(stop, history);
  }

  private navigateTo(stop: TrailStop, history: NavigationBehaviorOptions): void {
    void this.router.navigate([], {
      relativeTo: this.route,
      queryParams: { entry: stop.entry, link: stop.link },
      queryParamsHandling: 'merge',
      ...history,
    });
  }

  private follow(current: TrailStop): void {
    const expected = this.expected;
    this.expected = null;
    const returned = expected !== null && expected !== 'jump' && sameStop(expected.stop, current);
    if (!returned) this.returnedTo = null;
    const beneath = returned ? expected.kept : this.findStopsBeneath(current, expected === 'jump');
    this.openChain.set([...beneath, current]);
  }

  /** A route nobody asked for that names an open stop is the browser going back to it. */
  private findStopsBeneath(current: TrailStop, jumped: boolean): readonly TrailStop[] {
    const chain = this.chain().filter(isOpen);
    if (!isOpen(current)) return [];
    const top = chain.at(-1);
    if (top?.entry != null && top.entry === current.entry) return chain.slice(0, -1);
    if (jumped) return chain;
    const reopened = chain.map((stop) => sameStop(stop, current)).lastIndexOf(true);
    return chain.slice(0, Math.max(0, reopened));
  }
}

export function collectEntryIds(chain: readonly TrailStop[]): number[] {
  return chain.flatMap((stop) => entryIdFromParam(stop.entry) ?? []);
}

function isOpen(stop: TrailStop): boolean {
  return stop.entry !== null || stop.link !== null;
}

/** A superseded navigation is none: the newer one may be the second tap on the same card. */
function leavesRouteUnchanged(event: RouterEvent): boolean {
  if (event instanceof NavigationCancel)
    return event.code !== NavigationCancellationCode.SupersededByNewNavigation;
  return event instanceof NavigationSkipped || event instanceof NavigationError;
}

export function sameStop(left: TrailStop, right: TrailStop): boolean {
  return left.entry === right.entry && left.link === right.link;
}
