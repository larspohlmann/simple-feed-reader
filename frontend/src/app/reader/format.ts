import type { EntryDto } from './models';

/** Seconds between `iso` and `now`, positive when `iso` is in the past. Null
 *  for an unparseable input, which every caller renders as an empty label. */
function elapsedSeconds(iso: string, now: Date): number | null {
  const then = new Date(iso).getTime();
  if (Number.isNaN(then)) return null;
  return (now.getTime() - then) / 1000;
}

/** Which bucket (second/minute/hour/day) a gap of `seconds` falls into, and how
 *  many of that unit — the choice `relativeTime` (past) and `relativeTimeUntil`
 *  (future) share. `sign` picks the direction Intl.RelativeTimeFormat reads: -1
 *  renders "ago", +1 renders "in". Under a minute is the sign-free "now" bucket. */
function bucketGap(
  seconds: number,
  sign: -1 | 1,
): { value: number; unit: Intl.RelativeTimeFormatUnit } {
  if (seconds < 60) return { value: 0, unit: 'second' }; // numeric:auto → "now" / "jetzt"
  const minutes = Math.floor(seconds / 60);
  if (minutes < 60) return { value: sign * minutes, unit: 'minute' };
  const hours = Math.floor(minutes / 60);
  if (hours < 24) return { value: sign * hours, unit: 'hour' };
  return { value: sign * Math.floor(hours / 24), unit: 'day' };
}

/** The signed magnitude and unit `relativeTime`/`relativeTimeNarrow` share.
 *  Clamps a future instant to "now": both labels only ever describe the past. */
function relativeMagnitude(
  iso: string,
  now: Date,
): { value: number; unit: Intl.RelativeTimeFormatUnit } | null {
  const elapsed = elapsedSeconds(iso, now);
  if (elapsed === null) return null;
  return bucketGap(Math.max(0, Math.floor(elapsed)), -1);
}

/** One formatter per locale and style, not one per row: constructing an
 *  `Intl.RelativeTimeFormat` resolves locale data, and every card in the
 *  magazine builds two labels. */
const relativeFormatters = new Map<string, Intl.RelativeTimeFormat>();

function relativeFormatter(locale: string, style: 'short' | 'narrow'): Intl.RelativeTimeFormat {
  const key = `${locale}:${style}`;
  const cached = relativeFormatters.get(key);
  if (cached) return cached;
  const formatter = new Intl.RelativeTimeFormat(locale, { numeric: 'auto', style });
  relativeFormatters.set(key, formatter);
  return formatter;
}

/**
 * A short, localised "time ago" label (e.g. "5 min ago" / "vor 5 Min.") built from
 * Intl.RelativeTimeFormat so it follows the active UI language. `locale` is the
 * UI language code; pass a fixed `now` in tests.
 */
export function relativeTime(iso: string, locale = 'en', now: Date = new Date()): string {
  const magnitude = relativeMagnitude(iso, now);
  if (!magnitude) return '';
  return relativeFormatter(locale, 'short').format(magnitude.value, magnitude.unit);
}

type EntryDates = Pick<EntryDto, 'publishedAt' | 'createdAt'>;

/** The instant an entry's time shows: its published time, else when it was fetched. */
export function publishedOrCreated(entry: EntryDates): string {
  return entry.publishedAt ?? entry.createdAt;
}

/** How long ago an entry appeared. */
export function entryRelativeTime(entry: EntryDates, locale = 'en'): string {
  return relativeTime(publishedOrCreated(entry), locale);
}

/**
 * The narrowest form `relativeTime` has (e.g. "5m ago" / "vor 5 m") — same
 * bucketing, `style: 'narrow'` instead of `'short'`, for a kicker line too
 * tight for the full label (#769). Never longer than `relativeTime`'s output.
 */
export function relativeTimeNarrow(iso: string, locale = 'en', now: Date = new Date()): string {
  const magnitude = relativeMagnitude(iso, now);
  if (!magnitude) return '';
  return relativeFormatter(locale, 'narrow').format(magnitude.value, magnitude.unit);
}

/**
 * A short, localised "time until" label for a FUTURE instant (e.g. "in 45 min" /
 * "in 45 Min."), the forward-looking twin of `relativeTime`. A due-or-overdue
 * instant reads as "now": a feed past its next-fetch time is simply waiting for
 * the scheduler's next run, not something to count up as overdue.
 */
export function relativeTimeUntil(iso: string, locale = 'en', now: Date = new Date()): string {
  const elapsed = elapsedSeconds(iso, now);
  if (elapsed === null) return '';
  const { value, unit } = bucketGap(Math.max(0, Math.floor(-elapsed)), 1);
  return relativeFormatter(locale, 'short').format(value, unit);
}

/** One formatter per locale, not one per call: an `Intl.DateTimeFormat`
 *  resolves locale data, and these labels render from a template (re-read on
 *  every change-detection pass). Mirrors `relativeFormatters` above. */
const longDateFormatters = new Map<string, Intl.DateTimeFormat>();
const longDateTimeFormatters = new Map<string, Intl.DateTimeFormat>();

/** A localised long date (e.g. "July 22, 2026" / "22. Juli 2026"). */
export function formatLongDate(iso: string, locale = 'en'): string {
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return '';
  let formatter = longDateFormatters.get(locale);
  if (!formatter) {
    formatter = new Intl.DateTimeFormat(locale, { dateStyle: 'long' });
    longDateFormatters.set(locale, formatter);
  }
  return formatter.format(date);
}

/** A localised long date with a HH:MM clock time, browser timezone — for a
 *  diagnostic timestamp where the exact minute of a fetch attempt matters. */
export function formatLongDateTime(iso: string, locale = 'en'): string {
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return '';
  let formatter = longDateTimeFormatters.get(locale);
  if (!formatter) {
    formatter = new Intl.DateTimeFormat(locale, { dateStyle: 'long', timeStyle: 'short' });
    longDateTimeFormatters.set(locale, formatter);
  }
  return formatter.format(date);
}

/**
 * A localised long date, or an explicit fallback for "no date" fields (login,
 * refresh, approval). `fallback` is an already-translated string, not a key —
 * this module has no Transloco dependency, so the caller resolves it first.
 */
export function formatDateOr(iso: string | null, locale: string, fallback: string): string {
  return iso ? formatLongDate(iso, locale) : fallback;
}

/**
 * A short localised day-in-month (e.g. "Aug 16" / "16. Aug") for a row inside a
 * month-headed section, where `formatLongDate`'s year and full month are noise.
 * The month stays (short, not dropped) so a screenshotted row still reads as a date.
 */
export function formatDayInMonth(iso: string, locale = 'en'): string {
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return '';
  return new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'short' }).format(date);
}

const CLOCK: Intl.DateTimeFormatOptions = { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' };

/**
 * A zero-padded 24-hour `HH:MM` clock time, browser timezone. `hourCycle: 'h23'`
 * is forced regardless of locale — the debug log reads as a timeline
 * (`start → end`), and 12-hour AM/PM would make that arrow misleading.
 */
export function formatTime(iso: string): string {
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return '';
  return new Intl.DateTimeFormat(undefined, CLOCK).format(date);
}

const DATED_CLOCK: Intl.DateTimeFormatOptions = { ...CLOCK, day: 'numeric', month: 'short' };

/** A 24-hour `HH:MM` in the browser's time zone, with a short date ahead of it unless the instant is today. */
export function formatShortDateTime(iso: string, locale: string, now: Date = new Date()): string {
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return '';
  const today = date.toDateString() === now.toDateString();
  return new Intl.DateTimeFormat(locale, today ? CLOCK : DATED_CLOCK).format(date);
}

/**
 * Whether a trial's end date has passed. No trial (`iso === null`) is never
 * "expired" — that only describes one that ran out of time. Shared by the sidebar
 * indicator and both admin screens so the `<=` boundary cannot drift between them.
 */
export function trialExpired(iso: string | null, now: number = Date.now()): boolean {
  return iso !== null && new Date(iso).getTime() <= now;
}

/**
 * Whole days left in a still-running trial, or null when there is no trial or
 * it has already ended -- the one "how much runway is left" figure every
 * trial indicator in the app is built from.
 */
export function trialDaysRemaining(iso: string | null, now: number = Date.now()): number | null {
  if (iso === null) return null;
  const remainingMs = new Date(iso).getTime() - now;
  return remainingMs > 0 ? Math.ceil(remainingMs / 86_400_000) : null;
}

/**
 * Bytes as a whole KB figure, floored at 1 so a nonzero count never shows "0 KB".
 * Shared by the #309 debug log and the for-you bar's liveness figure so the
 * rounding can't drift between the two copies.
 */
export function bytesToKb(bytes: number): number {
  return Math.max(1, Math.round(bytes / 1024));
}

/**
 * A whole number with the active language's grouping separators -- `8,192` in
 * English, `8.192` in German. Uses `Intl` (not the fixed `LOCALE_ID`) for the same
 * reason `formatCost` does: a raw number beside `22. Juli 2026` would mix locales.
 */
export function formatInteger(value: number, locale: string): string {
  return new Intl.NumberFormat(locale, { maximumFractionDigits: 0 }).format(value);
}

/** A number with exactly one decimal in the active language -- `0.9` in English, `0,9` in German. */
export function formatOneDecimal(value: number, locale: string): string {
  return new Intl.NumberFormat(locale, {
    minimumFractionDigits: 1,
    maximumFractionDigits: 1,
  }).format(value);
}

/** An inclusive bound pair as `min–max`, each side grouped like `formatInteger`. */
export function formatRange(
  bounds: { readonly min: number; readonly max: number },
  locale: string,
): string {
  return `${formatInteger(bounds.min, locale)}–${formatInteger(bounds.max, locale)}`;
}

/** Nano-credits per credit. The API stores money as an integer -- floats do
 *  not hold money -- and this is the one place it becomes a human figure. */
const NANO_PER_CREDIT = 1_000_000_000;

/** How many decimals a price reads at. Four, not the provider's five: the fifth
 *  decimal cost the run-history row its phone width (#465), and no run this card
 *  records is cheap enough to round to `$ 0.0000` at four decimals anyway. */
const COST_FRACTION_DIGITS = 4;

/** What no reported price renders as. The provider said nothing about cost (a
 *  local model, or a run older than the column), which is a different
 *  statement from a cost of zero -- so it must not render as one, and it must
 *  not carry a currency symbol either. */
const NO_PRICE = '—';

/**
 * A price in nano-credits at card precision (`$ 0.0014`). Symbol always leads;
 * the number goes through `Intl` (not `toFixed`, which always writes `.`) so a
 * German card reads `$ 0,0014` beside `22. Juli 2026`. Shared by the history
 * card and each month section so the rounding can't drift between copies.
 */
export function formatCost(nanoCredits: number | null, locale: string): string {
  if (nanoCredits === null) return NO_PRICE;
  const credits = new Intl.NumberFormat(locale, {
    minimumFractionDigits: COST_FRACTION_DIGITS,
    maximumFractionDigits: COST_FRACTION_DIGITS,
  }).format(nanoCredits / NANO_PER_CREDIT);
  return `$ ${credits}`;
}

/**
 * A duration as `m:ss` -- `0:47`, `2:07` -- rolling into `h:mm:ss` past the
 * hour (`1:02:03`) for hour-plus podcasts. Deliberately not translated: a padded
 * clock reads as a duration and keeps the column aligned, unlike a value that
 * switches between `47 s` and `2 min 7 s`. Clamped at zero since neither a run
 * nor a media file ever reports a negative duration.
 */
export function formatDuration(seconds: number): string {
  const total = Math.max(0, Math.round(seconds));
  const clock = [Math.floor(total / 60) % 60, total % 60];
  if (total >= 3_600) clock.unshift(Math.floor(total / 3_600));
  return clock.map((part, index) => (index === 0 ? part : String(part).padStart(2, '0'))).join(':');
}

/** "today 10:40", "yesterday", else the day and month, in the given language. */
export function formatCalendarDay(iso: string, locale: string, now: Date = new Date()): string {
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return '';
  const dayBefore = new Date(now);
  dayBefore.setDate(now.getDate() - 1);
  if (date.toDateString() === now.toDateString()) {
    const today = relativeFormatter(locale, 'short').format(0, 'day');
    return `${today} ${formatShortDateTime(iso, locale, now)}`;
  }
  if (date.toDateString() === dayBefore.toDateString()) {
    return relativeFormatter(locale, 'short').format(-1, 'day');
  }
  return formatDayInMonth(iso, locale);
}

const BYTES_PER_MEBIBYTE = 1024 * 1024;

/** `4.2 MB` in English, `4,2 Mo` in French; whole kilobytes below one megabyte. */
export function formatFileSize(bytes: number, locale: string): string {
  const [value, unit, decimals] =
    bytes < BYTES_PER_MEBIBYTE
      ? [bytesToKb(bytes), 'kilobyte', 0]
      : [bytes / BYTES_PER_MEBIBYTE, 'megabyte', 1];
  return new Intl.NumberFormat(locale, {
    style: 'unit',
    unit,
    minimumFractionDigits: decimals,
    maximumFractionDigits: decimals,
  }).format(value);
}
