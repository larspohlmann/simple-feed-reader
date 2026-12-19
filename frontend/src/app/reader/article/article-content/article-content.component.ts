import {
  Component,
  ElementRef,
  computed,
  inject,
  input,
  output,
  signal,
  ChangeDetectionStrategy,
} from '@angular/core';
import { translateSignal } from '@jsverse/transloco';
import { ArticleBody } from './article-body.service';
import { AudioTrack } from '../../audio-player.service';
import { EmbedTrackOrigin } from '../../audio/embed-track';
import { SocialNetworkName } from '../../../core/social-network';
import { ChapterDto } from '../../models';
import { ServerHtmlDirective } from '../../../shared/server-html/server-html.directive';
import { injectOffline } from '../../../offline/connectivity.service';

/** The article body: its typography and every decoration `ArticleBody` gives it. */
@Component({
  selector: 'app-article-content',
  template: '',
  styleUrls: ['./article-content.component.scss'],
  providers: [ArticleBody],
  hostDirectives: [{ directive: ServerHtmlDirective, inputs: ['appServerHtml: html'] }],
  changeDetection: ChangeDetectionStrategy.Eager,
  host: {
    class: 'content',
    '[class.offline]': 'offline()',
    '[style.--needs-connection]': 'needsConnection()',
  },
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

  readonly element = inject<ElementRef<HTMLElement>>(ElementRef);
  protected readonly offline = injectOffline();
  private readonly needsConnectionLabel = translateSignal('reader.needsConnection');
  protected readonly needsConnection = computed(() => JSON.stringify(this.needsConnectionLabel()));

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
