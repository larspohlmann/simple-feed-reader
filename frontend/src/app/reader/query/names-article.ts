import { ParamMap } from '@angular/router';

/** Whether an address shows an article, or is about to: `?open=` becomes `entry` or `link`. */
export function namesArticle(params: ParamMap): boolean {
  return ['open', 'entry', 'link'].some((name) => params.has(name));
}
