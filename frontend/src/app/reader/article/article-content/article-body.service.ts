import {
  DestroyRef,
  ElementRef,
  Injectable,
  Injector,
  NgZone,
  Signal,
  computed,
  effect,
  inject,
  signal,
} from '@angular/core';
import { TranslocoService } from '@jsverse/transloco';
import { ImageProxyService } from '../../../shared/proxied-image/image-proxy.service';
import { PageLayer } from '../../../shared/scroll-host/page-layer';
import { decorateArticle } from '../decorators/decorate-article';
import { releaseHlsStreams } from '../../media/hls-streams';
import { ListAutoplayCoordinator } from '../../media/autoplay/list-autoplay-coordinator';
import { HandPlayedMedia } from '../../media/autoplay/hand-played-media';
import { reloadEmbedFrame, withScriptablePlayer } from '../../media/media-embeds';
import { AudioPlayerService, AudioTrack } from '../../audio-player.service';
import { EmbedMedia, embedMediaOfFrame } from '../../audio/embed-media';
import { EmbedTrackOrigin } from '../../audio/embed-track';
import { EMBED_BOX } from '../decorators/player-box';
import { rewriteLinks } from '../decorators/own-instance-body-links';
import { ownInstanceUrl } from '../../own-instance/own-instance-url';
import { OwnInstanceLinks } from '../../own-instance/own-instance-links.service';
import { SocialNetworkName } from '../../../core/social-network';
import { ChapterDto } from '../../models';
import { EmbedDetailsApi } from '../../embed-details-api';
import { ArticleChapters, apiPlayerFrame, chapterFrames } from './article-chapters';
import { ArticleIslands, isInIsland } from './article-islands';
import { ListenLauncher } from '../../audio/listen-launcher';
import { ArticleBodyAudio } from './article-body-audio';
import { ArticleEmbedAudio } from './article-embed-audio';
import { ArticleNarration } from './article-narration';
import { ArticleSlideshows } from './article-slideshows';
import { ArticlePlayerBars } from './article-player-bars';
import { ArticleUnplayableVideos } from './article-unplayable-videos';
import { ArticleEmbedDetails } from './article-embed-details';
import { ArticleBodyPictures } from './article-body-pictures';
import { ArticleLightbox } from '../lightbox/article-lightbox.service';
import { StoredImages } from '../../../offline/images/stored-images.service';
import { DEFERRED_SRC_ATTRIBUTE } from '../../../offline/images/stored-image-source';

interface ChapteredEmbed {
  readonly frame: HTMLIFrameElement;
  readonly media: EmbedMedia;
}

export interface ArticleBodyParts {
  readonly content: Signal<ElementRef<HTMLElement> | undefined>;
  readonly html: Signal<string>;
  readonly pageUrl: () => string | null;
  readonly network: () => SocialNetworkName | null;
  readonly enclosureUrl: () => string | null;
  readonly chapters: () => ChapterDto[];
  readonly audioTrack: () => AudioTrack | null;
  readonly origin: () => EmbedTrackOrigin | null;
  readonly decorated: (host: HTMLElement) => void;
}

@Injectable()
export class ArticleBody {
  private readonly injector = inject(Injector);
  private readonly zone = inject(NgZone);
  private readonly media = new HandPlayedMedia(inject(ListAutoplayCoordinator));
  private readonly audio = inject(AudioPlayerService);
  private readonly links = inject(OwnInstanceLinks);
  private readonly transloco = inject(TranslocoService);
  private readonly islands = new ArticleIslands(this.injector);
  private readonly unplayableVideos = new ArticleUnplayableVideos(this.islands, this.transloco);
  private readonly playerBars = new ArticlePlayerBars(this.islands);
  private readonly narration = new ArticleNarration(this.islands);
  private readonly slideshows = new ArticleSlideshows(this.islands);
  private readonly pictures = new ArticleBodyPictures(inject(ArticleLightbox), () =>
    this.transloco.translate('lightbox.enlarge'),
  );
  private readonly chapters = new ArticleChapters(this.audio, this.islands, this.injector);
  private readonly launcher = inject(ListenLauncher);
  private readonly embedAudio = new ArticleEmbedAudio(this.audio, this.launcher);
  private readonly bodyAudio = new ArticleBodyAudio(this.islands, this.audio, this.launcher);
  private readonly embedDetails = new ArticleEmbedDetails(inject(EmbedDetailsApi), this.audio);
  private readonly storedImages = inject(StoredImages);
  private readonly pageLayer = inject(PageLayer, { optional: true });
  private content: ArticleBodyParts['content'] = signal(undefined);

  constructor() {
    const onKeydown = (event: KeyboardEvent): void => {
      if (!this.pageLayer?.covered()) this.playerBars.toggleCinemaByKey(event);
    };
    this.zone.runOutsideAngular(() => document.addEventListener('keydown', onKeydown));
    inject(DestroyRef).onDestroy(() => document.removeEventListener('keydown', onKeydown));
  }

  connect(parts: ArticleBodyParts): void {
    this.content = parts.content;
    this.recoverFailedMedia(parts);
    this.decorateEachRender(parts);
    this.openLinksOnOwnInstance(parts);
  }

  /** Stops every embed's player, whichever provider's: most take no command to pause. */
  quiet(): void {
    const frames = this.content()?.nativeElement.querySelectorAll<HTMLIFrameElement>(
      `${EMBED_BOX} iframe[src]`,
    );
    for (const frame of Array.from(frames ?? [])) reloadEmbedFrame(frame);
    this.chapters.followReloadedFrames();
  }

  /** Body media arrive as server HTML, so one capturing listener gives images the proxy
   *  fallback and failed videos a link out (error events do not bubble). */
  private recoverFailedMedia(parts: ArticleBodyParts): void {
    effect(
      (onCleanup) => {
        const content = parts.content()?.nativeElement;
        if (!content) return;
        const recover = (event: Event) => {
          if (event.target instanceof Element && isInIsland(event.target)) return;
          if (event.target instanceof HTMLImageElement) {
            void this.injector.get(ImageProxyService).recover(event.target);
            return;
          }
          this.unplayableVideos.fail(event.target, parts.pageUrl());
        };
        content.addEventListener('error', recover, true);
        onCleanup(() => content.removeEventListener('error', recover, true));
      },
      { injector: this.injector },
    );
  }

  /** Re-decorate whenever the rendered HTML changes (new article, or Reader/Original toggle),
   *  releasing the swapped-out body's streams; the effect never re-runs under a playing video. */
  private decorateEachRender(parts: ArticleBodyParts): void {
    const chapters = computed(parts.chapters, { equal: sameChapters });
    effect(
      (onCleanup) => {
        parts.html();
        const chapterList = chapters();
        // The container is the render signal when the HTML string repeats (#101).
        const content = parts.content()?.nativeElement;
        if (!content) return;
        let cancelled = false;
        onCleanup(() => {
          cancelled = true;
          this.releaseRender(content);
        });
        queueMicrotask(() => {
          const host = parts.content()?.nativeElement;
          if (!host || cancelled) return;
          this.afterStoredImagesShow(host, () => {
            if (!cancelled) this.render(parts, host, chapterList);
          });
        });
      },
      { injector: this.injector },
    );
  }

  /** Runs apart from the render effect: the account can arrive after the body rendered, and a
   *  re-render would release the streams under a playing video. */
  private openLinksOnOwnInstance(parts: ArticleBodyParts): void {
    effect(
      (onCleanup) => {
        parts.html();
        const instances = this.links.instances();
        const mentionsAreMastodon = parts.network() === 'mastodon';
        if (!parts.content()?.nativeElement) return;
        let cancelled = false;
        onCleanup(() => (cancelled = true));
        queueMicrotask(() => {
          const host = parts.content()?.nativeElement;
          if (!host || cancelled) return;
          rewriteLinks(host, (href, text) =>
            ownInstanceUrl(href, mentionsAreMastodon ? { mastodonLinkText: text } : {}, instances),
          );
        });
      },
      { injector: this.injector },
    );
  }

  private releaseRender(content: HTMLElement): void {
    releaseHlsStreams(content);
    this.media.forgetAll();
    this.chapters.forget();
    this.islands.releaseAll();
    this.embedDetails.release();
    this.pictures.release();
  }

  private afterStoredImagesShow(host: HTMLElement, then: () => void): void {
    const deferred = Array.from(
      host.querySelectorAll<HTMLImageElement>(`img[${DEFERRED_SRC_ATTRIBUTE}]`),
    );
    if (deferred.length === 0) return then();
    void Promise.all(deferred.map((image) => this.showStoredImage(image))).then(then);
  }

  private async showStoredImage(image: HTMLImageElement): Promise<void> {
    const url = image.getAttribute(DEFERRED_SRC_ATTRIBUTE) ?? '';
    image.setAttribute('src', (await this.storedImages.findObjectUrl(url)) ?? url);
  }

  private render(parts: ArticleBodyParts, host: HTMLElement, chapterList: ChapterDto[]): void {
    const track = parts.audioTrack();
    decorateArticle(host, {
      enclosureUrl: parts.enclosureUrl(),
      embedSource: (url) => withScriptablePlayer(url, window.location.origin),
    });
    const listen = this.embedAudio.actions({
      origin: parts.origin(),
      detailsOf: (media) => this.embedDetails.detailsOf(media.url),
      onListened: (listened) => this.chapters.followTrack(listened),
    });
    this.zone.run(() => {
      this.playerBars.mount(host, listen);
      this.unplayableVideos.mount(host, parts.pageUrl());
      this.narration.mount(host);
      this.bodyAudio.mount(host, parts.origin());
      this.slideshows.mount(host);
      this.pictures.mount(host);
      this.attachBodyChapters(host, chapterList, track);
    });
    this.zone.runOutsideAngular(() => {
      this.loadEmbedDetails(chapterFrames(host));
      this.media.follow(host);
    });
    parts.decorated(host);
  }

  /** Before any fetched list, so the body's chapters are the one list under their frame. */
  private attachBodyChapters(
    host: HTMLElement,
    chapterList: ChapterDto[],
    track: AudioTrack | null,
  ): void {
    if (track) return;
    // Only decoration gives the player frame its API flag, so the embed is resolved after it.
    const chaptered = chapteredEmbedOf(host, chapterList);
    if (!chaptered) return;
    // A video queued from a list row gains its chapters once its article opens (#1810).
    this.embedDetails.seed(chaptered.media.url, chapterList);
    this.chapters.attachToFrame(chaptered.frame, chapterList);
  }

  private loadEmbedDetails(frames: HTMLIFrameElement[]): void {
    this.embedDetails.load(frames, (frame, details) =>
      this.chapters.attachToFrame(frame, details.chapters),
    );
  }
}

/** The embed the body's chapters belong to when no episode owns them: the first video player. */
function chapteredEmbedOf(host: HTMLElement, chapters: ChapterDto[]): ChapteredEmbed | null {
  const frame = chapters.length > 0 ? apiPlayerFrame(host) : null;
  const media = frame ? embedMediaOfFrame(frame) : null;
  return frame && media ? { frame, media } : null;
}

function sameChapters(left: ChapterDto[], right: ChapterDto[]): boolean {
  return (
    left.length === right.length &&
    left.every(
      (chapter, index) =>
        chapter.startSeconds === right[index].startSeconds && chapter.title === right[index].title,
    )
  );
}
