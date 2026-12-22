/** Your stream's tally; the sidebar row shows only while it is available. */
export interface YourStreamTallyDto {
  available: boolean;
  unreadCount: number;
  entryCount: number;
}

export const NO_YOUR_STREAM_TALLY: YourStreamTallyDto = {
  available: false,
  unreadCount: 0,
  entryCount: 0,
};

export function sameYourStreamTally(left: YourStreamTallyDto, right: YourStreamTallyDto): boolean {
  return (
    left.available === right.available &&
    left.unreadCount === right.unreadCount &&
    left.entryCount === right.entryCount
  );
}
