import { Dialog } from '@angular/cdk/dialog';
import { signal } from '@angular/core';
import { CdkDragDrop, CdkDropList, CdkDropListGroup } from '@angular/cdk/drag-drop';
import { By } from '@angular/platform-browser';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { HttpErrorResponse } from '@angular/common/http';
import { Router, provideRouter } from '@angular/router';
import { TranslocoService } from '@jsverse/transloco';
import { of, throwError } from 'rxjs';
import { aLabelTally } from '../../../../testing/label-testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { ConfirmData } from '../../../shared/confirm-dialog/confirm-dialog.component';
import { ConfirmService } from '../../../shared/confirm-dialog/confirm.service';
import { ActionSheet } from '../../../shared/action-sheet/action-sheet.service';
import { ToastService } from '../../../shared/toast/toast.service';
import { LayoutService } from '../../layout.service';
import { LabelCollection, LabelTally, UnlabeledTally } from '../../labels/labels.models';
import { LabelsStore } from '../../labels/labels.store';
import { Selection } from '../../query/query';
import { SubscriptionsStore } from '../../state/subscriptions.store';
import { ExportDialogService } from '../../export/export-dialog.service';
import { EditLabelDialogComponent } from '../../labels/edit-label-dialog.component';
import { SidebarCollectionComponent } from './sidebar-collection.component';
import { OrganiseFolders } from './organise-folders.service';
import { SidebarRowActions } from './sidebar-row-actions.service';

const tally = (id: number, name: string, over: Partial<LabelTally> = {}): LabelTally =>
  aLabelTally({ id, name, favoriteCount: 1, keptCount: 1, articleCount: 2, ...over });

describe('SidebarCollectionComponent (#2581)', () => {
  const labels = signal<LabelTally[]>([]);
  const unlabeled = signal<UnlabeledTally>({ favoriteCount: 1, keptCount: 1 });
  const unreadLabeledCount = signal(0);
  const edit = jest.fn();
  const remove = jest.fn();
  const reorder = jest.fn();
  const confirmThen = jest.fn();
  const agree = (): void => {
    confirmThen.mockImplementation((_question: ConfirmData, action: () => void) => action());
  };
  const showProblem = jest.fn();
  const openSheet = jest.fn();
  const menuFor = signal<string | null>(null);
  const coarse = signal(false);
  const openExport = jest.fn();
  const openDialog = jest.fn();

  function mount(
    collection: LabelCollection,
    selection: Selection = { kind: 'all', unread: false },
    organising = false,
  ): ComponentFixture<SidebarCollectionComponent> {
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      imports: [SidebarCollectionComponent, provideTranslocoTesting()],
      providers: [
        OrganiseFolders,
        provideRouter([{ path: '**', children: [] }]),
        {
          provide: LabelsStore,
          useValue: { labels, unlabeled, unreadLabeledCount, edit, remove, reorder },
        },
        {
          provide: SubscriptionsStore,
          useValue: { favoritesCount: signal(7), keptCount: signal(0) },
        },
        { provide: ConfirmService, useValue: { confirmThen } },
        { provide: ToastService, useValue: { showProblem } },
        { provide: ActionSheet, useValue: { open: openSheet } },
        { provide: ExportDialogService, useValue: { open: openExport } },
        { provide: Dialog, useValue: { open: openDialog } },
        { provide: LayoutService, useValue: { isCoarse: coarse } },
        {
          provide: SidebarRowActions,
          useValue: {
            menuFor,
            toggleMenu: jest.fn(),
            closeMenu: jest.fn(() => menuFor.set(null)),
          },
        },
      ],
    });
    const fixture = TestBed.createComponent(SidebarCollectionComponent);
    fixture.componentRef.setInput('collection', collection);
    fixture.componentRef.setInput('selection', selection);
    fixture.componentRef.setInput('organising', organising);
    fixture.detectChanges();
    return fixture;
  }

  const root = (fixture: ComponentFixture<unknown>): HTMLElement => fixture.nativeElement;
  const toggle = (fixture: ComponentFixture<unknown>): void => {
    root(fixture).querySelector<HTMLButtonElement>('.chevzone')?.click();
    fixture.detectChanges();
  };
  const rowNames = (fixture: ComponentFixture<unknown>): string[] =>
    Array.from(root(fixture).querySelectorAll('.label-row .name')).map(
      (name) => name.textContent?.trim() ?? '',
    );
  const openMenu = (fixture: ComponentFixture<unknown>, labelId: number): void => {
    menuFor.set(`label-favorites-${labelId}`);
    fixture.detectChanges();
  };
  const menuItem = (fixture: ComponentFixture<unknown>, text: string): HTMLButtonElement =>
    Array.from(root(fixture).querySelectorAll<HTMLButtonElement>('[role="menuitem"]')).find(
      (item) => item.textContent?.trim() === text,
    )!;

  beforeEach(() => {
    jest.clearAllMocks();
    confirmThen.mockReset();
    localStorage.clear();
    labels.set([]);
    unlabeled.set({ favoriteCount: 1, keptCount: 1 });
    unreadLabeledCount.set(0);
    menuFor.set(null);
    coarse.set(false);
  });

  it('heads the block with the collection, its icon, its total and its link', () => {
    const fixture = mount('favorites');

    const link = root(fixture).querySelector('.section-link')!;
    expect(link.querySelector('.label')?.textContent?.trim()).toBe('Favorites');
    expect(link.querySelector('app-icon')?.textContent?.trim()).toBe('star');
    expect(link.querySelector('.section-count')?.textContent?.trim()).toBe('7');
    expect(link.getAttribute('href')).toBe('/?view=favorites');
  });

  it('shows no total for an empty collection', () => {
    const fixture = mount('kept');

    expect(root(fixture).querySelector('.label')?.textContent?.trim()).toBe('Kept');
    expect(root(fixture).querySelector('.section-link app-icon')?.textContent?.trim()).toBe(
      'bookmark',
    );
    expect(root(fixture).querySelector('.section-count')).toBeNull();
  });

  it('marks the head current on the whole collection only', () => {
    expect(
      root(mount('favorites', { kind: 'favorites' }))
        .querySelector('.folder-head')
        ?.classList.contains('current'),
    ).toBe(true);
    expect(
      root(mount('favorites', { kind: 'favorites', label: 3 }))
        .querySelector('.folder-head')
        ?.classList.contains('current'),
    ).toBe(false);
  });

  it('has no chevron without subfolders', () => {
    labels.set([tally(1, 'Work', { favoriteCount: 0 })]);
    const fixture = mount('favorites');

    expect(root(fixture).querySelector('.chevzone')).toBeNull();
  });

  it('starts collapsed and opens on the chevron', () => {
    labels.set([tally(1, 'Work')]);
    const fixture = mount('favorites');

    expect(root(fixture).querySelector('.label-row')).toBeNull();
    toggle(fixture);
    expect(rowNames(fixture)).toEqual(['Work', 'Unlabeled']);
  });

  it('draws a label with the label icon and Unlabeled with the label-off icon', () => {
    labels.set([tally(1, 'Work')]);
    const browsing = mount('favorites');
    toggle(browsing);
    const organising = mount('favorites', { kind: 'all', unread: false }, true);
    toggle(organising);

    for (const fixture of [browsing, organising]) {
      const icons = Array.from(root(fixture).querySelectorAll('.label-row .nav app-icon')).map(
        (icon) => icon.textContent?.trim(),
      );
      expect(icons).toEqual(['label', 'label_off']);
    }
  });

  it('draws a styled label with its own glyph and colour and the Unlabeled row with label_off', () => {
    labels.set([tally(1, 'Work', { icon: 'restaurant', color: '#ff8800' }), tally(2, 'Home')]);
    const fixture = mount('favorites');
    toggle(fixture);

    const glyphs = Array.from(root(fixture).querySelectorAll('.label-row .nav')).map((nav) => ({
      icon: nav.querySelector('app-icon')?.textContent?.trim(),
      color: nav.querySelector<HTMLElement>('app-icon')?.style.color,
      dot: nav.querySelector('.dot') !== null,
    }));
    expect(glyphs.map((glyph) => glyph.icon)).toEqual(['restaurant', 'label', 'label_off']);
    expect(glyphs[0].color).toBe('var(--glyph-tint, #ff8800)');
    expect(glyphs[1].color).toBe('');
    expect(glyphs[1].dot).toBe(false);
  });

  it('hangs its label rows on the shared sidebar sublist', () => {
    labels.set([tally(1, 'Work')]);
    const fixture = mount('favorites');
    toggle(fixture);

    expect(root(fixture).querySelectorAll('.sublist .label-row')).toHaveLength(2);
    expect(root(fixture).querySelector('.sublist > .label-row .name')?.textContent).toContain(
      'Unlabeled',
    );
  });

  it('keeps the store’s order among equal places, Unlabeled last', () => {
    labels.set([tally(1, 'zebra'), tally(2, 'Apple'), tally(3, 'mango')]);
    unlabeled.set({ favoriteCount: 4, keptCount: 0 });
    const fixture = mount('favorites');
    toggle(fixture);

    expect(rowNames(fixture)).toEqual(['zebra', 'Apple', 'mango', 'Unlabeled']);
  });

  it('lists Unlabeled only while this collection holds a post without a label', () => {
    labels.set([tally(1, 'Work')]);
    unlabeled.set({ favoriteCount: 0, keptCount: 3 });
    const favorites = mount('favorites');
    toggle(favorites);
    expect(rowNames(favorites)).toEqual(['Work']);

    const kept = mount('kept');
    toggle(kept);
    expect(rowNames(kept)).toEqual(['Work', 'Unlabeled']);
  });

  it('lists a label only in the collection it has entries in', () => {
    labels.set([tally(2, 'Home'), tally(1, 'Work', { favoriteCount: 0, keptCount: 2 })]);
    const favorites = mount('favorites');
    toggle(favorites);
    expect(rowNames(favorites)).toEqual(['Home', 'Unlabeled']);

    const kept = mount('kept');
    toggle(kept);
    expect(rowNames(kept)).toEqual(['Home', 'Work', 'Unlabeled']);
  });

  it('leaves Unlabeled out when no label row shows', () => {
    labels.set([tally(1, 'Work', { favoriteCount: 0 })]);
    unlabeled.set({ favoriteCount: 5, keptCount: 0 });
    const fixture = mount('favorites');

    expect(root(fixture).querySelector('.label-row')).toBeNull();
  });

  it('links each row to its label and shows its count in this collection', () => {
    labels.set([tally(3, 'Work', { favoriteCount: 4, keptCount: 9 })]);
    unlabeled.set({ favoriteCount: 2, keptCount: 0 });
    const fixture = mount('favorites');
    toggle(fixture);

    const links = Array.from(root(fixture).querySelectorAll('.label-row .nav'));
    expect(links.map((link) => link.getAttribute('href'))).toEqual([
      '/?view=favorites&label=3',
      '/?view=favorites&label=unlabeled',
    ]);
    expect(links.map((link) => link.querySelector('.count')?.textContent?.trim())).toEqual([
      '4',
      '2',
    ]);
  });

  it('keeps the open state across a re-create', () => {
    labels.set([tally(1, 'Work')]);
    toggle(mount('favorites'));

    expect(rowNames(mount('favorites'))).toEqual(['Work', 'Unlabeled']);
    expect(root(mount('kept')).querySelector('.label-row')).toBeNull();
  });

  it('still opens and closes when localStorage throws', () => {
    labels.set([tally(1, 'Work')]);
    const getItem = jest.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
      throw new Error('blocked');
    });
    const setItem = jest.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new Error('blocked');
    });
    try {
      const fixture = mount('favorites');
      expect(root(fixture).querySelector('.label-row')).toBeNull();
      toggle(fixture);
      expect(rowNames(fixture)).toEqual(['Work', 'Unlabeled']);
    } finally {
      getItem.mockRestore();
      setItem.mockRestore();
    }
  });

  it('leaves an unstyled glyph without an inline colour, so the row colours it', () => {
    labels.set([tally(1, 'Home'), tally(2, 'Work')]);
    const fixture = mount('favorites', { kind: 'favorites', label: 2 });

    const rows = Array.from(root(fixture).querySelectorAll<HTMLElement>('.label-row'));
    expect(rows.map((row) => row.classList.contains('active'))).toEqual([false, true, false]);
    expect(
      rows.slice(0, 2).map((row) => row.querySelector<HTMLElement>('app-icon')?.style.color),
    ).toEqual(['', '']);
    expect(rows[0].querySelector('app-label-glyph')).not.toBeNull();
  });

  it('marks the row the selection is filtered by', () => {
    labels.set([tally(1, 'Home'), tally(2, 'Work')]);
    const fixture = mount('favorites', { kind: 'favorites', label: 2 });

    const active = Array.from(root(fixture).querySelectorAll('.label-row')).map((row) =>
      row.classList.contains('active'),
    );
    expect(active).toEqual([false, true, false]);
  });

  it('marks Unlabeled on the unlabeled selection, and nothing in the other collection', () => {
    labels.set([tally(1, 'Home')]);
    const fixture = mount('favorites', { kind: 'favorites', label: 'unlabeled' });
    const kept = mount('kept', { kind: 'favorites', label: 1 });
    toggle(kept);

    const activeIn = (target: ComponentFixture<unknown>): boolean[] =>
      Array.from(root(target).querySelectorAll('.label-row')).map((row) =>
        row.classList.contains('active'),
      );
    expect(activeIn(fixture)).toEqual([false, true]);
    expect(activeIn(kept)).toEqual([false, false]);
  });

  it('opens a collapsed block on a selection of one of its subfolders, without storing it', () => {
    labels.set([tally(1, 'Home'), tally(2, 'Work')]);
    const fixture = mount('favorites', { kind: 'favorites', label: 2 });

    expect(rowNames(fixture)).toEqual(['Home', 'Work', 'Unlabeled']);
    expect(localStorage.getItem('sfr.sidebar.favorites.collapsed')).toBeNull();
    expect(root(mount('favorites')).querySelector('.label-row')).toBeNull();
  });

  it('leaves the other collection collapsed on a subfolder selection', () => {
    labels.set([tally(1, 'Home')]);

    expect(
      root(mount('kept', { kind: 'favorites', label: 1 })).querySelector('.label-row'),
    ).toBeNull();
  });

  it('opens on a pill followed into a subfolder after it was drawn collapsed', () => {
    labels.set([tally(1, 'Home')]);
    const fixture = mount('favorites');
    expect(root(fixture).querySelector('.label-row')).toBeNull();

    fixture.componentRef.setInput('selection', { kind: 'favorites', label: 1 });
    fixture.detectChanges();

    expect(rowNames(fixture)).toEqual(['Home', 'Unlabeled']);
  });

  it('opens a block closed inside one subfolder again on the next', () => {
    labels.set([tally(1, 'Home'), tally(2, 'Work')]);
    const fixture = mount('favorites', { kind: 'favorites', label: 1 });
    toggle(fixture);

    fixture.componentRef.setInput('selection', { kind: 'favorites', label: 2 });
    fixture.detectChanges();

    expect(rowNames(fixture)).toEqual(['Home', 'Work', 'Unlabeled']);
  });

  it('offers Edit label, Export and Delete on a label row, Delete last', () => {
    labels.set([tally(1, 'Home')]);
    const fixture = mount('favorites');
    toggle(fixture);

    expect(root(fixture).querySelectorAll('.label-row app-sidebar-row-menu')).toHaveLength(2);
    openMenu(fixture, 1);
    const items = Array.from(root(fixture).querySelectorAll('[role="menuitem"]')).map((item) =>
      item.textContent?.trim(),
    );
    expect(items).toEqual(['Edit label…', 'Export', 'Delete']);
  });

  describe('export', () => {
    const openMenuKey = (fixture: ComponentFixture<unknown>, key: string): void => {
      menuFor.set(key);
      fixture.detectChanges();
    };

    it('offers only Export on the head and opens the whole collection', () => {
      const fixture = mount('kept');

      expect(root(fixture).querySelectorAll('.collection-head app-sidebar-row-menu')).toHaveLength(
        1,
      );
      openMenuKey(fixture, 'collection-kept');
      const items = Array.from(root(fixture).querySelectorAll('[role="menuitem"]'));
      expect(items.map((item) => item.textContent?.trim())).toEqual(['Export']);
      menuItem(fixture, 'Export').click();

      expect(openExport).toHaveBeenCalledWith({ collection: 'kept', label: null, title: 'Kept' });
      expect(menuFor()).toBeNull();
    });

    it('exports a label with the list and its name as the title', () => {
      labels.set([tally(4, 'Home')]);
      const fixture = mount('kept');
      toggle(fixture);

      openMenuKey(fixture, 'label-kept-4');
      menuItem(fixture, 'Export').click();

      expect(openExport).toHaveBeenCalledWith({
        collection: 'kept',
        label: 4,
        title: 'Kept – Home',
      });
      expect(menuFor()).toBeNull();
    });

    it('follows the active language in the head label and the export titles', () => {
      const fixture = mount('favorites');
      const transloco = TestBed.inject(TranslocoService);
      transloco.setActiveLang('de');
      fixture.detectChanges();
      const list = transloco.translate('reader.favorites');
      const unlabeled = transloco.translate('reader.labels.unlabeled');

      expect(list).not.toBe('Favorites');
      expect(
        root(fixture).querySelector('.collection-head .dots')?.getAttribute('aria-label'),
      ).toBe(transloco.translate('reader.manage', { name: list }));
      openMenuKey(fixture, 'collection-favorites');
      menuItem(fixture, transloco.translate('reader.export.action')).click();
      expect(openExport).toHaveBeenLastCalledWith(expect.objectContaining({ title: list }));
      labels.set([tally(4, 'Home')]);
      fixture.detectChanges();
      toggle(fixture);
      openMenuKey(fixture, 'label-favorites-unlabeled');
      menuItem(fixture, transloco.translate('reader.export.action')).click();
      expect(openExport).toHaveBeenLastCalledWith(
        expect.objectContaining({ title: `${list} – ${unlabeled}` }),
      );
    });

    it('offers only Export on Unlabeled', () => {
      labels.set([tally(4, 'Home')]);
      const fixture = mount('favorites');
      toggle(fixture);

      openMenuKey(fixture, 'label-favorites-unlabeled');
      const items = Array.from(root(fixture).querySelectorAll('[role="menuitem"]'));
      expect(items.map((item) => item.textContent?.trim())).toEqual(['Export']);
      menuItem(fixture, 'Export').click();

      expect(openExport).toHaveBeenCalledWith({
        collection: 'favorites',
        label: 'unlabeled',
        title: 'Favorites – Unlabeled',
      });
      expect(menuFor()).toBeNull();
    });
  });

  describe('edit', () => {
    it('opens the edit dialog for the label and closes the row menu', () => {
      labels.set([tally(1, 'Home', { icon: 'restaurant', color: '#ff8800' })]);
      const fixture = mount('favorites');
      toggle(fixture);
      openMenu(fixture, 1);

      menuItem(fixture, 'Edit label…').click();

      expect(openDialog).toHaveBeenCalledWith(EditLabelDialogComponent, {
        panelClass: 'app-dialog',
        data: { label: expect.objectContaining({ id: 1, name: 'Home', icon: 'restaurant' }) },
      });
      expect(menuFor()).toBeNull();
    });

    it('leaves the row as a link and offers no inline field', () => {
      labels.set([tally(1, 'Home')]);
      const fixture = mount('favorites');
      toggle(fixture);
      openMenu(fixture, 1);
      menuItem(fixture, 'Edit label…').click();
      fixture.detectChanges();

      expect(root(fixture).querySelector('.label-row input')).toBeNull();
      expect(root(fixture).querySelector('.label-row .nav')).not.toBeNull();
    });
  });

  describe('delete', () => {
    it('confirms with the number of articles the label is on', () => {
      labels.set([tally(1, 'Home', { articleCount: 12 })]);
      const fixture = mount('favorites');
      toggle(fixture);
      openMenu(fixture, 1);

      menuItem(fixture, 'Delete').click();

      expect(confirmThen).toHaveBeenCalledWith(
        expect.objectContaining({
          message: "Delete “Home”? It's on 12 articles.",
          danger: true,
        }),
        expect.any(Function),
      );
      expect(remove).not.toHaveBeenCalled();
    });

    it('says one article in the singular', () => {
      labels.set([tally(1, 'Home', { articleCount: 1 })]);
      const fixture = mount('favorites');
      toggle(fixture);
      openMenu(fixture, 1);

      menuItem(fixture, 'Delete').click();

      expect(confirmThen).toHaveBeenCalledWith(
        expect.objectContaining({
          message: "Delete “Home”? It's on 1 article.",
        }),
        expect.any(Function),
      );
    });

    it.each([
      [
        0,
        1,
        /^Delete “Home”\? It's on no article\. 1 rule sets this label and will be deleted too\.$/,
      ],
      [1, 1, /^Delete .* on 1 article\. 1 rule sets this label and will be deleted too\.$/],
      [12, 3, /^Delete .* on 12 articles\. 3 rules set this label and will be deleted too\.$/],
      [12, 0, /on 12 articles\.$/],
    ])(
      'on %i articles, says that %i rules setting the label go with it (#3219)',
      (articleCount, ruleCount, message) => {
        labels.set([tally(1, 'Home', { articleCount, ruleCount })]);
        const fixture = mount('favorites');
        toggle(fixture);
        openMenu(fixture, 1);

        menuItem(fixture, 'Delete').click();

        expect(confirmThen).toHaveBeenCalledWith(
          expect.objectContaining({ message: expect.stringMatching(message) }),
          expect.any(Function),
        );
      },
    );

    it.each([
      ['leaves the folder', '/?view=kept&label=1', '/?view=kept'],
      ['leaves the folder in the Labels list', '/?view=labeled&label=1', '/?view=labeled'],
      [
        'leaves the folder beneath an open story',
        '/trending/stories/5?view=kept&label=1',
        '/trending/stories/5?view=kept',
      ],
      [
        'leaves the folder beneath an open article',
        '/?view=kept&label=1&entry=9-tide',
        '/?view=kept&entry=9-tide',
      ],
      [
        'leaves the folder beneath an article on a story',
        '/trending/stories/5?view=kept&label=1&entry=9-tide',
        '/trending/stories/5?view=kept&entry=9-tide',
      ],
      ['leaves the folder beneath a search', '/?view=kept&label=1&q=tide', '/?view=kept&q=tide'],
      ["stays in another label's folder", '/?view=favorites&label=2', '/?view=favorites&label=2'],
    ])('deletes on confirm and %s', async (_, before, after) => {
      agree();
      remove.mockReturnValue(of(undefined));
      labels.set([tally(1, 'Home'), tally(2, 'Work')]);
      const fixture = mount('favorites');
      const router = TestBed.inject(Router);
      await router.navigateByUrl(before);
      toggle(fixture);
      openMenu(fixture, 1);

      menuItem(fixture, 'Delete').click();
      await fixture.whenStable();

      expect(remove).toHaveBeenCalledWith(1);
      expect(router.url).toBe(after);
    });

    it('shows a failed delete as a toast, keeps the row and stays on the list', async () => {
      agree();
      remove.mockReturnValue(
        throwError(
          () =>
            new HttpErrorResponse({
              status: 500,
              error: { type: 'server_error', title: 'Broken', status: 500 },
            }),
        ),
      );
      labels.set([tally(1, 'Home')]);
      const fixture = mount('favorites', { kind: 'favorites', label: 1 });
      const router = TestBed.inject(Router);
      await router.navigateByUrl('/?view=favorites&label=1');
      openMenu(fixture, 1);

      menuItem(fixture, 'Delete').click();
      await fixture.whenStable();
      fixture.detectChanges();

      expect(showProblem).toHaveBeenCalledWith(expect.objectContaining({ status: 500 }));
      expect(rowNames(fixture)).toEqual(['Home', 'Unlabeled']);
      expect(router.url).toBe('/?view=favorites&label=1');
    });
  });

  describe('on a coarse pointer', () => {
    const dotsIn = (fixture: ComponentFixture<unknown>): number =>
      root(fixture).querySelectorAll('.dots').length;
    const organise = (
      collection: LabelCollection,
    ): ComponentFixture<SidebarCollectionComponent> => {
      coarse.set(true);
      return mount(collection, { kind: 'all', unread: false }, true);
    };

    it('shows no ⋯ on the head, a label or Unlabeled while not organising', () => {
      coarse.set(true);
      labels.set([tally(1, 'Home')]);
      const fixture = mount('favorites');
      toggle(fixture);

      expect(rowNames(fixture)).toEqual(['Home', 'Unlabeled']);
      expect(dotsIn(fixture)).toBe(0);
      expect(root(fixture).querySelector('app-sidebar-row-menu')).toBeNull();
    });

    it('keeps the hover menus on a fine pointer', () => {
      coarse.set(false);
      labels.set([tally(1, 'Home')]);
      const fixture = mount('favorites');
      toggle(fixture);

      expect(root(fixture).querySelectorAll('app-sidebar-row-menu')).toHaveLength(3);
      expect(dotsIn(fixture)).toBe(3);
    });

    it('opens the label actions as a sheet while organising', () => {
      openSheet.mockReturnValue(of('edit'));
      labels.set([tally(1, 'Home')]);
      const fixture = organise('favorites');
      toggle(fixture);

      expect(root(fixture).querySelector('app-sidebar-row-menu')).toBeNull();
      root(fixture).querySelector<HTMLButtonElement>('.label-row .dots')!.click();
      fixture.detectChanges();

      expect(openSheet).toHaveBeenCalledWith(
        expect.objectContaining({
          title: 'Home',
          actions: [
            expect.objectContaining({ id: 'edit', label: 'Edit label…' }),
            expect.objectContaining({ id: 'moveUp', label: 'Move up', disabled: true }),
            expect.objectContaining({ id: 'moveDown', label: 'Move down', disabled: true }),
            expect.objectContaining({ id: 'export', label: 'Export' }),
            expect.objectContaining({ id: 'delete', label: 'Delete', danger: true }),
          ],
        }),
      );
      expect(openDialog).toHaveBeenCalledWith(
        EditLabelDialogComponent,
        expect.objectContaining({ data: { label: expect.objectContaining({ id: 1 }) } }),
      );
    });

    it('lists the labels without a link or a count while organising', () => {
      labels.set([tally(1, 'Home')]);
      const fixture = organise('favorites');
      toggle(fixture);

      expect(rowNames(fixture)).toEqual(['Home', 'Unlabeled']);
      expect(root(fixture).querySelector('a')).toBeNull();
      expect(root(fixture).querySelector('.count, .section-count')).toBeNull();
      expect(root(fixture).querySelectorAll('.handle-gap')).toHaveLength(1);
    });

    it('starts with its labels folded while organising, and opens from the title or the chevron', () => {
      labels.set([tally(1, 'Home')]);
      const fixture = organise('favorites');
      const chevronState = (): string | null =>
        root(fixture).querySelector('.chevzone')!.getAttribute('aria-expanded');
      expect(rowNames(fixture)).toEqual([]);
      expect(chevronState()).toBe('false');

      const title = root(fixture).querySelector<HTMLButtonElement>(
        '.collection-head button.section-link',
      )!;
      expect(title.getAttribute('aria-expanded')).toBe('false');
      title.click();
      fixture.detectChanges();
      expect(rowNames(fixture)).toEqual(['Home', 'Unlabeled']);
      expect(title.getAttribute('aria-expanded')).toBe('true');
      expect(chevronState()).toBe('true');

      toggle(fixture);
      expect(rowNames(fixture)).toEqual([]);
      expect(localStorage.getItem('sfr.sidebar.favorites.collapsed')).toBeNull();
    });

    it('has no chevron and a plain title while organising without label folders', () => {
      const fixture = organise('favorites');

      expect(root(fixture).querySelector('.chevzone')).toBeNull();
      expect(root(fixture).querySelector('.collection-head .section-link')!.tagName).toBe('SPAN');
      expect(dotsIn(fixture)).toBe(1);
    });

    it('does not open the folder of the label that is showing while organising', () => {
      labels.set([tally(1, 'Home'), tally(2, 'Work')]);
      coarse.set(true);
      const fixture = mount('favorites', { kind: 'favorites', label: 2 }, true);

      expect(rowNames(fixture)).toEqual([]);
    });

    it('keeps a folder closed by its chevron closed after organising', () => {
      labels.set([tally(1, 'Home'), tally(2, 'Work')]);
      coarse.set(true);
      const fixture = mount('favorites', { kind: 'favorites', label: 2 });
      expect(rowNames(fixture)).toEqual(['Home', 'Work', 'Unlabeled']);
      toggle(fixture);

      fixture.componentRef.setInput('organising', true);
      fixture.detectChanges();
      toggle(fixture);
      expect(rowNames(fixture)).toEqual(['Home', 'Work', 'Unlabeled']);
      fixture.componentRef.setInput('organising', false);
      fixture.detectChanges();

      expect(rowNames(fixture)).toEqual([]);
    });

    it('highlights no row while organising, whatever the selection filters by', () => {
      labels.set([tally(1, 'Home'), tally(2, 'Work')]);
      coarse.set(true);
      const fixture = mount('favorites', { kind: 'favorites', label: 2 }, true);
      toggle(fixture);

      expect(root(fixture).querySelectorAll('.label-row.active')).toHaveLength(0);
    });

    it('still shows the head of an empty collection while organising', () => {
      unlabeled.set({ favoriteCount: 0, keptCount: 0 });
      const fixture = organise('favorites');

      expect(root(fixture).querySelector('.collection-head .label')?.textContent).toContain(
        'Favorites',
      );
      expect(dotsIn(fixture)).toBe(1);
    });

    it('confirms a delete chosen from the sheet', () => {
      openSheet.mockReturnValue(of('delete'));
      agree();
      remove.mockReturnValue(of(undefined));
      labels.set([tally(1, 'Home', { articleCount: 3 })]);
      const fixture = organise('favorites');
      toggle(fixture);

      root(fixture).querySelector<HTMLButtonElement>('.label-row .dots')!.click();

      expect(confirmThen).toHaveBeenCalledWith(
        expect.objectContaining({
          message: expect.stringContaining("Delete “Home”? It's on 3 articles."),
        }),
        expect.any(Function),
      );
      expect(remove).toHaveBeenCalledWith(1);
    });

    it('exports a label chosen from the sheet', () => {
      openSheet.mockReturnValue(of('export'));
      labels.set([tally(4, 'Home')]);
      const fixture = organise('kept');
      toggle(fixture);

      root(fixture).querySelector<HTMLButtonElement>('.label-row .dots')!.click();

      expect(openExport).toHaveBeenCalledWith({
        collection: 'kept',
        label: 4,
        title: 'Kept – Home',
      });
    });

    it('opens an export-only sheet from the head and from Unlabeled', () => {
      openSheet.mockReturnValue(of('export'));
      labels.set([tally(4, 'Home')]);
      const fixture = organise('favorites');
      toggle(fixture);

      root(fixture).querySelector<HTMLButtonElement>('.collection-head .dots')!.click();
      const rows = root(fixture).querySelectorAll<HTMLButtonElement>('.label-row .dots');
      rows[rows.length - 1].click();

      expect(
        openSheet.mock.calls.map(([config]) =>
          config.actions.map((action: { id: string }) => action.id),
        ),
      ).toEqual([['export'], ['export']]);
      expect(openExport.mock.calls.map(([target]) => target)).toEqual([
        { collection: 'favorites', label: null, title: 'Favorites' },
        { collection: 'favorites', label: 'unlabeled', title: 'Favorites – Unlabeled' },
      ]);
    });
  });

  describe('Labels (#3215)', () => {
    const unused = tally(2, 'Unused', { favoriteCount: 0, keptCount: 0, articleCount: 0 });
    const openMenuKey = (fixture: ComponentFixture<unknown>, key: string): void => {
      menuFor.set(key);
      fixture.detectChanges();
    };

    beforeEach(() => labels.set([tally(1, 'Work', { articleCount: 5, unreadCount: 3 }), unused]));

    it('heads the block with its icon, its unread posts counted once, and its link (#3228)', () => {
      unreadLabeledCount.set(4);
      const link = root(mount('labeled')).querySelector('.section-link')!;

      expect(link.querySelector('.label')?.textContent?.trim()).toBe('Labels');
      expect(link.querySelector('app-icon')?.textContent?.trim()).toBe('label');
      expect(link.querySelector('.section-count')?.textContent?.trim()).toBe('4');
      expect(link.getAttribute('href')).toBe('/?view=labeled');
    });

    it('still shows the head, without a number or a chevron, when there is no label', () => {
      labels.set([]);
      const fixture = mount('labeled');

      expect(root(fixture).querySelector('.section-link .label')?.textContent).toContain('Labels');
      expect(root(fixture).querySelector('.section-count')).toBeNull();
      expect(root(fixture).querySelector('.chevzone')).toBeNull();
    });

    it('lists every label with its unread posts, one without any without a number, and no Unlabeled', () => {
      const fixture = mount('labeled');
      toggle(fixture);

      expect(rowNames(fixture)).toEqual(['Work', 'Unused']);
      const links = Array.from(root(fixture).querySelectorAll('.label-row .nav'));
      expect(links.map((link) => link.getAttribute('href'))).toEqual([
        '/?view=labeled&label=1',
        '/?view=labeled&label=2',
      ]);
      expect(links.map((link) => link.querySelector('.count')?.textContent?.trim())).toEqual([
        '3',
        undefined,
      ]);
    });

    it('shows no number once everything is read, its folders kept (#3228)', () => {
      labels.set([tally(1, 'Work', { articleCount: 5, unreadCount: 0 })]);
      const fixture = mount('labeled');
      toggle(fixture);

      expect(rowNames(fixture)).toEqual(['Work']);
      expect(root(fixture).querySelector('.count, .section-count')).toBeNull();
    });

    it('keeps counting every post in the label folders under Favorites (#3228)', () => {
      labels.set([tally(1, 'Work', { favoriteCount: 4, unreadCount: 1 })]);
      const fixture = mount('favorites');
      toggle(fixture);

      expect(root(fixture).querySelector('.label-row .count')?.textContent?.trim()).toBe('4');
    });

    it('marks the head on the whole list and the folder on its label', () => {
      const whole = root(mount('labeled', { kind: 'labeled', unread: false }));
      expect(whole.querySelector('.folder-head')?.classList).toContain('current');

      const narrowed = root(mount('labeled', { kind: 'labeled', unread: false, label: 2 }));
      expect(narrowed.querySelector('.folder-head')?.classList).not.toContain('current');
      expect(narrowed.querySelector('.label-row.active .name')?.textContent).toContain('Unused');
    });

    it('stays closed when another collection opens on the same label', () => {
      toggle(mount('favorites'));

      expect(root(mount('labeled')).querySelector('.label-row')).toBeNull();
      expect(
        root(mount('labeled', { kind: 'favorites', label: 1 })).querySelector('.label-row'),
      ).toBeNull();
    });

    it('exports the whole list and one label', () => {
      const fixture = mount('labeled');
      toggle(fixture);

      openMenuKey(fixture, 'collection-labeled');
      menuItem(fixture, 'Export').click();
      openMenuKey(fixture, 'label-labeled-1');
      menuItem(fixture, 'Export').click();

      expect(openExport.mock.calls.map(([target]) => target)).toEqual([
        { collection: 'labeled', label: null, title: 'Labels' },
        { collection: 'labeled', label: 1, title: 'Labels – Work' },
      ]);
    });

    it('edits a label no article carries', () => {
      const fixture = mount('labeled');
      toggle(fixture);
      openMenuKey(fixture, 'label-labeled-2');

      menuItem(fixture, 'Edit label…').click();

      expect(openDialog).toHaveBeenCalledWith(
        EditLabelDialogComponent,
        expect.objectContaining({ data: { label: unused } }),
      );
    });

    it('confirms the delete of a label no article carries without a warning', () => {
      const fixture = mount('labeled');
      toggle(fixture);
      openMenuKey(fixture, 'label-labeled-2');

      menuItem(fixture, 'Delete').click();

      expect(confirmThen).toHaveBeenCalledWith(
        expect.objectContaining({ message: "Delete “Unused”? It's on no article." }),
        expect.any(Function),
      );
    });

    it('stores a drop among all labels', () => {
      labels.set([...labels(), tally(3, 'Home')]);
      const fixture = mount('labeled');
      toggle(fixture);
      const list = fixture.debugElement.query(By.directive(CdkDropList)).injector.get(CdkDropList);

      list.dropped.emit({ previousIndex: 2, currentIndex: 1 } as CdkDragDrop<unknown>);

      expect(reorder).toHaveBeenCalledWith('labeled', [1, 3, 2]);
    });
  });

  it('names the list in each ⋯, as the same label stands in several blocks', () => {
    labels.set([tally(1, 'Work')]);
    const named = (['favorites', 'kept', 'labeled'] as const).map((collection) => {
      const fixture = mount(collection);
      toggle(fixture);
      return Array.from(root(fixture).querySelectorAll('.dots')).map((dots) =>
        dots.getAttribute('aria-label'),
      );
    });

    expect(named).toEqual([
      ['Manage Favorites', 'Manage Favorites – Work', 'Manage Favorites – Unlabeled'],
      ['Manage Kept', 'Manage Kept – Work', 'Manage Kept – Unlabeled'],
      ['Manage Labels', 'Manage Labels – Work'],
    ]);
  });

  describe('row limit (#2663)', () => {
    const eight = Array.from({ length: 8 }, (_, index) => tally(index + 1, `L${index + 1}`));
    const showMore = (fixture: ComponentFixture<unknown>): HTMLButtonElement | null =>
      root(fixture).querySelector<HTMLButtonElement>('.show-more');

    it('shows the first six labels, then Unlabeled, then a "Show more" link naming the rest', () => {
      labels.set(eight);
      const fixture = mount('favorites');
      toggle(fixture);

      expect(rowNames(fixture)).toEqual(['L1', 'L2', 'L3', 'L4', 'L5', 'L6', 'Unlabeled']);
      expect(showMore(fixture)?.textContent).toContain('Show 2 more');
      const sublist = Array.from(root(fixture).querySelector('.sublist')!.children);
      expect(sublist.at(-2)?.querySelector('.name')?.textContent).toContain('Unlabeled');
      expect(sublist.at(-1)?.tagName).toBe('APP-SIDEBAR-SHOW-MORE');
    });

    it('reveals every row on "Show more" and caps them again on "Show less"', () => {
      labels.set(eight);
      const fixture = mount('favorites');
      toggle(fixture);
      showMore(fixture)!.click();
      fixture.detectChanges();

      expect(rowNames(fixture)).toEqual([...eight.map((label) => label.name), 'Unlabeled']);
      expect(showMore(fixture)?.textContent).toContain('Show less');

      showMore(fixture)!.click();
      fixture.detectChanges();
      expect(rowNames(fixture)).toHaveLength(7);
    });

    it('leaves Unlabeled out of the six, and shows no link at six labels', () => {
      labels.set(eight.slice(0, 6));
      const fixture = mount('favorites');
      toggle(fixture);

      expect(rowNames(fixture)).toEqual(['L1', 'L2', 'L3', 'L4', 'L5', 'L6', 'Unlabeled']);
      expect(showMore(fixture)).toBeNull();
    });

    it('pins the active label after the six when it falls outside them', () => {
      labels.set(eight);
      const fixture = mount('favorites', { kind: 'favorites', label: 8 });

      expect(rowNames(fixture)).toEqual(['L1', 'L2', 'L3', 'L4', 'L5', 'L6', 'L8', 'Unlabeled']);
      expect(showMore(fixture)?.textContent).toContain('Show 1 more');
    });

    it('caps the list again when the block is re-opened', () => {
      labels.set(eight);
      const fixture = mount('favorites');
      toggle(fixture);
      showMore(fixture)!.click();
      fixture.detectChanges();
      toggle(fixture);
      toggle(fixture);

      expect(rowNames(fixture)).toHaveLength(7);
    });

    it('lists every label and no link while organising', () => {
      labels.set(eight);
      const fixture = mount('favorites', { kind: 'all', unread: false }, true);
      toggle(fixture);

      expect(rowNames(fixture)).toHaveLength(9);
      expect(showMore(fixture)).toBeNull();
    });
  });

  describe('ordering (#2640)', () => {
    const [home, work, keptOnly, play] = [
      tally(1, 'Home'),
      tally(2, 'Work'),
      tally(3, 'Kept only', { favoriteCount: 0 }),
      tally(4, 'Play'),
    ];
    const dropList = (fixture: ComponentFixture<unknown>): CdkDropList =>
      fixture.debugElement.query(By.directive(CdkDropList)).injector.get(CdkDropList);
    const drop = (fixture: ComponentFixture<unknown>, from: number, to: number): void => {
      const list = dropList(fixture);
      list.dropped.emit({
        previousIndex: from,
        currentIndex: to,
        container: list,
        previousContainer: list,
      } as CdkDragDrop<unknown>);
    };

    beforeEach(() => labels.set([home, work, keptOnly, play]));

    it('gives each label row a handle while organising, and Unlabeled none', () => {
      const fixture = mount('favorites', { kind: 'all', unread: false }, true);
      toggle(fixture);

      const rows = Array.from(root(fixture).querySelectorAll('.label-row'));
      expect(rows.map((row) => row.querySelector('.handle') !== null)).toEqual([
        true,
        true,
        true,
        false,
      ]);
      expect(rows[3].querySelector('.handle-gap')).not.toBeNull();
    });

    it('draws no handle outside organise mode', () => {
      const fixture = mount('favorites');
      toggle(fixture);

      expect(root(fixture).querySelector('.handle, .handle-gap')).toBeNull();
    });

    it('keeps Unlabeled out of the drop list', () => {
      const fixture = mount('favorites');
      toggle(fixture);

      const listed = Array.from(root(fixture).querySelectorAll('.label-drop .name'));
      expect(listed.map((name) => name.textContent?.trim())).toEqual(['Home', 'Work', 'Play']);
    });

    it('locks the label drags when the sidebar locks them', () => {
      coarse.set(true);
      const fixture = mount('favorites');
      fixture.componentRef.setInput('dragLocked', true);
      toggle(fixture);

      const rows = Array.from(root(fixture).querySelectorAll('.label-drop .label-row'));
      expect(rows).toHaveLength(3);
      expect(rows.every((row) => row.classList.contains('cdk-drag-disabled'))).toBe(true);
    });

    it('lets the label rows drag on a fine pointer', () => {
      const fixture = mount('favorites');
      toggle(fixture);

      const rows = Array.from(root(fixture).querySelectorAll('.label-drop .label-row'));
      expect(rows.some((row) => row.classList.contains('cdk-drag-disabled'))).toBe(false);
    });

    it('stores a drop in Favorites with the Kept-only label keeping its place', () => {
      const fixture = mount('favorites');
      toggle(fixture);

      drop(fixture, 2, 0);

      expect(reorder).toHaveBeenCalledWith('favorites', [play.id, home.id, work.id, keptOnly.id]);
    });

    describe('beyond the row limit', () => {
      const eight = Array.from({ length: 8 }, (_, index) => tally(index + 1, `L${index + 1}`));

      beforeEach(() => labels.set(eight));

      it('moves the pinned label that is dragged, not the hidden one in its place', () => {
        const fixture = mount('favorites', { kind: 'favorites', label: 8 });

        drop(fixture, 6, 0);

        expect(reorder).toHaveBeenCalledWith('favorites', [8, 1, 2, 3, 4, 5, 6, 7]);
      });

      it('moves the last label up one place from the sheet while organising', () => {
        openSheet.mockReturnValue(of('moveUp'));
        const fixture = mount('favorites', { kind: 'favorites', label: 8 }, true);
        toggle(fixture);

        root(fixture)
          .querySelectorAll<HTMLButtonElement>('.label-drop .label-row .dots')[7]
          .click();

        expect(openSheet.mock.calls[0][0].actions).toContainEqual(
          expect.objectContaining({ id: 'moveDown', disabled: true }),
        );
        expect(reorder).toHaveBeenCalledWith('favorites', [1, 2, 3, 4, 5, 6, 8, 7]);
      });
    });

    it('stores nothing when a label is dropped back where it was', () => {
      const fixture = mount('favorites');
      toggle(fixture);

      drop(fixture, 1, 1);

      expect(reorder).not.toHaveBeenCalled();
    });

    describe('with an order per section (#3230)', () => {
      const placed = (id: number, name: string, positions: LabelTally['positions']) =>
        tally(id, name, { positions });

      beforeEach(() =>
        labels.set([
          placed(1, 'Home', { labeled: 0, favorites: 3, kept: 1 }),
          placed(2, 'Work', { labeled: 1, favorites: 0, kept: 3 }),
          { ...placed(3, 'Kept only', { labeled: 2, favorites: 1, kept: 0 }), favoriteCount: 0 },
          placed(4, 'Play', { labeled: 3, favorites: 2, kept: 2 }),
        ]),
      );

      it.each([
        ['favorites', ['Work', 'Play', 'Home', 'Unlabeled']],
        ['kept', ['Kept only', 'Home', 'Play', 'Work', 'Unlabeled']],
        ['labeled', ['Home', 'Work', 'Kept only', 'Play']],
      ] as const)('lists %s in its own order', (collection, names) => {
        const fixture = mount(collection);
        toggle(fixture);

        expect(rowNames(fixture)).toEqual(names);
      });

      it('stores a drop in Favorites over the Favorites order, the hidden label in its place', () => {
        const fixture = mount('favorites');
        toggle(fixture);

        drop(fixture, 1, 2);

        expect(reorder).toHaveBeenCalledWith('favorites', [2, 3, 1, 4]);
      });

      it.each([
        ['moveUp', [3, 4, 1, 2]],
        ['moveDown', [3, 1, 2, 4]],
      ])('stores %s from the sheet in Kept over the Kept order', (choice, ids) => {
        openSheet.mockReturnValue(of(choice));
        const fixture = mount('kept', { kind: 'all', unread: false }, true);
        toggle(fixture);

        root(fixture)
          .querySelectorAll<HTMLButtonElement>('.label-drop .label-row .dots')[2]
          .click();

        expect(reorder).toHaveBeenCalledWith('kept', ids);
      });
    });

    it('keeps its labels in a drop group of their own', () => {
      const fixture = mount('favorites');
      toggle(fixture);
      const group = fixture.debugElement.injector.get(CdkDropListGroup<CdkDropList>);

      expect([...group._items]).toEqual([dropList(fixture)]);
    });

    it('moves a label down past the next label this collection shows', () => {
      openSheet.mockReturnValue(of('moveDown'));
      const fixture = mount('favorites', { kind: 'all', unread: false }, true);
      toggle(fixture);

      root(fixture).querySelector<HTMLButtonElement>('.label-row .dots')!.click();

      const [{ actions }] = openSheet.mock.calls[0];
      expect(actions).toEqual(
        expect.arrayContaining([
          expect.objectContaining({ id: 'moveUp', disabled: true }),
          expect.objectContaining({ id: 'moveDown', disabled: false }),
        ]),
      );
      expect(reorder).toHaveBeenCalledWith('favorites', [work.id, home.id, keptOnly.id, play.id]);
    });

    it('moves the last label up and offers no move down from it', () => {
      openSheet.mockReturnValue(of('moveUp'));
      const fixture = mount('favorites', { kind: 'all', unread: false }, true);
      toggle(fixture);

      root(fixture).querySelectorAll<HTMLButtonElement>('.label-drop .label-row .dots')[2].click();

      const [{ actions }] = openSheet.mock.calls[0];
      expect(actions).toEqual(
        expect.arrayContaining([
          expect.objectContaining({ id: 'moveUp', disabled: false }),
          expect.objectContaining({ id: 'moveDown', disabled: true }),
        ]),
      );
      expect(reorder).toHaveBeenCalledWith('favorites', [home.id, play.id, work.id, keptOnly.id]);
    });
  });
});
