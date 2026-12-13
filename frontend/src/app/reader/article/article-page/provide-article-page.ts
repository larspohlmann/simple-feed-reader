import { Provider, Type } from '@angular/core';
import { ListAutoplayCoordinator } from '../../media/autoplay/list-autoplay-coordinator';
import { UnlockedVideoElements } from '../../media/autoplay/unlocked-video-elements';
import { AUTOPLAY_REGION, AutoplayRegion } from '../../media/autoplay/autoplay-region';
import { ARTICLE_PAGE_SOURCE, ArticlePageSource } from './article-page-source';
import { ArticleLightbox } from '../lightbox/article-lightbox.service';
import { ArticleSummaryActions } from '../summary/article-summary-actions';
import { PostMediaLightbox } from '../../../shared/lightbox/post-media-lightbox';

/** The services a view's projected parts share with its article page. */
export function provideArticlePage(page: {
  readonly source: Type<ArticlePageSource>;
  readonly autoplayRegion: () => AutoplayRegion;
}): Provider[] {
  return [
    { provide: ARTICLE_PAGE_SOURCE, useExisting: page.source },
    ListAutoplayCoordinator,
    UnlockedVideoElements,
    { provide: AUTOPLAY_REGION, useFactory: page.autoplayRegion },
    ArticleLightbox,
    ArticleSummaryActions,
    { provide: PostMediaLightbox, useExisting: ArticleLightbox },
  ];
}

export function noAutoplayRegion(): AutoplayRegion {
  return () => undefined;
}
