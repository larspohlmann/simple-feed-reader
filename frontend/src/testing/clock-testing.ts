/** Moves `Date.now()` ahead while timers stay real; `jest.restoreAllMocks()` undoes it. */
export function shiftNow(milliseconds: number): void {
  const now = Date.now.bind(Date);
  jest.spyOn(Date, 'now').mockImplementation(() => now() + milliseconds);
}
