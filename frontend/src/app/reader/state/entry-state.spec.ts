import { anEntry, anEntryState } from '../../../testing/entry-testing';
import { EntryDto, EntryStoryDto } from '../models';
import { withAdoptedState } from './entry-state';

describe('withAdoptedState', () => {
  const adoptStory = (entry: EntryDto, story: EntryStoryDto | null) =>
    withAdoptedState(entry, anEntryState({ story }), () => false);

  describe('story (#3205)', () => {
    const inStory = anEntry({ savedSearches: [], story: { id: 7, entryCount: 12 } });

    it('takes a changed entry count', () => {
      expect(adoptStory(inStory, { id: 7, entryCount: 13 }).story).toEqual({
        id: 7,
        entryCount: 13,
      });
    });

    it('hands back the same entry for an equal story', () => {
      expect(adoptStory(inStory, { id: 7, entryCount: 12 })).toBe(inStory);
    });

    it('takes a story over an offline copy stored before entries carried one', () => {
      const stored = { ...inStory, story: undefined } as unknown as EntryDto;

      expect(adoptStory(stored, { id: 7, entryCount: 12 }).story).toEqual({
        id: 7,
        entryCount: 12,
      });
    });
  });
});
