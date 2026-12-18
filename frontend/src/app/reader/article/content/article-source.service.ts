import { Injectable, computed, inject, signal, untracked } from '@angular/core';
import { Observable } from 'rxjs';
import { ArticleSiteDto, EntryDto, ReaderContent, ReaderFailure } from '../../models';
import { EntryBodyService } from './entry-body.service';
import { escapeHtml } from '../../../shared/escape-html';
import { ReaderContentService } from './reader-content.service';
import { ReaderLoad, ReaderLoadOutcome } from './reader-load';
import { ReaderModeService } from './reader-mode.service';
import { isPost } from '../../entry/entry-text';
import { articlePostMedia } from '../post-media/article-post-media';
import { textOf } from '../../../shared/text-of';
import { StoredImages } from '../../../offline/images/stored-images.service';
import { deferStoredImages } from '../../../offline/images/stored-image-source';
import { SavedSummary, SummarySource } from '../summary/summary.models';
import { plainTextOf, transcriptTextOf } from '../summary/body-text';

const NO_ARTICLE_REASONS: ReadonlySet<ReaderFailure['reason']> = new Set([
  'unextractable',
  'empty',
  'mismatch',
  'player_page',
]);

/** What the open article shows: the extracted reader article, or the feed's
 *  own body, and the load lifecycle between them. */
@Injectable()
export class ArticleSource {
  private readonly reader = inject(ReaderContentService);
  private readonly bodyService = inject(EntryBodyService);
  private readonly readerMode = inject(ReaderModeService);
  private readonly storedImages = inject(StoredImages);
  private readonly shownEntry = signal<EntryDto | null>(null);
  readonly entry = computed(() => this.shownEntry() ?? notShownYet());

  private readonly load = new ReaderLoad();

  readonly loading = this.load.loading;
  readonly failed = this.load.failed;
  readonly errorDetail = this.load.errorDetail;
  readonly lostConnection = this.load.lostConnection;
  private readonly article = this.load.article;
  readonly pageHoldsNoArticle = computed(() => {
    const failure = this.load.failure();
    return failure !== null && NO_ARTICLE_REASONS.has(failure.reason);
  });
  /** The backend's reason the reader fell back; null after a transport failure,
   *  which carries no payload. */
  readonly failureReason = computed(() => this.load.failure()?.reason ?? null);
  /** The reader body is the free preview of a paywalled article (#785). The
   *  original view shows the feed's own teaser, which needs no such note. */
  readonly paywalled = computed(
    () => this.readerMode.mode() === 'reader' && (this.article()?.paywalled ?? false),
  );
  readonly paywallUrl = computed(() => this.article()?.url || this.entry().url || null);
  /** Set when the original view's hero image fails to load, so a broken picture
   *  hides rather than leaving a torn placeholder. Reset on every entry change. */
  private readonly heroFailedState = signal(false);
  readonly heroFailed = this.heroFailedState.asReadonly();

  /**
   * The picture that leads the ORIGINAL view. The reader view carries its own
   * lead inside contentHtml now (#681), so it needs no hero element here; only
   * the original view, which renders the raw feed body, still gets one.
   */
  readonly hero = computed(() => {
    const source = this.load.payload();
    if (source === null || this.readerMode.mode() === 'reader') return null;
    const image = source.originalHero;
    return image === null || this.heroFailed() ? null : image;
  });

  /** The feed body for the open entry, fetched from the store on demand. Read
   *  unconditionally (not just in original mode) so the request starts the
   *  moment the entry opens, not only once the reader toggle falls back to it. */
  private readonly feedBody = computed(() => this.bodyService.body(this.entry().id)());

  /** Whether the feed body failed to load and reader mode has no extracted
   *  article to show instead — the one case with nothing already on screen to
   *  fall back to beyond the summary. */
  readonly feedBodyFailed = computed(() => {
    if (this.readerMode.mode() === 'reader' && this.article()) return false;
    return this.feedBody()?.status === 'error';
  });

  /** The page shows the feed body, which is still on its way; meanwhile it shows the summary. */
  readonly awaitingFeedBody = computed(
    () => !this.showsReaderArticle() && this.feedBody()?.status === 'loading',
  );

  private readonly feedBodyHtml = computed(() => {
    const body = this.feedBody();
    return body?.status === 'ok' ? body.html : null;
  });

  /** The open entry's chapters, which come with its feed body (#1808). */
  readonly chapters = computed(() => {
    const body = this.feedBody();
    return body?.status === 'ok' ? body.chapters : [];
  });

  /** The open episode's transcript, which comes with its feed body (#1809). */
  readonly transcript = computed(() => {
    const body = this.feedBody();
    return body?.status === 'ok' ? body.transcript : null;
  });

  /** With no show notes of its own, the transcript is what there is to read, so it opens. */
  readonly transcriptIsTheBody = computed(() => {
    const body = this.feedBody();
    return body?.status === 'ok' && body.transcript !== null && textOf(body.html) === '';
  });

  /** The site the entry's URL lives on, named and iconed by the reader's page once it has loaded. */
  readonly articleSite = computed<ArticleSiteDto | null>(() => {
    const body = this.feedBody();
    const detail = body?.status === 'ok' ? body.articleSite : null;
    if (detail === null) return null;
    const article = this.article();
    return {
      name: article?.siteName || detail.name,
      url: detail.url,
      iconUrl: article?.siteIconUrl ?? detail.iconUrl,
    };
  });

  readonly savedSummary = computed<SavedSummary | null>(() => {
    const body = this.feedBody();
    return body?.status === 'ok' ? body.summary : null;
  });

  /** Which text the page shows, so a summary records what it was written from. */
  readonly shownSource = computed<SummarySource>(() => {
    if (this.transcriptIsTheBody()) return 'transcript';
    return this.showsReaderArticle() ? 'reader' : 'original';
  });

  /** What a summary is written from: the transcript when it is the body, else the shown text. */
  readonly summaryText = computed(() => {
    const transcript = this.transcript();
    return this.transcriptIsTheBody() && transcript !== null
      ? transcriptTextOf(transcript)
      : plainTextOf(this.shownHtml());
  });

  private readonly showsReaderArticle = computed(
    () => this.readerMode.mode() === 'reader' && this.article() !== null,
  );

  /** Recomputes once when the library's first load lands; later stores stay untracked, so an open body never re-renders. */
  readonly displayHtml = computed(() => {
    this.storedImages.ready();
    return deferStoredImages(this.shownHtml(), untracked(this.storedImages.urls));
  });

  private readonly shownHtml = computed(() => {
    const article = this.article();
    if (this.showsReaderArticle() && article) return article.contentHtml;
    // The summary renders at once; the body (once the store fetches it)
    // replaces it in place, and a failed fetch leaves the summary standing.
    return this.feedBodyHtml() ?? escapeHtml(this.entry().summary ?? '');
  });

  /** The post's own media still to show under its body, once the body settled (#1656). */
  readonly postMedia = computed(() => {
    const entry = this.entry();
    const status = this.feedBody()?.status;
    if (status === undefined || status === 'loading') return [];
    return articlePostMedia(entry, this.feedBodyHtml() ?? '');
  });

  dropHero(): void {
    this.heroFailedState.set(true);
  }

  /** Show an entry; only a new id loads, so a same-entry reference churn keeps the load and the toggle. */
  show(entry: EntryDto): void {
    const shownId = untracked(this.shownEntry)?.id;
    this.shownEntry.set(entry);
    if (entry.id !== shownId) this.open(entry);
  }

  private open(entry: EntryDto): void {
    this.heroFailedState.set(false);
    this.readerMode.reset();
    if (!entry.url || isPost(entry)) {
      this.load.idle();
      this.readerMode.setOriginalOnly();
      return;
    }
    this.runLoad(this.reader.load(entry.id));
  }

  /** Drop the article from the browser cache and refetch it. */
  reload(): void {
    this.runLoad(this.reader.reload(this.entry().id));
  }

  /** The inline error's retry action — refetches the entry's body. */
  retryBody(): void {
    this.bodyService.retry(this.entry().id);
  }

  private runLoad(source: Observable<ReaderContent>): void {
    this.load.run(source, (outcome) => this.settleMode(outcome));
  }

  private settleMode(outcome: ReaderLoadOutcome): void {
    if (outcome === 'ok') this.readerMode.enableToggle();
    else this.readerMode.setOriginalOnly();
  }
}

function notShownYet(): never {
  throw new Error('ArticleSource: no entry shown yet');
}
