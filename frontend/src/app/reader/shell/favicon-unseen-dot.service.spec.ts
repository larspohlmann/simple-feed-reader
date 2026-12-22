import { TestBed } from '@angular/core/testing';
import { FaviconUnseenDot } from './favicon-unseen-dot.service';
import {
  provideFeatureCountStubs,
  stubNotificationCount,
} from '../../../testing/feature-count-testing';

const PLAIN_HREFS = ['favicon.ico?v=7', 'favicon-32.png?v=7', 'favicon.svg?v=7'];

describe('FaviconUnseenDot', () => {
  let notifications: ReturnType<typeof stubNotificationCount>;

  function setUnseen(unseenCount: number): void {
    notifications.counts.set(new Map([['bluesky', unseenCount]]));
  }

  function iconHrefs(): (string | null)[] {
    return Array.from(document.head.querySelectorAll('link[rel="icon"]')).map((link) =>
      link.getAttribute('href'),
    );
  }

  beforeEach(() => {
    document.head.insertAdjacentHTML(
      'beforeend',
      '<link rel="icon" type="image/x-icon" href="favicon.ico?v=7" />' +
        '<link rel="icon" type="image/png" sizes="32x32" href="favicon-32.png?v=7" />' +
        '<link rel="icon" type="image/svg+xml" href="favicon.svg?v=7" />',
    );
    notifications = stubNotificationCount();
    TestBed.configureTestingModule({
      providers: [FaviconUnseenDot, provideFeatureCountStubs({ notifications })],
    });
    TestBed.inject(FaviconUnseenDot);
  });

  afterEach(() => {
    document.head.querySelectorAll('link[rel="icon"]').forEach((link) => link.remove());
  });

  it('leaves the icons alone while nothing is unseen', () => {
    TestBed.tick();

    expect(iconHrefs()).toEqual(PLAIN_HREFS);
  });

  it('shows the badged icons while a notification is unseen', () => {
    setUnseen(2);
    TestBed.tick();

    expect(iconHrefs()).toEqual([
      'favicon-unseen-32.png?v=1',
      'favicon-unseen-32.png?v=1',
      'favicon-unseen.svg?v=1',
    ]);
  });

  it('restores the plain icons once everything is seen', () => {
    setUnseen(2);
    TestBed.tick();
    setUnseen(0);
    TestBed.tick();

    expect(iconHrefs()).toEqual(PLAIN_HREFS);
  });

  it('restores the plain icons when the reader goes away', () => {
    setUnseen(2);
    TestBed.tick();
    TestBed.resetTestingModule();

    expect(iconHrefs()).toEqual(PLAIN_HREFS);
  });
});
