import { ElementRef, Signal, afterRenderEffect } from '@angular/core';
import { PAGE_COVERED_CLASS } from '../../shared/scroll-host/page-layer';

/** When the sidebar collapses, focus the "Show sidebar" button so a keyboard user who clicked "Hide
 *  sidebar" is not dropped to `<body>`. Of the shell's buttons it is the one on the layer the reader
 *  sees, not one in a list a story's covers (#2329). Call from an injection context. */
export function focusShowSidebarButtonOnCollapse(
  collapsed: Signal<boolean>,
  shell: HTMLElement,
): void {
  focusOnceTurnedTrue(collapsed, () => visibleButton(shell));
}

/** The counterpart inside the sidebar: coming back from hidden focuses its collapse button. */
export function focusCollapseButtonOnReturn(
  hidden: Signal<boolean>,
  button: Signal<ElementRef<HTMLButtonElement> | undefined>,
): void {
  focusOnceTurnedTrue(
    () => !hidden(),
    () => button()?.nativeElement,
  );
}

/** Armed only once the state has been false, so the first render pulls no focus. After render, because
 *  the button must be in the DOM already. */
function focusOnceTurnedTrue(
  state: () => boolean,
  findButton: () => HTMLButtonElement | undefined,
): void {
  let armed = false;
  afterRenderEffect(() => {
    if (!state()) {
      armed = true;
      return;
    }
    if (!armed) return;
    armed = false;
    findButton()?.focus({ preventScroll: true });
  });
}

function visibleButton(shell: HTMLElement): HTMLButtonElement | undefined {
  return [...shell.querySelectorAll<HTMLButtonElement>('.sidebar-show')].find(
    (button) => button.closest(`.${PAGE_COVERED_CLASS}`) === null,
  );
}
