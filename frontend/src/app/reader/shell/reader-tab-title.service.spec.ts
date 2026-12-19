import { DestroyRef, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { PageTitleService } from '../../core/i18n/page-title.service';
import { EntryDto } from '../models';
import { ListContext } from '../state/list-context';
import { ListCover } from './list-cover';
import { ArticleLayer, ArticleLayers } from './article-layers.service';
import { ListHeading } from './list-heading.service';
import { OpenLinkTitle } from './open-link-title';
import { ReaderRouteState } from './reader-route-state.service';
import { ReaderTabTitle } from './reader-tab-title.service';

const LINK_READER = {};

function setup({
  openEntry = null,
  linkTitle = '',
  layers = [],
}: {
  openEntry?: Pick<EntryDto, 'title' | 'source'> | null;
  linkTitle?: string;
  layers?: readonly Pick<ArticleLayer, 'kind'>[];
} = {}) {
  const pageTitle = { useText: jest.fn(), reset: jest.fn() };
  TestBed.configureTestingModule({
    providers: [
      ReaderTabTitle,
      ListCover,
      { provide: PageTitleService, useValue: pageTitle },
      {
        provide: ListHeading,
        useValue: { tabTitle: () => 'Unread', titleCount: () => ({ value: 3 }) },
      },
      { provide: ReaderRouteState, useValue: { openEntry: signal(openEntry) } },
      OpenLinkTitle,
      { provide: ArticleLayers, useValue: { layers: signal(layers) } },
    ],
  });
  const openLink = TestBed.inject(OpenLinkTitle);
  if (linkTitle !== '') openLink.show(linkTitle, LINK_READER);
  TestBed.inject(ReaderTabTitle);
  TestBed.tick();
  return { pageTitle, openLink };
}

describe('ReaderTabTitle', () => {
  it("names the tab after a story's list laid over the reader's (#2329)", () => {
    const { pageTitle } = setup();
    const storyHeading = { tabTitle: () => 'Harbour strike', titleCount: () => ({ value: 31 }) };

    TestBed.inject(ListCover).coverWith(
      {
        context: {} as ListContext,
        heading: storyHeading as unknown as ListHeading,
        open: signal(true),
      },
      TestBed.inject(DestroyRef),
    );
    TestBed.tick();

    expect(pageTitle.useText).toHaveBeenLastCalledWith('Harbour strike', 31);
  });

  it('names the tab after the open article', () => {
    const { pageTitle } = setup({ openEntry: { title: 'Headline', source: 'Feed' } });

    expect(pageTitle.useText).toHaveBeenLastCalledWith('Headline');
  });

  it('names the tab after the source when the open article has no title', () => {
    const { pageTitle } = setup({ openEntry: { title: '', source: 'Feed' } });

    expect(pageTitle.useText).toHaveBeenLastCalledWith('Feed');
  });

  it('names the tab after the list when no article is open', () => {
    const { pageTitle } = setup();

    expect(pageTitle.useText).toHaveBeenLastCalledWith('Unread', 3);
  });

  it('names the tab after a link page opened over the list', () => {
    const { pageTitle } = setup({ linkTitle: 'A shared story' });

    expect(pageTitle.useText).toHaveBeenLastCalledWith('A shared story');
  });

  it('names the tab after a link page layered over an open article', () => {
    const { pageTitle } = setup({
      openEntry: { title: 'Headline', source: 'Feed' },
      linkTitle: 'A shared story',
    });

    expect(pageTitle.useText).toHaveBeenLastCalledWith('A shared story');
  });

  it('restores the article title when the link closes', () => {
    const { pageTitle, openLink } = setup({
      openEntry: { title: 'Headline', source: 'Feed' },
      linkTitle: 'A shared story',
    });

    openLink.clear(LINK_READER);
    TestBed.tick();

    expect(pageTitle.useText).toHaveBeenLastCalledWith('Headline');
  });

  it('names the tab after the uncovered link only', () => {
    const { pageTitle, openLink } = setup({ linkTitle: 'The covered story' });

    openLink.show('The story above', {});
    openLink.clear(LINK_READER);
    TestBed.tick();

    expect(openLink.title()).toBe('The story above');
    expect(pageTitle.useText).toHaveBeenLastCalledWith('The story above');
  });

  it('names the tab after the product alone while a page is on its way', () => {
    const { pageTitle } = setup({ layers: [{ kind: 'pending' }] });

    expect(pageTitle.reset).toHaveBeenCalled();
    expect(pageTitle.useText).not.toHaveBeenCalled();
  });

  it('names the tab after the product alone while a link page loads its title', () => {
    const { pageTitle } = setup({ layers: [{ kind: 'link' }] });

    expect(pageTitle.reset).toHaveBeenCalled();
    expect(pageTitle.useText).not.toHaveBeenCalled();
  });

  it('keeps the article title while a link page over it loads', () => {
    const { pageTitle } = setup({
      openEntry: { title: 'Headline', source: 'Feed' },
      layers: [{ kind: 'entry' }, { kind: 'link' }],
    });

    expect(pageTitle.useText).toHaveBeenLastCalledWith('Headline');
  });
});
