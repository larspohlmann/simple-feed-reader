import { Injector, WritableSignal, inputBinding, signal } from '@angular/core';
import { AudioPlayerService, AudioTrack } from '../../audio-player.service';
import { EmbedMedia, embedMediaOfFrame } from '../../audio/embed-media';
import { AudioChapterPlayer } from '../../chapters/audio-chapter-player';
import { ChapterPlayer } from '../../chapters/chapter-player';
import { SoundCloudChapterPlayer } from '../../chapters/soundcloud-chapter-player';
import { YouTubeChapterPlayer } from '../../chapters/youtube-chapter-player';
import { SOUNDCLOUD_PLAYER_URL } from '../../media/soundcloud-widget-protocol';
import { ChapterDto } from '../../models';
import { playerBoxOf } from '../decorators/player-box';
import { EmbedChaptersComponent } from '../embed-chapters/embed-chapters.component';
import { ArticleIslands } from './article-islands';

const API_PLAYER = 'iframe[src*="enablejsapi=1"]';
const CHAPTER_FRAMES = `${API_PLAYER}, iframe[src^="${SOUNDCLOUD_PLAYER_URL}"]`;

export function apiPlayerFrame(host: HTMLElement): HTMLIFrameElement | null {
  return host.querySelector<HTMLIFrameElement>(API_PLAYER);
}

export function chapterFrames(host: HTMLElement): HTMLIFrameElement[] {
  return Array.from(host.querySelectorAll<HTMLIFrameElement>(CHAPTER_FRAMES));
}

interface ShownList {
  readonly frame: HTMLIFrameElement;
  readonly media: EmbedMedia;
  readonly player: WritableSignal<ChapterPlayer>;
}

export class ArticleChapters {
  private shown: ShownList[] = [];

  constructor(
    private readonly audio: AudioPlayerService,
    private readonly islands: ArticleIslands,
    private readonly injector: Injector,
  ) {}

  attachToFrame(frame: HTMLIFrameElement, chapters: readonly ChapterDto[]): void {
    const media = embedMediaOfFrame(frame);
    const after = playerBoxOf(frame);
    if (!media || !after.parentElement || chapters.length === 0 || this.hasList(frame)) return;
    const player = signal(this.embedPlayer(frame, media));
    this.islands.mountAfter(after, EmbedChaptersComponent, [
      inputBinding('chapters', () => chapters),
      inputBinding('player', player),
    ]);
    this.shown.push({ frame, media, player });
  }

  /** Once an embed is the audio player's track, its list seeks the player, not the paused frame (#1815). */
  followTrack(track: AudioTrack): void {
    for (const shown of this.shown.filter((each) => each.media.url === track.url)) {
      shown.player.set(this.audioPlayer(track));
    }
  }

  /** A reloaded frame holds a new player, which its list has to greet as on a new render. */
  followReloadedFrames(): void {
    for (const { frame, media, player } of this.shown) {
      player.update((current) =>
        current instanceof AudioChapterPlayer ? current : this.embedPlayer(frame, media),
      );
    }
  }

  forget(): void {
    this.shown = [];
  }

  private hasList(frame: HTMLIFrameElement): boolean {
    return this.shown.some((shown) => shown.frame === frame);
  }

  private embedPlayer(frame: HTMLIFrameElement, media: EmbedMedia): ChapterPlayer {
    const current = this.audio.current();
    if (current?.url === media.url) return this.audioPlayer(current);
    switch (media.kind) {
      case 'youtube':
        return new YouTubeChapterPlayer(frame);
      case 'soundcloud':
        return new SoundCloudChapterPlayer(frame);
      case 'mixcloud':
        throw new Error('A Mixcloud frame has no chapter player.');
    }
  }

  private audioPlayer(track: AudioTrack): AudioChapterPlayer {
    return new AudioChapterPlayer(this.audio, track, this.injector);
  }
}
