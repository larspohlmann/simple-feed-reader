import { HttpErrorResponse } from '@angular/common/http';
import {
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  HostListener,
  OnDestroy,
  computed,
  effect,
  inject,
  signal,
  viewChild,
  viewChildren,
} from '@angular/core';
import { Router } from '@angular/router';
import { TranslocoPipe } from '@jsverse/transloco';
import { Problem, parseProblem } from '../core/problem';
import { IconComponent } from '../shared/icon/icon.component';
import { TagGlyphComponent } from '../shared/tag-glyph/tag-glyph.component';
import { OverlayPanelComponent } from '../shared/overlay-panel/overlay-panel.component';
import { ScrollHosts } from '../shared/scroll-host/scroll-hosts.service';
import { bounceOnArrival } from '../shared/scroll-host/scroll-landing';
import { prefersReducedMotion } from '../core/reduced-motion';
import { SubscriptionsStore } from '../reader/state/subscriptions.store';
import { TagsStore } from '../reader/state/tags.store';
import { ActiveCategory } from './active-category';
import { CatalogApi } from '../reader/feeds/catalog/catalog-api';
import { CatalogStore } from '../reader/feeds/catalog/catalog.store';
import { CatalogSelection } from './catalog-selection.store';
import { CategoryChipsComponent } from './category-chips.component';
import { CategoryRailComponent } from './category-rail.component';
import { OnboardingSkip } from '../reader/feeds/catalog/onboarding-skip';
import { ButtonComponent } from '../shared/button/button.component';

/** How long a smooth scroll is given to settle before observations count again. */
const JUMP_SETTLE_MS = 700;

@Component({
  selector: 'app-discover',
  standalone: true,
  imports: [
    TranslocoPipe,
    IconComponent,
    TagGlyphComponent,
    ButtonComponent,
    OverlayPanelComponent,
    CategoryRailComponent,
    CategoryChipsComponent,
  ],
  changeDetection: ChangeDetectionStrategy.OnPush,
  providers: [CatalogSelection, ActiveCategory],
  templateUrl: './discover.component.html',
  styleUrl: './discover.component.scss',
})
export class DiscoverComponent implements OnDestroy {
  private readonly api = inject(CatalogApi);
  private readonly router = inject(Router);
  private readonly subs = inject(SubscriptionsStore);
  private readonly tags = inject(TagsStore);
  private readonly skip = inject(OnboardingSkip);
  private readonly catalog = inject(CatalogStore);

  readonly selection = inject(CatalogSelection);
  readonly active = inject(ActiveCategory);

  readonly categories = this.catalog.categories;
  readonly loading = this.catalog.loading;
  readonly submitting = signal(false);
  readonly error = signal<Problem | null>(null);

  /** Resolved and there is genuinely nothing to pick — nobody has imported a
   *  catalog yet. The shell will not redirect into this state, but the route
   *  stays reachable from Settings, so it has to say something honest. */
  readonly catalogEmpty = computed(() => this.catalog.resolved() && !this.catalog.hasEntries());

  private readonly sections = viewChildren<ElementRef<HTMLElement>>('section');
  private readonly sectionList = viewChild<ElementRef<HTMLElement>>('sectionList');
  private readonly panel = viewChild.required(OverlayPanelComponent);
  private readonly scrollHosts = inject(ScrollHosts);
  private readonly reduceMotion = prefersReducedMotion();
  private stopLanding: () => void = () => undefined;
  private observer: IntersectionObserver | null = null;
  private settleTimer: ReturnType<typeof setTimeout> | null = null;

  /** categoryId -> picked count, recomputed for the rail and the chips. */
  readonly pickedByCategory = computed(() => {
    const counts: Record<number, number> = {};
    for (const category of this.categories()) {
      counts[category.id] = this.selection.selectedInCategory(category.id);
    }
    return counts;
  });

  /** A translation key, not an assembled string, so each language keeps its
   *  own word order. Only four states are reachable (a feed has exactly one
   *  category); zero is its own key because "0 feeds in 0 categories" would
   *  read as a claim the catalog is empty (#146). */
  readonly summaryKey = computed(() => {
    const feeds = this.selection.selectedCount();
    if (feeds === 0) return 'discover.summaryNone';
    if (feeds === 1) return 'discover.summaryOne';

    return this.selection.selectedCategoryCount() === 1
      ? 'discover.summaryOneCategory'
      : 'discover.summaryManyCategories';
  });

  /** Selection state follows whatever the store holds, including each reload. */
  private readonly syncSelection = effect(() => {
    this.selection.setCategories(this.catalog.categories());
  });

  /** Re-wires the scroll-spy whenever rendered sections change. The catalog
   *  loads async, so `sections()` is empty on the first frame; `ngAfterViewInit`
   *  would miss the later fill, but this effect re-runs on every change.
   *  Disconnects the prior observer first so it never leaks or double-observes. */
  private readonly wireObserver = effect(() => {
    const sections = this.sections();
    this.observer?.disconnect();
    if (typeof IntersectionObserver === 'undefined') return;

    // rootMargin pins the "active" band near the top of the viewport, so the
    // active category is the one whose header you just scrolled past — not
    // whichever section happens to occupy the most pixels.
    this.observer = new IntersectionObserver(
      (entries) => {
        for (const entry of entries) {
          if (!entry.isIntersecting) continue;
          const id = Number((entry.target as HTMLElement).dataset['categoryId']);
          if (!Number.isNaN(id)) this.active.observed(id);
        }
      },
      { rootMargin: '0px 0px -70% 0px', threshold: 0 },
    );
    for (const section of sections) this.observer.observe(section.nativeElement);
  });

  constructor() {
    this.load();
  }

  load(): void {
    this.error.set(null);
    this.catalog.load();
  }

  ngOnDestroy(): void {
    this.observer?.disconnect();
    if (this.settleTimer) clearTimeout(this.settleTimer);
    this.stopLanding();
  }

  onJump(categoryId: number): void {
    this.active.jumpTo(categoryId);
    const target = this.sections().find(
      (section) => Number(section.nativeElement.dataset['categoryId']) === categoryId,
    );
    if (target) this.jumpTo(target.nativeElement);

    if (this.settleTimer) clearTimeout(this.settleTimer);
    this.settleTimer = setTimeout(() => this.active.settled(), JUMP_SETTLE_MS);
  }

  private jumpTo(section: HTMLElement): void {
    const scroller = this.scrollHosts.forElement(this.panel().body().nativeElement);
    const top =
      scroller.toContentY(section.getBoundingClientRect().top) - scroller.scrollPaddingTop();
    scroller.scrollTo({ top, behavior: this.reduceMotion ? 'auto' : 'smooth' });
    this.stopLanding();
    const list = this.sectionList()?.nativeElement;
    if (list && !this.reduceMotion) this.stopLanding = bounceOnArrival(scroller, list, top);
  }

  onSkip(): void {
    this.skip.remember();
    void this.router.navigate(['/']);
  }

  /** Escape closes the picker the same way the X and "Skip for now" do — the
   *  modal convention, and the reader's own dialogs behave this way too. */
  @HostListener('document:keydown.escape')
  onEscape(): void {
    this.onSkip();
  }

  /**
   * Subscribe, then navigate — and nothing else. The sweep is NOT started here:
   * the reader shell owns it, driven by "subscriptions exist that have never
   * been fetched", so there is no ordering between two components to get wrong.
   */
  onSubscribe(): void {
    const ids = this.selection.selectedIds();
    if (ids.length === 0 || this.submitting()) return;

    this.submitting.set(true);
    this.error.set(null);
    this.api.subscribe(ids).subscribe({
      next: () => {
        this.subs.load();
        this.tags.load();
        this.submitting.set(false);
        void this.router.navigate(['/']);
      },
      error: (error: HttpErrorResponse) => {
        this.error.set(parseProblem(error));
        this.submitting.set(false);
      },
    });
  }
}
