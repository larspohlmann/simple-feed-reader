import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { ArticleSettle, SETTLE_CAP_MS } from './article-settle';

const VIEWPORT_HEIGHT = 800;

const IMAGE_HEIGHT = 200;

function anImage(parts: { top: number; complete: boolean }): HTMLImageElement {
  const image = document.createElement('img');
  Object.defineProperty(image, 'complete', { value: parts.complete });
  jest
    .spyOn(image, 'getBoundingClientRect')
    .mockReturnValue({ top: parts.top, bottom: parts.top + IMAGE_HEIGHT } as DOMRect);
  return image;
}

describe('ArticleSettle', () => {
  const loading = signal(true);
  const expectsBody = signal(true);
  const region = signal<HTMLElement | undefined>(undefined);
  const partsPending = signal(false);
  const key = signal('entry:1');
  let host: HTMLDivElement;
  let settle: ArticleSettle;

  beforeEach(() => {
    jest.useFakeTimers();
    Object.defineProperty(window, 'innerHeight', { value: VIEWPORT_HEIGHT, configurable: true });
    host = document.createElement('div');
    document.body.appendChild(host);
    loading.set(true);
    expectsBody.set(true);
    region.set(host);
    partsPending.set(false);
    key.set('entry:1');
    settle = TestBed.runInInjectionContext(
      () => new ArticleSettle({ key, loading, expectsBody, region, partsPending }),
    );
    TestBed.tick();
  });

  afterEach(() => {
    host.remove();
    jest.useRealTimers();
  });

  function finishLoading(): void {
    loading.set(false);
    TestBed.tick();
  }

  it('is not settled while loading', () => {
    expect(settle.settled()).toBe(false);
  });

  it('settles a page without a body once loading ends', () => {
    expectsBody.set(false);
    TestBed.tick();
    expect(settle.settled()).toBe(false);

    finishLoading();

    expect(settle.settled()).toBe(true);
  });

  it('waits for the decoration of a body', () => {
    finishLoading();
    expect(settle.settled()).toBe(false);

    settle.markDecorated();

    expect(settle.settled()).toBe(true);
  });

  it('waits for an incomplete image on the first screen', () => {
    const image = anImage({ top: 100, complete: false });
    host.appendChild(image);
    finishLoading();

    settle.markDecorated();
    expect(settle.settled()).toBe(false);

    image.dispatchEvent(new Event('load'));
    expect(settle.settled()).toBe(true);
  });

  it('settles on a failed first-screen image', () => {
    const image = anImage({ top: 100, complete: false });
    host.appendChild(image);
    finishLoading();

    settle.markDecorated();
    image.dispatchEvent(new Event('error'));

    expect(settle.settled()).toBe(true);
  });

  it('waits for every pending image on the first screen', () => {
    const first = anImage({ top: 100, complete: false });
    const second = anImage({ top: 400, complete: false });
    host.append(first, second);
    finishLoading();
    settle.markDecorated();

    first.dispatchEvent(new Event('load'));
    expect(settle.settled()).toBe(false);

    second.dispatchEvent(new Event('load'));
    expect(settle.settled()).toBe(true);
  });

  it('does not wait for an image below the first screen', () => {
    host.appendChild(anImage({ top: 900, complete: false }));
    finishLoading();

    settle.markDecorated();

    expect(settle.settled()).toBe(true);
  });

  it('does not wait for an image above a restored scroll position', () => {
    host.appendChild(anImage({ top: -IMAGE_HEIGHT - 100, complete: false }));
    finishLoading();

    settle.markDecorated();

    expect(settle.settled()).toBe(true);
  });

  it('settles at the cap whatever is still loading', () => {
    finishLoading();

    jest.advanceTimersByTime(SETTLE_CAP_MS - 1);
    expect(settle.settled()).toBe(false);

    jest.advanceTimersByTime(1);
    expect(settle.settled()).toBe(true);
  });

  it('goes back to placeholders when a reload starts', () => {
    finishLoading();
    settle.markDecorated();
    expect(settle.settled()).toBe(true);

    loading.set(true);
    TestBed.tick();

    expect(settle.settled()).toBe(false);
  });

  it('goes back to placeholders when another article shows without a load', () => {
    finishLoading();
    settle.markDecorated();

    key.set('entry:2');
    TestBed.tick();
    expect(settle.settled()).toBe(false);

    settle.markDecorated();
    expect(settle.settled()).toBe(true);
  });

  it('ignores a decoration from before the reload', () => {
    finishLoading();
    loading.set(true);
    TestBed.tick();

    settle.markDecorated();
    expect(settle.settled()).toBe(false);

    jest.advanceTimersByTime(SETTLE_CAP_MS);
    expect(settle.settled()).toBe(false);
  });

  it('ignores an image from before the reload', () => {
    const image = anImage({ top: 100, complete: false });
    host.appendChild(image);
    finishLoading();
    settle.markDecorated();

    loading.set(true);
    TestBed.tick();
    finishLoading();
    image.dispatchEvent(new Event('load'));

    expect(settle.settled()).toBe(false);
  });

  it('stays settled when the body re-decorates without a load', () => {
    finishLoading();
    settle.markDecorated();
    host.appendChild(anImage({ top: 100, complete: false }));

    settle.markDecorated();

    expect(settle.settled()).toBe(true);
  });

  it('holds a ready page while the view’s other parts are pending', () => {
    partsPending.set(true);
    finishLoading();
    settle.markDecorated();
    expect(settle.settled()).toBe(false);

    partsPending.set(false);
    TestBed.tick();

    expect(settle.settled()).toBe(true);
  });

  it('does not settle when the parts arrive before the page is ready', () => {
    partsPending.set(true);
    finishLoading();

    partsPending.set(false);
    TestBed.tick();

    expect(settle.settled()).toBe(false);
  });

  it('settles at the cap while the view’s other parts are still pending', () => {
    partsPending.set(true);
    finishLoading();
    settle.markDecorated();

    jest.advanceTimersByTime(SETTLE_CAP_MS);

    expect(settle.settled()).toBe(true);
  });
});
