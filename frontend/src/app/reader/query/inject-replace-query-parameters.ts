import { inject } from '@angular/core';
import { ActivatedRoute, Params, Router } from '@angular/router';

export function injectReplaceQueryParameters(): (queryParams: Params) => void {
  const router = inject(Router);
  const route = inject(ActivatedRoute);
  return (queryParams) =>
    void router.navigate([], {
      relativeTo: route,
      queryParams,
      queryParamsHandling: 'merge',
      replaceUrl: true,
    });
}
