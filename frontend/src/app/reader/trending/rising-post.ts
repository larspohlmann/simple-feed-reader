import { Signal, computed, inject } from '@angular/core';

import { EntryDto } from '../models';
import { OpenStory } from '../state/open-story';

/** Whether the post came with the rise of the story whose page lists it (#3306); no outside such a page. */
export function injectIsRisingPost(entry: Signal<EntryDto>): Signal<boolean> {
  const openStory = inject(OpenStory, { optional: true });
  return computed(() => openStory?.isOfTheRise(entry()) ?? false);
}
