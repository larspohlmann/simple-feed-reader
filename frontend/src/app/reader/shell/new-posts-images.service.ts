import { Injectable, computed, effect, inject } from '@angular/core';
import { injectTabHidden } from '../../core/tab-visibility';
import { entryImage, renditionSrcset } from '../list/preview-image';
import { COVER_BOX_SIZES, FULL_COLUMN_SIZES } from '../list/rendition-sizes';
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

  private readonly firstWithImage = computed(() =>
    this.waitingRows()
      .map(leadOf)
      .filter((entry) => entryImage(entry) !== null)
      .slice(0, PRELOADED_IMAGES),
  );

  private readonly _preload = effect(() => {
    if (this.tabHidden()) return;
    this.firstWithImage().forEach((entry) => this.preload(entry));
  });

  /** A post's block, and so its picture's width, is not known yet: the magazine leads with full-column ones. */
  private preload(entry: EntryDto): void {
    const { url } = entryImage(entry)!;
    if (this.requestedUrls.has(url)) return;
    this.requestedUrls.add(url);
    const image = new Image();
    image.referrerPolicy = 'no-referrer';
    const srcset = renditionSrcset(entry.imageRenditions);
    if (srcset !== null) {
      image.sizes = this.layout.mode() === 'magazine' ? FULL_COLUMN_SIZES : COVER_BOX_SIZES;
      image.srcset = srcset;
    }
    image.src = url;
  }
}
