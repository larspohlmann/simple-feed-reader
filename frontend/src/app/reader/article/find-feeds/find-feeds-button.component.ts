import { ChangeDetectionStrategy, Component, inject, input } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { NeedsServerDirective } from '../../../offline/needs-server.directive';
import { IconComponent } from '../../../shared/icon/icon.component';
import { ListActionDirective } from '../../../shared/list-action/list-action.directive';
import { RefreshActions } from '../../shell/refresh-actions.service';

@Component({
  selector: 'app-find-feeds-button',
  imports: [TranslocoPipe, IconComponent, ListActionDirective, NeedsServerDirective],
  templateUrl: './find-feeds-button.component.html',
  styleUrl: './find-feeds-button.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class FindFeedsButtonComponent {
  readonly url = input.required<string>();

  protected readonly refresh = inject(RefreshActions);
}
