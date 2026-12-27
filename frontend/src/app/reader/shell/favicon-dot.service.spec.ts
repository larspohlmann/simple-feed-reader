import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { NewPosts } from '../state/new-posts';
import { FaviconDot } from './favicon-dot.service';
import { NewPostsWatch } from './new-posts-watch.service';
import {
  provideFeatureCountStubs,
  stubNotificationCount,
} from '../../../testing/feature-count-testing';

const PLAIN_HREFS = ['favicon.ico?v=7', 'favicon-32.png?v=7', 'favicon.svg?v=7'];
const NOTIFICATION_HREFS = [
  'favicon-unseen-32.png?v=1',
  'favicon-unseen-32.png?v=1',
  'favicon-unseen.svg?v=1',
];
const NEW_POSTS_HREFS = [
  'favicon-new-posts-32.png?v=1',
  'favicon-new-posts-32.png?v=1',
  'favicon-new-posts.svg?v=1',
];

describe('FaviconDot', () => {
  const pending = signal<NewPosts | null>(null);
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
    pending.set(null);
    TestBed.configureTestingModule({
      providers: [
        FaviconDot,
        provideFeatureCountStubs({ notifications }),
        { provide: NewPostsWatch, useValue: { pending } },
      ],
    });
    TestBed.inject(FaviconDot);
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

    expect(iconHrefs()).toEqual(NOTIFICATION_HREFS);
  });

  it('shows the new posts icons while new posts wait in the list (#3299)', () => {
    pending.set({ count: 2, more: false });
    TestBed.tick();
    expect(iconHrefs()).toEqual(NEW_POSTS_HREFS);

    pending.set(null);
    TestBed.tick();
    expect(iconHrefs()).toEqual(PLAIN_HREFS);
  });

  it('shows an unseen notification ahead of waiting posts', () => {
    pending.set({ count: 2, more: false });
    setUnseen(1);
    TestBed.tick();
    expect(iconHrefs()).toEqual(NOTIFICATION_HREFS);

    setUnseen(0);
    TestBed.tick();
    expect(iconHrefs()).toEqual(NEW_POSTS_HREFS);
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
