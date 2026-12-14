import { Injectable, Signal, computed, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, convertToParamMap } from '@angular/router';
import { ArticleReturn } from '../article-page/article-page.component';

/** An open article as its raw query params name it; `link` is the link reader over it. */
interface TrailStop {
  entry: string | null;
  link: string | null;
}

/** The articles a reader jumped through by related cards, so back steps through them. */
@Injectable()
export class RelatedTrail {
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);
  private readonly queryParameters = toSignal(this.route.queryParamMap, {
    initialValue: convertToParamMap({}),
  });
  private readonly current = computed(
    (): TrailStop => ({
      entry: this.queryParameters().get('entry'),
      link: this.queryParameters().get('link'),
    }),
    { equal: sameStop },
  );
  private readonly stops = signal<readonly TrailStop[]>([]);
  /** The route change this trail caused itself: `'jump'` accepts any, a stop only that one. */
  private expected: TrailStop | 'jump' | null = null;
  private returnedTo: TrailStop | null = null;

  readonly depth: Signal<number> = computed(() => this.stops().length);

  constructor() {
    effect(() => {
      const current = this.current();
      untracked(() => this.follow(current));
    });
  }

  returnsTo(otherwise: ArticleReturn): ArticleReturn {
    return this.depth() === 0 ? otherwise : 'article';
  }

  record(): void {
    const current = this.current();
    const last = this.stops().at(-1);
    if (last === undefined || !sameStop(last, current))
      this.stops.update((stops) => [...stops, current]);
    this.expected = 'jump';
  }

  /** Whether the open article is the one back just stepped to; true once, for the first to ask. */
  takeReturn(): boolean {
    const returned = this.returnedTo !== null && sameStop(this.returnedTo, this.current());
    this.returnedTo = null;
    return returned;
  }

  stepBack(): boolean {
    const stops = this.stops();
    const previous = stops.at(-1);
    if (previous === undefined) return false;
    this.stops.set(stops.slice(0, -1));
    this.expected = previous;
    this.returnedTo = previous;
    void this.router.navigate([], {
      relativeTo: this.route,
      queryParams: { entry: previous.entry, link: previous.link },
      queryParamsHandling: 'merge',
    });
    return true;
  }

  private follow(current: TrailStop): void {
    const expected = this.expected;
    this.expected = null;
    const returned = expected !== null && expected !== 'jump' && sameStop(expected, current);
    if (!returned) this.returnedTo = null;
    if (expected === 'jump' || returned) return;
    this.stops.set([]);
  }
}

function sameStop(left: TrailStop, right: TrailStop): boolean {
  return left.entry === right.entry && left.link === right.link;
}
