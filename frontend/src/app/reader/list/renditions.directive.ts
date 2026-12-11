import { Directive, computed, inject, input, linkedSignal } from '@angular/core';
import { ImageRenditionDto } from '../models';
import { renditionSrcset } from './preview-image';
import { StoredImages } from '../../offline/images/stored-images.service';
import { storedImageSource } from '../../offline/images/stored-image-source';

/** Lets the browser load the smallest rendition that covers the image's rendered width;
 *  an image without renditions keeps its plain `src`, and a stored one shows its device copy alone. */
@Directive({
  selector: 'img[appRenditions]',
  exportAs: 'appRenditions',
  host: { '[attr.src]': 'shownSrc()', '[attr.srcset]': 'srcset()', '[attr.sizes]': 'sizes()' },
})
export class RenditionsDirective {
  readonly src = input.required<string>();
  readonly appRenditions = input.required<readonly ImageRenditionDto[] | undefined>();
  /** The image's rendered width as a `sizes` value, read off its block's CSS. Bind it
   *  (`[renditionSizes]="'132px'"`): a static attribute would also land in the DOM. */
  readonly renditionSizes = input.required<string>();

  private readonly storedImages = inject(StoredImages);
  /** Sync stores a rendition rather than the plain `src` when one is wide enough, so either may be on the device. */
  private readonly storedUrl = computed(() =>
    [this.src(), ...(this.appRenditions() ?? []).map(({ url }) => url)].find((url) =>
      this.storedImages.isStored(url),
    ),
  );
  protected readonly shownSrc = storedImageSource(computed(() => this.storedUrl() ?? this.src()));
  private readonly droppedToSrc = linkedSignal({
    source: this.appRenditions,
    computation: () => false,
  });
  protected readonly srcset = computed(() =>
    this.droppedToSrc() || this.storedUrl() !== undefined
      ? null
      : renditionSrcset(this.appRenditions()),
  );
  protected readonly sizes = computed(() =>
    this.srcset() === null ? null : this.renditionSizes(),
  );

  /** Drops a failed srcset so the browser retries the plain, verified `src`; false when
   *  there was none to drop, and the failure is the image's own. */
  fallBackToSrc(): boolean {
    if (this.srcset() === null) return false;
    this.droppedToSrc.set(true);
    return true;
  }
}
