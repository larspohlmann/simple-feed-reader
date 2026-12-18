import { DOCUMENT } from '@angular/common';
import { ChangeDetectionStrategy, Component, ElementRef, inject, input } from '@angular/core';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { ImageLightbox } from '../../shared/lightbox/image-lightbox.service';
import { DisclosureComponent } from '../../shared/disclosure/disclosure.component';
import { LightboxSlide } from '../../shared/lightbox/lightbox-slide';

/** A step beside its screenshot: `send-to-reader/<image>.webp`, and `<image>-large.webp` at twice its size. */
export interface IllustratedStep {
  readonly textKey: string;
  readonly altKey: string;
  readonly image: string;
  readonly width: number;
  readonly height: number;
}

@Component({
  selector: 'app-illustrated-steps',
  imports: [DisclosureComponent, TranslocoPipe],
  templateUrl: './illustrated-steps.component.html',
  styleUrl: './illustrated-steps.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class IllustratedStepsComponent {
  readonly steps = input.required<readonly IllustratedStep[]>();

  private readonly lightbox = inject(ImageLightbox);
  private readonly transloco = inject(TranslocoService);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);
  private readonly baseUri = inject(DOCUMENT).baseURI;

  protected enlarge(index: number): void {
    const origins = this.host.nativeElement.querySelectorAll<HTMLElement>('.tutorial-shot');
    const slides: LightboxSlide[] = this.steps().map((step, position) => ({
      src: new URL(`send-to-reader/${step.image}-large.webp`, this.baseUri).href,
      srcset: null,
      width: step.width * 2,
      height: step.height * 2,
      sizeKnown: true,
      alt: this.transloco.translate(step.altKey),
      caption: `${position + 1}. ${this.transloco.translate(step.textKey)}`,
      origin: origins.item(position),
    }));
    void this.lightbox.open({ slides, index });
  }
}
