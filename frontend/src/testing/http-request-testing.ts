import { HttpTestingController, TestRequest } from '@angular/common/http/testing';

/** The oldest request in flight; `match` hands out every request it matches, so this matches only one. */
export function takeFirstRequest(http: HttpTestingController): TestRequest | undefined {
  let taken = false;
  return http.match(() => !taken && (taken = true))[0];
}
