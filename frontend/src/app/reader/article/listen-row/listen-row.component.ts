import { ChangeDetectionStrategy, Component, input } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { IconComponent } from '../../../shared/icon/icon.component';
import { ListenOffer } from '../../audio/listen-offer';
import { NeedsServerDirective } from '../../../offline/needs-server.directive';
import { injectOffline } from '../../../offline/connectivity.service';

@Component({
  selector: 'app-listen-row',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [IconComponent, TranslocoPipe, NeedsServerDirective],
  templateUrl: './listen-row.component.html',
  styleUrl: './listen-row.component.scss',
})
export class ListenRowComponent {
  protected readonly offline = injectOffline();
  readonly audio = input.required<ListenOffer>();
}
