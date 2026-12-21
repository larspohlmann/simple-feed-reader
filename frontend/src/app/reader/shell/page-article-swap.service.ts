import { HttpErrorResponse } from '@angular/common/http';
import { DestroyRef, Injectable, inject, signal } from '@angular/core';
import { Observable, Subscription, filter, finalize, map, switchMap, tap, zip } from 'rxjs';
import { TokenStore } from '../../core/auth/token.store';
import { parseProblem } from '../../core/problem';
import { ToastService } from '../../shared/toast/toast.service';
import { ReaderContentService } from '../article/content/reader-content.service';
import { entryPageKey, linkPageKey } from '../article/reading/article-page-key';
import { RelatedTrail, collectEntryIds } from '../article/related-articles/related-trail';
import { LabelsStore } from '../labels/labels.store';
import { EntryDto } from '../models';
import { SignedUrl, linkParam } from '../query/link-param';
import { PageMark, OpenedPageApi } from '../opened-page-api';
import { ListScrollMemory } from '../scroll/list-scroll-memory';
import { EntryRowCache } from '../state/entry-row-cache';
import { SubscriptionsStore } from '../state/subscriptions.store';
import { ReaderRouteState } from './reader-route-state.service';

export interface PageSave {
  readonly url: string;
  readonly mark: PageMark;
}

/** Puts the user's article of an address in place of its link page, and the page back once the article is gone. */
@Injectable()
export class PageArticleSwap {
  private readonly api = inject(OpenedPageApi);
  private readonly trail = inject(RelatedTrail);
  private readonly routeState = inject(ReaderRouteState);
  private readonly scrollMemory = inject(ListScrollMemory);
  private readonly subscriptions = inject(SubscriptionsStore);
  private readonly labels = inject(LabelsStore);
  private readonly toast = inject(ToastService);
  private readonly rows = inject(EntryRowCache);
  private readonly content = inject(ReaderContentService);
  private readonly signedIn = inject(TokenStore).isAuthenticated;

  private readonly runningSave = signal<PageSave | null>(null);
  readonly saving = this.runningSave.asReadonly();
  private readerLeft = false;

  constructor() {
    inject(DestroyRef).onDestroy(() => (this.readerLeft = true));
  }

  /** Silent when the ask fails: the link page stays. */
  showArticleOf(target: SignedUrl): Subscription {
    return this.api
      .openUrl(target.url)
      .pipe(
        map(({ entryId }) => entryId),
        filter((entryId): entryId is number => entryId !== null && !this.isOpen(entryId)),
        switchMap((entryId) => this.routeState.holdEntry(entryId)),
      )
      .subscribe({
        next: (entryId) => this.replaceLink(target, entryId),
        error: () => undefined,
      });
  }

  save(target: SignedUrl, mark: PageMark): void {
    if (this.runningSave() !== null) return;
    this.runningSave.set({ url: target.url, mark });
    this.savePage(target, mark)
      .pipe(finalize(() => this.runningSave.set(null)))
      .subscribe({
        next: (entryId) => {
          this.carryPosition(linkPageKey(target.url), entryPageKey(entryId));
          this.replaceLink(target, entryId);
        },
        error: (error: HttpErrorResponse) => {
          if (this.signedIn()) this.toast.showProblem(parseProblem(error));
        },
      });
  }

  /** `otherwise` runs for a post, which has no page to show, under another page, and when the page cannot be opened. */
  showPageOf(entry: EntryDto, otherwise: () => void): void {
    const isPost = entry.canonicalItemId !== null || entry.titleDerived;
    if (entry.url === null || isPost || !this.isOnTop(entry)) {
      otherwise();
      return;
    }
    this.api.openUrl(entry.url).subscribe({
      next: ({ link }) => {
        if (!this.isOnTop(entry)) return;
        if (link === null) {
          otherwise();
          return;
        }
        this.carryPosition(entryPageKey(entry.id), linkPageKey(link.url));
        const target = { url: link.url, token: link.readerToken };
        this.trail.replaceTop({ entry: null, link: linkParam(target) });
      },
      error: otherwise,
    });
  }

  private savePage(target: SignedUrl, mark: PageMark): Observable<number> {
    return this.api.savePage(target, mark).pipe(
      filter(() => this.signedIn()),
      tap(({ entryId }) => {
        this.subscriptions.reloadQuietly();
        this.labels.reload();
        if (mark === 'kept') this.rows.announceKept(entryId);
      }),
      filter(() => !this.readerLeft),
      switchMap(({ entryId }) =>
        zip(this.routeState.holdEntry(entryId), this.content.handToEntry(target, entryId)),
      ),
      map(([entryId]) => entryId),
    );
  }

  private isOpen(entryId: number): boolean {
    return collectEntryIds(this.trail.chain()).includes(entryId);
  }

  private isOnTop(entry: EntryDto): boolean {
    return (
      this.isInReader() &&
      this.routeState.openEntryId() === entry.id &&
      this.trail.chain().at(-1)?.link === null
    );
  }

  /** The trail of a reader the user has left still names its last page. */
  private isInReader(): boolean {
    return !this.readerLeft && this.signedIn();
  }

  private replaceLink(target: SignedUrl, entryId: number): void {
    if (!this.isInReader() || this.trail.chain().at(-1)?.link !== linkParam(target)) return;
    if (this.isOpen(entryId)) this.trail.closeLinkAt(this.trail.depth());
    else this.trail.replaceTop({ entry: String(entryId), link: null });
  }

  private carryPosition(from: string, to: string): void {
    this.scrollMemory.saveArticle(to, this.scrollMemory.readArticle(from));
  }
}
