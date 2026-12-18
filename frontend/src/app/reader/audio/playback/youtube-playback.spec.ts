import { WATCH_URL } from '../../../../testing/embed-media-testing';
import {
  deliverMessage,
  frameOf,
  messagesOf,
  playbackFixture,
  PlaybackFixture,
  recordPosts,
} from '../../../../testing/frame-playback-testing';
import {
  LISTENING,
  playerCommand,
  YOUTUBE_PLAYER_ORIGIN,
} from '../../media/youtube-player-protocol';
import { SoundCloudPlayback } from './soundcloud-playback';
import { YouTubePlayback } from './youtube-playback';

const READY = { event: 'onReady', info: {} };
const HEAR_BLOCKED_START = playerCommand('addEventListener', ['onAutoplayBlocked']);

type Fixture = PlaybackFixture<YouTubePlayback>;

function delivery(frame: HTMLIFrameElement, data: unknown, origin = YOUTUBE_PLAYER_ORIGIN): void {
  deliverMessage(frame, JSON.stringify(data), origin);
}

function playbackWithSource(url = WATCH_URL): Fixture {
  return playbackFixture((host) => new YouTubePlayback(host), url);
}

function loadedPlayback(url?: string): Fixture {
  return playbackWithSource(url).loaded();
}

function readyPlayback(url?: string): Fixture {
  return loadedPlayback(url).ready(JSON.stringify(READY));
}

describe('YouTubePlayback', () => {
  afterEach(() => {
    document.body.innerHTML = '';
  });

  describe('frame', () => {
    it('marks its frame as one that shows video', () => {
      const host = document.createElement('div');
      const youTube = new YouTubePlayback(host);
      youTube.src = WATCH_URL;
      void youTube.play();
      expect(host.querySelector('iframe')!.hasAttribute('data-video')).toBe(true);
      youTube.dispose();

      const soundHost = document.createElement('div');
      const soundCloud = new SoundCloudPlayback(soundHost);
      soundCloud.src = 'https://soundcloud.com/a/b';
      void soundCloud.play();
      expect(soundHost.querySelector('iframe')!.hasAttribute('data-video')).toBe(false);
      soundCloud.dispose();
    });

    it('loads the privacy-enhanced embed of a watch url with the iframe API on', () => {
      const { playback, frame } = playbackWithSource(WATCH_URL);

      expect(frame.getAttribute('src')).toBe(
        `https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?enablejsapi=1&origin=${encodeURIComponent(window.location.origin)}&playsinline=1&controls=0`,
      );
      expect(frame.getAttribute('title')).toBe('YouTube');
      expect(playback.src).toBe(WATCH_URL);
      playback.dispose();
    });

    it('loads the embed of a youtu.be link', () => {
      const { playback, frame } = playbackWithSource('https://youtu.be/dQw4w9WgXcQ');

      expect(frame.getAttribute('src')).toContain(
        'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?enablejsapi=1',
      );
      playback.dispose();
    });

    it('asks the player to speak once the frame has loaded', () => {
      const { playback, frame, posted } = playbackWithSource();

      expect(posted).toEqual([]);
      frame.dispatchEvent(new Event('load'));

      expect(posted).toEqual([{ message: LISTENING, origin: YOUTUBE_PLAYER_ORIGIN }]);
      playback.dispose();
    });
  });

  describe('play', () => {
    it('prompts the player again for a play asked before ready, then plays on initialDelivery', async () => {
      const { playback, frame, posted, events } = loadedPlayback();

      await playback.play();

      expect(messagesOf(posted)).toEqual([LISTENING, LISTENING]);
      expect(events).toEqual(['play']);

      delivery(frame, { event: 'initialDelivery', info: { currentTime: 0 } });

      expect(messagesOf(posted).slice(2)).toEqual([
        HEAR_BLOCKED_START,
        playerCommand('setPlaybackRate', [1]),
        playerCommand('playVideo', []),
      ]);
      playback.dispose();
    });

    it('plays on onReady as the first message as well', async () => {
      const { playback, frame, posted } = loadedPlayback();
      await playback.play();

      delivery(frame, READY);

      expect(messagesOf(posted).slice(2)).toEqual([
        HEAR_BLOCKED_START,
        playerCommand('setPlaybackRate', [1]),
        playerCommand('playVideo', []),
      ]);
      playback.dispose();
    });

    it('does not prompt the player again once it has spoken', async () => {
      const { playback, posted } = readyPlayback();

      await playback.play();

      expect(messagesOf(posted)).toEqual([
        LISTENING,
        HEAR_BLOCKED_START,
        playerCommand('setPlaybackRate', [1]),
        playerCommand('playVideo', []),
      ]);
      playback.dispose();
    });

    it('seeks to a restored position before playing', async () => {
      const { playback, frame, posted } = loadedPlayback();
      playback.currentTime = 256;

      await playback.play();
      delivery(frame, READY);

      expect(messagesOf(posted).slice(2)).toEqual([
        HEAR_BLOCKED_START,
        playerCommand('setPlaybackRate', [1]),
        playerCommand('seekTo', [256, true]),
        playerCommand('playVideo', []),
      ]);
      playback.dispose();
    });

    it('plays from the start without a seek', async () => {
      const { playback, posted } = readyPlayback();
      playback.currentTime = 0;

      await playback.play();

      expect(messagesOf(posted).slice(1)).toEqual([
        HEAR_BLOCKED_START,
        playerCommand('setPlaybackRate', [1]),
        playerCommand('playVideo', []),
      ]);
      playback.dispose();
    });

    it('ignores a message that is not a widget message', async () => {
      const { playback, frame, posted } = loadedPlayback();
      await playback.play();

      deliverMessage(frame, 'not json', YOUTUBE_PLAYER_ORIGIN);
      delivery(frame, 42);

      expect(messagesOf(posted)).toEqual([LISTENING, LISTENING]);
      playback.dispose();
    });
  });

  describe('a start the browser blocks (#3019)', () => {
    const BLOCKED = { event: 'onAutoplayBlocked', info: null };

    it('reports a pause and the block, and the next play starts the player', async () => {
      const { playback, frame, posted, events } = readyPlayback();
      await playback.play();

      delivery(frame, BLOCKED);
      expect(events).toEqual(['play', 'pause', 'blocked']);

      await playback.play();
      expect(events).toEqual(['play', 'pause', 'blocked', 'play']);
      expect(messagesOf(posted).slice(-2)).toEqual([
        playerCommand('playVideo', []),
        playerCommand('playVideo', []),
      ]);
      playback.dispose();
    });

    it('keeps the restored position for the next play', async () => {
      const { playback, frame, posted } = readyPlayback();
      playback.currentTime = 256;
      await playback.play();

      delivery(frame, { event: 'infoDelivery', info: { currentTime: 0, playerState: -1 } });
      delivery(frame, BLOCKED);
      await playback.play();

      expect(messagesOf(posted).slice(-2)).toEqual([
        playerCommand('seekTo', [256, true]),
        playerCommand('playVideo', []),
      ]);
      playback.dispose();
    });
  });

  describe('a place restored with the metadata, after the start was asked for (#3019)', () => {
    it('is sent to the player once it plays, and not while it starts', async () => {
      const { playback, frame, posted } = readyPlayback();
      await playback.play();

      playback.currentTime = 256;
      expect(messagesOf(posted).at(-1)).toEqual(playerCommand('playVideo', []));

      delivery(frame, { event: 'onStateChange', info: 1 });
      expect(messagesOf(posted).at(-1)).toEqual(playerCommand('seekTo', [256, true]));
      playback.dispose();
    });

    it('is not overwritten by the zero the player reports before it starts', async () => {
      const { playback, frame, events } = readyPlayback();
      await playback.play();
      playback.currentTime = 256;

      delivery(frame, { event: 'infoDelivery', info: { currentTime: 0, playerState: -1 } });

      expect(playback.currentTime).toBe(256);
      expect(events).toEqual(['play']);

      delivery(frame, { event: 'infoDelivery', info: { playerState: 1 } });
      expect(playback.currentTime).toBe(256);
      delivery(frame, { event: 'infoDelivery', info: { currentTime: 257 } });

      expect(playback.currentTime).toBe(257);
      playback.dispose();
    });
  });

  describe('pause and seek', () => {
    it('pauses the player once ready', async () => {
      const { playback, frame, posted } = readyPlayback();
      await playback.play();
      delivery(frame, { event: 'onStateChange', info: 1 });

      playback.pause();

      expect(messagesOf(posted).at(-1)).toEqual(playerCommand('pauseVideo', []));
      playback.dispose();
    });

    it('seeks at once after the player started playing', () => {
      const { playback, frame, posted } = readyPlayback();
      delivery(frame, { event: 'onStateChange', info: 1 });

      playback.currentTime = 30;

      expect(messagesOf(posted).at(-1)).toEqual(playerCommand('seekTo', [30, true]));
      playback.dispose();
    });
  });

  describe('messages', () => {
    it('reads time, duration, loaded fraction and the playing state from infoDelivery', () => {
      const { playback, frame, events } = readyPlayback();

      delivery(frame, {
        event: 'infoDelivery',
        info: { currentTime: 42.5, duration: 600, videoLoadedFraction: 0.25, playerState: 1 },
      });

      expect(playback.currentTime).toBe(42.5);
      expect(playback.duration).toBe(600);
      expect(playback.buffered.end(0)).toBe(150);
      expect(events).toEqual([
        'loadedmetadata',
        'durationchange',
        'progress',
        'timeupdate',
        'playing',
        'play',
      ]);
      playback.dispose();
    });

    it('reads only what an infoDelivery carries', () => {
      const { playback, frame, events } = readyPlayback();

      delivery(frame, { event: 'infoDelivery', info: { currentTime: 3 } });
      delivery(frame, { event: 'infoDelivery', info: { duration: 0, playerState: 3 } });
      delivery(frame, { event: 'infoDelivery', info: { currentTime: 'soon', duration: NaN } });
      delivery(frame, { event: 'infoDelivery' });

      expect(playback.currentTime).toBe(3);
      expect(playback.duration).toBeNaN();
      expect(events).toEqual(['timeupdate']);
      playback.dispose();
    });

    it('emits pause for state 2 and pause then ended for state 0', () => {
      const { playback, frame, events } = readyPlayback();
      delivery(frame, { event: 'onStateChange', info: 1 });

      delivery(frame, { event: 'onStateChange', info: 2 });
      expect(events).toEqual(['playing', 'play', 'pause']);

      delivery(frame, { event: 'onStateChange', info: 1 });
      delivery(frame, { event: 'onStateChange', info: 0 });
      expect(events).toEqual(['playing', 'play', 'pause', 'playing', 'play', 'pause', 'ended']);
      playback.dispose();
    });

    it('emits nothing for buffering, cued and unstarted', () => {
      const { playback, frame, events } = readyPlayback();

      delivery(frame, { event: 'onStateChange', info: 3 });
      delivery(frame, { event: 'onStateChange', info: 5 });
      delivery(frame, { event: 'onStateChange', info: -1 });

      expect(events).toEqual([]);
      playback.dispose();
    });

    it('marks the element dead on a player error', () => {
      const { playback, frame, events } = readyPlayback();

      delivery(frame, { event: 'onError', info: 150 });

      expect(playback.error?.code).toBe(4);
      expect(events).toEqual(['error']);
      playback.dispose();
    });

    it('accepts nothing from www.youtube.com', async () => {
      const { playback, frame, posted, events } = loadedPlayback();
      await playback.play();

      delivery(frame, READY, 'https://www.youtube.com');
      delivery(frame, { event: 'onError', info: 150 }, 'https://www.youtube.com');

      expect(messagesOf(posted)).toEqual([LISTENING, LISTENING]);
      expect(events).toEqual(['play']);
      expect(playback.error).toBeNull();
      playback.dispose();
    });
  });

  describe('playback rate', () => {
    it('sends the rate once ready and on every change', () => {
      const { playback, frame, posted } = loadedPlayback();
      playback.playbackRate = 1.5;
      expect(messagesOf(posted)).toEqual([LISTENING]);

      delivery(frame, READY);
      expect(messagesOf(posted).slice(1)).toEqual([
        HEAR_BLOCKED_START,
        playerCommand('setPlaybackRate', [1.5]),
      ]);

      playback.playbackRate = 2;
      expect(messagesOf(posted).slice(3)).toEqual([playerCommand('setPlaybackRate', [2])]);
      playback.dispose();
    });
  });

  describe('a new source', () => {
    it('builds the fresh player on play and prompts it again for a play before it has spoken', async () => {
      const { playback, host } = loadedPlayback();

      playback.src = 'https://youtu.be/aaaaaaaaaaa';
      await playback.play();
      const frame = frameOf(host);
      const posted = recordPosts(frame);
      frame.dispatchEvent(new Event('load'));
      await playback.play();

      expect(frame.getAttribute('src')).toContain('/embed/aaaaaaaaaaa?');
      expect(messagesOf(posted)).toEqual([LISTENING, LISTENING]);
      playback.dispose();
    });
  });

  describe('next video in the same player', () => {
    const NEXT_URL = 'https://www.youtube.com/watch?v=aqz-KE-bpKQ';
    const OUTGOING = {
      event: 'infoDelivery',
      info: {
        playerState: 1,
        currentTime: 5.4,
        duration: 19,
        videoData: { video_id: 'dQw4w9WgXcQ' },
      },
    };
    const INCOMING = {
      event: 'infoDelivery',
      info: {
        playerState: 2,
        currentTime: 0,
        duration: 635,
        videoData: { video_id: 'aqz-KE-bpKQ' },
      },
    };

    function switchedPlayback(): Fixture {
      const fixture = readyPlayback();
      fixture.playback.src = NEXT_URL;
      return fixture;
    }

    it('keeps the frame and posts nothing for the switch itself', () => {
      const { playback, host, frame, posted } = switchedPlayback();

      expect(frameOf(host)).toBe(frame);
      expect(messagesOf(posted).slice(-1)).toEqual([playerCommand('setPlaybackRate', [1])]);
      playback.dispose();
    });

    it('loads the new video on play', async () => {
      const { playback, posted } = switchedPlayback();

      await playback.play();

      expect(messagesOf(posted).at(-2)).toEqual(
        playerCommand('loadVideoById', [{ videoId: 'aqz-KE-bpKQ', startSeconds: 0 }]),
      );
      playback.dispose();
    });

    it('re-applies the rate right after loading the new video', async () => {
      const { playback, posted } = switchedPlayback();
      playback.playbackRate = 1.5;

      await playback.play();

      expect(messagesOf(posted).slice(-2)).toEqual([
        playerCommand('loadVideoById', [{ videoId: 'aqz-KE-bpKQ', startSeconds: 0 }]),
        playerCommand('setPlaybackRate', [1.5]),
      ]);
      playback.dispose();
    });

    it('re-applies the rate when the delivery names the new video', async () => {
      const { playback, frame, posted } = switchedPlayback();
      await playback.play();
      playback.playbackRate = 1.25;
      const before = messagesOf(posted).length;

      delivery(frame, INCOMING);

      expect(messagesOf(posted).slice(before)).toEqual([playerCommand('setPlaybackRate', [1.25])]);
      playback.dispose();
    });

    it('loads the new video from a held seek, with no separate seek', async () => {
      const { playback, posted } = switchedPlayback();
      playback.currentTime = 42;

      await playback.play();

      expect(messagesOf(posted).slice(-2, -1)).toEqual([
        playerCommand('loadVideoById', [{ videoId: 'aqz-KE-bpKQ', startSeconds: 42 }]),
      ]);
      expect(messagesOf(posted)).not.toContainEqual(playerCommand('seekTo', [42, true]));
      playback.dispose();
    });

    it('plays rather than loads again on a second play', async () => {
      const { playback, frame, posted } = switchedPlayback();
      await playback.play();
      delivery(frame, INCOMING);
      delivery(frame, { event: 'onStateChange', info: 1 });

      await playback.play();

      expect(messagesOf(posted).at(-1)).toEqual(playerCommand('playVideo', []));
      playback.dispose();
    });

    it("ignores the outgoing video's last reports", () => {
      const { playback, frame, events } = switchedPlayback();

      delivery(frame, OUTGOING);
      delivery(frame, { event: 'infoDelivery', info: { currentTime: 5.43 } });
      delivery(frame, { event: 'onStateChange', info: 1 });

      expect(playback.currentTime).toBe(0);
      expect(playback.duration).toBeNaN();
      expect(events).not.toContain('play');
      expect(events).not.toContain('timeupdate');
      expect(events).not.toContain('loadedmetadata');
      playback.dispose();
    });

    it("does not end the new track on the outgoing video's end", () => {
      const { playback, frame, events } = switchedPlayback();

      delivery(frame, { event: 'onStateChange', info: 0 });

      expect(events).not.toContain('ended');
      playback.dispose();
    });

    it('reads reports again once one names the new video', () => {
      const { playback, frame } = switchedPlayback();
      delivery(frame, OUTGOING);

      delivery(frame, INCOMING);
      delivery(frame, { event: 'infoDelivery', info: { currentTime: 1.5 } });

      expect(playback.duration).toBe(635);
      expect(playback.currentTime).toBe(1.5);
      playback.dispose();
    });

    it('reports an error while waiting for the new video', () => {
      const { playback, frame, events } = switchedPlayback();

      delivery(frame, { event: 'onError', info: 150 });

      expect(events).toContain('error');
      expect(playback.error?.code).toBe(4);
      playback.dispose();
    });

    it('reports a blocked start after an in-place switch', async () => {
      const { playback, frame, events } = switchedPlayback();
      await playback.play();

      delivery(frame, { event: 'onAutoplayBlocked', info: null });

      expect(events.slice(-2)).toEqual(['pause', 'blocked']);
      playback.dispose();
    });

    it('builds a fresh frame for a url with no video id and reads it unfiltered', async () => {
      const { playback, host, frame } = switchedPlayback();

      playback.src = 'https://example.com/none';
      await playback.play();
      const fresh = frameOf(host);
      delivery(fresh, { event: 'infoDelivery', info: { duration: 12 } });

      expect(fresh).not.toBe(frame);
      expect(playback.duration).toBe(12);
      playback.dispose();
    });

    it('reads a fresh frame unfiltered after a switch was still waiting', async () => {
      const { playback, host } = switchedPlayback();

      playback.src = 'https://example.com/none';
      playback.load();
      const fresh = frameOf(host);
      recordPosts(fresh);
      fresh.dispatchEvent(new Event('load'));
      delivery(fresh, { event: 'infoDelivery', info: { duration: 12 } });

      expect(playback.duration).toBe(12);
      playback.dispose();
    });
  });
});
