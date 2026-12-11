import { Directive, ElementRef, Injector, computed, inject, input, output } from '@angular/core';
import { ImageProxyService } from './image-proxy.service';
import { StoredImages } from '../../offline/images/stored-images.service';
import { storedImageSource } from '../../offline/images/stored-image-source';

/** An <img> that shows a stored image's device copy, and retries any other through the backend proxy before it counts as broken. */
@Directive({
  selector: 'img[appProxiedImage]',
  host: {
    '[attr.src]': 'shownSrc()',
    '[attr.data-stored-src]': 'storedUrl()',
    '(error)': 'onError()',
  },
})
export class ProxiedImageDirective {
  readonly src = input.required<string>();
  readonly appProxiedImageFallback = input(true);
  readonly imageFailed = output<void>();

  private readonly storedImages = inject(StoredImages);
  protected readonly shownSrc = storedImageSource(this.src);
  protected readonly storedUrl = computed(() =>
    this.storedImages.isStored(this.src()) ? this.src() : null,
  );

  private readonly image = inject<ElementRef<HTMLImageElement>>(ElementRef).nativeElement;
  // Resolved on the first error only, so hosts rendered without HttpClient never need one.
  private readonly injector = inject(Injector);

  protected onError(): void {
    if (!this.appProxiedImageFallback()) {
      this.imageFailed.emit();
      return;
    }
    void this.injector
      .get(ImageProxyService)
      .recover(this.image)
      .then((outcome) => {
        if (outcome === 'failed') this.imageFailed.emit();
      });
  }
}
