import { Provider } from '@angular/core';

import { OpenStory } from '../app/reader/state/open-story';

export function provideOpenStory(isOfTheRise: OpenStory['isOfTheRise']): Provider {
  return { provide: OpenStory, useValue: { isOfTheRise } };
}
