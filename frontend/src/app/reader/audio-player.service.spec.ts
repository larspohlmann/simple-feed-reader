import { TestBed } from '@angular/core/testing';
import {
  AUDIO_ELEMENT_FACTORY,
  AudioPlayerService,
  AudioTrack,
  FRAME_PLAYBACK_FACTORY,
  RESTART_THRESHOLD_SECONDS,
} from './audio-player.service';
import { chaptersOnly } from './audio/audio-track';
import { PRECACHE_LEAD_SECONDS } from './audio/audio-deck';
import type { FramePlayback } from './audio/playback/frame-playback';
import type { FrameKind } from './audio/playback/playback-kind';
import { PlaylistStore } from './audio/playlist.store';
import { ListenPositions } from './audio/listen-positions';
import { TokenStore } from '../core/auth/token.store';
import { provideAccountIdentity } from '../../testing/account-identity-testing';
import { FakeAudio } from '../../testing/fake-audio-element';
import { installFakeMediaSession } from '../../testing/fake-media-session';
import { timeRanges } from '../../testing/time-ranges-testing';
import type { ChapterDto } from './models';

const SRC_NOT_SUPPORTED = 4;
const NETWORK = 2;

/** A provider frame driven like an element; the service sees only the `PlaybackElement` slice. */
class FakeFramePlayback extends FakeAudio {
  dispose = jest.fn();
}

function track(overrides: Partial<AudioTrack> = {}): AudioTrack {
  return {
    url: 'https://x.test/ep.mp3',
    title: 'Episode 1',
    faviconUrl: null,
    imageUrl: null,
    durationInSeconds: 120,
    ...overrides,
  };
}

/** The element playing when the service starts, and the standby one caching the next track. */
let audio: FakeAudio;
let standby: FakeAudio;
/** Every audio element made so far, and every provider frame with the kind it was asked for. */
let audios: FakeAudio[];
let frames: FakeFramePlayback[];
let frameKinds: FrameKind[];

function make(): AudioPlayerService {
  audios = [];
  frames = [];
  frameKinds = [];
  TestBed.resetTestingModule();
  TestBed.configureTestingModule({
    providers: [
      provideAccountIdentity(),
      {
        provide: AUDIO_ELEMENT_FACTORY,
        useValue: () => {
          const element = new FakeAudio();
          audios.push(element);
          return element as unknown as HTMLAudioElement;
        },
      },
      {
        provide: FRAME_PLAYBACK_FACTORY,
        useValue: (kind: FrameKind) => {
          const playback = new FakeFramePlayback();
          frameKinds.push(kind);
          frames.push(playback);
          return playback as unknown as FramePlayback;
        },
      },
    ],
  });
  const service = TestBed.inject(AudioPlayerService);
  [audio, standby] = audios;
  return service;
}

describe('AudioPlayerService', () => {
  beforeEach(() => localStorage.clear());

  it('plays the current track from a chapter', () => {
    const service = make();
    service.play(track());
    audio.duration = 600;
    audio.readyState = HTMLMediaElement.HAVE_METADATA;
    audio.fire('loadedmetadata');

    service.playFrom(track(), 300);

    expect(audio.currentTime).toBe(300);
    expect(service.position()).toBe(300);
    expect(audio.play).toHaveBeenCalled();
  });

  describe('a start the browser refuses without a press (#3019)', () => {
    const VIDEO = track({ url: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ' });

    function blockedVideo(): AudioPlayerService {
      const service = make();
      service.play(VIDEO);
      frames[0].fire('pause');
      frames[0].fire('blocked');
      return service;
    }

    it('asks for a press until the track plays', () => {
      const service = blockedVideo();

      expect(service.playing()).toBe(false);
      expect(service.needsPress()).toBe(true);

      service.toggle();

      expect(service.needsPress()).toBe(false);
    });

    it('asks no more once another track is loaded or the player closes', () => {
      const switched = blockedVideo();
      switched.play(track());
      expect(switched.needsPress()).toBe(false);

      const closed = blockedVideo();
      closed.stop();
      expect(closed.needsPress()).toBe(false);
    });

    it('asks for none after a pause of the listener', () => {
      const service = make();
      service.play(VIDEO);

      service.toggle();

      expect(service.needsPress()).toBe(false);
    });

    it.each([
      ['NotAllowedError', true],
      ['AbortError', false],
    ])('reads a refused audio file: %s asks for a press: %s', async (name, expected) => {
      const service = make();
      audio.play.mockReturnValue(Promise.reject(new DOMException('', name)));

      service.play(track());
      await Promise.resolve();
      await Promise.resolve();

      expect(service.needsPress()).toBe(expected);
    });
  });

  it('starts a restored track at a chapter once its metadata tells its length', () => {
    localStorage.setItem(
      'sfr.audio',
      JSON.stringify({ track: track({ durationInSeconds: null }), position: 0 }),
    );
    const service = make();

    service.playFrom(track({ durationInSeconds: null }), 300);
    expect(audio.currentTime).toBe(0);
    audio.duration = 600;
    audio.readyState = HTMLMediaElement.HAVE_METADATA;
    audio.fire('loadedmetadata');

    expect(audio.currentTime).toBe(300);
    expect(service.position()).toBe(300);
  });

  it('drops a chapter start still waiting for metadata when another track takes over', () => {
    const service = make();
    service.play(track({ durationInSeconds: null }));
    service.playFrom(track({ durationInSeconds: null }), 300);

    service.play(track({ url: 'https://x.test/other.mp3', durationInSeconds: null }));
    audio.duration = 600;
    audio.readyState = HTMLMediaElement.HAVE_METADATA;
    audio.fire('loadedmetadata');

    expect(audio.currentTime).toBe(0);
    expect(service.position()).toBe(0);
  });

  it('starts at a chapter tapped after a dropped connection, not where it stopped', () => {
    const service = make();
    service.play(track());
    audio.duration = 3600;
    audio.fire('loadedmetadata');
    audio.currentTime = 600;
    audio.fire('timeupdate');
    audio.fail(NETWORK);

    service.playFrom(track(), 1500);
    expect(audio.load).toHaveBeenCalled();
    audio.fire('loadedmetadata');

    expect(audio.currentTime).toBe(1500);
    expect(service.position()).toBe(1500);
  });

  it('loads another track first and starts it at the chapter once its length is known', () => {
    const service = make();
    service.play(track({ url: 'https://x.test/other.mp3' }));

    service.playFrom(track({ url: 'https://x.test/ep.mp3', durationInSeconds: 600 }), 300);
    expect(service.current()?.url).toBe('https://x.test/ep.mp3');
    audio.duration = 600;
    audio.fire('loadedmetadata');

    expect(audio.currentTime).toBe(300);
    expect(service.playing()).toBe(true);
  });

  it('plays a track: sets it current, seeds the duration, starts the element', () => {
    const service = make();

    service.play(track({ durationInSeconds: 120 }));

    expect(service.current()?.url).toBe('https://x.test/ep.mp3');
    expect(service.duration()).toBe(120);
    expect(audio.play).toHaveBeenCalled();
    expect(service.playing()).toBe(true);
  });

  it('corrects the duration once the element reports its metadata', () => {
    const service = make();
    service.play(track({ durationInSeconds: 120 }));

    audio.duration = 118.5;
    audio.fire('loadedmetadata');

    expect(service.duration()).toBe(118.5);
  });

  it('follows the element position on time updates', () => {
    const service = make();
    service.play(track());

    audio.currentTime = 42;
    audio.fire('timeupdate');

    expect(service.position()).toBe(42);
  });

  it('toggles pause and resume from the current playing state', () => {
    const service = make();
    service.play(track());

    service.toggle();
    expect(audio.pause).toHaveBeenCalled();
    expect(service.playing()).toBe(false);

    service.toggle();
    expect(audio.play).toHaveBeenCalledTimes(2);
    expect(service.playing()).toBe(true);
  });

  it('clamps a seek to the track bounds', () => {
    const service = make();
    service.play(track({ durationInSeconds: 120 }));

    service.seek(999);
    expect(audio.currentTime).toBe(120);
    expect(service.position()).toBe(120);

    service.seek(-5);
    expect(audio.currentTime).toBe(0);
    expect(service.position()).toBe(0);
  });

  it('skips relative to the current position', () => {
    const service = make();
    service.play(track({ durationInSeconds: 120 }));
    audio.currentTime = 40;
    audio.fire('timeupdate');

    service.skip(15);

    expect(service.position()).toBe(55);
  });

  it('stops: clears the track and forgets the saved state', () => {
    const service = make();
    service.play(track());
    audio.currentTime = 30;
    audio.fire('timeupdate');

    service.stop();

    expect(service.current()).toBeNull();
    expect(service.playing()).toBe(false);
    expect(audio.pause).toHaveBeenCalled();
    expect(localStorage.getItem('sfr.audio')).toBeNull();
  });

  it('rehydrates the last track paused at its saved position on construct', () => {
    const first = make();
    first.play(track({ durationInSeconds: 120 }));
    audio.currentTime = 30;
    audio.fire('timeupdate');

    const restored = make();

    expect(restored.current()?.url).toBe('https://x.test/ep.mp3');
    expect(restored.position()).toBe(30);
    expect(restored.playing()).toBe(false);
    expect(audio.play).not.toHaveBeenCalled();
  });

  it('saves the latest position when the page is hidden, past the write throttle', () => {
    const service = make();
    service.play(track());
    audio.currentTime = 12;
    audio.fire('timeupdate');
    audio.currentTime = 18;
    audio.fire('timeupdate');

    window.dispatchEvent(new Event('pagehide'));

    expect(JSON.parse(localStorage.getItem('sfr.audio') ?? '{}').position).toBe(18);
  });

  it('stops and clears when the signed-in identity changes', () => {
    const service = make();
    const tokens = TestBed.inject(TokenStore);
    tokens.set('a-jwt');
    TestBed.tick();
    service.play(track());
    audio.currentTime = 30;
    audio.fire('timeupdate');

    tokens.clear();
    TestBed.tick();

    expect(service.current()).toBeNull();
    expect(localStorage.getItem('sfr.audio')).toBeNull();
  });

  describe('as a playlist', () => {
    // Hour-long, so the next track stays outside the pre-cache lead and one element plays throughout.
    const hour = { durationInSeconds: 3600 };
    const one = track({ url: 'https://x.test/1.mp3', title: 'One', ...hour });
    const two = track({ url: 'https://x.test/2.mp3', title: 'Two', ...hour });
    const three = track({ url: 'https://x.test/3.mp3', title: 'Three', ...hour });

    function titles(service: AudioPlayerService): string[] {
      return service.tracks().map((queued) => queued.title);
    }

    function at(seconds: number): void {
      audio.currentTime = seconds;
      audio.fire('timeupdate');
    }

    it('adds without interrupting what plays', () => {
      const service = make();
      service.play(one);
      audio.play.mockClear();

      service.enqueue(two);
      service.enqueue(three);

      expect(titles(service)).toEqual(['One', 'Two', 'Three']);
      expect(service.current()).toBe(one);
      expect(audio.src).toBe(one.url);
      expect(audio.play).not.toHaveBeenCalled();
      expect(service.isQueued(two.url)).toBe(true);
    });

    it('loads the first added track paused into an empty player', () => {
      const service = make();

      service.enqueue(one);

      expect(service.current()).toBe(one);
      expect(audio.src).toBe(one.url);
      expect(audio.play).not.toHaveBeenCalled();
      expect(service.playing()).toBe(false);
    });

    it('plays a listened track next to the current one and keeps the queue', () => {
      const service = make();
      service.play(one);
      service.enqueue(two);

      service.play(three);

      expect(titles(service)).toEqual(['One', 'Three', 'Two']);
      expect(service.current()).toBe(three);
      expect(audio.src).toBe(three.url);
      expect(service.playing()).toBe(true);
    });

    it('advances to the next track when one ends, and stops after the last', () => {
      const service = make();
      service.play(one);
      service.enqueue(two);

      audio.fire('ended');
      expect(service.current()).toBe(two);
      expect(audio.src).toBe(two.url);
      expect(service.playing()).toBe(true);

      audio.pause();
      audio.fire('ended');
      expect(service.current()).toBe(two);
      expect(service.playing()).toBe(false);
    });

    it('plays the reordered order', () => {
      const service = make();
      service.play(one);
      service.enqueue(two);
      service.enqueue(three);

      service.move(2, 1);
      audio.fire('ended');

      expect(titles(service)).toEqual(['One', 'Three', 'Two']);
      expect(service.current()).toBe(three);
    });

    it('steps with next and previous', () => {
      const service = make();
      service.play(one);
      service.enqueue(two);

      service.next();
      expect(service.current()).toBe(two);
      expect(service.hasNext()).toBe(false);

      service.previous();
      expect(service.current()).toBe(one);
      expect(service.hasPrevious()).toBe(false);
    });

    it('restarts the current track on previous once past the threshold', () => {
      const service = make();
      service.play(one);
      service.enqueue(two);
      service.next();
      at(RESTART_THRESHOLD_SECONDS + 1);

      service.previous();

      expect(service.current()).toBe(two);
      expect(audio.currentTime).toBe(0);
    });

    it('restarts the first track on previous', () => {
      const service = make();
      service.play(one);
      at(1);

      service.previous();

      expect(service.current()).toBe(one);
      expect(audio.currentTime).toBe(0);
    });

    it('skips a dead track while playing', () => {
      const service = make();
      service.play(one);
      service.enqueue(two);

      audio.fail(SRC_NOT_SUPPORTED);

      expect(service.current()).toBe(two);
      expect(audio.src).toBe(two.url);
    });

    it('stops on a dead last track and shows it paused', () => {
      const service = make();
      service.play(one);

      audio.fail(SRC_NOT_SUPPORTED);

      expect(service.current()).toBe(one);
      expect(service.playing()).toBe(false);
    });

    it('waits on a dead track loaded paused, and skips it once play is pressed', () => {
      const service = make();
      service.enqueue(one);
      service.enqueue(two);
      audio.fail(SRC_NOT_SUPPORTED);
      expect(service.current()).toBe(one);

      service.toggle();

      expect(service.current()).toBe(two);
      expect(audio.src).toBe(two.url);
      expect(service.playing()).toBe(true);
    });

    it('pauses on a dropped connection, keeping the place, and reloads it on play', () => {
      const service = make();
      service.play(one);
      service.enqueue(two);
      at(600);

      audio.fail(NETWORK);

      expect(service.current()).toBe(one);
      expect(service.playing()).toBe(false);
      expect(JSON.parse(localStorage.getItem('sfr.audio') ?? '{}').position).toBe(600);

      audio.play.mockClear();
      service.toggle();
      expect(audio.load).toHaveBeenCalled();
      expect(audio.play).toHaveBeenCalled();
      audio.duration = 3600;
      audio.fire('loadedmetadata');
      expect(audio.currentTime).toBe(600);
    });

    it('plays a chosen row', () => {
      const service = make();
      service.play(one);
      service.enqueue(two);

      service.playAt(1);

      expect(service.current()).toBe(two);
      expect(service.playing()).toBe(true);
    });

    it('hands a removed playing track over to the next one, still playing', () => {
      const service = make();
      service.play(one);
      service.enqueue(two);
      audio.play.mockClear();

      service.dequeue(one.url);

      expect(audio.play).toHaveBeenCalled();

      expect(titles(service)).toEqual(['Two']);
      expect(audio.src).toBe(two.url);
      expect(service.playing()).toBe(true);
    });

    it('keeps a paused player paused when its track is removed', () => {
      const service = make();
      service.play(one);
      service.enqueue(two);
      service.toggle();
      audio.play.mockClear();

      service.dequeue(one.url);

      expect(service.current()).toBe(two);
      expect(audio.play).not.toHaveBeenCalled();
    });

    it('stops when the last track is removed', () => {
      const service = make();
      service.play(one);

      service.dequeue(one.url);

      expect(service.current()).toBeNull();
      expect(localStorage.getItem('sfr.audio')).toBeNull();
    });

    it('restores the playlist, its current track and position paused', () => {
      const first = make();
      first.play(one);
      first.enqueue(two);
      first.next();
      at(20);
      window.dispatchEvent(new Event('pagehide'));

      const restored = make();

      expect(titles(restored)).toEqual(['One', 'Two']);
      expect(restored.current()?.url).toBe(two.url);
      expect(restored.position()).toBe(20);
      expect(audio.play).not.toHaveBeenCalled();
    });

    it('restores the single track saved before playlists', () => {
      localStorage.setItem('sfr.audio', JSON.stringify({ track: one, position: 9 }));

      const restored = make();

      expect(titles(restored)).toEqual(['One']);
      expect(restored.position()).toBe(9);
    });

    it('binds the OS track controls only while there is a track to step to, and plays nothing after close', () => {
      const { handlers, restore } = installFakeMediaSession();
      try {
        const service = make();
        service.play(one);
        TestBed.tick();
        expect(handlers['nexttrack']).toBeNull();
        expect(handlers['previoustrack']).toBeNull();

        service.enqueue(two);
        TestBed.tick();
        handlers['nexttrack']?.({});
        expect(service.current()).toBe(two);
        TestBed.tick();
        expect(handlers['nexttrack']).toBeNull();
        handlers['previoustrack']?.({});
        expect(service.current()).toBe(one);

        service.stop();
        audio.play.mockClear();
        handlers['play']?.({});
        expect(audio.play).not.toHaveBeenCalled();
      } finally {
        restore();
      }
    });
  });

  describe('chapters', () => {
    const chapters: ChapterDto[] = [
      { startSeconds: 0, title: 'Intro' },
      { startSeconds: 60, title: 'Main' },
      { startSeconds: 180, title: 'Outro' },
    ];
    const chaptered = track({ chapters, durationInSeconds: 300 });

    function at(seconds: number): void {
      audio.currentTime = seconds;
      audio.fire('timeupdate');
    }

    /** Playing the chaptered track with its metadata read, so a seek applies at once. */
    function playingChaptered(): AudioPlayerService {
      const service = make();
      service.play(chaptered);
      audio.duration = 300;
      audio.readyState = HTMLMediaElement.HAVE_METADATA;
      audio.fire('loadedmetadata');
      return service;
    }

    it('knows no chapter on a track without them', () => {
      const service = make();
      service.play(track());
      at(42);

      expect(service.chapters()).toEqual([]);
      expect(service.chapterControls.index()).toBe(-1);
      expect(service.chapterControls.current()).toBeNull();
      expect(service.chapterControls.progress()).toBeNull();
      expect(service.chapterControls.hasPrevious()).toBe(false);
      expect(service.chapterControls.hasNext()).toBe(false);
    });

    it('follows the current chapter as playback moves', () => {
      const service = playingChaptered();

      at(30);
      expect(service.chapterControls.index()).toBe(0);
      expect(service.chapterControls.current()?.title).toBe('Intro');

      at(61);
      expect(service.chapterControls.index()).toBe(1);
      expect(service.chapterControls.current()?.title).toBe('Main');
    });

    it('titles the OS metadata with the current chapter and clears it on stop', () => {
      const { session, restore } = installFakeMediaSession();
      try {
        const service = playingChaptered();
        at(30);
        TestBed.tick();
        expect(session.metadata?.init).toMatchObject({ title: 'Intro', artist: 'Episode 1' });

        at(61);
        TestBed.tick();
        expect(session.metadata?.init.title).toBe('Main');

        service.stop();
        TestBed.tick();
        expect(session.metadata).toBeNull();
      } finally {
        restore();
      }
    });

    it('measures the progress through the current chapter', () => {
      const service = playingChaptered();

      at(90);

      expect(service.chapterControls.progress()).toEqual({ fraction: 0.25, secondsLeft: 90 });
    });

    it('has no progress on the last chapter until the metadata tells the length', () => {
      const service = make();
      service.play(track({ chapters, durationInSeconds: null }));
      at(240);
      expect(service.chapterControls.progress()).toBeNull();

      audio.duration = 300;
      audio.fire('loadedmetadata');

      expect(service.chapterControls.progress()).toEqual({ fraction: 0.5, secondsLeft: 60 });
    });

    it('steps to the next chapter until the last one', () => {
      const service = playingChaptered();
      at(30);
      expect(service.chapterControls.hasNext()).toBe(true);

      service.chapterControls.next();
      expect(audio.currentTime).toBe(60);
      expect(service.position()).toBe(60);

      service.chapterControls.next();
      expect(service.position()).toBe(180);
      expect(service.chapterControls.hasNext()).toBe(false);

      service.chapterControls.next();
      expect(service.position()).toBe(180);
    });

    it('restarts the chapter on previous once past the threshold, and steps back within it', () => {
      const service = playingChaptered();
      at(60 + RESTART_THRESHOLD_SECONDS + 1);
      expect(service.chapterControls.hasPrevious()).toBe(true);

      service.chapterControls.previous();
      expect(audio.currentTime).toBe(60);
      expect(service.position()).toBe(60);

      service.chapterControls.previous();
      expect(service.position()).toBe(0);
      expect(service.chapterControls.hasPrevious()).toBe(false);

      service.chapterControls.previous();
      expect(service.position()).toBe(0);
    });

    it('plays a chapter: seeks to its start and resumes a paused player', () => {
      const service = playingChaptered();
      service.toggle();
      expect(service.playing()).toBe(false);

      service.chapterControls.play(2);

      expect(audio.currentTime).toBe(180);
      expect(service.position()).toBe(180);
      expect(service.playing()).toBe(true);
    });

    it('ignores a chapter the track does not have', () => {
      const service = playingChaptered();
      at(30);

      service.chapterControls.play(7);

      expect(service.position()).toBe(30);
    });

    it('plays a chapter of another queued track once its length is known', () => {
      const service = make();
      service.play(track({ url: 'https://x.test/other.mp3', durationInSeconds: 3600 }));
      service.enqueue(track({ chapters, durationInSeconds: null }));

      service.playTrackChapter(1, 1);
      expect(service.current()?.url).toBe('https://x.test/ep.mp3');
      expect(audio.src).toBe('https://x.test/ep.mp3');
      expect(audio.currentTime).toBe(0);
      audio.duration = 300;
      audio.fire('loadedmetadata');

      expect(audio.currentTime).toBe(60);
      expect(service.position()).toBe(60);
      expect(service.playing()).toBe(true);
    });

    it('plays a chapter of the current track through chapterControls.play', () => {
      const service = playingChaptered();
      service.toggle();
      audio.load.mockClear();

      service.playTrackChapter(0, 2);

      expect(audio.load).not.toHaveBeenCalled();
      expect(audio.currentTime).toBe(180);
      expect(service.playing()).toBe(true);
    });

    it('describes a queued track with its details and saves them, without reloading it', () => {
      const service = make();
      service.enqueue(track());
      audio.load.mockClear();

      service.describe('https://x.test/ep.mp3', {
        title: 'Its own',
        durationSeconds: 300,
        chapters,
        artworkUrl: null,
      });

      expect(service.current()?.title).toBe('Its own');
      expect(service.current()?.chapters).toEqual(chapters);
      expect(service.chapters()).toEqual(chapters);
      expect(audio.src).toBe('https://x.test/ep.mp3');
      expect(audio.load).not.toHaveBeenCalled();
      const saved = JSON.parse(localStorage.getItem('sfr.audio') ?? '{}');
      expect(saved.tracks[0].chapters).toEqual(chapters);
      expect(saved.tracks[0].title).toBe('Its own');
    });

    it('shows the length of a current track that had none until described', () => {
      const service = make();
      service.enqueue(track({ durationInSeconds: null }));
      audio.load.mockClear();
      expect(service.duration()).toBe(0);

      service.describe('https://x.test/ep.mp3', {
        title: null,
        durationSeconds: 300,
        chapters: [],
        artworkUrl: null,
      });

      expect(service.duration()).toBe(300);
      expect(audio.load).not.toHaveBeenCalled();
    });

    it('keeps a length the element already reported', () => {
      const service = make();
      service.enqueue(track({ durationInSeconds: null }));
      audio.duration = 290;
      audio.fire('loadedmetadata');

      service.describe('https://x.test/ep.mp3', {
        title: null,
        durationSeconds: 300,
        chapters: [],
        artworkUrl: null,
      });

      expect(service.duration()).toBe(290);
    });

    it('describes a track behind the current one', () => {
      const service = make();
      service.play(track({ url: 'https://x.test/other.mp3' }));
      service.enqueue(track());

      service.describe('https://x.test/ep.mp3', chaptersOnly(chapters));

      expect(service.tracks()[1].chapters).toEqual(chapters);
      expect(service.chapters()).toEqual([]);
    });

    it('leaves the playlist alone for an url that is not queued', () => {
      const service = make();
      service.play(track());
      const tracks = service.tracks();

      service.describe('https://x.test/none.mp3', chaptersOnly(chapters));

      expect(service.tracks()).toBe(tracks);
    });

    it('leaves an empty player stopped for an url that is not queued', () => {
      const service = make();
      const store = TestBed.inject(PlaylistStore);
      const clear = jest.spyOn(store, 'clear');

      service.describe('https://x.test/none.mp3', chaptersOnly(chapters));

      expect(service.current()).toBeNull();
      expect(clear).not.toHaveBeenCalled();
    });
  });

  describe('pre-caching', () => {
    it('asks the element to buffer ahead', () => {
      make();

      expect(audio.preload).toBe('auto');
    });

    it('reports the end of the cached range the playhead is in', () => {
      const service = make();
      service.play(track());
      audio.currentTime = 30;
      audio.buffered = timeRanges([0, 10], [20, 75], [90, 100]);

      audio.fire('progress');

      expect(service.buffered()).toBe(75);
    });

    it('reports nothing ahead when the playhead sits outside every cached range', () => {
      const service = make();
      service.play(track());
      audio.currentTime = 50;
      audio.buffered = timeRanges([0, 10]);

      audio.fire('progress');

      expect(service.buffered()).toBe(50);
    });

    describe('the next track', () => {
      const long = (name: string) =>
        track({ url: `https://x.test/${name}.mp3`, title: name, durationInSeconds: 3600 });
      const [first, second, third] = ['first', 'second', 'third'].map(long);

      function playing(...tracks: AudioTrack[]): AudioPlayerService {
        const service = make();
        service.play(tracks[0]);
        for (const queued of tracks.slice(1)) service.enqueue(queued);
        return service;
      }

      function progressAt(seconds: number, cachedTo = seconds): void {
        audio.currentTime = seconds;
        audio.buffered = timeRanges([0, cachedTo]);
        audio.fire('progress');
      }

      it('waits while the current track is far from its end', () => {
        playing(first, second);

        progressAt(60, 600);

        expect(standby.src).toBe('');
      });

      it('caches once the current track nears its end', () => {
        playing(first, second);

        progressAt(3600 - PRECACHE_LEAD_SECONDS);

        expect(standby.src).toBe(second.url);
        expect(standby.preload).toBe('auto');
      });

      it('caches once the current track is cached to its end', () => {
        playing(first, second);

        progressAt(60, 3600);

        expect(standby.src).toBe(second.url);
      });

      it('caches a track queued after the current one finished loading', () => {
        const service = playing(first);
        progressAt(60, 3600);

        service.enqueue(second);

        expect(standby.src).toBe(second.url);
      });

      it('caches once metadata shows a short track is within the lead', () => {
        const service = make();
        service.enqueue(track({ url: 'https://x.test/a.mp3', durationInSeconds: null }));
        service.enqueue(second);
        expect(standby.src).toBe('');

        audio.duration = 60;
        audio.fire('loadedmetadata');

        expect(standby.src).toBe(second.url);
      });

      it('starts a cached track at a chapter at once, its metadata already read', () => {
        const service = playing(first, second);
        progressAt(3500);
        standby.duration = 3600;
        standby.readyState = HTMLMediaElement.HAVE_METADATA;

        service.playFrom(second, 300);

        expect(service.current()?.url).toBe(second.url);
        expect(standby.currentTime).toBe(300);
        expect(service.position()).toBe(300);
      });

      it('follows a reorder', () => {
        const service = playing(first, second, third);
        progressAt(3500);

        service.move(2, 1);
        progressAt(3501);

        expect(standby.src).toBe(third.url);
      });

      it('plays the cached element when the current track ends', () => {
        const service = playing(first, second);
        progressAt(3500);

        audio.fire('ended');

        expect(service.current()).toBe(second);
        expect(standby.play).toHaveBeenCalled();
        expect(service.playing()).toBe(true);
        expect(service.position()).toBe(0);
      });

      it('stops listening to the element it swapped out', () => {
        const service = playing(first, second);
        progressAt(3500);
        audio.fire('ended');

        audio.currentTime = 99;
        audio.fire('timeupdate');
        audio.fire('pause');

        expect(service.position()).toBe(0);
        expect(service.playing()).toBe(true);
      });

      it('keeps the outgoing track cached for previous', () => {
        const service = playing(first, second);
        progressAt(3500);
        audio.fire('ended');
        audio.play.mockClear();

        service.previous();

        expect(service.current()).toBe(first);
        expect(audio.play).toHaveBeenCalled();
        expect(audio.currentTime).toBe(0);
      });

      it('drops the cached track on close', () => {
        const service = playing(first, second);
        progressAt(3500);

        service.stop();

        expect(standby.src).toBe('');
        expect(standby.load).toHaveBeenCalled();
      });
    });

    it('starts a new track with nothing cached', () => {
      const service = make();
      service.play(track());
      audio.buffered = timeRanges([0, 80]);
      audio.fire('progress');

      service.play(track({ url: 'https://x.test/other.mp3' }));

      expect(service.buffered()).toBe(0);
    });
  });

  describe('playback speed', () => {
    it('starts at normal speed and steps 1 → 1.25 → 1.5 → 2 → 1', () => {
      const service = make();
      const seen = [service.rate()];

      for (let step = 0; step < 4; step++) {
        service.cycleRate();
        seen.push(service.rate());
      }

      expect(seen).toEqual([1, 1.25, 1.5, 2, 1]);
    });

    it('plays at the chosen speed on both elements', () => {
      const service = make();

      service.cycleRate();

      expect(audio.playbackRate).toBe(1.25);
      expect(standby.playbackRate).toBe(1.25);
    });

    it('keeps the speed when the next track loads', () => {
      const service = make();
      service.cycleRate();

      service.play(track({ url: 'https://x.test/one.mp3' }));
      service.play(track({ url: 'https://x.test/two.mp3' }));

      expect(service.current()?.url).toBe('https://x.test/two.mp3');
      expect(audio.playbackRate).toBe(1.25);
    });

    it('remembers the speed across a reload and a stop', () => {
      const first = make();
      first.cycleRate();
      first.cycleRate();
      first.stop();

      const reloaded = make();

      expect(reloaded.rate()).toBe(1.5);
      expect(audio.playbackRate).toBe(1.5);
    });

    it('falls back to normal speed for a stored speed off the list', () => {
      localStorage.setItem('sfr.audio.rate', '3');

      expect(make().rate()).toBe(1);
    });
  });

  describe('with an embed track', () => {
    const WATCH_URL = 'https://www.youtube.com/watch?v=JsBZOcqZerk';
    const WIDGET_URL =
      'https://w.soundcloud.com/player/?url=https%3A%2F%2Fapi.soundcloud.com%2Ftracks%2F123456789';
    const VIDEO_SECONDS = 600;
    const video = track({ url: WATCH_URL, title: 'Talk', durationInSeconds: null });
    const sound = track({ url: WIDGET_URL, title: 'Mix', durationInSeconds: null });
    const episode = track({
      url: 'https://x.test/after.mp3',
      title: 'After',
      durationInSeconds: 3600,
    });

    /** The frame driving the current track. */
    function frame(): FakeFramePlayback {
      return frames[frames.length - 1];
    }

    function videoKnowsItsLength(): void {
      frame().duration = VIDEO_SECONDS;
      frame().readyState = HTMLMediaElement.HAVE_METADATA;
      frame().fire('loadedmetadata');
    }

    function videoCachedToItsEnd(): void {
      frame().buffered = timeRanges([0, VIDEO_SECONDS]);
      frame().fire('progress');
    }

    it('plays a YouTube video through a youtube playback', () => {
      const service = make();

      service.play(video);

      expect(frameKinds).toEqual(['youtube']);
      expect(frame().src).toBe(WATCH_URL);
      expect(frame().play).toHaveBeenCalled();
      expect(service.playing()).toBe(true);
    });

    it('plays a SoundCloud track through a soundcloud playback', () => {
      const service = make();

      service.play(sound);

      expect(frameKinds).toEqual(['soundcloud']);
      expect(frame().src).toBe(WIDGET_URL);
      expect(service.current()).toBe(sound);
    });

    it('restores a video paused and seeks its saved position once the frame knows its length', () => {
      const first = make();
      first.play(video);
      frame().currentTime = 42;
      frame().fire('timeupdate');
      window.dispatchEvent(new Event('pagehide'));

      const restored = make();

      expect(frameKinds).toEqual(['youtube']);
      expect(restored.current()?.url).toBe(WATCH_URL);
      expect(restored.position()).toBe(42);
      expect(restored.playing()).toBe(false);
      expect(frame().play).not.toHaveBeenCalled();

      videoKnowsItsLength();

      expect(frame().currentTime).toBe(42);
      expect(restored.position()).toBe(42);
    });

    it('skips a video the provider will not play, like a dead enclosure', () => {
      const service = make();
      service.play(video);
      service.enqueue(episode);
      const dead = frame();

      dead.fail(SRC_NOT_SUPPORTED);

      expect(service.current()).toBe(episode);
      expect(dead.dispose).not.toHaveBeenCalled();
      expect(dead.pause).toHaveBeenCalled();
      const taken = audios[0];
      expect(taken.src).toBe(episode.url);
      expect(taken.play).toHaveBeenCalled();
      expect(service.playing()).toBe(true);
    });

    it('plays the frame at the chosen speed', () => {
      const service = make();
      service.play(video);

      service.cycleRate();

      expect(frame().playbackRate).toBe(1.25);
      expect(frame().defaultPlaybackRate).toBe(1.25);
    });

    it('caches an episode queued after the video on a file element once the video nears its end', () => {
      const service = make();
      service.play(video);
      service.enqueue(episode);
      videoKnowsItsLength();
      expect(audios.map((element) => element.src)).not.toContain(episode.url);

      videoCachedToItsEnd();

      expect(audios.map((element) => element.src)).toContain(episode.url);
      expect(frameKinds).toEqual(['youtube']);
      expect(frame().src).toBe(WATCH_URL);
    });

    it('plays the cached episode when the video ends', () => {
      const service = make();
      service.play(video);
      service.enqueue(episode);
      videoKnowsItsLength();
      videoCachedToItsEnd();
      const cached = audios.find((element) => element.src === episode.url);

      frame().fire('ended');

      expect(service.current()).toBe(episode);
      expect(cached?.play).toHaveBeenCalled();
      expect(frame().pause).toHaveBeenCalled();
      expect(service.playing()).toBe(true);
    });

    describe('started', () => {
      const otherVideo = track({ url: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ' });

      it('is set once the media reports playing', () => {
        const service = make();

        service.play(video);

        expect(service.started()).toBe(false);
        frame().fire('playing');
        expect(service.started()).toBe(true);
      });

      it('resets on every load, an in-place switch included', () => {
        const service = make();
        service.play(video);
        service.enqueue(otherVideo);
        frame().fire('playing');

        service.next();

        expect(service.started()).toBe(false);
        frame().fire('playing');
        expect(service.started()).toBe(true);
      });

      it('clears when the track ends', () => {
        const service = make();
        service.play(video);
        frame().fire('playing');

        frame().fire('ended');

        expect(service.started()).toBe(false);
      });

      it('stays while paused', () => {
        const service = make();
        service.play(video);
        frame().fire('playing');

        frame().fire('pause');

        expect(service.started()).toBe(true);
      });

      it('clears on stop', () => {
        const service = make();
        service.play(video);
        frame().fire('playing');

        service.stop();

        expect(service.started()).toBe(false);
      });

      it('stays false when a cached file takes over without playing', () => {
        const service = make();
        service.play(video);
        service.enqueue(episode);
        frame().fire('playing');
        videoKnowsItsLength();
        videoCachedToItsEnd();

        frame().fire('ended');

        expect(service.current()).toBe(episode);
        expect(service.started()).toBe(false);
      });
    });

    it('stops: pauses the frame, drops the standby and leaves the player empty', () => {
      const service = make();
      service.play(video);

      service.stop();

      expect(service.current()).toBeNull();
      expect(service.playing()).toBe(false);
      expect(frame().pause).toHaveBeenCalled();
      expect(standby.src).toBe('');
      expect(standby.load).toHaveBeenCalled();
      expect(localStorage.getItem('sfr.audio')).toBeNull();
    });
  });

  describe('remembering where a long track was left (#1866)', () => {
    const LONG = track({ url: 'https://x.test/long.mp3', durationInSeconds: 3600 });
    const OTHER = track({ url: 'https://x.test/other.mp3', durationInSeconds: 3600 });
    const positions = () => TestBed.inject(ListenPositions);

    function playedTo(service: AudioPlayerService, ...seconds: number[]): void {
      service.play(LONG);
      for (const second of seconds) {
        audio.currentTime = second;
        audio.fire('timeupdate');
      }
    }

    it('remembers the place when playback pauses', () => {
      const service = make();
      playedTo(service, 100, 600);

      audio.pause();

      expect(positions().get(LONG.url)).toEqual({
        url: LONG.url,
        seconds: 600,
        durationSeconds: 3600,
      });
    });

    it('remembers nothing of a short track', () => {
      const service = make();
      service.play(track({ durationInSeconds: 600 }));
      audio.currentTime = 300;
      audio.fire('timeupdate');

      audio.pause();

      expect(positions().get(track().url)).toBeNull();
    });

    it('remembers the place of the track another one replaces', () => {
      const service = make();
      playedTo(service, 100, 600);

      service.play(OTHER);

      expect(positions().get(LONG.url)?.seconds).toBe(600);
    });

    it('remembers the place when the connection drops', () => {
      const service = make();
      playedTo(service, 100, 600);

      audio.fail(NETWORK);

      expect(positions().get(LONG.url)?.seconds).toBe(600);
    });

    it('remembers the place when the player is closed', () => {
      const service = make();
      playedTo(service, 100, 600);
      audio.pause = jest.fn();

      service.stop();

      expect(positions().get(LONG.url)?.seconds).toBe(600);
    });

    it('forgets the place once the track ends', () => {
      const service = make();
      playedTo(service, 100, 600);

      audio.fire('ended');

      expect(positions().get(LONG.url)).toBeNull();
    });

    it('forgets the place of a track that ends with another one queued', () => {
      const service = make();
      playedTo(service, 100, 600);
      service.enqueue(OTHER);

      audio.fire('ended');

      expect(positions().get(LONG.url)).toBeNull();
    });
  });
});
