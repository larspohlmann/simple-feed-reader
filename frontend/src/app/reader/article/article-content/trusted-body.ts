import { DomSanitizer, SafeHtml } from '@angular/platform-browser';

/** The one place Angular's HTML sanitizer is skipped: it would strip an image's `data-srcset` and `loading`. */
export function trustSanitizedBody(sanitizer: DomSanitizer, html: string): SafeHtml {
  // Safe only because every article body is cleaned by the backend's EntrySanitizer, the XSS barrier.
  return sanitizer.bypassSecurityTrustHtml(html);
}
