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
    const shownX = container === undefined ? mainScroll.x : renderedX(container);
    jumpTo(index);
    if (container === undefined || shownX === mainScroll.x) {
      return;
    }
    container.style.transform = translateX(shownX);
    // Unflushed, the jump back counts as a transition whose late cancel event ends the slide.
    container.getBoundingClientRect();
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

function renderedX(container: HTMLElement): number {
  const transform = getComputedStyle(container).transform;
  return transform === '' || transform === 'none' ? 0 : new DOMMatrixReadOnly(transform).m41;
}

function translateX(x: number): string {
  return `translate3d(${x}px,0px,0)`;
}
