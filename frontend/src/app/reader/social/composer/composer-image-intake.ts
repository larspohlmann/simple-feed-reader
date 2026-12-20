import { Injectable, computed, inject, signal } from '@angular/core';
import { EMPTY, Observable, filter, map } from 'rxjs';
import { SOCIAL_NETWORK_NAMES } from '../../../core/social-network';
import { matchesAccept } from '../../../shared/file-drop/matches-accept';
import { ComposerAttachments } from './composer-attachments';
import { ComposerLanes } from './composer-lanes';

export const ACCEPTED_IMAGE_TYPES = 'image/jpeg,image/png,image/webp,image/gif';
const IMAGE_ADDRESS = /^https?:\/\/\S+$/i;

/** Takes images from the picker, a drop and the clipboard into the dialog's attachments. */
@Injectable()
export class ComposerImageIntake {
  private readonly attachments = inject(ComposerAttachments);
  private readonly lanes = inject(ComposerLanes);
  private dragDepth = 0;

  readonly locked = signal(false);
  readonly leftOut = signal(0);
  readonly dragging = signal(false);
  readonly takesMedia = computed(() =>
    this.lanes.active().some((lane) => lane.context()?.media != null),
  );
  readonly warnings = computed(() =>
    this.lanes.active().flatMap((lane) => {
      const key = lane.mediaWarning();
      return key === null
        ? []
        : [{ key, lane: lane.network, network: SOCIAL_NETWORK_NAMES[lane.network] }];
    }),
  );

  pick(files: File[]): void {
    if (!this.takesImagesNow()) return;
    const images = files.filter((file) => matchesAccept(file, ACCEPTED_IMAGE_TYPES));
    if (images.length === 0) return;
    this.leftOut.set(this.attachments.addFiles(images, this.lanes.attachLimit()));
  }

  enterDrag(event: DragEvent): void {
    if (!this.carriesFiles(event)) return;
    event.preventDefault();
    if (!this.takesImagesNow()) return;
    this.dragDepth += 1;
    this.dragging.set(true);
  }

  /** Held even when not taken, or the browser opens the dropped file and the draft is lost. */
  overDrag(event: DragEvent): void {
    if (!this.carriesFiles(event)) return;
    event.preventDefault();
    if (this.takesImagesNow() || event.dataTransfer === null) return;
    event.dataTransfer.dropEffect = 'none';
  }

  leaveDrag(): void {
    this.dragDepth = Math.max(0, this.dragDepth - 1);
    this.dragging.set(this.dragDepth > 0);
  }

  dropFiles(event: DragEvent): void {
    if (!this.carriesFiles(event)) return;
    event.preventDefault();
    this.dragDepth = 0;
    this.dragging.set(false);
    this.pick(Array.from(event.dataTransfer?.files ?? []));
  }

  /** Emits the pasted text once it turned out to be an image address and became an attachment. */
  paste(event: ClipboardEvent): Observable<string> {
    if (!this.takesImagesNow()) return EMPTY;
    const files = Array.from(event.clipboardData?.files ?? []);
    if (files.some((file) => matchesAccept(file, ACCEPTED_IMAGE_TYPES))) {
      event.preventDefault();
      this.pick(files);
      return EMPTY;
    }
    const pasted = event.clipboardData?.getData('text/plain') ?? '';
    if (!IMAGE_ADDRESS.test(pasted.trim())) return EMPTY;
    return this.attachments.addUrl(pasted.trim()).pipe(
      filter(Boolean),
      map(() => pasted),
    );
  }

  private takesImagesNow(): boolean {
    return this.takesMedia() && !this.locked();
  }

  private carriesFiles(event: DragEvent): boolean {
    return event.dataTransfer?.types.includes('Files') === true;
  }
}
