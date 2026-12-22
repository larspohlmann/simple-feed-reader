import { DOCUMENT } from '@angular/common';
import {
  DestroyRef,
  Injectable,
  NgZone,
  computed,
  inject,
  linkedSignal,
  signal,
} from '@angular/core';
import { EMPTY, Observable, filter, map } from 'rxjs';
import { SOCIAL_NETWORK_NAMES } from '../../../core/social-network';
import { matchesAccept } from '../../../shared/file-drop/matches-accept';
import { ComposerAttachments } from './composer-attachments';
import { MediaNotice, megabytesWithin } from './media-fit';
import { ComposerLanes } from './composer-lanes';

export const ACCEPTED_IMAGE_TYPES = 'image/jpeg,image/png,image/webp,image/gif';
export const ACCEPTED_VIDEO_TYPES = 'video/mp4,video/quicktime,video/webm';
const UNTYPED_VIDEO_NAMES = '.mp4,.mov,.webm';
const WEB_ADDRESS = /^https?:\/\/\S+$/i;
const IMAGE_FILE_PATH = /\.(jpe?g|png|webp|gif)([?#]|$)/i;

/**
 * Takes images or one video from the picker, a drop and the clipboard into the dialog's attachments.
 * While the composer is open it holds every file drag in the window, backdrop included.
 */
@Injectable()
export class ComposerMediaIntake {
  private readonly attachments = inject(ComposerAttachments);
  private readonly lanes = inject(ComposerLanes);
  private readonly zone = inject(NgZone);
  private dragDepth = 0;
  /** What a refusal was judged against, by keys alone: typing and upload progress leave it. */
  private readonly judgedAgainst = computed(() =>
    [
      ...this.attachments.items().map((item) => item.key),
      ...this.lanes.active().map((lane) => lane.network),
    ].join(' '),
  );
  private readonly lastRefusal = linkedSignal<string, MediaNotice | null>({
    source: this.judgedAgainst,
    computation: () => null,
  });

  readonly locked = signal(false);
  readonly leftOut = signal(0);
  readonly dragging = signal(false);
  /** Why the last file or address was not taken. */
  readonly refusal = this.lastRefusal.asReadonly();
  readonly takesVideo = computed(() => this.lanes.videoCap() > 0);
  readonly takesMedia = computed(() =>
    this.lanes.active().some((lane) => lane.context()?.media != null),
  );
  /** Whether a video is refused out loud: not while a lane's context may still offer one. */
  private readonly refusesVideo = computed(
    () =>
      !this.takesVideo() && this.lanes.active().every((lane) => lane.state().status !== 'loading'),
  );
  readonly warnings = computed(() =>
    this.lanes.active().flatMap((lane) => {
      const warning = lane.mediaWarning();
      return warning === null
        ? []
        : [{ ...warning, lane: lane.network, network: SOCIAL_NETWORK_NAMES[lane.network] }];
    }),
  );

  constructor() {
    const listeners: Record<string, (event: DragEvent) => void> = {
      dragenter: (event) => this.zone.run(() => this.enterDrag(event)),
      dragover: (event) => this.overDrag(event),
      dragleave: () => this.zone.run(() => this.leaveDrag()),
      drop: (event) => this.zone.run(() => this.dropFiles(event)),
    };
    const document = inject(DOCUMENT);
    this.zone.runOutsideAngular(() => {
      for (const [type, listener] of Object.entries(listeners)) {
        document.addEventListener(type, listener as EventListener);
      }
    });
    inject(DestroyRef).onDestroy(() => {
      for (const [type, listener] of Object.entries(listeners)) {
        document.removeEventListener(type, listener as EventListener);
      }
    });
  }

  pick(files: File[]): void {
    if (!this.takesMediaNow()) return;
    this.forgetLastPick();
    const media = files.filter((file) => this.isTaken(file));
    const video = media.find((file) => this.isVideo(file));
    if (video !== undefined) {
      this.takeVideo(video, media.length);
    } else if (media.length > 0) {
      this.takeImages(media);
    }
    if (files.some((file) => this.isRefused(file))) {
      this.refuse({ key: 'social.composer.media.videoNotTaken' });
    }
  }

  /** Emits the pasted text once it turned out to be an image address and became an attachment. */
  paste(event: ClipboardEvent): Observable<string> {
    if (!this.takesMediaNow()) return EMPTY;
    const files = Array.from(event.clipboardData?.files ?? []);
    if (files.some((file) => this.isTaken(file) || this.isRefused(file))) {
      event.preventDefault();
      this.pick(files);
      return EMPTY;
    }
    const pasted = event.clipboardData?.getData('text/plain') ?? '';
    return WEB_ADDRESS.test(pasted.trim()) ? this.takeAddress(pasted) : EMPTY;
  }

  private takeImages(images: File[]): void {
    if (this.attachments.hasVideo()) {
      this.refuse({ key: 'social.composer.media.besideVideo' });
      return;
    }
    this.leftOut.set(this.attachments.addFiles(images, this.lanes.attachLimit()));
  }

  private takeVideo(video: File, pickedCount: number): void {
    if (pickedCount > 1 || this.attachments.items().length > 0) {
      this.refuse({ key: 'social.composer.media.videoAlone' });
      return;
    }
    const cap = this.lanes.videoCap();
    if (video.size > cap) {
      const params = { megabytes: megabytesWithin(cap) };
      this.refuse({ key: 'social.composer.media.videoOverCap', params });
      return;
    }
    this.attachments.addVideo(video);
  }

  /** Beside a video only an address that names an image file is refused; any other is text. */
  private takeAddress(pasted: string): Observable<string> {
    const address = pasted.trim();
    this.forgetLastPick();
    if (this.attachments.hasVideo()) {
      if (IMAGE_FILE_PATH.test(address)) this.refuse({ key: 'social.composer.media.besideVideo' });
      return EMPTY;
    }
    return this.attachments.addUrl(address).pipe(
      filter(Boolean),
      map(() => pasted),
    );
  }

  private refuse(notice: MediaNotice): void {
    this.lastRefusal.set(notice);
  }

  private forgetLastPick(): void {
    this.lastRefusal.set(null);
    this.leftOut.set(0);
  }

  private isTaken(file: File): boolean {
    if (matchesAccept(file, ACCEPTED_IMAGE_TYPES)) return true;
    return this.takesVideo() && this.isVideo(file);
  }

  private isRefused(file: File): boolean {
    return this.refusesVideo() && this.isVideo(file);
  }

  private isVideo(file: File): boolean {
    return matchesAccept(file, file.type === '' ? UNTYPED_VIDEO_NAMES : ACCEPTED_VIDEO_TYPES);
  }

  private enterDrag(event: DragEvent): void {
    if (!this.carriesFiles(event)) return;
    event.preventDefault();
    if (!this.takesMediaNow()) return;
    this.dragDepth += 1;
    this.dragging.set(true);
  }

  /** Held even when not taken, or the browser opens the dropped file and the draft is lost. */
  private overDrag(event: DragEvent): void {
    if (!this.carriesFiles(event)) return;
    event.preventDefault();
    if (this.takesMediaNow() || event.dataTransfer === null) return;
    event.dataTransfer.dropEffect = 'none';
  }

  private leaveDrag(): void {
    this.dragDepth = Math.max(0, this.dragDepth - 1);
    this.dragging.set(this.dragDepth > 0);
  }

  private dropFiles(event: DragEvent): void {
    if (!this.carriesFiles(event)) return;
    event.preventDefault();
    this.dragDepth = 0;
    this.dragging.set(false);
    this.pick(Array.from(event.dataTransfer?.files ?? []));
  }

  private takesMediaNow(): boolean {
    return this.takesMedia() && !this.locked();
  }

  private carriesFiles(event: DragEvent): boolean {
    return event.dataTransfer?.types.includes('Files') === true;
  }
}
