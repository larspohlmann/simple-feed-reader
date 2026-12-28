import { DOCUMENT } from '@angular/common';
import { DestroyRef, Injectable, NgZone, inject } from '@angular/core';
import { prefersReducedMotion } from '../../core/reduced-motion';
import type { ScrollHost } from './scroll-host';

const SHORTEST_JUMP_MS = 300;
const LONGEST_JUMP_MS = 600;
const JUMP_MS_PER_PX = 0.06;

/** Arriving at up to this multiple of its average speed, a jump never has to brake and speed up again. */
const FASTEST_ARRIVAL = 1.5;

/** What a user reaches for to take the scroll back from a running jump. */
const TAKEOVER_EVENTS = ['wheel', 'pointerdown', 'keydown'] as const;

interface Jump {
  readonly from: number;
  readonly distance: number;
  readonly duration: number;
  /** Pixels per millisecond, signed like `distance`. */
  readonly arrivalSpeed: number;
}

/**
 * Scrolls to a destination and lands on the spring as one motion (#2970): the scroll arrives at
 * the speed the dip launches with. The native smooth scroll brakes to a stop, so it cannot.
 */
@Injectable()
export class SpringJump {
  private readonly view = inject(DOCUMENT).defaultView!;
  private readonly zone = inject(NgZone);
  private readonly reduceMotion = prefersReducedMotion();
  private frame = 0;

  constructor() {
    inject(DestroyRef).onDestroy(() => this.stop());
  }

  /** `content` is what dips on arrival, which resolves the promise; a jump the user takes over never does. */
  start(scroller: ScrollHost, content: HTMLElement, destination: number): Promise<void> {
    this.stop();
    if (this.reduceMotion) {
      scroller.scrollTop = destination;
      return Promise.resolve();
    }
    const jump = this.planJump(scroller, content, destination);
    if (jump.distance === 0) return Promise.resolve();
    return new Promise((resolve) =>
      this.zone.runOutsideAngular(() => {
        this.listenForTakeover();
        this.run(jump, scroller, (arrivedAt) => {
          dipOnSpring(content, jump.arrivalSpeed, arrivedAt);
          resolve();
        });
      }),
    );
  }

  readonly stop = (): void => {
    this.view.cancelAnimationFrame(this.frame);
    for (const type of TAKEOVER_EVENTS) {
      this.view.removeEventListener(type, this.stop, { capture: true });
    }
  };

  private listenForTakeover(): void {
    for (const type of TAKEOVER_EVENTS) {
      this.view.addEventListener(type, this.stop, { capture: true, passive: true });
    }
  }

  private planJump(scroller: ScrollHost, content: HTMLElement, destination: number): Jump {
    const from = scroller.scrollTop;
    const furthest = Math.max(0, scroller.scrollHeight - scroller.clientHeight);
    const distance = Math.min(Math.max(0, destination), furthest) - from;
    const duration = Math.min(
      SHORTEST_JUMP_MS + Math.abs(distance) * JUMP_MS_PER_PX,
      LONGEST_JUMP_MS,
    );
    const style = getComputedStyle(content);
    const speed = Math.min(
      parseFloat(style.getPropertyValue('--space-5')) * launchRate(style),
      (FASTEST_ARRIVAL * Math.abs(distance)) / duration,
    );
    return { from, distance, duration, arrivalSpeed: Math.sign(distance) * speed };
  }

  private run(jump: Jump, scroller: ScrollHost, onLanded: (at: number) => void): void {
    const advance = (now: number, startedAt: number): void => {
      const elapsed = Math.min(now - startedAt, jump.duration);
      scroller.scrollTop = positionAt(jump, elapsed);
      if (elapsed < jump.duration) {
        this.frame = this.view.requestAnimationFrame((next) => advance(next, startedAt));
        return;
      }
      this.stop();
      onLanded(startedAt + jump.duration);
    };
    this.frame = this.view.requestAnimationFrame((now) => advance(now, now));
  }
}

/** How fast `--spring-impulse` leaves rest, in dip depths per millisecond; 0 where the browser cannot play it. */
function launchRate(style: CSSStyleDeclaration): number {
  return parseFloat(style.getPropertyValue('--spring-impulse-launch')) / 1000;
}

/** A cubic from rest at `from` to `arrivalSpeed` at the destination. */
function positionAt(jump: Jump, elapsed: number): number {
  const progress = elapsed / jump.duration;
  const eased = progress * progress * (3 - 2 * progress);
  const carried = progress * progress * (progress - 1);
  return jump.from + jump.distance * eased + jump.arrivalSpeed * jump.duration * carried;
}

/** The spring's overshoot, launched at `speed` the way the content was travelling. */
function dipOnSpring(content: HTMLElement, speed: number, arrivedAt: number): void {
  if (speed === 0) return;
  const style = getComputedStyle(content);
  const depth = -speed / launchRate(style);
  const dip = content.animate(
    [{ transform: 'translateY(0)' }, { transform: `translateY(${depth}px)` }],
    {
      duration: parseFloat(style.getPropertyValue('--spring-duration')) * 1000,
      easing: style.getPropertyValue('--spring-impulse').trim(),
    },
  );
  // Left to itself the dip starts a frame late, and the content stands still for that frame.
  dip.startTime = arrivedAt;
}
