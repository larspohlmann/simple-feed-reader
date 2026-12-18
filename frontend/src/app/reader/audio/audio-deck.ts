import { PlaybackElement, PlaybackEvent, PlaybackSlot } from './playback/playback-element';
import { FrameKind, PlaybackKind, playbackKindOf } from './playback/playback-kind';
import { PlaybackSlotFactory } from './playback/playback-slots';

/** The next track starts caching once the playing one is this close to its end, or fully cached. */
export const PRECACHE_LEAD_SECONDS = 300;

type PlaybackHandlers = Record<PlaybackEvent, () => void>;

interface HeldSlot extends PlaybackSlot {
  url: string | null;
}

/** Two file slots, one playing and one caching the next track (#1429), and a slot per frame kind
 *  held for the deck's life, so a started provider player takes the next video in place (#3020).
 *  An element's own `src` reads back normalised, so each slot's url is kept as queued. */
export class AudioDeck {
  private fileSlot: HeldSlot;
  private standby: HeldSlot;
  private current: HeldSlot;
  private readonly frames = new Map<FrameKind, HeldSlot>();
  private rate = 1;

  constructor(
    private readonly createSlot: PlaybackSlotFactory,
    private readonly handlers: PlaybackHandlers,
  ) {
    this.fileSlot = this.hold('file');
    this.standby = this.hold('file');
    this.current = this.fileSlot;
  }

  get element(): PlaybackElement {
    return this.current.element;
  }

  /** Points playback at `url`; true when the standby slot held it and took over, cache and all.
   *  The outgoing file stays on standby, so stepping back to it is cached too. */
  load(url: string): boolean {
    const kind = playbackKindOf(url);
    if (kind !== 'file') {
      this.start(this.frameSlot(kind), url);
      return false;
    }
    if (this.standby.url !== url) {
      this.start(this.fileSlot, url);
      return false;
    }
    [this.fileSlot, this.standby] = [this.standby, this.fileSlot];
    this.switchTo(this.fileSlot);
    return true;
  }

  /** Caches a file `url` on standby once the playing track (`duration`, cached to `buffered`) nears its end. */
  cacheNearTheEnd(url: string, duration: number, buffered: number): void {
    if (playbackKindOf(url) !== 'file' || url === this.standby.url || duration <= 0) return;
    const remaining = duration - this.current.element.currentTime;
    if (buffered < duration - 1 && remaining > PRECACHE_LEAD_SECONDS) return;
    this.standby.url = url;
    this.standby.element.src = url;
  }

  setRate(rate: number): void {
    this.rate = rate;
    for (const slot of [this.fileSlot, this.standby, ...this.frames.values()]) {
      this.applyRate(slot.element);
    }
  }

  release(): void {
    this.switchTo(this.fileSlot);
    for (const slot of this.frames.values()) slot.url = null;
    this.fileSlot.url = null;
    this.standby.dispose();
    this.standby = this.hold('file');
  }

  private start(slot: HeldSlot, url: string): void {
    this.switchTo(slot);
    slot.url = url;
    slot.element.src = url;
  }

  private switchTo(slot: HeldSlot): void {
    const previous = this.current;
    this.current = slot;
    if (previous !== slot) previous.element.pause();
  }

  private frameSlot(kind: FrameKind): HeldSlot {
    let slot = this.frames.get(kind);
    if (!slot) {
      slot = this.hold(kind);
      this.frames.set(kind, slot);
    }
    return slot;
  }

  private hold(kind: PlaybackKind): HeldSlot {
    const slot = this.createSlot(kind);
    slot.element.preload = 'auto';
    this.listen(slot.element);
    this.applyRate(slot.element);
    return { ...slot, url: null };
  }

  /** Every slot is bound once; only the current one is heard. */
  private listen(element: PlaybackElement): void {
    for (const type of Object.keys(this.handlers) as PlaybackEvent[]) {
      element.addEventListener(type, () => {
        if (element === this.current.element) this.handlers[type]();
      });
    }
  }

  /** The default rate too: a new `src` resets `playbackRate` to it. */
  private applyRate(element: PlaybackElement): void {
    element.defaultPlaybackRate = this.rate;
    element.playbackRate = this.rate;
  }
}
