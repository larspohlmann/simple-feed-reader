import {
  Component,
  DestroyRef,
  ElementRef,
  computed,
  effect,
  inject,
  input,
  output,
  signal,
  untracked,
  viewChild,
} from '@angular/core';
import { ScrollHosts } from '../../../shared/scroll-host/scroll-hosts.service';
import { PageLayer } from '../../../shared/scroll-host/page-layer';
import type { ScrollHost } from '../../../shared/scroll-host/scroll-host';
import { bounceOnArrival } from '../../../shared/scroll-host/scroll-landing';
import { ProgressRailComponent } from '../../../shared/progress-rail/progress-rail.component';
import { ScrollProgressRail } from '../../../shared/progress-rail/scroll-progress-rail';
import { IconComponent } from '../../../shared/icon/icon.component';
import { PaneBarComponent } from '../../../shared/pane-bar/pane-bar.component';
import { SpinnerComponent } from '../../../shared/spinner/spinner.component';
import {
  BACK_TO_TOP_AFTER_PX,
  ToTopButtonComponent,
} from '../../../shared/to-top-button/to-top-button.component';
import { HandednessService } from '../../../core/preferences/handedness.service';
import { prefersReducedMotion } from '../../../core/reduced-motion';
import { nextHeaderHidden } from '../../scroll/header-scroll';
import { ArticleGestures } from './article-gestures.service';

/** The reader's layer: its frame, hide-on-scroll toolbar, its scroller (the pane's box,
 *  or the page), the progress rail, the to-top button and the return gestures. The article
 *  itself, the toolbar's actions and the nameplate are projected by the reader using it. */
@Component({
  selector: 'app-article-layer',
  imports: [
    ProgressRailComponent,
    IconComponent,
    PaneBarComponent,
    SpinnerComponent,
    ToTopButtonComponent,
  ],
  providers: [ArticleGestures],
  templateUrl: './article-layer.component.html',
  styleUrl: './article-layer.component.scss',
  host: { '[class.on-page]': 'onPage' },
})
export class ArticleLayerComponent {
  /** Full-screen reading (the mobile overlay) vs. the split pane. The article
   *  is its own layer: its own hide-on-scroll toolbar, slide-out back button,
   *  and return gestures. The shell's app bar stays beneath, untouched (#128). */
  readonly fullscreen = input(false);
  readonly progressRail = input.required<ScrollProgressRail>();
  readonly withTail = input(false);
  readonly backLabel = input.required<string>();
  /** The page shown; a new one starts at the top with the toolbar presented. */
  readonly resetKey = input.required<string>();

  readonly back = output<void>();
  readonly scrolled = output<number>();
  readonly toTop = output<void>();
  readonly barResized = output<void>();

  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);
  private readonly reduceMotion = prefersReducedMotion();
  private readonly scrollerRef = viewChild<ElementRef<HTMLElement>>('scroller');
  private readonly readerRef = viewChild<ElementRef<HTMLElement>>('reader');
  private stopLanding: () => void = () => undefined;
  private readonly scrollHosts = inject(ScrollHosts);
  private readonly pageLayer = inject(PageLayer, { optional: true });
  /** The overlay's article owns the page (#2038); the split pane scrolls its own box. */
  protected readonly onPage = this.pageLayer !== null;
  readonly scroller = computed((): ScrollHost | undefined => {
    const element = this.scrollerRef()?.nativeElement;
    if (!element) return undefined;
    return this.pageLayer
      ? this.scrollHosts.forPage(element, this.pageLayer)
      : this.scrollHosts.forElement(element);
  });
  protected readonly gestures = inject(ArticleGestures);
  protected readonly leftHanded = inject(HandednessService).leftHanded;
  readonly leaving = this.gestures.leaving;

  /** Back-to-top affordance: revealed once the reader has scrolled past a screen. */
  protected readonly showToTop = signal(false);

  /** Full-screen only: the toolbar retracts scrolling down and returns
   *  scrolling up, exactly like the list's app bar over the list — driven by
   *  this article's own scroller alone. */
  protected readonly toolbarHidden = signal(false);
  private lastToolbarScrollTop = 0;

  constructor() {
    inject(DestroyRef).onDestroy(() => this.stopLanding());
    this.gestures.connect({
      fullscreen: this.fullscreen,
      scroller: this.scroller,
      back: () => this.back.emit(),
    });
    effect((onCleanup) => {
      const scroller = this.scroller();
      if (scroller) onCleanup(scroller.listen(() => this.onScroll(scroller.scrollTop)));
    });
    effect(() => {
      this.resetKey();
      untracked(() => this.reset());
    });
  }

  /** The toolbar's back button. Full-screen it plays the same slide-out as a
   *  back-swipe rather than cutting straight to the list; the split pane has
   *  no overlay to slide, so it closes directly. */
  protected onBackButton(): void {
    if (this.fullscreen()) this.gestures.slideBack();
    else this.back.emit();
  }

  scrollToTop(heading: HTMLElement | undefined): void {
    this.jumpTo(0);
    // The unmounting button would drop focus to <body>; without preventScroll focus() cancels the scroll.
    heading?.focus({ preventScroll: true });
  }

  /** A smooth jump that lands on the spring (#2932, #2935). */
  jumpTo(top: number): void {
    const scroller = this.scroller();
    scroller?.scrollTo({ top, behavior: this.reduceMotion ? 'auto' : 'smooth' });
    this.stopLanding();
    const reader = this.readerRef()?.nativeElement;
    if (scroller && reader && !this.reduceMotion) {
      this.stopLanding = bounceOnArrival(scroller, reader, top);
    }
  }

  private onScroll(scrollTop: number): void {
    this.showToTop.set(scrollTop > BACK_TO_TOP_AFTER_PX);
    if (this.fullscreen()) {
      // `isWide` is false by definition here: full-screen reading only exists
      // on the narrow layout, and the split pane keeps its toolbar put.
      this.toolbarHidden.set(
        nextHeaderHidden({
          previousHidden: this.toolbarHidden(),
          lastTop: this.lastToolbarScrollTop,
          top: scrollTop,
          isWide: false,
        }),
      );
    }
    this.lastToolbarScrollTop = scrollTop;
    this.scrolled.emit(scrollTop);
  }

  private reset(): void {
    this.gestures.settle();
    this.showToTop.set(false);
    this.toolbarHidden.set(false);
    this.lastToolbarScrollTop = 0;
    const scroller = this.scroller();
    if (scroller) scroller.scrollTop = 0;
  }

  /** The toolbar floats over the scroller, which reserves its height (#1332). */
  protected reserveToolbarHeight(height: number): void {
    this.host.nativeElement.style.setProperty('--reader-bar-h', `${height}px`);
    this.barResized.emit();
  }
}
