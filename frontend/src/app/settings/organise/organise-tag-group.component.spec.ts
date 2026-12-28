import { API_BASE_URL } from '../../core/api';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { signal } from '@angular/core';
import { CdkDrag, CdkDropList } from '@angular/cdk/drag-drop';
import { By } from '@angular/platform-browser';
import { provideRouter } from '@angular/router';
import { of } from 'rxjs';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { OrganiseTagGroupComponent } from './organise-tag-group.component';
import { OrganiseGroup, OrganiseStore } from './organise.store';
import { SubscriptionsStore } from '../../reader/state/subscriptions.store';
import { TagsStore } from '../../reader/state/tags.store';
import { ManageActions } from '../../reader/feeds/manage/manage-actions.service';
import { TagActions } from '../../reader/feeds/manage/tag-actions.service';
import { LayoutService } from '../../reader/layout.service';
import { ActionSheet } from '../../shared/action-sheet/action-sheet.service';
import { LanguageService } from '../../core/i18n/language.service';
import { SubscriptionDto, TagDto } from '../../reader/models';
import { makeNetworkSavedFeed, makeSubscription } from '../../reader/testing/subscription.factory';
import { INCLUDED_EVERYWHERE } from '../../reader/tag-inclusion';
import { OrganiseFeedRowComponent } from './organise-feed-row.component';

const TECH: TagDto = {
  id: 2,
  name: 'Tech',
  color: null,
  icon: null,
  position: 0,
  parentId: null,
  ...INCLUDED_EVERYWHERE,
};
const OTHER_TAG: TagDto = {
  id: 4,
  name: 'Nachrichten',
  color: null,
  icon: null,
  position: 1,
  parentId: null,
  ...INCLUDED_EVERYWHERE,
};
const THIRD_TAG: TagDto = {
  id: 6,
  name: 'Kultur',
  color: null,
  icon: null,
  position: 2,
  parentId: null,
  ...INCLUDED_EVERYWHERE,
};

const feed = (id: number, title: string, tagIds: number[]): SubscriptionDto =>
  makeSubscription({
    id,
    feedId: id,
    title,
    feedUrl: `https://feed-${id}.example/rss`,
    position: id,
    tags: tagIds.map((tagId, index) => ({
      id: tagId,
      name: `Tag ${tagId}`,
      color: null,
      icon: null,
      position: index,
      parentId: null,
      ...INCLUDED_EVERYWHERE,
    })),
  });

const SUB_A = feed(10, 'taz', [TECH.id]);
const SUB_B = feed(11, 'heise', [TECH.id]);
const SUB_WITH_TWO_TAGS = feed(12, 'netzpolitik', [TECH.id, OTHER_TAG.id]);

const GROUP: OrganiseGroup = {
  key: TECH.id,
  tag: TECH,
  network: null,
  parentKey: null,
  depth: 0,
  subscriptions: [SUB_A, SUB_B],
  members: [SUB_A, SUB_B],
  totalCount: 2,
};
const UNTAGGED_GROUP: OrganiseGroup = {
  key: 'untagged',
  tag: null,
  network: null,
  parentKey: null,
  depth: 0,
  subscriptions: [SUB_A, SUB_B],
  members: [SUB_A, SUB_B],
  totalCount: 2,
};
const THIRD_GROUP: OrganiseGroup = {
  key: THIRD_TAG.id,
  tag: THIRD_TAG,
  network: null,
  parentKey: null,
  depth: 0,
  subscriptions: [],
  members: [],
  totalCount: 0,
};

describe('OrganiseTagGroupComponent', () => {
  let fixture: ComponentFixture<OrganiseTagGroupComponent>;

  const tagActions = {
    editTag: jest.fn(),
    deleteTag: jest.fn(),
  };

  const manage = {
    reorderTagFeeds: jest.fn(),
    reorderUntagged: jest.fn(),
    moveFeedToTag: jest.fn(),
    editSubscription: jest.fn(),
    setInclusion: jest.fn(),
    unsubscribe: jest.fn(),
  };

  async function render(
    group: OrganiseGroup,
    options: { expanded?: boolean; selected?: number[]; coarse?: boolean } = {},
  ) {
    localStorage.clear();
    for (const spy of [...Object.values(manage), ...Object.values(tagActions)]) spy.mockReset();

    await TestBed.resetTestingModule()
      .configureTestingModule({
        imports: [OrganiseTagGroupComponent, provideTranslocoTesting()],
        providers: [
          provideRouter([]),
          provideHttpClient(),
          provideHttpClientTesting(),
          { provide: API_BASE_URL, useValue: 'https://api.test' },
          OrganiseStore,
          { provide: ManageActions, useValue: manage },
          { provide: TagActions, useValue: tagActions },
          { provide: LayoutService, useValue: { isCoarse: signal(options.coarse ?? false) } },
          { provide: ActionSheet, useValue: { open: jest.fn(() => of(undefined)) } },
          {
            provide: SubscriptionsStore,
            useValue: { subscriptions: signal([SUB_A, SUB_B, SUB_WITH_TWO_TAGS]) },
          },
          { provide: TagsStore, useValue: { tags: signal([TECH, OTHER_TAG, THIRD_TAG]) } },
        ],
      })
      .compileComponents();

    const store = TestBed.inject(OrganiseStore);
    if (options.expanded !== false) store.toggleGroup(group.key);
    for (const id of options.selected ?? []) store.toggleFeed(id);

    fixture = TestBed.createComponent(OrganiseTagGroupComponent);
    fixture.componentRef.setInput('group', group);
    fixture.detectChanges();

    return { store, manage, component: fixture.componentInstance };
  }

  it('shows the total feed count, not the filtered count', async () => {
    await render({ ...GROUP, subscriptions: [SUB_A], totalCount: 12 });

    expect(fixture.nativeElement.textContent).toContain('12');
  });

  /**
   * #659: the untagged name follows a language switch like its transloco-pipe
   * siblings; a direct translate() is a one-shot read (the #411 trap).
   */
  it('translates the untagged group name on a language switch', async () => {
    await render(UNTAGGED_GROUP);

    expect(fixture.debugElement.query(By.css('.name')).nativeElement.textContent).toBe('Untagged');

    TestBed.inject(LanguageService).set('de');
    fixture.detectChanges();

    expect(fixture.debugElement.query(By.css('.name')).nativeElement.textContent).toBe('Ohne Tag');
  });

  it('renders no feed rows while the group is collapsed', async () => {
    await render(GROUP, { expanded: false });

    expect(fixture.debugElement.queryAll(By.css('app-organise-feed-row'))).toHaveLength(0);
  });

  it('marks the header checkbox indeterminate when some feeds are selected', async () => {
    await render(GROUP, { selected: [SUB_A.id] });

    const box = fixture.debugElement.query(By.css('[data-test="group-select"]')).nativeElement;
    expect(box.indeterminate).toBe(true);
    expect(box.checked).toBe(false);
  });

  it('selects every feed of the group from the header checkbox', async () => {
    const { store } = await render(GROUP);

    fixture.debugElement.query(By.css('[data-test="group-select"]')).nativeElement.click();

    expect(store.selectedCount()).toBe(GROUP.subscriptions.length);
  });

  it('reorders within the tag when a feed moves down', async () => {
    const { manage } = await render(GROUP);

    fixture.debugElement
      .queryAll(By.css('app-organise-feed-row'))[0]
      .componentInstance.moveDown.emit();

    expect(manage.reorderTagFeeds).toHaveBeenCalledWith(GROUP.tag!.id, [SUB_B.id, SUB_A.id]);
  });

  it('reorders the untagged list when the group is the untagged bucket', async () => {
    const { manage } = await render(UNTAGGED_GROUP);

    fixture.debugElement
      .queryAll(By.css('app-organise-feed-row'))[0]
      .componentInstance.moveDown.emit();

    expect(manage.reorderUntagged).toHaveBeenCalledWith([SUB_B.id, SUB_A.id]);
  });

  it('disables the feed arrows and drag under an active filter, and writes nothing', async () => {
    const { store, manage } = await render(GROUP);
    store.titleFilter.set('heise');
    fixture.detectChanges();

    const row = fixture.debugElement.queryAll(By.css('app-organise-feed-row'))[0];
    expect(row.componentInstance.reorderable()).toBe(false);
    expect(fixture.debugElement.query(By.css('[data-test="arrows-only"]'))).not.toBeNull();

    row.componentInstance.moveDown.emit();

    expect(manage.reorderTagFeeds).not.toHaveBeenCalled();
  });

  it('disables the untagged arrows under an active filter, and writes nothing', async () => {
    const { store, manage } = await render(UNTAGGED_GROUP);
    store.titleFilter.set('heise');
    fixture.detectChanges();

    const row = fixture.debugElement.queryAll(By.css('app-organise-feed-row'))[0];
    expect(row.componentInstance.reorderable()).toBe(false);

    row.componentInstance.moveDown.emit();

    expect(manage.reorderUntagged).not.toHaveBeenCalled();
  });

  it('ignores a same-group drop reorder under an active filter', async () => {
    const { store, manage, component } = await render(GROUP);
    store.titleFilter.set('heise');

    component.onFeedDropped({
      previousContainer: { data: GROUP },
      container: { data: GROUP },
      item: { data: SUB_A },
      previousIndex: 0,
      currentIndex: 1,
    } as never);

    expect(manage.reorderTagFeeds).not.toHaveBeenCalled();
  });

  it('moves a feed to a third tag at the drop index, out of its source tag', async () => {
    const { manage, component } = await render(THIRD_GROUP);

    // SUB_WITH_TWO_TAGS is dragged out of TECH (2) and dropped on THIRD_GROUP
    // (6) at index 2. The move carries the source, the target and the index;
    // dropping the source tag and keeping OTHER_TAG is the server's job.
    component.onFeedDropped({
      previousContainer: { data: GROUP },
      container: { data: THIRD_GROUP },
      item: { data: SUB_WITH_TWO_TAGS },
      previousIndex: 0,
      currentIndex: 2,
    } as never);

    expect(manage.moveFeedToTag).toHaveBeenCalledWith(SUB_WITH_TWO_TAGS, {
      fromTagId: TECH.id,
      toTagId: THIRD_TAG.id,
      position: 2,
    });
  });

  it('moves a feed onto the untagged group at the drop index', async () => {
    const { manage, component } = await render(UNTAGGED_GROUP);

    component.onFeedDropped({
      previousContainer: { data: GROUP },
      container: { data: UNTAGGED_GROUP },
      item: { data: SUB_A },
      previousIndex: 0,
      currentIndex: 1,
    } as never);

    expect(manage.moveFeedToTag).toHaveBeenCalledWith(SUB_A, {
      fromTagId: TECH.id,
      toTagId: null,
      position: 1,
    });
  });

  it('ignores a dropped tag header instead of mistaking it for a feed', async () => {
    const { manage, component } = await render(THIRD_GROUP);

    // onFeedDropped must never treat a non-feed payload as a SubscriptionDto
    // -- `subscription.tags` would be absent, since neither an OrganiseGroup
    // nor a TagDto has a `tags` field. See onHeaderDropped below.
    component.onFeedDropped({
      previousContainer: { data: GROUP },
      container: { data: THIRD_GROUP },
      item: { data: GROUP },
      previousIndex: 0,
      currentIndex: 0,
    } as never);

    expect(manage.moveFeedToTag).not.toHaveBeenCalled();
    expect(manage.reorderTagFeeds).not.toHaveBeenCalled();
    expect(manage.reorderUntagged).not.toHaveBeenCalled();
  });

  it('appends a feed dropped on the header, which shows no list to index into', async () => {
    const { manage, component } = await render(THIRD_GROUP);

    component.onHeaderDropped({
      previousContainer: { data: GROUP },
      container: { data: THIRD_GROUP },
      item: { data: SUB_WITH_TWO_TAGS },
      previousIndex: 0,
      currentIndex: 0,
    } as never);

    expect(manage.moveFeedToTag).toHaveBeenCalledWith(SUB_WITH_TWO_TAGS, {
      fromTagId: TECH.id,
      toTagId: THIRD_TAG.id,
      position: null,
    });
  });

  it('turns drag off on a coarse pointer, keeping the arrows', async () => {
    await render(GROUP, { coarse: true });

    const rows = fixture.debugElement.queryAll(By.css('app-organise-feed-row'));
    expect(rows[0].componentInstance.sortable()).toBe(false);
    expect(fixture.debugElement.query(By.css('[data-test="arrows-only"]'))).not.toBeNull();
  });

  /**
   * Asserts on the DOM (`cdk-drag-disabled`, which CdkDrag reflects from its
   * `disabled` input) rather than the protected headerDragDisabled() value --
   * that also catches the template binding decoupling from the computed.
   */
  describe('headerDragDisabled', () => {
    it('disables the header drag on a coarse pointer', async () => {
      await render(GROUP, { coarse: true });

      const head = fixture.debugElement.query(By.css('.head')).nativeElement;
      expect(head.classList.contains('cdk-drag-disabled')).toBe(true);
    });

    it('disables the header drag under an active filter', async () => {
      const { store } = await render(GROUP);
      store.titleFilter.set('heise');
      fixture.detectChanges();

      const head = fixture.debugElement.query(By.css('.head')).nativeElement;
      expect(head.classList.contains('cdk-drag-disabled')).toBe(true);
    });

    it('disables the header drag for the untagged group, which has no tag to reorder', async () => {
      await render(UNTAGGED_GROUP);

      const head = fixture.debugElement.query(By.css('.head')).nativeElement;
      expect(head.classList.contains('cdk-drag-disabled')).toBe(true);
    });

    it('leaves the header drag enabled with a fine pointer, no filter, and a real tag', async () => {
      await render(GROUP);

      const head = fixture.debugElement.query(By.css('.head')).nativeElement;
      expect(head.classList.contains('cdk-drag-disabled')).toBe(false);
    });
  });

  describe('drop lists', () => {
    const listsOf = () =>
      fixture.debugElement
        .queryAll(By.directive(CdkDropList))
        .map((list) => list.injector.get(CdkDropList));

    it('lets feeds, and only feeds, into the header and the feed list', async () => {
      await render(GROUP);
      const feedDrag = { data: SUB_A } as CdkDrag;
      const tagDrag = { data: TECH } as CdkDrag;

      for (const list of listsOf()) {
        expect(list.enterPredicate(feedDrag, list)).toBe(true);
        expect(list.enterPredicate(tagDrag, list)).toBe(false);
      }
      expect(listsOf()).toHaveLength(2);
    });
  });

  describe('saved articles pinned first', () => {
    const SAVED = makeSubscription({ id: 90, feedId: 90, sourceFormat: 'saved', position: 9 });
    const groupOf = (tag: TagDto | null): OrganiseGroup => ({
      key: tag?.id ?? 'untagged',
      tag,
      network: null,
      parentKey: null,
      depth: 0,
      subscriptions: [SAVED, SUB_A, SUB_B],
      members: [SAVED, SUB_A, SUB_B],
      totalCount: 3,
    });
    const arrows = () =>
      fixture.debugElement
        .queryAll(By.directive(OrganiseFeedRowComponent))
        .map((row) => row.componentInstance as OrganiseFeedRowComponent)
        .map((row) => [row.canMoveUp(), row.canMoveDown()]);
    const pinnedArrows = [
      [false, false],
      [false, true],
      [true, false],
    ];
    const dropList = () => fixture.debugElement.query(By.css('.feeds')).injector.get(CdkDropList);

    it('gives the saved row no arrows and the row below it no up arrow', async () => {
      await render(groupOf(null));
      expect(arrows()).toEqual(pinnedArrows);
    });

    it('leaves a network saved feed below Saved articles free to move', async () => {
      const savedFromBluesky = makeNetworkSavedFeed('bluesky', { id: 91, feedId: 91 });
      await render({
        key: 'untagged',
        tag: null,
        network: null,
        parentKey: null,
        depth: 0,
        subscriptions: [SAVED, savedFromBluesky, SUB_A],
        members: [SAVED, savedFromBluesky, SUB_A],
        totalCount: 3,
      });
      expect(arrows()).toEqual(pinnedArrows);
    });

    it('keeps the arrows of a tag group that holds a saved feed first', async () => {
      await render(groupOf(TECH));
      expect(arrows()).toEqual([
        [false, true],
        [true, true],
        [true, false],
      ]);
    });

    it('refuses to sort another feed to the top of the untagged list', async () => {
      await render(groupOf(null));
      const list = dropList();
      expect(list.sortPredicate(0, { data: SUB_A } as CdkDrag, list)).toBe(false);
      expect(list.sortPredicate(1, { data: SUB_A } as CdkDrag, list)).toBe(true);
    });

    it('lets a tag group sort any feed to the top', async () => {
      await render(groupOf(TECH));
      const list = dropList();
      expect(list.sortPredicate(0, { data: SUB_A } as CdkDrag, list)).toBe(true);
    });
  });

  describe('header drag', () => {
    const header = () => fixture.debugElement.query(By.css('.head'));

    it('reports the drag of its header: start, pointer height, end', async () => {
      const { component } = await render(GROUP);
      const reported: string[] = [];
      component.tagDragStarted.subscribe(() => reported.push('started'));
      component.tagDragMoved.subscribe((clientY) => reported.push(`moved ${clientY}`));
      component.tagDragEnded.subscribe(() => reported.push('ended'));

      header().triggerEventHandler('cdkDragStarted', {});
      header().triggerEventHandler('cdkDragMoved', { pointerPosition: { x: 5, y: 120 } });
      header().triggerEventHandler('cdkDragEnded', {});

      expect(reported).toEqual(['started', 'moved 120', 'ended']);
    });
  });
});
