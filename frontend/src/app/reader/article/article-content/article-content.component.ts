import { Component, ElementRef, computed, inject, input, output, signal } from '@angular/core';
import { DomSanitizer } from '@angular/platform-browser';
import { ArticleBody } from './article-body.service';
import { AudioTrack } from '../../audio-player.service';
import { EmbedTrackOrigin } from '../../audio/embed-track';
import { SocialNetworkName } from '../../../core/social-network';
import { ChapterDto } from '../../models';
import { trustSanitizedBody } from './trusted-body';

/** The article body: its typography and every decoration `ArticleBody` gives it. */
@Component({
  selector: 'app-article-content',
  template: '',
  styleUrls: ['./article-content.component.scss'],
  providers: [ArticleBody],
  host: { class: 'content', '[innerHTML]': 'body()' },
})
export class ArticleContentComponent {
  readonly html = input.required<string>();
  readonly pageUrl = input.required<string | null>();
  readonly network = input<SocialNetworkName | null>(null);
  readonly enclosureUrl = input<string | null>(null);
  readonly chapters = input<ChapterDto[]>([]);
  readonly audioTrack = input<AudioTrack | null>(null);
  readonly origin = input<EmbedTrackOrigin | null>(null);
  readonly decorated = output<HTMLElement>();

  private readonly sanitizer = inject(DomSanitizer);
  protected readonly body = computed(() => trustSanitizedBody(this.sanitizer, this.html()));

  readonly element = inject<ElementRef<HTMLElement>>(ElementRef);

  constructor() {
    inject(ArticleBody).connect({
      content: signal(this.element),
      html: this.html,
      pageUrl: this.pageUrl,
      network: this.network,
      enclosureUrl: this.enclosureUrl,
      chapters: this.chapters,
      audioTrack: this.audioTrack,
      origin: this.origin,
      decorated: (host) => this.decorated.emit(host),
    });
  }
}
