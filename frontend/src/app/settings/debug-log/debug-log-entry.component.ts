import { ChangeDetectionStrategy, Component, computed, inject, input, output } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { LanguageService } from '../../core/i18n/language.service';
import { bytesToKb } from '../../reader/format';
import { DebugLogDetail, DebugLogEntry } from '../settings.models';
import { debugLogTime } from './debug-log-time';
import { PillDirective, PillTone } from '../../shared/pill/pill.directive';

function pickVerdictTone(verdict: string): PillTone {
  if (verdict === 'usable') return 'success';
  return verdict === 'unusable' || verdict === 'transport-failed' ? 'danger' : 'filled';
}

/** One logged provider call: the row, its notes and, once expanded, the request
 *  and response bodies the parent fetched. */
@Component({
  selector: 'app-debug-log-entry',
  imports: [PillDirective, TranslocoPipe],
  templateUrl: './debug-log-entry.component.html',
  styleUrl: './debug-log-entry.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class DebugLogEntryComponent {
  private readonly language = inject(LanguageService);

  readonly entry = input.required<DebugLogEntry>();
  readonly expanded = input(false);
  readonly detail = input<DebugLogDetail | null>(null);
  readonly toggled = output();

  protected readonly pickVerdictTone = pickVerdictTone;

  readonly time = computed(() => debugLogTime(this.entry().createdAt, this.language.lang()));
  readonly requestKb = computed(() => bytesToKb(this.entry().requestBytes));
  readonly responseKb = computed(() => bytesToKb(this.entry().responseBytes));
  readonly wireKb = computed(() => bytesToKb(this.entry().wireBytes));

  /** Null while streaming; clamped at 0 so a clock skew never shows a negative time. */
  readonly durationSeconds = computed(() => {
    const entry = this.entry();
    if (entry.finishedAt === null) return null;
    const elapsedMs = new Date(entry.finishedAt).getTime() - new Date(entry.createdAt).getTime();
    return Math.max(0, Math.round(elapsedMs / 1000));
  });

  copy(text: string): void {
    void navigator.clipboard.writeText(text);
  }
}
