import { signal } from '@angular/core';
import { EMPTY, Observable, of, throwError } from 'rxjs';
import { StubAudioPlayer } from '../../../testing/stub-audio-player';
import { VIDEO_MEDIA, WATCH_URL } from '../../../testing/embed-media-testing';
import { ChapterDto, EntryDto } from '../models';
import { noEmbedDetails } from '../../../testing/embed-details-testing';
import { StubListenLauncher } from '../../../testing/stub-listen-launcher';
import type { TrackDetails } from './audio-track';
import { embedTrackOrigin, toEmbedTrack } from './embed-track';
import { EntryAudio } from './entry-audio';
import type { ListenLauncher } from './listen-launcher';

const EPISODE = 'https://x.test/ep.mp3';

const entry = (over: Partial<EntryDto> = {}): EntryDto =>
  ({
    title: 'Ep 1',
    faviconUrl: null,
    imageUrl: null,
    attachments: [{ url: EPISODE, mimeType: 'audio/mpeg' }],
    ...over,
  }) as EntryDto;

function setUp(subject: EntryDto | null = entry()) {
  const player = new StubAudioPlayer();
  const audio = new EntryAudio(
    { entry: () => subject },
    player.asService(),
    new StubListenLauncher(player).asService(),
  );
  return { player, audio };
}

describe('EntryAudio', () => {
  it('turns the audio enclosure into a track', () => {
    expect(setUp().audio.track()).toEqual(expect.objectContaining({ url: EPISODE, title: 'Ep 1' }));
  });

  it('has no track, and does nothing, for an entry without audio', () => {
    const { player, audio } = setUp(entry({ attachments: [] }));

    audio.play();
    audio.togglePlaying();
    audio.toggleQueued();

    expect(audio.track()).toBeNull();
    expect(audio.queued()).toBe(false);
    expect(player.played).toEqual([]);
    expect(player.queue()).toEqual([]);
  });

  it('turns the embed its source names into a track when there is no enclosure', () => {
    const player = new StubAudioPlayer();
    const video = entry({ attachments: [] });
    const audio = new EntryAudio(
      { entry: () => video, embed: { media: () => VIDEO_MEDIA, details: noEmbedDetails } },
      player.asService(),
      new StubListenLauncher(player).asService(),
    );

    audio.play();

    expect(player.played).toEqual([toEmbedTrack(embedTrackOrigin(video), VIDEO_MEDIA)]);
    expect(audio.duration()).toBeNull();
  });

  it('prefers the enclosure to the embed', () => {
    const player = new StubAudioPlayer();
    const audio = new EntryAudio(
      {
        entry: () => entry(),
        embed: { media: () => VIDEO_MEDIA, details: noEmbedDetails },
      },
      player.asService(),
      new StubListenLauncher(player).asService(),
    );

    expect(audio.track()?.url).toBe(EPISODE);
  });

  describe('the details of an embed (#3016)', () => {
    const DETAILS: TrackDetails = {
      title: 'The video',
      durationSeconds: 344,
      chapters: [],
      artworkUrl: null,
    };

    function setUpVideo(detailsOf: () => Observable<TrackDetails>) {
      const player = new StubAudioPlayer();
      const asked = jest.fn(detailsOf);
      const audio = new EntryAudio(
        {
          entry: () => entry({ attachments: [] }),
          embed: { media: () => VIDEO_MEDIA, details: { detailsOf: asked } },
        },
        player.asService(),
        new StubListenLauncher(player).asService(),
      );
      return { player, audio, asked };
    }

    it('go to its track once it plays', () => {
      const { player, audio, asked } = setUpVideo(() => of(DETAILS));
      expect(asked).not.toHaveBeenCalled();

      audio.play();

      expect(asked).toHaveBeenCalledWith(VIDEO_MEDIA);
      expect(player.described).toEqual([{ url: WATCH_URL, details: DETAILS }]);
    });

    it('go to its track once it is queued, and are not asked for when it leaves', () => {
      const { player, audio, asked } = setUpVideo(() => of(DETAILS));

      audio.toggleQueued();
      audio.toggleQueued();

      expect(asked).toHaveBeenCalledTimes(1);
      expect(player.described).toEqual([{ url: WATCH_URL, details: DETAILS }]);
    });

    it('may fail without a trace', () => {
      const { player, audio } = setUpVideo(() => throwError(() => new Error('offline')));

      audio.play();

      expect(player.described).toEqual([]);
    });

    it('show the length of the track in the playlist', () => {
      const { player, audio } = setUpVideo(() => EMPTY);
      const track = audio.track()!;
      player.tracks.set([track]);
      expect(audio.duration()).toBeNull();

      player.tracks.set([{ ...track, durationInSeconds: 344 }]);
      expect(audio.duration()).toBe('5:44');

      player.tracks.set([]);
      expect(audio.duration()).toBeNull();
    });
  });

  it('formats the declared duration, and has none when the feed declares none (#1449)', () => {
    const declared = entry({
      attachments: [{ url: EPISODE, mimeType: 'audio/mpeg', durationInSeconds: 125 }],
    });
    expect(setUp(declared).audio.duration()).toBe('2:05');
    expect(setUp().audio.duration()).toBeNull();
  });

  it('carries the chapters its source gives, once they load (#1810)', () => {
    const chapters = signal<ChapterDto[]>([]);
    const player = new StubAudioPlayer();
    const audio = new EntryAudio(
      { entry: () => entry(), chapters },
      player.asService(),
      new StubListenLauncher(player).asService(),
    );
    expect(audio.track()).not.toHaveProperty('chapters');

    chapters.set([{ startSeconds: 0, title: 'Intro' }]);

    expect(audio.track()?.chapters).toEqual([{ startSeconds: 0, title: 'Intro' }]);
  });

  it('shares the chapters with the player only once the track has some (#1810)', () => {
    const chapters = signal<ChapterDto[]>([]);
    const player = new StubAudioPlayer();
    const audio = new EntryAudio(
      { entry: () => entry(), chapters },
      player.asService(),
      new StubListenLauncher(player).asService(),
    );

    audio.shareChapters();
    expect(player.described).toEqual([]);

    chapters.set([{ startSeconds: 0, title: 'Intro' }]);
    audio.shareChapters();

    expect(player.described).toEqual([
      {
        url: EPISODE,
        details: {
          title: null,
          durationSeconds: null,
          chapters: [{ startSeconds: 0, title: 'Intro' }],
          artworkUrl: null,
        },
      },
    ]);
  });

  it('has no track while no entry is open', () => {
    expect(setUp(null).audio.track()).toBeNull();
  });

  it('plays the track', () => {
    const { player, audio } = setUp();
    audio.play();
    expect(player.played).toEqual([audio.track()]);
  });

  it('reads as playing only while its own track is the one playing', () => {
    const { player, audio } = setUp();
    player.playing.set(true);
    player.current.set({ ...audio.track()!, url: 'https://x.test/other.mp3' });
    expect(audio.playing()).toBe(false);

    player.current.set(audio.track());
    expect(audio.playing()).toBe(true);

    player.playing.set(false);
    expect(audio.playing()).toBe(false);
  });

  it('pauses when its track is playing', () => {
    const { player, audio } = setUp();
    player.current.set(audio.track());
    player.playing.set(true);

    audio.togglePlaying();

    expect(player.toggles).toBe(1);
    expect(player.played).toEqual([]);
  });

  it('plays when another track is playing', () => {
    const { player, audio } = setUp();
    player.current.set({ ...audio.track()!, url: 'https://x.test/other.mp3' });
    player.playing.set(true);

    audio.togglePlaying();

    expect(player.played).toEqual([audio.track()]);
    expect(player.toggles).toBe(0);
  });

  it('adds the track to the playlist and, once queued, takes it out again', () => {
    const { player, audio } = setUp();

    audio.toggleQueued();
    expect(player.queue()).toEqual([EPISODE]);
    expect(audio.queued()).toBe(true);

    audio.toggleQueued();
    expect(player.queue()).toEqual([]);
    expect(audio.queued()).toBe(false);
  });

  it('starts the track through the launcher, which may ask first (#1866)', () => {
    const player = new StubAudioPlayer();
    const listen = jest.fn();
    const audio = new EntryAudio({ entry: () => entry() }, player.asService(), {
      listen,
    } as unknown as ListenLauncher);

    audio.play();

    expect(listen).toHaveBeenCalledWith(
      expect.objectContaining({ url: EPISODE }),
      expect.any(Function),
    );
    expect(player.played).toEqual([]);
  });
});
