import { Injectable, inject } from '@angular/core';
import { ParamMap, Params, Router } from '@angular/router';
import { entryChangeParams } from './link-param';

/** Opens and closes the search. A search started from an article keeps the way back to it in the URL
 *  (`fromEntry`/`fromLink`), so closing the search reopens that article even after a resume-reload. */
@Injectable({ providedIn: 'root' })
export class SearchNavigation {
  private readonly router = inject(Router);

  search(term: string): void {
    if (term) this.navigate({ q: term, ...entryChangeParams(null) });
    else this.navigate(this.closingParams());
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
    const fromEntry = params.get('fromEntry');
    const fromLink = params.get('fromLink');
    if (fromEntry === null && fromLink === null) return { q: null, ...entryChangeParams(null) };
    return { q: null, entry: fromEntry, link: fromLink, fromEntry: null, fromLink: null };
  }

  private currentParams(): ParamMap {
    return this.router.routerState.snapshot.root.queryParamMap;
  }

  private navigate(queryParams: Params): void {
    void this.router.navigate(['/'], { queryParams, queryParamsHandling: 'merge' });
  }
}
