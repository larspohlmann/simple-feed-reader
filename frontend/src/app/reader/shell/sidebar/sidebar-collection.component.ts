import {
  CdkDrag,
  CdkDragHandle,
  CdkDropList,
  CdkDropListGroup,
  DragStartDelay,
} from '@angular/cdk/drag-drop';
import { NgTemplateOutlet } from '@angular/common';
import { Dialog } from '@angular/cdk/dialog';
import { HttpErrorResponse } from '@angular/common/http';
import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  computed,
  inject,
  input,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { Router, RouterLink } from '@angular/router';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { parseProblem } from '../../../core/problem';
import { pluralKey } from '../../../core/i18n/plural-key';
import { folderToggle } from '../../../core/preferences/folder-toggle';
import { ActionSheetAction } from '../../../shared/action-sheet/action-sheet.component';
import { ActionSheet } from '../../../shared/action-sheet/action-sheet.service';
import { TOUCH_DRAG_START_DELAY } from '../../../shared/touch-drag-delay';
import { ConfirmService } from '../../../shared/confirm-dialog/confirm.service';
import { cappedRows } from '../../../shared/row-limit';
import { IconComponent } from '../../../shared/icon/icon.component';
import { LabelGlyphComponent } from '../../../shared/label-glyph/label-glyph.component';
import { ToastService } from '../../../shared/toast/toast.service';
import { ExportDialogService } from '../../export/export-dialog.service';
import { LayoutService } from '../../layout.service';
import { COLLECTIONS, LabelCollection, LabelFilter, LabelTally } from '../../labels/labels.models';
import { EditLabelDialogComponent } from '../../labels/edit-label-dialog.component';
import { LabelMove, placeLabel, sortByPosition } from '../../labels/label-order';
import { LabelsStore } from '../../labels/labels.store';
import { isCollectionSelection } from '../../labels/label-folder';
import { Selection } from '../../query/query';
import { SelectionParams, selectionQueryParams } from '../../query/selection-params';
import { SubscriptionsStore } from '../../state/subscriptions.store';
import { organisableToggle } from './organise-folders.service';
import { SidebarRowActions } from './sidebar-row-actions.service';
import { SidebarRowMenuComponent } from './sidebar-row-menu.component';
import { SidebarShowMoreComponent } from './sidebar-show-more.component';

/** A subfolder of the block: a label, or the posts that carry none (`label` null). */
interface CollectionFolder {
  filter: LabelFilter;
  params: SelectionParams;
  count: number;
  label: LabelTally | null;
}

interface LabelFolder extends CollectionFolder {
  filter: number;
  label: LabelTally;
}

const MOVE_STEPS: Partial<Record<string, number>> = { moveUp: -1, moveDown: 1 };

/** The sidebar's Favorites, Kept or Labels block (#2581, #3215): the collection's head, with a subfolder per label
 *  it holds; Labels holds them all, and its numbers count unread posts (#3228). */
@Component({
  selector: 'app-sidebar-collection',
  // Its own drop group: the sidebar's would connect the collections to each other and to the feed lists.
  hostDirectives: [CdkDropListGroup],
  imports: [
    CdkDrag,
    CdkDragHandle,
    CdkDropList,
    NgTemplateOutlet,
    RouterLink,
    TranslocoPipe,
    IconComponent,
    LabelGlyphComponent,
    SidebarRowMenuComponent,
    SidebarShowMoreComponent,
  ],
  templateUrl: './sidebar-collection.component.html',
  styleUrl: './sidebar-collection.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SidebarCollectionComponent {
  readonly collection = input.required<LabelCollection>();
  readonly selection = input.required<Selection>();
  readonly organising = input(false);
  readonly dragLocked = input(false);
  readonly dragDelay = input<DragStartDelay>(TOUCH_DRAG_START_DELAY);

  private readonly labels = inject(LabelsStore);
  private readonly subscriptions = inject(SubscriptionsStore);
  private readonly confirm = inject(ConfirmService);
  private readonly toast = inject(ToastService);
  private readonly sheet = inject(ActionSheet);
  private readonly exportDialog = inject(ExportDialogService);
  private readonly dialog = inject(Dialog);
  private readonly transloco = inject(TranslocoService);
  private readonly router = inject(Router);
  private readonly destroyRef = inject(DestroyRef);
  protected readonly rows = inject(SidebarRowActions);
  protected readonly screen = inject(LayoutService);
  protected readonly selectionQueryParams = selectionQueryParams;

  protected readonly icon = computed(() => COLLECTIONS[this.collection()].icon);
  protected readonly toggleLabel = computed(() => COLLECTIONS[this.collection()].toggleKey);

  protected readonly total = computed(() => {
    switch (this.collection()) {
      case 'favorites':
        return this.subscriptions.favoritesCount();
      case 'kept':
        return this.subscriptions.keptCount();
      case 'labeled':
        return this.labels.unreadLabeledCount();
    }
  });

  private readonly orderedLabels = computed(() =>
    sortByPosition(this.labels.labels(), this.collection()),
  );

  protected readonly labelFolders = computed((): LabelFolder[] => {
    const collection = this.collection();
    const { countField } = COLLECTIONS[collection];
    const listsEveryLabel = collection === 'labeled';
    return this.orderedLabels()
      .filter((label) => listsEveryLabel || label[countField] > 0)
      .map((label) => ({
        ...this.folderFor(label.id, label[countField]),
        filter: label.id,
        label,
      }));
  });

  /** Unlabeled, last and outside the drag order, shown only beside a label folder. */
  protected readonly unlabeledFolder = computed((): CollectionFolder | null => {
    const collection = this.collection();
    if (collection === 'labeled') return null;
    const unlabeled = this.labels.unlabeled()[COLLECTIONS[collection].countField];
    if (this.labelFolders().length === 0 || unlabeled === 0) return null;
    return { ...this.folderFor('unlabeled', unlabeled), label: null };
  });

  /** The label the list is narrowed to, when it is this collection's list. */
  protected readonly activeFilter = computed((): LabelFilter | null => {
    const selection = this.selection();
    if (!isCollectionSelection(selection) || selection.kind !== this.collection()) return null;
    return selection.label ?? null;
  });

  /** Organising lifts the cap, so every label can be dragged. */
  protected readonly labelList = cappedRows({
    rows: this.labelFolders,
    isPinned: (folder) => folder.filter === this.activeFilter(),
    showAll: this.organising,
  });

  private readonly drawerFolder = folderToggle(
    () => `sfr.sidebar.${this.collection()}.collapsed`,
    this.activeFilter,
  );
  protected readonly folder = organisableToggle({
    folder: this.collection,
    organising: this.organising,
    drawer: {
      expanded: this.drawerFolder.expanded,
      toggle: () => {
        this.drawerFolder.toggle();
        this.labelList.collapse();
      },
    },
  });

  protected readonly headCurrent = computed(
    () => this.selection().kind === this.collection() && this.activeFilter() === null,
  );

  protected listName(): string {
    return this.transloco.translate(`reader.${this.collection()}`);
  }

  protected menuKey(folder: CollectionFolder): string {
    return `label-${this.collection()}-${folder.filter}`;
  }

  protected folderName(folder: CollectionFolder): string {
    return folder.label?.name ?? this.transloco.translate('reader.labels.unlabeled');
  }

  protected titleWithList(folder: CollectionFolder | null): string {
    return folder === null ? this.listName() : `${this.listName()} – ${this.folderName(folder)}`;
  }

  protected openExportDialog(label: LabelFilter | null, title: string): void {
    this.rows.closeMenu();
    this.exportDialog.open({ collection: this.collection(), label, title });
  }

  protected openEditDialog(label: LabelTally): void {
    this.rows.closeMenu();
    this.dialog.open(EditLabelDialogComponent, { panelClass: 'app-dialog', data: { label } });
  }

  protected confirmDelete(label: LabelTally): void {
    this.rows.closeMenu();
    this.confirm.confirmThen(
      {
        title: this.transloco.translate('reader.labels.deleteTitle'),
        message: this.formatDeleteQuestion(label),
        confirmLabel: this.transloco.translate('reader.labels.delete'),
        danger: true,
      },
      () => this.delete(label),
    );
  }

  protected moveLabel(move: LabelMove): void {
    if (move.previousIndex === move.currentIndex) return;
    const fullOrder = this.orderedLabels().map((label) => label.id);
    this.labels.reorder(this.collection(), placeLabel(fullOrder, this.visibleLabelIds(), move));
  }

  protected openSheet(folder: CollectionFolder | null): void {
    const label = folder?.label ?? null;
    const index = label === null ? -1 : this.visibleLabelIds().indexOf(label.id);
    const actions =
      label === null
        ? [this.exportAction()]
        : [this.editAction(), ...this.moveActions(index), this.exportAction(), this.deleteAction()];
    const title = folder === null ? this.listName() : this.folderName(folder);
    this.sheet
      .open({ title, actions })
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe((choice) => {
        if (choice === 'export')
          this.openExportDialog(folder?.filter ?? null, this.titleWithList(folder));
        if (label === null) return;
        if (choice === 'edit') this.openEditDialog(label);
        if (choice === 'delete') this.confirmDelete(label);
        const step = choice === undefined ? undefined : MOVE_STEPS[choice];
        if (step !== undefined)
          this.moveLabel({ previousIndex: index, currentIndex: index + step });
      });
  }

  private folderFor(filter: LabelFilter, count: number): Omit<CollectionFolder, 'label'> {
    return {
      filter,
      params: selectionQueryParams({ view: this.collection(), label: filter }),
      count,
    };
  }

  private visibleLabelIds(): number[] {
    return this.labelList.visible().map((folder) => folder.filter);
  }

  private moveActions(index: number): ActionSheetAction[] {
    return [
      {
        id: 'moveUp',
        label: this.transloco.translate('reader.moveTagUp'),
        symbol: 'arrow_upward',
        disabled: index <= 0,
      },
      {
        id: 'moveDown',
        label: this.transloco.translate('reader.moveTagDown'),
        symbol: 'arrow_downward',
        disabled: index >= this.labelList.visible().length - 1,
      },
    ];
  }

  private exportAction(): ActionSheetAction {
    return {
      id: 'export',
      label: this.transloco.translate('reader.export.action'),
      symbol: 'download',
    };
  }

  private editAction(): ActionSheetAction {
    return {
      id: 'edit',
      label: this.transloco.translate('reader.labels.edit'),
      symbol: 'edit',
    };
  }

  private deleteAction(): ActionSheetAction {
    return {
      id: 'delete',
      label: this.transloco.translate('reader.labels.delete'),
      symbol: 'delete',
      danger: true,
    };
  }

  /** The rules that set a label are deleted with it, so the question names them. */
  private formatDeleteQuestion({ name, articleCount, ruleCount }: LabelTally): string {
    const questionKey =
      articleCount === 0
        ? 'reader.labels.deleteConfirmUnused'
        : pluralKey('reader.labels.deleteConfirm', articleCount);
    const question = this.transloco.translate(questionKey, { name, count: articleCount });
    if (ruleCount === 0) return question;
    const rulesKey = pluralKey('reader.labels.deleteRules', ruleCount);
    return `${question} ${this.transloco.translate(rulesKey, { count: ruleCount })}`;
  }

  private delete(label: LabelTally): void {
    this.labels.remove(label.id).subscribe({
      next: () => this.leaveFolder(label.id),
      error: (error: HttpErrorResponse) => this.showFailure(error),
    });
  }

  private showFailure(error: HttpErrorResponse): void {
    this.toast.showProblem(parseProblem(error));
  }

  /** Asks the URL, which also names the folder beneath an open story, article or search. */
  private leaveFolder(labelId: number): void {
    const openLabel = this.router.routerState.snapshot.root.queryParamMap.get('label');
    if (openLabel !== String(labelId)) return;
    void this.router.navigate([], {
      queryParams: { label: null },
      queryParamsHandling: 'merge',
    });
  }
}
