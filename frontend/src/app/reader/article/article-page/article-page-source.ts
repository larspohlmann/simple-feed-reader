import { InjectionToken, Signal } from '@angular/core';
import { AudioTrack } from '../../audio-player.service';
import { EmbedTrackOrigin } from '../../audio/embed-track';
import { SocialNetworkName } from '../../../core/social-network';
import { ChapterDto, HeroImageDto, ImageRenditionDto } from '../../models';
import { SavedSummary, SummaryTarget } from '../summary/summary.models';

export interface ArticlePageBody {
  readonly html: string;
  readonly pageUrl: string | null;
  readonly network: SocialNetworkName | null;
}

export interface ArticlePageBodyAudio {
  readonly enclosureUrl: string | null;
  readonly chapters: ChapterDto[];
  readonly track: AudioTrack | null;
  readonly origin: EmbedTrackOrigin | null;
}

export interface ArticlePageFailure {
  readonly messageKey: string;
  readonly quiet: boolean;
  readonly detail: string | null;
  readonly lostConnection: boolean;
}

export interface ArticlePageFavicon {
  readonly url: string | null;
  readonly avatarUrl: string | null;
}

export interface ArticlePagePaywall {
  readonly url: string | null;
}

/** What an article page shows, whichever view fills it. */
export interface ArticlePageSource {
  readonly key: Signal<string>;
  readonly url: Signal<string | null>;
  /** Where "open original" goes; `url` stays the address a share names. */
  readonly openUrl: Signal<string | null>;
  readonly title: Signal<string>;
  readonly shareTitle: Signal<string>;
  readonly titleHidden: Signal<boolean>;
  readonly nameplate: Signal<string>;
  readonly favicon: Signal<ArticlePageFavicon | null>;
  readonly body: Signal<ArticlePageBody | null>;
  readonly bodyAudio: Signal<ArticlePageBodyAudio | null>;
  readonly lead: Signal<HeroImageDto | null>;
  readonly leadVersions: Signal<readonly ImageRenditionDto[]>;
  readonly paywall: Signal<ArticlePagePaywall | null>;
  readonly loading: Signal<boolean>;
  readonly canRefresh: Signal<boolean>;
  readonly failure: Signal<ArticlePageFailure | null>;
  readonly socialPost: Signal<boolean>;
  readonly summaryTarget: Signal<SummaryTarget | null>;
  readonly savedSummary: Signal<SavedSummary | null>;
  readonly summaryText: Signal<string>;
  dropLead(): void;
  reload(): void;
  /** Keeps a finished summary with the article it is of, which need not be the one shown by then. */
  keepSummary(target: SummaryTarget, summary: SavedSummary): void;
}

export const ARTICLE_PAGE_SOURCE = new InjectionToken<ArticlePageSource>('ArticlePageSource');
