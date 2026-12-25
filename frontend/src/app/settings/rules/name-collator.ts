import { Signal, computed, inject } from '@angular/core';
import { LanguageService } from '../../core/i18n/language.service';

export function buildNameCollator(lang: string): Intl.Collator {
  return new Intl.Collator(lang, { sensitivity: 'base', numeric: true });
}

/** Orders rule terms and feed names as the reader's language does. */
export function injectNameCollator(): Signal<Intl.Collator> {
  const { lang } = inject(LanguageService);
  return computed(() => buildNameCollator(lang()));
}
