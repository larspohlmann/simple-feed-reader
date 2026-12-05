import { Injectable, effect, inject, untracked } from '@angular/core';
import { injectTabHidden } from '../../../core/tab-visibility';
import { SelectionKind } from '../../query/query';
import { ListHeading } from '../../shell/list-heading.service';
import { ListContext } from '../../state/list-context';

const NEVER_RELOADED: ReadonlySet<SelectionKind> = new Set([
  'search',
  'trending',
  'trending-story',
  'notifications',
]);

/** Reloads the list once each time its heading count rises, while the list shows nothing (#2739). */
@Injectable()
export class EmptyListReload {
  private readonly heading = inject(ListHeading);
  private readonly list = inject(ListContext);
  private readonly tabHidden = injectTabHidden();
  private lastSeen = untracked(this.heading.titleCount).value;

  constructor() {
    effect(() => this.reloadOnRise());
  }

  private reloadOnRise(): void {
    const count = this.heading.titleCount().value;
    const hidden = this.tabHidden();
    const loading = this.list.entries.loading();
    const kind = this.list.selection().kind;
    if (NEVER_RELOADED.has(kind) || hidden || loading) return;
    const rose = count > this.lastSeen;
    this.lastSeen = count;
    if (rose) untracked(() => this.list.entries.reload());
  }
}
