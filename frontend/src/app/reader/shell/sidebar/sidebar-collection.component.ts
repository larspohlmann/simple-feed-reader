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
  signal,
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
import { IconComponent } from '../../../shared/icon/icon.component';
import { LabelGlyphComponent } from '../../../shared/label-glyph/label-glyph.component';
import { ToastService } from '../../../shared/toast/toast.service';
import { ExportDialogService } from '../../export/export-dialog.service';
import { LayoutService } from '../../layout.service';
import { COLLECTIONS, LabelCollection, LabelFilter, LabelTally } from '../../labels/labels.models';
import { EditLabelDialogComponent } from '../../labels/edit-label-dialog.component';
import { LabelMove, placeLabel } from '../../labels/label-order';
import { LabelsStore } from '../../labels/labels.store';
import { Selection, SelectionOf } from '../../query/query';
import { SelectionParams, selectionQueryParams } from '../../query/selection-params';
import { SubscriptionsStore } from '../../state/subscriptions.store';
import { SidebarRowActions } from './sidebar-row-actions.service';
import { limitSidebarRows } from './sidebar-row-limit';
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

type CollectionSelection = SelectionOf<LabelCollection>;

const MOVE_STEPS: Partial<Record<string, number>> = { moveUp: -1, moveDown: 1 };

const isLabelFolder = (folder: CollectionFolder): folder is LabelFolder => folder.label !== null;

const isCollectionSelection = (selection: Selection): selection is CollectionSelection =>
  selection.kind === 'favorites' || selection.kind === 'kept';

/** The sidebar's Favorites or Kept block (#2581): the collection's head, with a subfolder per label it holds. */
@Component({
  selector: 'app-sidebar-collection',
  // Its own drop group: the sidebar's would connect Favorites to Kept and to the feed lists.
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

  protected readonly total = computed(() =>
    this.collection() === 'favorites'
      ? this.subscriptions.favoritesCount()
      : this.subscriptions.keptCount(),
  );

  private readonly countIn = computed(() => COLLECTIONS[this.collection()].countField);

  protected readonly labelFolders = computed((): LabelFolder[] => {
    const countIn = this.countIn();
    return this.labels
      .labels()
      .filter((label) => label[countIn] > 0)
      .map((label) => ({ ...this.folderFor(label.id, label[countIn]), filter: label.id, label }));
  });

  /** Unlabeled, last and outside the drag order, shown only beside a label folder. */
  protected readonly unlabeledFolder = computed((): CollectionFolder | null => {
    const unlabeled = this.labels.unlabeled()[this.countIn()];
    if (this.labelFolders().length === 0 || unlabeled === 0) return null;
    return { ...this.folderFor('unlabeled', unlabeled), label: null };
  });

  /** The label the list is narrowed to, when it is this collection's list. */
  protected readonly activeFilter = computed((): LabelFilter | null => {
    const selection = this.selection();
    if (!isCollectionSelection(selection) || selection.kind !== this.collection()) return null;
    return selection.label ?? null;
  });

  /** Whether "Show more" is open. In memory only, reset when the block re-opens. */
  protected readonly listExpanded = signal(false);

  private readonly allFolders = computed((): CollectionFolder[] => {
    const unlabeled = this.unlabeledFolder();
    return unlabeled === null ? this.labelFolders() : [...this.labelFolders(), unlabeled];
  });

  /** Organising shows every label, so each can be dragged; otherwise the list is capped. */
  private readonly visibleFolders = computed((): CollectionFolder[] => {
    const all = this.allFolders();
    if (this.organising() || this.listExpanded()) return all;
    const activeFilter = this.activeFilter();
    return limitSidebarRows(all, (folder) => folder.filter === activeFilter);
  });

  protected readonly visibleLabelFolders = computed(() =>
    this.visibleFolders().filter(isLabelFolder),
  );

  protected readonly visibleUnlabeledFolder = computed(
    () => this.visibleFolders().find((folder) => !isLabelFolder(folder)) ?? null,
  );

  protected readonly hiddenFolderCount = computed(
    () => this.allFolders().length - this.visibleFolders().length,
  );

  protected readonly folder = folderToggle(
    () => `sfr.sidebar.${this.collection()}.collapsed`,
    this.activeFilter,
  );

  protected readonly headCurrent = computed(
    () => this.selection().kind === this.collection() && this.activeFilter() === null,
  );

  protected toggleFolder(): void {
    this.folder.toggle();
    this.listExpanded.set(false);
  }

  protected toggleList(): void {
    this.listExpanded.update((open) => !open);
  }

  protected listName(): string {
    return this.transloco.translate(`reader.${this.collection()}`);
  }

  protected menuKey(folder: CollectionFolder): string {
    return `label-${this.collection()}-${folder.filter}`;
  }

  protected folderName(folder: CollectionFolder): string {
    return folder.label?.name ?? this.transloco.translate('reader.labels.unlabeled');
  }

  protected exportTitle(folder: CollectionFolder | null): string {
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
    this.confirm
      .ask({
        title: this.transloco.translate('reader.labels.deleteTitle'),
        message: this.transloco.translate(
          pluralKey('reader.labels.deleteConfirm', label.articleCount),
          { name: label.name, count: label.articleCount },
        ),
        confirmLabel: this.transloco.translate('reader.labels.delete'),
        danger: true,
      })
      .subscribe((confirmed) => {
        if (confirmed) this.delete(label);
      });
  }

  protected moveLabel(move: LabelMove): void {
    if (move.previousIndex === move.currentIndex) return;
    const fullOrder = this.labels.labels().map((label) => label.id);
    this.labels.reorder(placeLabel(fullOrder, this.visibleLabelIds(), move));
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
          this.openExportDialog(folder?.filter ?? null, this.exportTitle(folder));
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
    return this.labelFolders().map((folder) => folder.filter);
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
        disabled: index >= this.labelFolders().length - 1,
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

  private delete(label: LabelTally): void {
    const selection = this.selection();
    this.labels.remove(label.id).subscribe({
      next: () => {
        if (isCollectionSelection(selection) && selection.label === label.id) {
          this.openWholeCollection(selection.kind);
        }
      },
      error: (error: HttpErrorResponse) => this.showFailure(error),
    });
  }

  private showFailure(error: HttpErrorResponse): void {
    this.toast.showProblem(parseProblem(error));
  }

  private openWholeCollection(collection: LabelCollection): void {
    void this.router.navigate(['/'], {
      queryParams: selectionQueryParams({ view: collection }),
      queryParamsHandling: 'merge',
    });
  }
}
