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

type Picture = Pick<EntryDto, 'imageUrl' | 'imageRenditions'>;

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
      .map((item) => this.pickPicture(leadOf(item)))
      .filter(({ imageUrl }) => imageUrl)
      .slice(0, PRELOADED_IMAGES)
      .forEach((picture, index) => this.preload(picture, this.guessSizes(index)));
  });

  /** In the magazine a link share shows its card's picture, never its own (#3332). */
  private pickPicture(entry: EntryDto): Picture {
    const [card] = entry.linkCards;
    if (!card || entry.share !== 'link' || !this.showsMagazine()) return entry;
    return { imageUrl: card.imageUrl, imageRenditions: [] };
  }

  private preload({ imageUrl, imageRenditions }: Picture, sizes: string): void {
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
    if (!this.showsMagazine()) return COVER_BOX_SIZES;
    return index === 0 ? FULL_COLUMN_SIZES : SPLIT_SIDE_IMAGE_SIZES;
  }

  private showsMagazine(): boolean {
    return this.layout.mode() === 'magazine';
  }
}
