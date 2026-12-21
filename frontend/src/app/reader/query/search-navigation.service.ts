import { Injectable, inject, signal } from '@angular/core';
import { NavigationExtras, NavigationStart, ParamMap, Params, Router } from '@angular/router';
import { filter } from 'rxjs';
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

  private readonly editing = signal(false);
  /** Whether the last navigation changed the term of the search shown; it holds until the next one. */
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
    const editing = this.currentParams().has('q');
    this.navigate({ q: term, ...entryChangeParams(null) }, { state: { [SEARCH_EDIT]: editing } });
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
    if (!namesArticleToReturnTo(params)) return { q: null, ...entryChangeParams(null) };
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
    void this.router.navigate(['/'], { ...extras, queryParams, queryParamsHandling: 'merge' });
  }
}
