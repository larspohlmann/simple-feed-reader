import { Injectable, inject, signal } from '@angular/core';
import { NavigationExtras, NavigationStart, ParamMap, Params, Router } from '@angular/router';
import { filter } from 'rxjs';
import { EntriesStore } from '../state/entries.store';
import { entryChangeParams } from './link-param';

const SEARCH_EDIT = 'searchEdit';

export function namesArticleToReturnTo(params: ParamMap): boolean {
  return params.has('fromEntry') || params.has('fromLink');
}

/** Opens and closes the search. A search started from an article keeps the way back to it in the URL
 *  (`fromEntry`/`fromLink`), so closing the search reopens that article even after a resume-reload. */
@Injectable({ providedIn: 'root' })
export class SearchNavigation {
  private readonly router = inject(Router);
  private readonly entries = inject(EntriesStore);

  private readonly editing = signal(false);
  /** Whether the last navigation changed the term of a search whose rows are shown; it holds until the next one. */
  readonly editingSearch = this.editing.asReadonly();

  constructor() {
    this.router.events
      .pipe(filter((event) => event instanceof NavigationStart))
      .subscribe(() =>
        this.editing.set(this.router.currentNavigation()?.extras.state?.[SEARCH_EDIT] === true),
      );
  }

  search(term: string): void {
    if (!term) {
      this.close();
      return;
    }
    this.navigate(
      { q: term, ...entryChangeParams(null) },
      { state: { [SEARCH_EDIT]: this.changesShownSearch() } },
    );
  }

  /** A new search still loading has none of its rows on screen, only those of the list it left (#3281). */
  private changesShownSearch(): boolean {
    return this.currentParams().has('q') && (this.editing() || !this.entries.loading());
  }

  close(): void {
    this.navigate(this.closingParams());
  }

  searchFromArticle(term: string): void {
    const params = this.currentParams();
    this.navigate({
      q: term,
      ...entryChangeParams(null),
      fromEntry: params.get('entry'),
      fromLink: params.get('link'),
    });
  }

  private closingParams(): Params {
    const params = this.currentParams();
    return {
      q: null,
      entry: params.get('fromEntry'),
      link: params.get('fromLink'),
      fromEntry: null,
      fromLink: null,
    };
  }

  private currentParams(): ParamMap {
    return this.router.routerState.snapshot.root.queryParamMap;
  }

  private navigate(queryParams: Params, extras: NavigationExtras = {}): void {
    void this.router.navigate(['/'], {
      ...extras,
      queryParams: { ...queryParams, savedSearch: null },
      queryParamsHandling: 'merge',
    });
  }
}
