import type PhotoSwipe from 'photoswipe';

export interface SpringMotion {
  readonly easing: string;
  readonly duration: number;
}

/**
 * PhotoSwipe's goTo() (the arrows, the arrow keys) jumps its strip; this slides it there instead,
 * from wherever it shows now, so a second click mid-slide carries on without a jump.
 */
export function slideOnSpring(photoSwipe: PhotoSwipe, readMotion: () => SpringMotion): void {
  const jumpTo = photoSwipe.goTo.bind(photoSwipe);
  photoSwipe.goTo = (index: number) => {
    const { container, mainScroll } = photoSwipe;
    if (container === undefined) {
      jumpTo(index);
      return;
    }
    const computed = getComputedStyle(container);
    const shownX = new DOMMatrixReadOnly(computed.transform).m41;
    jumpTo(index);
    if (shownX === mainScroll.x) {
      return;
    }
    container.style.transform = translateX(shownX);
    // Unflushed, the jump back counts as a transition whose late cancel event ends the slide.
    void computed.transitionProperty;
    const { easing, duration } = readMotion();
    photoSwipe.animations.startTransition({
      target: container,
      transform: translateX(mainScroll.x),
      easing,
      duration,
      isMainScroll: true,
      // Stopped before it began (a drag, another click), the strip still shows where it started.
      onComplete: () => mainScroll.moveTo(mainScroll.x),
    });
  };
}

function translateX(x: number): string {
  return `translate3d(${x}px,0px,0)`;
}
