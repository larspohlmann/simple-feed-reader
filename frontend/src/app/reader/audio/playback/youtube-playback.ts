import {
  finiteNumberOf,
  LISTENING,
  playerCommand,
  playerInfoOf,
  playerMessageOf,
  PlayerMessage,
  recordOf,
  YOUTUBE_PLAYER_ORIGIN,
} from '../../media/youtube-player-protocol';
import { youTubeVideoId } from '../embed-media';
import { FramePlayback } from './frame-playback';

const ENDED = 0;
const PLAYING = 1;
const PAUSED = 2;

/** WebKit blocks the first start: the player loads after the press that asked for it (#3019). */
const AUTOPLAY_BLOCKED = 'onAutoplayBlocked';

/** Plays a YouTube video's sound through its iframe API in the hidden frame (#1815). */
export class YouTubePlayback extends FramePlayback {
  private awaitedVideoId: string | null = null;
  private pendingVideoId: string | null = null;

  constructor(host: HTMLElement) {
    super(host, YOUTUBE_PLAYER_ORIGIN, 'YouTube');
  }

  protected frameUrlFor(url: string): string {
    const videoId = youTubeVideoId(url) ?? '';
    const pageOrigin = encodeURIComponent(window.location.origin);
    return `${YOUTUBE_PLAYER_ORIGIN}/embed/${videoId}?enablejsapi=1&origin=${pageOrigin}&playsinline=1&controls=0`;
  }

  /** A paused player may answer nothing until prompted (#1814). */
  protected override promptProvider(): void {
    this.post(LISTENING);
  }

  protected override switchInPlace(url: string): boolean {
    this.awaitedVideoId = null;
    this.pendingVideoId = null;
    const videoId = youTubeVideoId(url);
    if (videoId === null) return false;
    this.awaitedVideoId = videoId;
    this.pendingVideoId = videoId;
    return true;
  }

  protected override becameReady(): void {
    this.awaitedVideoId = null;
    this.pendingVideoId = null;
    this.command('addEventListener', [AUTOPLAY_BLOCKED]);
    super.becameReady();
  }

  protected isReadyMessage(data: unknown): boolean {
    return playerMessageOf(data) !== null;
  }

  protected readMessage(data: unknown): void {
    const message = playerMessageOf(data);
    if (message === null) return;
    if (this.isFromOutgoingVideo(message)) return;
    if (this.namesAwaitedVideo(message)) {
      this.awaitedVideoId = null;
      this.applyRate();
    }
    switch (message['event']) {
      case 'infoDelivery':
      case 'initialDelivery':
        this.readInfo(playerInfoOf(message));
        return;
      case 'onStateChange':
        this.readState(message['info']);
        return;
      case AUTOPLAY_BLOCKED:
        this.reportBlocked();
        return;
      case 'onError':
        this.reportFailure();
        return;
      default:
        return;
    }
  }

  protected start(seconds: number | null): void {
    if (this.pendingVideoId !== null) {
      const startSeconds = seconds !== null && seconds > 0 ? seconds : 0;
      this.command('loadVideoById', [{ videoId: this.pendingVideoId, startSeconds }]);
      this.pendingVideoId = null;
      this.applyRate();
      return;
    }
    if (seconds !== null && seconds > 0) this.seekTo(seconds);
    this.command('playVideo', []);
  }

  protected stop(): void {
    this.command('pauseVideo', []);
  }

  protected seekTo(seconds: number): void {
    this.command('seekTo', [seconds, true]);
  }

  protected override applyRate(): void {
    this.command('setPlaybackRate', [this.playbackRate]);
  }

  private isFromOutgoingVideo(message: PlayerMessage): boolean {
    if (this.awaitedVideoId === null) return false;
    const event = message['event'];
    if (event === 'onError' || event === AUTOPLAY_BLOCKED) return false;
    return !this.namesAwaitedVideo(message);
  }

  private namesAwaitedVideo(message: PlayerMessage): boolean {
    const event = message['event'];
    if (event !== 'infoDelivery' && event !== 'initialDelivery') return false;
    const videoId = recordOf(playerInfoOf(message)['videoData'])?.['video_id'];
    return videoId === this.awaitedVideoId;
  }

  private readInfo(info: PlayerMessage): void {
    const duration = finiteNumberOf(info['duration']);
    if (duration !== null && duration > 0) this.reportDuration(duration);
    const loadedFraction = finiteNumberOf(info['videoLoadedFraction']);
    if (loadedFraction !== null) this.reportLoaded(loadedFraction);
    const currentTime = finiteNumberOf(info['currentTime']);
    if (currentTime !== null) this.reportTime(currentTime);
    this.readState(info['playerState']);
  }

  private readState(state: unknown): void {
    switch (state) {
      case PLAYING:
        this.reportPlaying();
        return;
      case PAUSED:
        this.reportPaused();
        return;
      case ENDED:
        this.reportEnded();
        return;
      default:
        return;
    }
  }

  private command(name: string, commandArguments: unknown[]): void {
    this.post(playerCommand(name, commandArguments));
  }
}
