import { Injector } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { aLinkCard } from '../../../../testing/entry-testing';
import { LinkReaderNavigation } from '../../shell/link-reader-navigation.service';
import { RelatedLinkNavigation } from './related-link-navigation';
import { RelatedTrail } from './related-trail';

describe('RelatedLinkNavigation', () => {
  const calls: string[] = [];
  const shell = {
    openedCard: jest.fn(),
    layer: jest.fn(() => calls.push('layer')),
    openAlone: jest.fn(() => calls.push('openAlone')),
    close: jest.fn(() => calls.push('close')),
  };
  const trail = { record: jest.fn(() => calls.push('record')) };
  const card = aLinkCard({ url: 'https://news.test/a' });

  function setUp(): LinkReaderNavigation {
    calls.length = 0;
    jest.clearAllMocks();
    TestBed.configureTestingModule({
      providers: [
        { provide: LinkReaderNavigation, useValue: shell },
        { provide: RelatedTrail, useValue: trail },
      ],
    });
    const child = Injector.create({
      providers: [{ provide: LinkReaderNavigation, useClass: RelatedLinkNavigation }],
      parent: TestBed.inject(Injector),
    });
    return child.get(LinkReaderNavigation);
  }

  it('records the trail before the shell opens the card alone', () => {
    setUp().openAlone(card);

    expect(calls).toEqual(['record', 'openAlone']);
    expect(shell.openAlone).toHaveBeenCalledWith(card);
  });

  it('records the trail before the shell layers the card', () => {
    setUp().layer(card);

    expect(calls).toEqual(['record', 'layer']);
    expect(shell.layer).toHaveBeenCalledWith(card);
  });

  it('closes through the shell without recording', () => {
    const navigation = setUp();

    navigation.close();

    expect(calls).toEqual(['close']);
  });

  it('finds an opened card through the shell', () => {
    const navigation = setUp();
    shell.openedCard.mockReturnValue(card);

    expect(navigation.openedCard(card.url)).toBe(card);
    expect(shell.openedCard).toHaveBeenCalledWith(card.url);
  });
});
