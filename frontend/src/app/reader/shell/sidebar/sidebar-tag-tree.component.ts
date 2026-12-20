import {
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  computed,
  inject,
  input,
  model,
  output,
  signal,
  viewChildren,
} from '@angular/core';
import { NgTemplateOutlet } from '@angular/common';
import {
  CdkDrag,
  CdkDragDrop,
  CdkDragHandle,
  CdkDropList,
  DragStartDelay,
} from '@angular/cdk/drag-drop';
import { TranslocoPipe } from '@jsverse/transloco';
import { IconComponent } from '../../../shared/icon/icon.component';
import { TagGlyphComponent } from '../../../shared/tag-glyph/tag-glyph.component';
import { SidebarFeedRowComponent } from './sidebar-feed-row.component';
import { SidebarGroupRowComponent } from './sidebar-group-row.component';
import { SidebarSubtagBadgeComponent } from './sidebar-subtag-badge.component';
import { SidebarRowActions } from './sidebar-row-actions.service';
import { SidebarTagRowMenuComponent } from './sidebar-tag-row-menu.component';
import { DropData, feedMove, isFeedDrag } from './sidebar-drops';
import { TagNode } from '../../state/subscription-derivations';
import { TagDragSession } from '../../tag-drag-session';
import { Selection, selectedTagIdOf } from '../../query/query';
import { selectionQueryParams } from '../../query/selection-params';
import { TagDto } from '../../models';
import { isSubscriptionDrag } from '../../drag-payload';
import { ManageActions } from '../../feeds/manage/manage-actions.service';
import { TagActions } from '../../feeds/manage/tag-actions.service';
import { toggled } from '../../../core/toggled-set';

interface TagBranchView {
  readonly node: TagNode;
  readonly open: boolean;
  readonly depth: number;
  readonly children: readonly TagBranchView[];
}

@Component({
  selector: 'app-sidebar-tag-tree',
  imports: [
    IconComponent,
    TagGlyphComponent,
    SidebarFeedRowComponent,
    SidebarGroupRowComponent,
    SidebarSubtagBadgeComponent,
    SidebarTagRowMenuComponent,
    TranslocoPipe,
    CdkDropList,
    CdkDrag,
    CdkDragHandle,
    NgTemplateOutlet,
  ],
  templateUrl: './sidebar-tag-tree.component.html',
  styleUrl: './sidebar-tag-tree.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { class: 'tags' },
})
export class SidebarTagTreeComponent {
  protected readonly selectionQueryParams = selectionQueryParams;
  protected readonly manage = inject(ManageActions);
  private readonly tagActions = inject(TagActions);
  protected readonly rows = inject(SidebarRowActions);
  protected readonly tagSession = inject(TagDragSession);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);
  private readonly tagHeadRows = viewChildren<ElementRef<HTMLElement>>('tagHeadRow');

  readonly tagTree = input.required<TagNode[]>();
  readonly selection = input.required<Selection>();
  readonly organising = input(false);
  readonly dragLocked = input(false);
  readonly dragDelay = input<DragStartDelay>(0);
  readonly expanded = model.required<ReadonlySet<number>>();

  readonly feedDropped = output<CdkDragDrop<DropData>>();
  readonly feedDragStarted = output<void>();
  readonly feedDragEnded = output<void>();

  protected readonly activeTagId = computed(() => selectedTagIdOf(this.selection()));
  protected readonly isFeedDrag = isFeedDrag;

  readonly tagGroups = computed<TagBranchView[]>(() => {
    const expanded = this.expanded();
    const branch = (node: TagNode, depth: number): TagBranchView => {
      const open = expanded.has(node.tag.id);
      const children = open ? node.children.map((child) => branch(child, depth + 1)) : [];
      return { node, open, depth, children };
    };
    return this.tagTree().map((root) => branch(root, 0));
  });

  /** Key of the drop target currently under the pointer, for the hover outline. */
  readonly dropHover = signal<string | null>(null);

  /** Typed drop-target for a tag (a template literal wouldn't narrow to DropData). */
  readonly tagDrop = (tag: TagDto): DropData => ({ kind: 'tag', tag });

  toggle(tagId: number): void {
    this.expanded.update((set) => toggled(set, tagId));
  }

  startTagDrag(tag: TagDto): void {
    const list = this.host.nativeElement;
    const headers = this.tagHeadRows().map(({ nativeElement }) => ({
      tagId: Number(nativeElement.dataset['tagId']),
      element: nativeElement,
    }));
    this.tagSession.start(tag, { headers, listEnd: list, origin: list });
  }

  moveTagDrag(clientY: number): void {
    this.tagSession.move(clientY);
  }

  endTagDrag(): void {
    const ended = this.tagSession.end();
    if (ended === null) return;
    this.tagActions.moveTag(ended.tag, ended.drop);
    const parentId = ended.drop.parentId;
    if (parentId !== null) this.expanded.update((open) => new Set(open).add(parentId));
  }

  onTagHeadDrop(event: CdkDragDrop<DropData>): void {
    this.dropHover.set(null);
    if (!isSubscriptionDrag(event.item.data)) return;
    // A tag header shows no feed list, so a feed dropped on it appends.
    this.manage.moveFeedToTag(
      event.item.data,
      feedMove(event.previousContainer.data, event.container.data, null),
    );
  }

  protected dropFeed(event: CdkDragDrop<DropData>): void {
    this.dropHover.set(null);
    this.feedDropped.emit(event);
  }

  protected endFeedDrag(): void {
    this.dropHover.set(null);
    this.feedDragEnded.emit();
  }
}
