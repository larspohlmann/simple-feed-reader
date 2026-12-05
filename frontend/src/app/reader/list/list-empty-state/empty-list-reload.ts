import { Directive, effect, inject, untracked } from '@angular/core';
import { injectTabHidden } from '../../../core/tab-visibility';
import { countTracksList } from '../../query/query';
import { ListHeading } from '../../shell/list-heading.service';
import { ListContext } from '../../state/list-context';

@Directive()
export class EmptyListReload {
  private readonly heading = inject(ListHeading);
  private readonly list = inject(ListContext);
  private readonly tabHidden = injectTabHidden();
  private lastSeen = untracked(this.heading.titleCount).value;

  private readonly _reloadOnRise = effect(() => {
    const count = this.heading.titleCount().value;
    const hidden = this.tabHidden();
    const loading = this.list.entries.loading();
    const tracksList = countTracksList(this.list.selection());
    if (!tracksList || hidden || loading) return;
    const rose = count > this.lastSeen;
    this.lastSeen = count;
    if (rose) untracked(() => this.list.entries.reload());
  });
}
