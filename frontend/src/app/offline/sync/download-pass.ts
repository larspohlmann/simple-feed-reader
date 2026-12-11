export interface DownloadPass {
  isInterrupted(): boolean;
  isStillWanted(entryId: number): boolean;
}
