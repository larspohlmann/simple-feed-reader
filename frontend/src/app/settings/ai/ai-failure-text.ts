import { Injectable, inject } from '@angular/core';
import { TranslocoService } from '@jsverse/transloco';
import { AiFailure, SERVER_TEXT_KINDS, ScopedAiFailure, isPickerFailure } from './ai-failure';
import { ModelPicking } from './ai-settings.service';

/** The server's own sentence for kinds whose next move is "correct the form
 *  and retry"; the rest keep a translated message, since the backend's prose
 *  doesn't say "enter the key again" -- and in German it wouldn't say it in
 *  German. A production 500 or dead connection carries no sentence, which is
 *  what the generic fallback is for. */
@Injectable({ providedIn: 'root' })
export class AiFailureText {
  private readonly i18n = inject(TranslocoService);

  forAction(scoped: ScopedAiFailure | null, action: 'load' | 'add'): string | null {
    if (!scoped || scoped.scope.action !== action) return null;

    return this.message(scoped.failure);
  }

  forPicker(scoped: ScopedAiFailure | null, picking: ModelPicking): string | null {
    if (!scoped || !isPickerFailure(scoped.scope, picking)) return null;

    return this.message(scoped.failure);
  }

  forActivation(scoped: ScopedAiFailure | null, configId: number): string | null {
    if (scoped?.scope.action !== 'activate' || scoped.scope.configId !== configId) return null;

    return this.message(scoped.failure);
  }

  message(failure: AiFailure): string {
    if (!SERVER_TEXT_KINDS.has(failure.kind)) return this.errorText(failure.kind);
    if (failure.fieldErrors.length) return this.fieldText(failure);

    return failure.detail ?? this.errorText(failure.kind);
  }

  /** `apiKey` becomes "API key"; a path this build does not know keeps its
   *  raw name, which is still more use than dropping the message. */
  private fieldText(failure: AiFailure): string {
    return failure.fieldErrors
      .map((fieldError) => {
        const key = `settings.ai.fields.${fieldError.field}`;
        const label = this.i18n.translate(key);
        const name = label === key ? fieldError.field : label;

        return `${name}: ${fieldError.messages.join(' ')}`;
      })
      .join(' ');
  }

  private errorText(kind: AiFailure['kind']): string {
    return this.i18n.translate(`settings.ai.errors.${kind}`);
  }
}
