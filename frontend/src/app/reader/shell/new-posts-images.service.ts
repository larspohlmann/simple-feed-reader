import { Injectable, effect, inject } from '@angular/core';
import { injectTabHidden } from '../../core/tab-visibility';
import { renditionSrcset } from '../list/preview-image';
import {
  COVER_BOX_SIZES,
  FULL_COLUMN_SIZES,
  SPLIT_SIDE_IMAGE_SIZES,
} from '../list/rendition-sizes';
import { EntryDto } from '../models';
import { ReadingLayoutService } from '../reading-layout.service';
import { leadOf } from '../state/list-item';
import { NewPostsWatch } from './new-posts-watch.service';

/** About a screenful of posts. */
const PRELOADED_IMAGES = 6;

/** Loads the first pictures of the posts on offer, so that they stand there when the reader asks for them (#3328).
 *  Injected for its effect. */
@Injectable()
export class NewPostsImages {
  private readonly layout = inject(ReadingLayoutService);
  private readonly tabHidden = injectTabHidden();
  private readonly waitingRows = inject(NewPostsWatch).waitingRows;
  private readonly requestedUrls = new Set<string>();

  private readonly _preload = effect(() => {
    if (this.tabHidden()) return;
    this.waitingRows()
      .map(leadOf)
      .filter(({ imageUrl }) => imageUrl)
      .slice(0, PRELOADED_IMAGES)
      .forEach((entry, index) => this.preload(entry, this.guessSizes(index)));
  });

  private preload({ imageUrl, imageRenditions }: EntryDto, sizes: string): void {
    if (imageUrl === null || this.requestedUrls.has(imageUrl)) return;
    this.requestedUrls.add(imageUrl);
    const image = new Image();
    image.referrerPolicy = 'no-referrer';
    image.sizes = sizes;
    image.srcset = renditionSrcset(imageRenditions) ?? '';
    image.src = imageUrl;
  }

  /** The posts are not laid out yet; the magazine mostly opens on one full-column picture and goes on with splits. */
  private guessSizes(index: number): string {
    if (this.layout.mode() !== 'magazine') return COVER_BOX_SIZES;
    return index === 0 ? FULL_COLUMN_SIZES : SPLIT_SIDE_IMAGE_SIZES;
  }
}
