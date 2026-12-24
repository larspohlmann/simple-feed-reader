import { ElementRef, signal } from '@angular/core';
import { TestBed, fakeAsync, tick } from '@angular/core/testing';
import { LayoutService } from '../../layout.service';
import { ArticleGestures } from './article-gestures.service';
import { installMockResizeObserver, resizeTo } from '../../../../testing/resize-observer-testing';

describe('ArticleGestures', () => {
  let gestures: ArticleGestures;
  let back: jest.Mock;
  let layer: HTMLDivElement;
  const isCoarse = signal(true);
  const originalResizeObserver = globalThis.ResizeObserver;

  beforeEach(() => {
    installMockResizeObserver();
    isCoarse.set(true);
    layer = document.createElement('div');
    Object.defineProperty(layer, 'offsetWidth', { value: 375 });
    TestBed.configureTestingModule({
      providers: [
        ArticleGestures,
        { provide: ElementRef, useValue: new ElementRef(layer) },
        { provide: LayoutService, useValue: { isCoarse } },
      ],
    });
    gestures = TestBed.inject(ArticleGestures);
    back = jest.fn();
    gestures.connect({ fullscreen: signal(true), scroller: signal(undefined), back });
  });

  afterEach(() => {
    globalThis.ResizeObserver = originalResizeObserver;
  });

  it('leaves a very long article without the slide-out, which iOS ends the page for (#3025)', fakeAsync(() => {
    resizeTo(layer, 99_620);

    gestures.slideBack();

    expect(gestures.snapTransition()).toBe('none');
    tick(0);
    expect(back).toHaveBeenCalledTimes(1);
  }));

  it('slides a very long article out where the pointer is not touch (#3216)', fakeAsync(() => {
    isCoarse.set(false);
    resizeTo(layer, 99_620);

    gestures.slideBack();

    expect(gestures.tooLongToSlide()).toBe(false);
    expect(gestures.snapTransition()).toBe('transform 220ms ease-out');
    tick(219);
    expect(back).not.toHaveBeenCalled();
    tick(1);
    expect(back).toHaveBeenCalledTimes(1);
  }));

  it('still slides an article of ordinary length out', fakeAsync(() => {
    resizeTo(layer, 30_000);

    gestures.slideBack();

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
