export interface PointerInit extends MouseEventInit {
  readonly pointerType?: string;
  readonly pointerId?: number;
  readonly isPrimary?: boolean;
}

/** Jest's jsdom has no `PointerEvent`: a mouse event carrying a primary touch's fields unless `init` says otherwise. */
export function dispatchPointer(target: Element, type: string, init: PointerInit = {}): MouseEvent {
  const { pointerType = 'touch', pointerId = 1, isPrimary = true, ...mouse } = init;
  const event = new MouseEvent(type, { bubbles: true, cancelable: true, ...mouse });
  Object.assign(event, { pointerType, pointerId, isPrimary });
  target.dispatchEvent(event);
  return event;
}
