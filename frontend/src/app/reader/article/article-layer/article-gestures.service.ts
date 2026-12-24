import {
  DestroyRef,
  ElementRef,
  Injectable,
  NgZone,
  Signal,
  computed,
  effect,
  inject,
  signal,
} from '@angular/core';
import {
  AXIS_LOCK_MIN,
  isBackSwipe,
  overscrollTriggersBack,
  rubberBand,
} from '../../reader-gestures';
import { LayoutService } from '../../layout.service';
import type { ScrollHost } from '../../../shared/scroll-host/scroll-host';
import { prefersReducedMotion } from '../../../core/reduced-motion';
import { PageLayer } from '../../../shared/scroll-host/page-layer';
import { atBottom } from '../../../shared/at-bottom';
import { observeResize } from '../../../shared/observe-resize';

/** How far the rubber-banded overscroll pull may travel. */
const MAX_PULL = 160;
/** Slide-out/return animation before the list takes over. */
const LEAVE_ANIM_MS = 220;
/** Past this area a sliding layer's backing store makes iOS end the page process (#3025). */
const MAX_SLIDING_AREA_PX = 375 * 40_000;

/** How far the frame travels to leave the screen, rightward or upward. */
const offscreenRight = (): number => (typeof window !== 'undefined' ? window.innerWidth : 999);
const offscreenAbove = (): number => (typeof window !== 'undefined' ? -window.innerHeight : -999);

/** Players whose own horizontal drag (a scrubber, an embed) the back-swipe must yield to (#1057). */
const MEDIA_CONTROL_SELECTOR = 'audio, video, input[type="range"], .reader-embed';

/** Whether a touch began on a media player's own control rather than the article surface. */
function startsOnMediaControl(target: EventTarget | null): boolean {
  return target instanceof Element && target.closest(MEDIA_CONTROL_SELECTOR) !== null;
}

export interface ArticleGestureHost {
  readonly fullscreen: Signal<boolean>;
  readonly scroller: Signal<ScrollHost | undefined>;
  readonly back: () => void;
}

/** Touch gestures (full-screen only): a rightward swipe or a pull past the end
 *  returns to the list. dragX follows a horizontal swipe; pull follows an
 *  at-the-end overscroll (rubber-banded). `leaving` commits to going back, sliding
 *  the frame off-screen the way the gesture went: right, or up after a pull. */
@Injectable()
export class ArticleGestures {
  private readonly layer = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  private readonly reduceMotion = prefersReducedMotion();
  private readonly layout = inject(LayoutService);
  private host: ArticleGestureHost = {
    fullscreen: signal(false),
    scroller: signal(undefined),
    back: () => undefined,
  };

  private readonly dragX = signal(0);
  private readonly dragY = signal(0);
  private readonly pull = signal(0);
  private readonly snapping = signal(false);
  private readonly leavingState = signal(false);
  readonly leaving = this.leavingState.asReadonly();
  private readonly pastSlidingArea = signal(false);
  /** Touch only: a mouse device never ends the page, and its wide layer passes the area early (#3216). */
  readonly tooLongToSlide = computed(() => this.pastSlidingArea() && this.layout.isCoarse());
  private touchStartX = 0;
  private touchStartY = 0;
  private touchDx = 0;
  private touchDy = 0;
  private axis: 'none' | 'h' | 'v' = 'none';
  private atBottomOnStart = false;
  // A drag on a player's own control (#1057) or across a text selection (#1989)
  // is not the back-swipe's to take.
  private gestureSuppressed = false;
  private leaveTimer = 0;

  readonly swipeTransform = computed(() =>
    this.dragX() === 0 && this.dragY() === 0
      ? 'none'
      : `translate3d(${this.dragX()}px, ${this.dragY()}px, 0)`,
  );
  /** Moves the article alone, not the layer: the spinner the pull reveals sits at its end. */
  readonly pullTransform = computed(() =>
    this.pull() === 0 ? 'none' : `translate3d(0, ${-this.pull()}px, 0)`,
  );
  private readonly moving = computed(
    () => this.dragX() !== 0 || this.dragY() !== 0 || this.pull() !== 0,
  );
  private readonly slides = computed(() => !this.reduceMotion && !this.tooLongToSlide());
  readonly snapTransition = computed(() =>
    this.slides() && this.snapping() ? `transform ${LEAVE_ANIM_MS}ms ease-out` : 'none',
  );
  readonly pulling = computed(() => this.pull() > 0);
  readonly pullArmed = computed(() => overscrollTriggersBack(this.pull()));

  constructor() {
    this.markPageLayerWhileMoving();
    this.watchSlidingArea();
    // A swipe may start anywhere on the article layer. touchmove is non-passive so a
    // committed horizontal swipe / at-end pull can preventDefault the scroll.
    const element = this.layer;
    const start = (touchEvent: TouchEvent) => this.onTouchStart(touchEvent);
    const move = (touchEvent: TouchEvent) => this.onTouchMove(touchEvent);
    const end = () => this.onTouchEnd();
    element.addEventListener('touchstart', start, { passive: true });
    element.addEventListener('touchmove', move, { passive: false });
    element.addEventListener('touchend', end);
    element.addEventListener('touchcancel', end);
    inject(DestroyRef).onDestroy(() => {
      element.removeEventListener('touchstart', start);
      element.removeEventListener('touchmove', move);
      element.removeEventListener('touchend', end);
      element.removeEventListener('touchcancel', end);
      if (this.leaveTimer) clearTimeout(this.leaveTimer);
    });
  }

  private markPageLayerWhileMoving(): void {
    const pageLayer = inject(PageLayer, { optional: true });
    if (!pageLayer) return;
    effect(() => {
      if (this.moving()) {
        pageLayer.startMoving();
      } else {
        pageLayer.stopMoving();
      }
    });
  }

  private watchSlidingArea(): void {
    const stop = observeResize(inject(NgZone), [this.layer], () =>
      this.pastSlidingArea.set(
        this.layer.offsetWidth * this.layer.offsetHeight > MAX_SLIDING_AREA_PX,
      ),
    );
    inject(DestroyRef).onDestroy(stop);
  }

  connect(host: ArticleGestureHost): void {
    this.host = host;
  }

  onTouchStart(touchEvent: TouchEvent): void {
    if (!this.tracking(touchEvent)) return;
    this.gestureSuppressed = startsOnMediaControl(touchEvent.target) || this.selectingText();
    if (this.gestureSuppressed) return;
    const touch = touchEvent.touches[0];
    this.touchStartX = touch.clientX;
    this.touchStartY = touch.clientY;
    this.touchDx = 0;
    this.touchDy = 0;
    this.axis = 'none';
    const scroller = this.host.scroller();
    this.atBottomOnStart = scroller !== undefined && atBottom(scroller);
    this.snapping.set(false);
  }

  onTouchMove(touchEvent: TouchEvent): void {
    if (this.gestureSuppressed || !this.tracking(touchEvent)) return;
    if (this.selectingText()) {
      this.abandon();
      return;
    }
    const touch = touchEvent.touches[0];
    const deltaX = touch.clientX - this.touchStartX;
    const deltaY = touch.clientY - this.touchStartY;
    this.touchDx = deltaX;
    this.touchDy = deltaY;
    if (!this.lockAxis(deltaX, deltaY)) return;
    this.followDrag(deltaX, deltaY, touchEvent);
  }

  onTouchEnd(): void {
    if (this.gestureSuppressed) {
      this.gestureSuppressed = false;
      return;
    }
    if (!this.host.fullscreen() || this.leaving()) return;
    const axis = this.axis;
    this.axis = 'none';
    this.snapping.set(true);
    if (axis === 'h' && isBackSwipe(this.touchDx, this.touchDy)) {
      this.dragX.set(offscreenRight());
      this.pull.set(0);
      this.leave();
    } else if (axis === 'v' && overscrollTriggersBack(this.pull())) {
      this.dragY.set(offscreenAbove());
      this.leave();
    } else {
      this.dragX.set(0);
      this.pull.set(0);
    }
  }

  /** The full-screen back button's slide-out: the same as a back-swipe. */
  slideBack(): void {
    if (this.leaving()) return;
    this.snapping.set(true);
    this.pull.set(0);
    this.dragX.set(offscreenRight());
    this.leave();
  }

  /** Back in place with no slide-out pending: a layer kept for the next article starts clean. */
  settle(): void {
    clearTimeout(this.leaveTimer);
    this.leaveTimer = 0;
    this.leavingState.set(false);
    this.snapping.set(false);
    this.dragX.set(0);
    this.dragY.set(0);
    this.pull.set(0);
  }

  /** A single-finger touch on a full-screen article that is not already leaving. */
  private tracking(touchEvent: TouchEvent): boolean {
    return this.host.fullscreen() && !this.leaving() && touchEvent.touches.length === 1;
  }

  /** Whether the article holds a text selection the finger may be extending. */
  private selectingText(): boolean {
    const selection = window.getSelection();
    return (
      selection !== null && !selection.isCollapsed && this.layer.contains(selection.anchorNode)
    );
  }

  /** Give the rest of this touch up and snap whatever it moved back into place. */
  private abandon(): void {
    this.gestureSuppressed = true;
    this.axis = 'none';
    this.snapping.set(true);
    this.dragX.set(0);
    this.pull.set(0);
  }

  /** Decide the drag's axis once it has travelled far enough; false until then. */
  private lockAxis(deltaX: number, deltaY: number): boolean {
    if (this.axis !== 'none') return true;
    if (Math.abs(deltaX) < AXIS_LOCK_MIN && Math.abs(deltaY) < AXIS_LOCK_MIN) return false;
    this.axis = Math.abs(deltaX) > Math.abs(deltaY) ? 'h' : 'v';
    return true;
  }

  private followDrag(deltaX: number, deltaY: number, touchEvent: TouchEvent): void {
    if (this.axis === 'h') {
      const rightward = Math.max(0, deltaX); // rightward-only "back" swipe
      this.dragX.set(rightward);
      if (rightward > 0) touchEvent.preventDefault();
    } else if (this.atBottomOnStart && deltaY < 0) {
      // Pulling up past the article's end.
      this.pull.set(rubberBand(-deltaY, MAX_PULL));
      touchEvent.preventDefault();
    }
  }

  /** Commit to returning to the list once the leave animation has played. */
  private leave(): void {
    this.leavingState.set(true);
    this.leaveTimer = window.setTimeout(() => this.host.back(), this.slides() ? LEAVE_ANIM_MS : 0);
  }
}
