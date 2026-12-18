import { OverlayContainer } from '@angular/cdk/overlay';
import { DestroyRef, InjectionToken, Injectable, computed, inject, signal } from '@angular/core';
import { onIdentityChange } from '../core/auth/session-identity';
import {
  EMPTY_PLAYLIST,
  Playlist,
  append,
  currentTrack,
  indexOf,
  insertNext,
  move,
  remove,
  select,
  withDetails,
} from './audio/playlist';
import { PlaylistStore } from './audio/playlist.store';
import { PlaybackMemory } from './audio/playback-memory';
import { AudioDeck } from './audio/audio-deck';
import type { PlaybackElement } from './audio/playback/playback-element';
import {
  FramePlaybackFactory,
  playbackSlotFactory,
  providerPlayback,
} from './audio/playback/playback-slots';
import { ListenPositions } from './audio/listen-positions';
import { cachedEnd } from './audio/cached-end';
import { AudioTrack, TrackDetails } from './audio/audio-track';
import { reflectInMediaSession } from './audio/media-session-reflection';
import { PlaybackRate } from './audio/playback-rate';
import { RESTART_THRESHOLD_SECONDS, TrackChapters } from './audio/track-chapters';
import { PlaybackPosition } from './chapters/chapter-player';
import { isRefusal } from './media/autoplay/playback-refusal';

export type { AudioTrack, AudioTrackEntry, TrackDetails } from './audio/audio-track';

/** Injected so tests supply a stub: jsdom does not implement HTMLMediaElement. */
export const AUDIO_ELEMENT_FACTORY = new InjectionToken<() => HTMLAudioElement>(
  'AUDIO_ELEMENT_FACTORY',
  { providedIn: 'root', factory: () => () => new Audio() },
);

/** Injected so tests supply a stub: a provider frame cannot play in jsdom. */
export const FRAME_PLAYBACK_FACTORY = new InjectionToken<FramePlaybackFactory>(
  'FRAME_PLAYBACK_FACTORY',
  {
    providedIn: 'root',
    factory: () => {
      // The overlay container must precede the hidden host in tree order, or CSS refuses the slot anchor.
      inject(OverlayContainer).getContainerElement();
      return providerPlayback;
    },
  },
);

/** Jump size for the skip controls and the OS seek keys (#915). */
export const SKIP_SECONDS = 15;
export { RESTART_THRESHOLD_SECONDS };

/**
 * The reader's single audio player. It owns its playback elements in code, never
 * placed in a template, so playback keeps running while the reader
 * view unmounts and across route changes; the mini-player bar is only a
 * reflection of these signals. It plays a playlist (#1429): the queue rules live
 * in `Playlist`, this service only drives the element from it. A second, standby
 * element caches the next track and swaps in when playback reaches it. The playlist and
 * position are saved through PlaylistStore and rehydrated paused on reload, and
 * cleared when the identity changes so one account's podcasts never bleed into
 * the next session.
 */
@Injectable({ providedIn: 'root' })
export class AudioPlayerService {
  private readonly deck = new AudioDeck(
    playbackSlotFactory(inject(AUDIO_ELEMENT_FACTORY), inject(FRAME_PLAYBACK_FACTORY)),
    {
      progress: () => this.onProgress(),
      timeupdate: () => this.onTimeUpdate(),
      loadedmetadata: () => this.onMetadata(),
      durationchange: () => this.onMetadata(),
      play: () => this.onPlaying(true),
      playing: () => this._started.set(true),
      pause: () => this.onPlaying(false),
      ended: () => this.onEnded(),
      error: () => this.onError(),
      blocked: () => this._needsPress.set(true),
    },
  );
  private readonly memory = new PlaybackMemory(
    inject(PlaylistStore),
    inject(ListenPositions),
    () => ({ playlist: this._playlist(), position: this._position(), duration: this._duration() }),
  );
  private readonly playbackRate = inject(PlaybackRate);

  private readonly _playlist = signal<Playlist>(EMPTY_PLAYLIST);
  private readonly _playing = signal(false);
  private readonly _started = signal(false);
  private readonly _needsPress = signal(false);
  private readonly _position = signal(0);
  private readonly _duration = signal(0);
  private readonly _buffered = signal(0);

  readonly tracks = computed(() => this._playlist().tracks);
  readonly index = computed(() => this._playlist().index);
  readonly current = computed(() => currentTrack(this._playlist()));
  readonly hasPrevious = computed(() => this.index() > 0);
  readonly hasNext = computed(() => this.index() < this.tracks().length - 1);
  readonly playing = this._playing.asReadonly();
  /** The current track's media has really played since it loaded and has not ended. */
  readonly started = this._started.asReadonly();
  readonly needsPress = this._needsPress.asReadonly();
  readonly position = this._position.asReadonly();
  readonly duration = this._duration.asReadonly();
  /** How far ahead of the playhead the stream is cached, in seconds from the start. */
  readonly buffered = this._buffered.asReadonly();
  readonly rate = this.playbackRate.value;

  readonly chapters = computed(() => this.current()?.chapters ?? []);
  readonly hasChapters = computed(() => this.chapters().length > 0);
  /** The position as the chapter helpers read it: the duration null while unknown. */
  readonly playbackPosition = computed<PlaybackPosition>(() => ({
    seconds: this._position(),
    durationSeconds: this._duration() > 0 ? this._duration() : null,
  }));
  readonly chapterControls = new TrackChapters(this.chapters, this.playbackPosition, {
    current: () => this.current(),
    seek: (seconds) => this.seek(seconds),
    playFrom: (track, seconds) => this.playFrom(track, seconds),
  });

  private pendingSeek: number | null = null;

  constructor() {
    reflectInMediaSession(
      this,
      {
        play: () => this.resume(),
        pause: () => this.element.pause(),
        skip: (seconds) => this.skip(seconds),
        seek: (seconds) => this.seek(seconds),
        previous: () => this.previous(),
        next: () => this.next(),
      },
      SKIP_SECONDS,
    );
    this.restore();
    this.deck.setRate(this.rate());
    this.memory.saveOnPageHide(inject(DestroyRef));
    onIdentityChange(() => this.stop());
  }

  isQueued(url: string): boolean {
    return indexOf(this._playlist(), url) !== -1;
  }

  toggleQueued(track: AudioTrack): void {
    if (this.isQueued(track.url)) this.dequeue(track.url);
    else this.enqueue(track);
  }

  play(track: AudioTrack): void {
    if (this.current()?.url === track.url) return this.resume();
    this.go(insertNext(this._playlist(), track));
  }

  /** Plays `track` from `seconds`, seeking once its metadata is known; another track loads first (#1808). */
  playFrom(track: AudioTrack, seconds: number): void {
    if (this.current()?.url !== track.url) this.apply(insertNext(this._playlist(), track));
    this.seekOnceLoaded(seconds);
    this.resume();
  }

  enqueue(track: AudioTrack): void {
    this.apply(append(this._playlist(), track));
  }

  dequeue(url: string): void {
    const wasPlaying = this._playing();
    this.apply(remove(this._playlist(), url));
    if (wasPlaying) this.resume();
  }

  playAt(index: number): void {
    if (index === this.index()) return this.resume();
    this.go(select(this._playlist(), index));
  }

  move(from: number, to: number): void {
    this.apply(move(this._playlist(), from, to));
  }

  next(): void {
    if (this.hasNext()) this.go(select(this._playlist(), this.index() + 1));
  }

  previous(): void {
    if (this._position() > RESTART_THRESHOLD_SECONDS || !this.hasPrevious()) return this.seek(0);
    this.go(select(this._playlist(), this.index() - 1));
  }

  /** Plays the queued track at `trackIndex` from its chapter `chapterIndex`; another track loads first. */
  playTrackChapter(trackIndex: number, chapterIndex: number): void {
    if (trackIndex !== this.index()) this.apply(select(this._playlist(), trackIndex));
    this.chapterControls.play(chapterIndex);
  }

  /** Gives the queued track at `url` its own title, length and chapters, for a track queued
   *  before its article was opened. */
  describe(url: string, details: TrackDetails): void {
    const described = withDetails(this._playlist(), url, details);
    if (described !== this._playlist()) this.apply(described);
  }

  toggle(): void {
    if (!this.current()) return;
    if (this._playing()) this.element.pause();
    else this.resume();
  }

  seek(seconds: number): void {
    const clamped = Math.max(0, Math.min(this._duration(), seconds));
    this.element.currentTime = clamped;
    this.pendingSeek = null;
    this._position.set(clamped);
  }

  skip(delta: number): void {
    this.seek(this._position() + delta);
  }

  cycleRate(): void {
    this.deck.setRate(this.playbackRate.cycle());
  }

  stop(): void {
    this.memory.rememberPlace();
    this.element.pause();
    this.deck.release();
    this._playlist.set(EMPTY_PLAYLIST);
    this._playing.set(false);
    this._started.set(false);
    this._needsPress.set(false);
    this._position.set(0);
    this._duration.set(0);
    this._buffered.set(0);
    this.memory.saveQueue();
  }

  private go(playlist: Playlist): void {
    this.apply(playlist);
    this.resume();
  }

  /** Every queue change lands here: a new current track loads (paused), an empty queue stops. */
  private apply(playlist: Playlist): void {
    const track = currentTrack(playlist);
    if (!track) return this.stop();
    const changed = track.url !== this.current()?.url;
    if (changed) this.memory.rememberPlace();
    this._playlist.set(playlist);
    if (changed) this.load(track);
    else if (this._duration() === 0) this._duration.set(track.durationInSeconds ?? 0);
    this.memory.saveQueue();
    this.precacheNext();
  }

  private load(track: AudioTrack): void {
    this.pendingSeek = null;
    this._started.set(false);
    this._needsPress.set(false);
    this._duration.set(track.durationInSeconds ?? 0);
    this._position.set(0);
    this._buffered.set(0);
    const cached = this.deck.load(track.url);
    this.element.currentTime = 0;
    if (cached) this.adoptCachedElement();
  }

  /** The element that took over fired its load events while on standby; read them now. */
  private adoptCachedElement(): void {
    this.onPlaying(false);
    this.onMetadata();
    this.onProgress();
  }

  private precacheNext(): void {
    const next = this.tracks()[this.index() + 1];
    if (next) this.deck.cacheNearTheEnd(next.url, this._duration(), this._buffered());
  }

  private resume(): void {
    if (!this.current()) return;
    if (this.sourceIsDead()) return this.playNextOrStop();
    if (this.element.error) this.reloadAtPosition();
    const element = this.element;
    void element.play().catch((error: unknown) => {
      if (element === this.element && isRefusal(error)) this._needsPress.set(true);
    });
  }

  private onTimeUpdate(): void {
    this._position.set(this.element.currentTime);
    this.onProgress();
    this.memory.saveThrottled();
  }

  private onProgress(): void {
    this._buffered.set(cachedEnd(this.element.buffered, this.element.currentTime));
    this.precacheNext();
  }

  private onMetadata(): void {
    const duration = this.element.duration;
    if (Number.isFinite(duration) && duration > 0) this._duration.set(duration);
    if (this.pendingSeek !== null) this.seek(this.pendingSeek);
    this.precacheNext();
  }

  private onPlaying(playing: boolean): void {
    this._playing.set(playing);
    if (playing) this._needsPress.set(false);
    else this.memory.save();
  }

  /** A dead enclosure (an expired podcast link) never ends, so it is skipped; a dropped
   *  connection only pauses, keeping the listener's place for play to reload from. */
  private onError(): void {
    if (this.sourceIsDead()) {
      if (this._playing()) this.playNextOrStop();
      return;
    }
    this._playing.set(false);
    this.memory.save();
  }

  private onEnded(): void {
    this._started.set(false);
    this._position.set(this._duration());
    this.memory.forgetPlace();
    this.playNextOrStop();
  }

  private playNextOrStop(): void {
    if (this.hasNext()) return this.next();
    this._playing.set(false);
  }

  private sourceIsDead(): boolean {
    const error = this.element.error;
    return !!error && error.code === error.MEDIA_ERR_SRC_NOT_SUPPORTED;
  }

  private seekOnceLoaded(seconds: number): void {
    if (this.element.readyState >= HTMLMediaElement.HAVE_METADATA) return this.seek(seconds);
    this.pendingSeek = seconds;
  }

  private reloadAtPosition(): void {
    this.pendingSeek ??= this._position();
    this.element.load();
  }

  private restore(): void {
    const saved = this.memory.load();
    if (!saved) return;
    const track = currentTrack(saved.playlist);
    if (!track) return;
    this._playlist.set(saved.playlist);
    this.load(track);
    this._position.set(saved.position);
    this.pendingSeek = saved.position;
  }

  private get element(): PlaybackElement {
    return this.deck.element;
  }
}
