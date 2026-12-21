import { provideSocialAccounts } from './social-accounts-testing';
import { Provider, signal } from '@angular/core';
import { ListAutoplayService } from '../app/core/preferences/list-autoplay.service';
import { ArticlePostActions } from '../app/reader/article/post-actions/article-post-actions.service';
import { ImageProxyService } from '../app/shared/proxied-image/image-proxy.service';
import { failingImageProxy } from './image-proxy-testing';
import { ArticleSummaryApi } from '../app/reader/article/summary/article-summary-api';
import { EMPTY } from 'rxjs';
import { UrlOpener } from '../app/reader/shell/url-opener.service';
import { EntryBodyService } from '../app/reader/article/content/entry-body.service';
import {
  NO_SUMMARY_AVAILABILITY,
  SummaryAvailabilityService,
} from '../app/core/summary-availability.service';

/** A `UrlOpener` that opens nothing; the shell provides the real one. */
export function provideInertUrlOpener(): Provider {
  return { provide: UrlOpener, useValue: { openFromArticle: () => EMPTY } };
}

/** The collaborators an article page's shell reaches for, stubbed inert. */
export function provideArticlePageStubs(): Provider[] {
  return [
    { provide: ListAutoplayService, useValue: { enabled: signal(false) } },
    provideSocialAccounts(),
    { provide: ArticlePostActions, useValue: {} },
    { provide: ImageProxyService, useValue: failingImageProxy() },
    { provide: ArticleSummaryApi, useValue: { generate: jest.fn() } },
    { provide: EntryBodyService, useValue: {} },
    provideInertUrlOpener(),
    {
      provide: SummaryAvailabilityService,
      useValue: { summaries: signal(NO_SUMMARY_AVAILABILITY).asReadonly(), apply: jest.fn() },
    },
  ];
}

/** Let the content-processing microtask and any follow-up effect settle. */
export async function settleContent(fixture: { detectChanges(): void }): Promise<void> {
  await Promise.resolve();
  fixture.detectChanges();
  await Promise.resolve();
}

// 660 words read as "≈ 3 min".
export function longArticleHtml(words = 660): string {
  return `<p>${Array.from({ length: words }, (_, index) => `w${index}`).join(' ')}</p>`;
}
