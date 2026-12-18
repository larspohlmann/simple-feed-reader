import { WATCH_URL, WIDGET_URL } from '../../../testing/embed-media-testing';
import { FakeAudio } from '../../../testing/fake-audio-element';
import { AudioDeck } from './audio-deck';
import { PlaybackEvent, PlaybackSlot } from './playback/playback-element';
import { PlaybackKind } from './playback/playback-kind';
import { PlaybackSlotFactory } from './playback/playback-slots';

const EPISODE_URL = 'https://x.test/ep.mp3';
const NEXT_EPISODE_URL = 'https://x.test/next.mp3';
const OTHER_WATCH_URL = 'https://www.youtube.com/watch?v=9bZkp7q19f0';
const DURATION = 3600;

interface RecordedSlot extends PlaybackSlot {
  readonly kind: PlaybackKind;
  readonly element: FakeAudio;
  disposed: boolean;
}

function recordingSlots(): { created: RecordedSlot[]; createSlot: PlaybackSlotFactory } {
  const created: RecordedSlot[] = [];
  const createSlot: PlaybackSlotFactory = (kind) => {
    const slot: RecordedSlot = {
      kind,
      element: new FakeAudio(),
      disposed: false,
      dispose: () => {
        slot.disposed = true;
      },
    };
    created.push(slot);
    return slot;
  };
  return { created, createSlot };
}

function kindsOf(slots: RecordedSlot[]): PlaybackKind[] {
  return slots.map((slot) => slot.kind);
}

describe('AudioDeck', () => {
  let created: RecordedSlot[];
  let heard: PlaybackEvent[];
  let deck: AudioDeck;

  beforeEach(() => {
    heard = [];
  });

  function make(): AudioDeck {
    const slots = recordingSlots();
    created = slots.created;
    deck = new AudioDeck(slots.createSlot, {
      progress: () => heard.push('progress'),
      timeupdate: () => heard.push('timeupdate'),
      loadedmetadata: () => heard.push('loadedmetadata'),
      durationchange: () => heard.push('durationchange'),
      play: () => heard.push('play'),
      playing: () => heard.push('playing'),
      pause: () => heard.push('pause'),
      ended: () => heard.push('ended'),
      error: () => heard.push('error'),
      blocked: () => heard.push('blocked'),
    });
    return deck;
  }

  function cacheNext(url: string): void {
    deck.cacheNearTheEnd(url, DURATION, DURATION);
  }

  it('starts with two file slots, both preloading', () => {
    make();

    expect(kindsOf(created)).toEqual(['file', 'file']);
    expect(deck.element).toBe(created[0].element);
    expect(created.map((slot) => slot.element.preload)).toEqual(['auto', 'auto']);
  });

  it('loads a file url into the playing file slot', () => {
    make();

    expect(deck.load(EPISODE_URL)).toBe(false);

    expect(created[0].element.src).toBe(EPISODE_URL);
    expect(created).toHaveLength(2);
  });

  describe('a track of another kind', () => {
    it('holds a youtube slot beside the file slots', () => {
      make();

      expect(deck.load(WATCH_URL)).toBe(false);

      expect(kindsOf(created)).toEqual(['file', 'file', 'youtube']);
      expect(created.some((slot) => slot.disposed)).toBe(false);
      expect(deck.element).toBe(created[2].element);
      expect(created[2].element.src).toBe(WATCH_URL);
      expect(created[2].element.preload).toBe('auto');
    });

    it('pauses the file slot it leaves for a frame', () => {
      make();
      deck.load(EPISODE_URL);
      created[0].element.paused = false;

      deck.load(WATCH_URL);

      expect(created[0].element.paused).toBe(true);
    });

    it('reuses the youtube slot for the next video', () => {
      make();
      deck.load(WATCH_URL);

      deck.load(OTHER_WATCH_URL);

      expect(created).toHaveLength(3);
      expect(deck.element).toBe(created[2].element);
      expect(created[2].element.src).toBe(OTHER_WATCH_URL);
    });

    it('keeps the youtube slot across a file in between', () => {
      make();
      deck.load(WATCH_URL);
      created[2].element.paused = false;

      deck.load(EPISODE_URL);
      expect(created[2].element.paused).toBe(true);
      deck.load(OTHER_WATCH_URL);

      expect(created).toHaveLength(3);
      expect(created.some((slot) => slot.disposed)).toBe(false);
      expect(deck.element).toBe(created[2].element);
      expect(created[2].element.src).toBe(OTHER_WATCH_URL);
    });

    it('holds one slot per frame kind', () => {
      make();
      deck.load(WATCH_URL);
      deck.load(WIDGET_URL);

      deck.load(OTHER_WATCH_URL);

      expect(kindsOf(created)).toEqual(['file', 'file', 'youtube', 'soundcloud']);
      expect(deck.element).toBe(created[2].element);
    });

    it('plays the slot held later at the current rate', () => {
      make();
      deck.setRate(1.5);

      deck.load(WATCH_URL);

      expect(created[2].element.playbackRate).toBe(1.5);
      expect(created[2].element.defaultPlaybackRate).toBe(1.5);
    });

    it('hears the slot held later', () => {
      make();
      deck.load(WATCH_URL);

      created[2].element.fire('timeupdate');

      expect(heard).toEqual(['timeupdate']);
    });

    it('hears only the current slot', () => {
      make();
      deck.load(WATCH_URL);
      deck.load(EPISODE_URL);

      created[2].element.fire('timeupdate');

      expect(heard).toEqual([]);
    });

    it('does not hear the slot it leaves pausing at once', () => {
      make();
      deck.load(WATCH_URL);

      deck.load(EPISODE_URL);

      expect(created[2].element.pause).toHaveBeenCalled();
      expect(heard).toEqual([]);
    });

    it('caches nothing for a frame url', () => {
      make();
      deck.load(EPISODE_URL);

      cacheNext(WATCH_URL);

      expect(created).toHaveLength(2);
      expect(created[1].element.src).toBe('');
    });

    it('still swaps into a cached file after a frame', () => {
      make();
      deck.load(WATCH_URL);
      cacheNext(EPISODE_URL);

      expect(deck.load(EPISODE_URL)).toBe(true);

      expect(deck.element).toBe(created[1].element);
      expect(created[2].disposed).toBe(false);
    });

    it('leaves a frame slot alone when the file standby takes over from a file', () => {
      make();
      deck.load(WATCH_URL);
      deck.load(EPISODE_URL);
      created[2].element.paused = false;
      cacheNext(NEXT_EPISODE_URL);

      expect(deck.load(NEXT_EPISODE_URL)).toBe(true);

      expect(created[2].element.paused).toBe(false);
    });
  });

  it('caches nothing while the playing track is far from its end', () => {
    make();
    deck.load(EPISODE_URL);

    deck.cacheNearTheEnd(NEXT_EPISODE_URL, DURATION, 600);

    expect(created[1].element.src).toBe('');
  });

  it('hears only the playing slot', () => {
    make();

    created[1].element.fire('play');
    created[0].element.fire('play');

    expect(heard).toEqual(['play']);
  });

  it('stops hearing a slot that moved to standby', () => {
    make();
    deck.load(EPISODE_URL);
    cacheNext(NEXT_EPISODE_URL);
    deck.load(NEXT_EPISODE_URL);

    created[0].element.fire('timeupdate');
    created[1].element.fire('timeupdate');

    expect(heard).toEqual(['timeupdate']);
    expect(deck.element).toBe(created[1].element);
  });

  describe('release', () => {
    it('disposes the standby slot and holds a fresh file slot', () => {
      make();
      deck.load(EPISODE_URL);

      deck.release();

      expect(created[1].disposed).toBe(true);
      expect(created[0].disposed).toBe(false);
      expect(kindsOf(created)).toEqual(['file', 'file', 'file']);
      expect(created[2].element.preload).toBe('auto');
    });

    it('pauses a frame left playing and points the deck at a file slot', () => {
      make();
      deck.load(WATCH_URL);
      created[2].element.paused = false;

      deck.release();

      expect(created[2].element.paused).toBe(true);
      expect(created[2].disposed).toBe(false);
      expect(deck.element).toBe(created[0].element);
    });

    it('keeps the frame slots and forgets their urls', () => {
      make();
      deck.load(WATCH_URL);
      deck.release();

      expect(deck.load(WATCH_URL)).toBe(false);

      expect(created[2].disposed).toBe(false);
      expect(deck.element).toBe(created[2].element);
      expect(kindsOf(created)).toEqual(['file', 'file', 'youtube', 'file']);
    });

    it('forgets the released urls, so the same track loads afresh', () => {
      make();
      deck.load(EPISODE_URL);
      cacheNext(NEXT_EPISODE_URL);
      deck.release();

      expect(deck.load(NEXT_EPISODE_URL)).toBe(false);
      expect(created[0].element.src).toBe(NEXT_EPISODE_URL);
    });

    it('plays the fresh slot at the current rate', () => {
      make();
      deck.setRate(2);

      deck.release();

      expect(created[2].element.playbackRate).toBe(2);
    });
  });

  it('sets the rate on every slot, frame slots and the default rate too', () => {
    make();
    deck.load(WATCH_URL);

    deck.setRate(1.25);

    for (const slot of created) {
      expect(slot.element.playbackRate).toBe(1.25);
      expect(slot.element.defaultPlaybackRate).toBe(1.25);
    }
  });
});
