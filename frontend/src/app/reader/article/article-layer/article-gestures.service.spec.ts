import { ElementRef, signal } from '@angular/core';
import { TestBed, fakeAsync, tick } from '@angular/core/testing';
import { ArticleGestures } from './article-gestures.service';
import {
  fireResizeOf,
  installMockResizeObserver,
} from '../../../../testing/resize-observer-testing';

describe('ArticleGestures', () => {
  let gestures: ArticleGestures;
  let back: jest.Mock;
  let layer: HTMLDivElement;
  const originalResizeObserver = globalThis.ResizeObserver;

  beforeEach(() => {
    installMockResizeObserver();
    layer = document.createElement('div');
    TestBed.configureTestingModule({
      providers: [ArticleGestures, { provide: ElementRef, useValue: new ElementRef(layer) }],
    });
    gestures = TestBed.inject(ArticleGestures);
    back = jest.fn();
    gestures.connect({ fullscreen: signal(true), scroller: signal(undefined), back });
  });

  afterEach(() => {
    globalThis.ResizeObserver = originalResizeObserver;
  });

  function measure(width: number, height: number): void {
    Object.defineProperty(layer, 'offsetWidth', { value: width, configurable: true });
    Object.defineProperty(layer, 'offsetHeight', { value: height, configurable: true });
    fireResizeOf(layer);
  }

  it('leaves a very long article without the slide-out, which iOS ends the page for (#3025)', fakeAsync(() => {
    measure(375, 99_620);

    gestures.slideBack();

    expect(gestures.tooLongToSlide()).toBe(true);
    expect(gestures.snapTransition()).toBe('none');
    tick(0);
    expect(back).toHaveBeenCalledTimes(1);
  }));

  it('still slides an article of ordinary length out', fakeAsync(() => {
    measure(375, 30_000);

    gestures.slideBack();

    expect(gestures.tooLongToSlide()).toBe(false);
    expect(gestures.snapTransition()).toBe('transform 220ms ease-out');
    tick(219);
    expect(back).not.toHaveBeenCalled();
    tick(1);
    expect(back).toHaveBeenCalledTimes(1);
  }));

  it('settles back into place after a slide-out, ready for the next article (#2919)', fakeAsync(() => {
    gestures.slideBack();
    tick(220);
    expect(back).toHaveBeenCalledTimes(1);
    expect(gestures.leaving()).toBe(true);

    gestures.settle();

    expect(gestures.leaving()).toBe(false);
    expect(gestures.swipeTransform()).toBe('none');
    expect(gestures.pullTransform()).toBe('none');
    expect(gestures.snapTransition()).toBe('none');
  }));

  it('cancels a slide-out still under way when it settles', fakeAsync(() => {
    gestures.slideBack();
    gestures.settle();
    tick(220);

    expect(back).not.toHaveBeenCalled();
  }));
});
