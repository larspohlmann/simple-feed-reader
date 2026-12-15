import { Injectable, Signal, computed, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, convertToParamMap } from '@angular/router';
import { ArticleReturn } from '../article-page/article-page.component';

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
  }

  returnsTo(otherwise: ArticleReturn): ArticleReturn {
    return this.depth() === 0 ? otherwise : 'article';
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
    if (sameStop(previous, this.current())) {
      this.openChain.set([...kept, previous]);
      return true;
    }
    this.expected = { stop: previous, kept };
    this.returnedTo = previous;
    this.navigateTo(previous);
    return true;
  }

  closeLinkAt(depth: number): void {
    const stop = this.chain()[depth];
    if (stop === undefined) return;
    const withoutLink: TrailStop = { entry: stop.entry, link: null };
    const kept = this.chain().slice(0, depth);
    if (sameStop(withoutLink, this.current())) {
      this.openChain.set([...kept, withoutLink]);
      return;
    }
    this.expected = { stop: withoutLink, kept };
    this.navigateTo(withoutLink);
  }

  private navigateTo(stop: TrailStop): void {
    void this.router.navigate([], {
      relativeTo: this.route,
      queryParams: { entry: stop.entry, link: stop.link },
      queryParamsHandling: 'merge',
    });
  }

  private follow(current: TrailStop): void {
    const expected = this.expected;
    this.expected = null;
    const returned = expected !== null && expected !== 'jump' && sameStop(expected.stop, current);
    if (!returned) this.returnedTo = null;
    const chain = this.chain();
    const top = chain.at(-1);
    if (returned) this.openChain.set([...expected.kept, current]);
    else if (top?.entry != null && top.entry === current.entry)
      this.openChain.set([...chain.slice(0, -1), current]);
    else if (expected === 'jump') this.openChain.set([...chain, current]);
    else this.openChain.set([current]);
  }
}

function sameStop(left: TrailStop, right: TrailStop): boolean {
  return left.entry === right.entry && left.link === right.link;
}
