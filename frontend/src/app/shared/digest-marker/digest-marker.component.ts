import { ChangeDetectionStrategy, Component, computed, inject } from '@angular/core';
import { TranslocoService } from '@jsverse/transloco';
import { ActiveDictionary } from '../../core/i18n/active-dictionary';
import { IconComponent } from '../icon/icon.component';

/** The envelope on a row whose articles go into the digest mail (#3200): a sign, not a button. */
@Component({
  selector: 'app-digest-marker',
  imports: [IconComponent],
  template: '<app-icon name="mail" size="dense" />',
  styleUrl: './digest-marker.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: {
    role: 'img',
    '[attr.aria-label]': 'title()',
    '[title]': 'title()',
  },
})
export class DigestMarkerComponent {
  private readonly i18n = inject(TranslocoService);
  private readonly dictionary = inject(ActiveDictionary);

  protected readonly title = computed(() => {
    this.dictionary.loaded();
    return this.i18n.translate('reader.digest.included');
  });
}
