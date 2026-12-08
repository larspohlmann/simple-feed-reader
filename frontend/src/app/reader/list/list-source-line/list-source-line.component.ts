import { ChangeDetectionStrategy, Component, computed, inject, input } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { LanguageService } from '../../../core/i18n/language.service';
import { formatInteger, formatShortDateTime } from '../../format';
import { ListDebug, ListSource } from '../../state/list-debug';

const SOURCE_KEYS: Record<ListSource, string> = {
  cache: 'reader.listSource.cache',
  'database-cached': 'reader.listSource.databaseCached',
  'database-not-stored': 'reader.listSource.databaseNotStored',
  'database-uncached': 'reader.listSource.databaseUncached',
  'database-cache-off': 'reader.listSource.databaseCacheOff',
};

const UNKNOWN = '—';

/** One muted line above a list's first entry: where its first page came from and how long it took (#2797). */
@Component({
  selector: 'app-list-source-line',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [TranslocoPipe],
  templateUrl: './list-source-line.component.html',
  styleUrl: './list-source-line.component.scss',
})
export class ListSourceLineComponent {
  readonly debug = input.required<ListDebug>();

  private readonly language = inject(LanguageService);

  readonly sourceKey = computed(() => SOURCE_KEYS[this.debug().source]);
  readonly sourceParams = computed(() => {
    const { builtAt, writtenAt } = this.debug();
    return { built: this.formatStamp(builtAt), written: this.formatStamp(writtenAt) };
  });
  readonly timingParams = computed(() => {
    const { serverMs, totalMs } = this.debug();
    return {
      server: serverMs === null ? UNKNOWN : formatInteger(serverMs, this.language.lang()),
      total: formatInteger(totalMs, this.language.lang()),
    };
  });

  private formatStamp(iso: string | null): string {
    return iso === null ? UNKNOWN : formatShortDateTime(iso, this.language.lang());
  }
}
