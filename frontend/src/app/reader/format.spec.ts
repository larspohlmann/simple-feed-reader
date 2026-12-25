import {
  bytesToKb,
  formatCost,
  formatDateOr,
  formatDayInMonth,
  formatDuration,
  formatLongDate,
  formatLongDateTime,
  formatOneDecimal,
  formatCalendarDay,
  formatFileSize,
  formatRange,
  formatTime,
  relativeTime,
  relativeTimeNarrow,
  relativeTimeUntil,
  trialDaysRemaining,
  trialExpired,
  entryRelativeTime,
} from './format';

describe('relativeTime', () => {
  const now = new Date('2026-07-22T12:00:00Z');

  it('formats buckets in English', () => {
    expect(relativeTime('2026-07-22T11:59:30Z', 'en', now)).toBe('now');
    const min = relativeTime('2026-07-22T11:30:00Z', 'en', now);
    expect(min).toContain('30');
    expect(min).toContain('ago');
    expect(relativeTime('2026-07-22T09:00:00Z', 'en', now)).toContain('ago');
    expect(relativeTime('2026-07-20T12:00:00Z', 'en', now)).toContain('ago');
  });

  it('formats in German', () => {
    expect(relativeTime('2026-07-22T11:59:30Z', 'de', now)).toBe('jetzt');
    const min = relativeTime('2026-07-22T11:30:00Z', 'de', now);
    expect(min).toContain('vor');
    expect(min).toContain('30');
  });

  it('handles bad input', () => expect(relativeTime('nope', 'en', now)).toBe(''));
});

// #769: a narrow card has no room for the full "15 days ago" label.
describe('relativeTimeNarrow', () => {
  const now = new Date('2026-07-22T12:00:00Z');

  it('matches relativeTime\'s "now" bucket in both locales', () => {
    expect(relativeTimeNarrow('2026-07-22T11:59:30Z', 'en', now)).toBe('now');
    expect(relativeTimeNarrow('2026-07-22T11:59:30Z', 'de', now)).toBe('jetzt');
  });

  it('is strictly shorter than relativeTime in English, past the "now" bucket', () => {
    for (const iso of ['2026-07-22T11:30:00Z', '2026-07-22T09:00:00Z', '2026-07-20T12:00:00Z']) {
      const short = relativeTime(iso, 'en', now);
      const narrow = relativeTimeNarrow(iso, 'en', now);
      expect(narrow.length).toBeLessThan(short.length);
    }
  });

  it('is never longer than relativeTime in German, past the "now" bucket', () => {
    for (const iso of ['2026-07-22T11:30:00Z', '2026-07-22T09:00:00Z', '2026-07-20T12:00:00Z']) {
      const short = relativeTime(iso, 'de', now);
      const narrow = relativeTimeNarrow(iso, 'de', now);
      expect(narrow.length).toBeLessThanOrEqual(short.length);
    }
  });

  it('handles bad input', () => expect(relativeTimeNarrow('nope', 'en', now)).toBe(''));
});

// A feed's next-due time is a FUTURE instant, so it reads "in 45 min", not
// "45 min ago". An already-due (past) time is not overdue-shamed — it reads as
// "now", because the scheduler will pick it up on its next run.
describe('relativeTimeUntil', () => {
  const now = new Date('2026-07-22T12:00:00Z');

  it('formats a future instant as "in …" in English', () => {
    const min = relativeTimeUntil('2026-07-22T12:45:00Z', 'en', now);
    expect(min).toContain('45');
    expect(min).toContain('in');
    expect(relativeTimeUntil('2026-07-22T15:00:00Z', 'en', now)).toContain('in');
  });

  it('formats a future instant in German', () => {
    expect(relativeTimeUntil('2026-07-22T12:45:00Z', 'de', now)).toContain('45');
  });

  it('reads a due-or-overdue instant as "now"', () => {
    expect(relativeTimeUntil('2026-07-22T11:30:00Z', 'en', now)).toBe('now');
    expect(relativeTimeUntil('2026-07-22T12:00:00Z', 'en', now)).toBe('now');
  });

  it('handles bad input', () => expect(relativeTimeUntil('nope', 'en', now)).toBe(''));
});

describe('formatLongDate', () => {
  it('renders a localised long date and empties on bad input', () => {
    expect(formatLongDate('2026-07-22T12:00:00Z', 'en')).toContain('2026');
    expect(formatLongDate('2026-07-22T12:00:00Z', 'de')).toContain('2026');
    expect(formatLongDate('nope', 'en')).toBe('');
  });
});

describe('formatLongDateTime', () => {
  // Renders in the runner's timezone, so this asserts the date and a HH:MM
  // shape rather than an exact clock value, to stay green wherever it runs.
  it('renders a localised long date with a clock time and empties on bad input', () => {
    const en = formatLongDateTime('2026-07-22T09:05:00Z', 'en');
    expect(en).toContain('2026');
    expect(en).toMatch(/\d{1,2}:\d{2}/);
    expect(formatLongDateTime('2026-07-22T09:05:00Z', 'de')).toMatch(/\d{1,2}:\d{2}/);
    expect(formatLongDateTime('nope', 'en')).toBe('');
  });
});

describe('formatTime', () => {
  // Renders in the test runner's own timezone, so this asserts shape (not an
  // exact clock value) to stay green regardless of where the suite runs.
  it('renders a zero-padded 24-hour HH:MM clock time', () => {
    expect(formatTime('2026-07-22T09:05:00Z')).toMatch(/^\d{2}:\d{2}$/);
  });

  it('empties on bad input', () => {
    expect(formatTime('nope')).toBe('');
  });
});

describe('formatDateOr', () => {
  it('renders the localised date when one is present', () => {
    expect(formatDateOr('2026-07-22T12:00:00Z', 'en', 'never')).toContain('2026');
  });

  it('renders the given fallback, not the date formatter’s own empty string, when there is none', () => {
    expect(formatDateOr(null, 'en', 'never')).toBe('never');
  });
});

describe('formatDayInMonth', () => {
  it('renders the day and a short month, without a year', () => {
    const rendered = formatDayInMonth('2026-08-16T09:12:00Z', 'en');
    expect(rendered).toContain('16');
    expect(rendered).toContain('Aug');
    expect(rendered).not.toContain('2026');
  });

  it('renders in German, day-first and unlike the English rendering', () => {
    const rendered = formatDayInMonth('2026-08-16T09:12:00Z', 'de');
    expect(rendered).toBe('16. Aug.');
    expect(rendered).not.toBe(formatDayInMonth('2026-08-16T09:12:00Z', 'en'));
  });

  it('empties on bad input', () => {
    expect(formatDayInMonth('nope', 'en')).toBe('');
  });
});

describe('trialExpired', () => {
  const now = new Date('2026-07-22T12:00:00Z').getTime();

  it('is false when there is no trial at all', () => {
    expect(trialExpired(null, now)).toBe(false);
  });

  it('is true once the trial end date has passed', () => {
    expect(trialExpired('2026-07-22T11:59:59Z', now)).toBe(true);
  });

  it('is true at the exact moment the trial ends', () => {
    expect(trialExpired('2026-07-22T12:00:00Z', now)).toBe(true);
  });

  it('is false while the trial is still running', () => {
    expect(trialExpired('2026-07-23T12:00:00Z', now)).toBe(false);
  });
});

describe('trialDaysRemaining', () => {
  const now = new Date('2026-07-22T12:00:00Z').getTime();

  it('is null when there is no trial at all', () => {
    expect(trialDaysRemaining(null, now)).toBeNull();
  });

  it('is null once the trial end date has passed', () => {
    expect(trialDaysRemaining('2026-07-22T11:59:59Z', now)).toBeNull();
  });

  it('rounds up to whole days for a still-running trial', () => {
    const endsAt = new Date(now + 2.5 * 86_400_000).toISOString();
    expect(trialDaysRemaining(endsAt, now)).toBe(3);
  });

  it('reads exactly one day left as 1, not 0', () => {
    const endsAt = new Date(now + 86_400_000).toISOString();
    expect(trialDaysRemaining(endsAt, now)).toBe(1);
  });
});

describe('formatCost', () => {
  it('renders a price at the four decimals the card reads at', () => {
    expect(formatCost(1_370_000, 'en')).toBe('$ 0.0014');
  });

  it('renders an em dash when the provider reported no price at all', () => {
    expect(formatCost(null, 'en')).toBe('—');
  });

  it('renders a cost of zero as zero rather than as unpriced', () => {
    expect(formatCost(0, 'en')).toBe('$ 0.0000');
  });

  it('keeps the symbol leading but the separator local', () => {
    expect(formatCost(1_370_000, 'de')).toBe('$ 0,0014');
  });

  it('rounds a sub-cent remainder to the nearest four-decimal figure', () => {
    expect(formatCost(1_374_000, 'en')).toBe('$ 0.0014');
    expect(formatCost(1_351_000, 'en')).toBe('$ 0.0014');
    expect(formatCost(1_449_000, 'en')).toBe('$ 0.0014');
    expect(formatCost(1_451_000, 'en')).toBe('$ 0.0015');
  });

  it('renders a large total without losing the fixed precision', () => {
    expect(formatCost(918_200_000, 'en')).toBe('$ 0.9182');
  });

  /* The cheapest run this card has recorded is around a hundredth of a
     credit; four decimals still separate that from free. A figure small
     enough to collapse to `$ 0.0000` was weighed and accepted in #465. */
  it('still separates a cheap run from a free one', () => {
    expect(formatCost(100_000, 'en')).toBe('$ 0.0001');
  });
});

describe('formatRange', () => {
  it('joins the grouped bounds with an en dash in the given language', () => {
    expect(formatRange({ min: 1024, max: 262144 }, 'en')).toBe('1,024–262,144');
    expect(formatRange({ min: 1024, max: 262144 }, 'de')).toBe('1.024–262.144');
  });
});

describe('formatDuration', () => {
  it('pads the seconds so the column reads as a duration', () => {
    expect(formatDuration(47)).toBe('0:47');
  });

  it('rolls a full minute over', () => {
    expect(formatDuration(60)).toBe('1:00');
  });

  it('pads a single-digit seconds remainder', () => {
    expect(formatDuration(127)).toBe('2:07');
  });

  it('renders a run that took no measurable time as zero', () => {
    expect(formatDuration(0)).toBe('0:00');
  });

  it('rolls into an hours field once past sixty minutes', () => {
    expect(formatDuration(3_723)).toBe('1:02:03');
  });

  it('pads minutes and seconds inside an hours field', () => {
    expect(formatDuration(7_325)).toBe('2:02:05');
  });

  it('never renders a negative duration', () => {
    expect(formatDuration(-5)).toBe('0:00');
  });
});

describe('bytesToKb', () => {
  it('rounds to the nearest whole KB', () => {
    expect(bytesToKb(2048)).toBe(2);
    expect(bytesToKb(1536)).toBe(2);
    expect(bytesToKb(1000)).toBe(1);
  });

  it('floors at 1 KB for any nonzero byte count', () => {
    expect(bytesToKb(1)).toBe(1);
    expect(bytesToKb(100)).toBe(1);
  });

  it('floors at 1 KB even for zero bytes', () => {
    expect(bytesToKb(0)).toBe(1);
  });
});

describe('entryRelativeTime', () => {
  const minutesAgo = (minutes: number) => new Date(Date.now() - minutes * 60_000).toISOString();

  it('dates an entry by when it was published', () => {
    const entry = { publishedAt: minutesAgo(5), createdAt: minutesAgo(120) };
    expect(entryRelativeTime(entry, 'en')).toBe(relativeTime(entry.publishedAt, 'en'));
  });

  it('dates an entry without a published time by when it was fetched', () => {
    const entry = { publishedAt: null, createdAt: minutesAgo(120) };
    expect(entryRelativeTime(entry, 'en')).toBe(relativeTime(entry.createdAt, 'en'));
  });
});

describe('formatOneDecimal', () => {
  it('always shows one decimal in the language of the page', () => {
    expect(formatOneDecimal(0.85, 'en')).toBe('0.9');
    expect(formatOneDecimal(3, 'en')).toBe('3.0');
    expect(formatOneDecimal(1234.56, 'de')).toBe('1.234,6');
  });
});

describe('formatCalendarDay', () => {
  const now = new Date(2026, 11, 25, 12, 0);
  const at = (day: number, hour: number): string => new Date(2026, 11, day, hour, 40).toISOString();

  it('names today with the clock, in the given language', () => {
    expect(formatCalendarDay(at(25, 10), 'en', now)).toBe('today 10:40');
    expect(formatCalendarDay(at(25, 10), 'de', now)).toBe('heute 10:40');
  });

  it('names yesterday without a clock', () => {
    expect(formatCalendarDay(at(24, 23), 'en', now)).toBe('yesterday');
    expect(formatCalendarDay(at(24, 0), 'fr', now)).toBe('hier');
  });

  it('dates anything older', () => {
    expect(formatCalendarDay(at(21, 10), 'en', now)).toBe('Dec 21');
    expect(formatCalendarDay(at(23, 23), 'en', now)).toBe('Dec 23');
  });

  it('is empty for an unreadable instant', () => {
    expect(formatCalendarDay('nonsense', 'en', now)).toBe('');
  });
});

describe('formatFileSize', () => {
  it('reads megabytes at one decimal in the given language', () => {
    expect(formatFileSize(4_404_019, 'en')).toBe('4.2 MB');
    expect(formatFileSize(1_048_576, 'en')).toBe('1.0 MB');
  });

  it('reads whole kilobytes below one megabyte', () => {
    expect(formatFileSize(524_288, 'en')).toBe('512 kB');
    expect(formatFileSize(10, 'en')).toBe('1 kB');
  });

  it.each([
    ['fr', '4,2 Mo', '512 ko'],
    ['es', '4,2 MB', '512 kB'],
    ['de', '4,2 MB', '512 kB'],
  ])('names the unit as %s does', (locale, megabytes, kilobytes) => {
    const plain = (text: string): string => text.replace(/\s/g, ' ');

    expect(plain(formatFileSize(4_404_019, locale))).toBe(megabytes);
    expect(plain(formatFileSize(524_288, locale))).toBe(kilobytes);
  });
});
