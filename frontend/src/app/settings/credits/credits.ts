export interface Credit {
  readonly name: string;
  readonly license: string;
  readonly url: string;
}

export interface CreditGroup {
  readonly icon: string;
  readonly titleKey: string;
  readonly credits: readonly Credit[];
}

/** GDELT and Tranco ask for a citation, not a licence, so their host stands in the licence slot. */
export const CREDIT_GROUPS: readonly CreditGroup[] = [
  {
    icon: 'code',
    titleKey: 'settings.credits.libraries',
    credits: [
      {
        name: 'Readability.php',
        license: 'Apache-2.0',
        url: 'https://github.com/fivefilters/readability.php',
      },
      {
        name: 'league/commonmark',
        license: 'BSD-3-Clause',
        url: 'https://commonmark.thephpleague.com',
      },
      { name: 'highlight.js', license: 'BSD-3-Clause', url: 'https://highlightjs.org' },
      { name: 'hls.js', license: 'Apache-2.0', url: 'https://github.com/video-dev/hls.js' },
      { name: 'PhotoSwipe', license: 'MIT', url: 'https://photoswipe.com' },
    ],
  },
  {
    icon: 'font_download',
    titleKey: 'settings.credits.fonts',
    credits: [
      {
        name: 'Newsreader',
        license: 'OFL-1.1',
        url: 'https://github.com/productiontype/Newsreader',
      },
      { name: 'Inrond Soft', license: 'OFL-1.1', url: 'https://inrond.hairlineui.com' },
    ],
  },
  {
    icon: 'interests',
    titleKey: 'settings.credits.icons',
    credits: [
      { name: 'Material Symbols', license: 'Apache-2.0', url: 'https://fonts.google.com/icons' },
      { name: 'Simple Icons', license: 'CC0-1.0', url: 'https://simpleicons.org' },
    ],
  },
  {
    icon: 'database',
    titleKey: 'settings.credits.data',
    credits: [
      {
        name: 'InfoBubble World RSS Database',
        license: 'ODbL-1.0',
        url: 'https://github.com/infobubble/infobubble-support',
      },
      {
        name: 'The GDELT Project',
        license: 'gdeltproject.org',
        url: 'https://www.gdeltproject.org',
      },
      { name: 'Tranco', license: 'tranco-list.eu', url: 'https://tranco-list.eu' },
      {
        name: 'Majestic Million',
        license: 'CC BY 3.0',
        url: 'https://majestic.com/reports/majestic-million',
      },
      {
        name: 'Google Books Ngram',
        license: 'CC BY 3.0',
        url: 'https://storage.googleapis.com/books/ngrams/books/datasetsv3.html',
      },
      { name: 'Snowball stopwords', license: 'BSD-3-Clause', url: 'https://snowballstem.org' },
    ],
  },
];
