import { Signal, inject } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, ParamMap, convertToParamMap } from '@angular/router';

export function injectQueryParameters(): Signal<ParamMap> {
  return toSignal(inject(ActivatedRoute).queryParamMap, { initialValue: convertToParamMap({}) });
}
