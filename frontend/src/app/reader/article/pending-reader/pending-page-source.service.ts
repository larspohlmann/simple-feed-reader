import { Injectable, signal } from '@angular/core';
import {
  ArticlePageBody,
  ArticlePageBodyAudio,
  ArticlePageFailure,
  ArticlePageFavicon,
  ArticlePagePaywall,
  ArticlePageSource,
} from '../article-page/article-page-source';
import { HeroImageDto, ImageRenditionDto } from '../../models';
import { SavedSummary, SummaryTarget } from '../summary/summary.models';

/** The article page of a page still on its way: it never finishes loading. */
@Injectable()
export class PendingPageSource implements ArticlePageSource {
  readonly key = signal('pending').asReadonly();
  readonly url = signal<string | null>(null).asReadonly();
  readonly openUrl = signal<string | null>(null).asReadonly();
  readonly title = signal('').asReadonly();
  readonly shareTitle = signal('').asReadonly();
  readonly titleHidden = signal(false).asReadonly();
  readonly nameplate = signal('').asReadonly();
  readonly favicon = signal<ArticlePageFavicon | null>(null).asReadonly();
  readonly body = signal<ArticlePageBody | null>(null).asReadonly();
  readonly bodyAudio = signal<ArticlePageBodyAudio | null>(null).asReadonly();
  readonly lead = signal<HeroImageDto | null>(null).asReadonly();
  readonly expectedLeadRatio = signal<number | null>(null).asReadonly();
  readonly leadVersions = signal<readonly ImageRenditionDto[]>([]).asReadonly();
  readonly paywall = signal<ArticlePagePaywall | null>(null).asReadonly();
  readonly loading = signal(true).asReadonly();
  readonly canRefresh = signal(false).asReadonly();
  readonly failure = signal<ArticlePageFailure | null>(null).asReadonly();
  readonly socialPost = signal(false).asReadonly();
  readonly summaryTarget = signal<SummaryTarget | null>(null).asReadonly();
  readonly savedSummary = signal<SavedSummary | null>(null).asReadonly();
  readonly summaryText = signal('').asReadonly();

  dropLead(): void {
    return undefined;
  }

  reload(): void {
    return undefined;
  }
}
