import { ElementRef, signal } from '@angular/core';
import { TestBed, fakeAsync, tick } from '@angular/core/testing';
import { ArticleGestures } from './article-gestures.service';

describe('ArticleGestures', () => {
  it('settles back into place after a slide-out, ready for the next article (#2919)', fakeAsync(() => {
    TestBed.configureTestingModule({
      providers: [
        ArticleGestures,
        { provide: ElementRef, useValue: new ElementRef(document.createElement('div')) },
      ],
    });
    const gestures = TestBed.inject(ArticleGestures);
    const back = jest.fn();
    gestures.connect({ fullscreen: signal(true), scroller: signal(undefined), back });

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
    TestBed.configureTestingModule({
      providers: [
        ArticleGestures,
        { provide: ElementRef, useValue: new ElementRef(document.createElement('div')) },
      ],
    });
    const gestures = TestBed.inject(ArticleGestures);
    const back = jest.fn();
    gestures.connect({ fullscreen: signal(true), scroller: signal(undefined), back });

    gestures.slideBack();
    gestures.settle();
    tick(220);

    expect(back).not.toHaveBeenCalled();
  }));
});
