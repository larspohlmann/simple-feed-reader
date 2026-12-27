import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';

import { anEntry } from '../../../testing/entry-testing';
import { provideOpenStory } from '../../../testing/open-story-testing';
import { injectIsRisingPost } from './rising-post';

describe('injectIsRisingPost', () => {
  const entry = signal(anEntry({ id: 1 }));
  const isRisingPost = () => TestBed.runInInjectionContext(() => injectIsRisingPost(entry));

  beforeEach(() => entry.set(anEntry({ id: 1 })));

  it('says no where no story page lists the post', () => {
    expect(isRisingPost()()).toBe(false);
  });

  it('asks the open story, also once the row shows another post', () => {
    const newest = anEntry({ id: 2 });
    TestBed.configureTestingModule({
      providers: [provideOpenStory((asked) => asked === newest)],
    });
    const rising = isRisingPost();
    expect(rising()).toBe(false);

    entry.set(newest);

    expect(rising()).toBe(true);
  });
});
