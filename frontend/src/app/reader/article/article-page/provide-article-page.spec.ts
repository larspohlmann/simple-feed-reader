import { Injectable } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { AUTOPLAY_REGION } from '../../media/autoplay/autoplay-region';
import { StubArticlePageSource } from '../../../../testing/article-page-source-testing';
import { ARTICLE_PAGE_SOURCE } from './article-page-source';
import { ArticleLightbox } from '../lightbox/article-lightbox.service';
import { PostMediaLightbox } from '../../../shared/lightbox/post-media-lightbox';
import { ImageProxyService } from '../../../shared/proxied-image/image-proxy.service';
import { ImageLightbox } from '../../../shared/lightbox/image-lightbox.service';
import { noAutoplayRegion, provideArticlePage } from './provide-article-page';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';

@Injectable()
class FakePageSource extends StubArticlePageSource {
  constructor() {
    super();
  }
}

describe('provideArticlePage', () => {
  it('hands the page the view’s own source instance', () => {
    TestBed.configureTestingModule({
      providers: [
        provideConnectivityForTest(),
        FakePageSource,
        provideArticlePage({ source: FakePageSource, autoplayRegion: noAutoplayRegion }),
      ],
    });

    expect(TestBed.inject(ARTICLE_PAGE_SOURCE)).toBe(TestBed.inject(FakePageSource));
  });

  it('builds the autoplay region from the view’s factory', () => {
    const region = () => undefined;
    TestBed.configureTestingModule({
      providers: [
        provideConnectivityForTest(),
        FakePageSource,
        provideArticlePage({ source: FakePageSource, autoplayRegion: () => region }),
      ],
    });

    expect(TestBed.inject(AUTOPLAY_REGION)).toBe(region);
  });

  it('opens post media through the view’s own article lightbox', () => {
    TestBed.configureTestingModule({
      providers: [
        provideConnectivityForTest(),
        FakePageSource,
        { provide: ImageProxyService, useValue: {} },
        { provide: ImageLightbox, useValue: {} },
        provideArticlePage({ source: FakePageSource, autoplayRegion: noAutoplayRegion }),
      ],
    });

    expect(TestBed.inject(PostMediaLightbox)).toBe(TestBed.inject(ArticleLightbox));
  });
});
