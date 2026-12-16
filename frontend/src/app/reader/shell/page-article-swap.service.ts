import { HttpErrorResponse } from '@angular/common/http';
import { Injectable, inject, signal } from '@angular/core';
import { Observable, Subscription, finalize, switchMap } from 'rxjs';
import { parseProblem } from '../../core/problem';
import { ToastService } from '../../shared/toast/toast.service';
import { entryPageKey, linkPageKey } from '../article/reading/article-page-key';
import { RelatedTrail, collectEntryIds } from '../article/related-articles/related-trail';
import { LabelsStore } from '../labels/labels.store';
import { EntryDto } from '../models';
import { SignedUrl, linkParam } from '../query/link-param';
import { PageMark, ReaderApi } from '../reader-api';
import { ListScrollMemory } from '../scroll/list-scroll-memory';
import { SubscriptionsStore } from '../state/subscriptions.store';
import { ReaderRouteState } from './reader-route-state.service';

/** Puts the user's article of an address in place of its link page, and the page back once the article is gone. */
@Injectable()
export class PageArticleSwap {
  private readonly api = inject(ReaderApi);
  private readonly trail = inject(RelatedTrail);
  private readonly routeState = inject(ReaderRouteState);
  private readonly scrollMemory = inject(ListScrollMemory);
  private readonly subscriptions = inject(SubscriptionsStore);
  private readonly labels = inject(LabelsStore);
  private readonly toast = inject(ToastService);

  private readonly savingMark = signal<PageMark | null>(null);
  readonly saving = this.savingMark.asReadonly();

  /** Silent when the ask fails: the link page stays. */
  showArticleOf(target: SignedUrl): Subscription {
    return this.api.openUrl(target.url).subscribe({
      next: ({ entryId }) => {
        if (entryId === null || this.isOpen(entryId)) return;
        this.routeState.holdEntry(entryId).subscribe({
          next: () => this.replaceLink(target, entryId),
          error: () => undefined,
        });
      },
      error: () => undefined,
    });
  }

  save(target: SignedUrl, mark: PageMark): void {
    if (this.savingMark() !== null) return;
    this.savingMark.set(mark);
    this.savePage(target, mark)
      .pipe(finalize(() => this.savingMark.set(null)))
      .subscribe({
        next: (entryId) => {
          this.carryPosition(linkPageKey(target.url), entryPageKey(entryId));
          this.replaceLink(target, entryId);
        },
        error: (error: HttpErrorResponse) => this.toast.showProblem(parseProblem(error)),
      });
  }

  /** `otherwise` runs for a post, which has no page to show, and when the page cannot be opened. */
  showPageOf(entry: EntryDto, otherwise: () => void): void {
    if (entry.url === null || entry.canonicalItemId !== null || entry.titleDerived) {
      otherwise();
      return;
    }
    this.api.openUrl(entry.url).subscribe({
      next: ({ link }) => {
        if (this.routeState.openEntryId() !== entry.id) return;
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
      switchMap(({ entryId }) => {
        this.subscriptions.reloadQuietly();
        this.labels.reload();
        return this.routeState.holdEntry(entryId);
      }),
    );
  }

  private isOpen(entryId: number): boolean {
    return collectEntryIds(this.trail.chain()).includes(entryId);
  }

  /** Not once the user has left the page. */
  private replaceLink(target: SignedUrl, entryId: number): void {
    if (this.trail.chain().at(-1)?.link !== linkParam(target)) return;
    if (this.isOpen(entryId)) this.trail.closeLinkAt(this.trail.depth());
    else this.trail.replaceTop({ entry: String(entryId), link: null });
  }

  private carryPosition(from: string, to: string): void {
    this.scrollMemory.saveArticle(to, this.scrollMemory.readArticle(from));
  }
}
