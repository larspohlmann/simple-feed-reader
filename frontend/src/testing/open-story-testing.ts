import { Provider } from '@angular/core';

import { OpenStory } from '../app/reader/state/open-story';

/** An open story that says of every post whether it belongs to the rise. */
export function provideOpenStory(isOfTheRise: OpenStory['isOfTheRise']): Provider {
  return { provide: OpenStory, useValue: { isOfTheRise } };
}
