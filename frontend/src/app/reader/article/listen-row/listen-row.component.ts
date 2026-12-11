import { ChangeDetectionStrategy, Component, input, inject } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { IconComponent } from '../../../shared/icon/icon.component';
import { ListenOffer } from '../../audio/listen-offer';
import { ConnectivityService } from '../../../offline/connectivity.service';

@Component({
  selector: 'app-listen-row',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [IconComponent, TranslocoPipe],
  templateUrl: './listen-row.component.html',
  styleUrl: './listen-row.component.scss',
})
export class ListenRowComponent {
  protected readonly offline = inject(ConnectivityService).offline;
  readonly audio = input.required<ListenOffer>();
}
