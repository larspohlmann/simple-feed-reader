/** Every value the one `<img src>` under the root has held since, so a test can prove a url was never set. */
export function recordSourceChanges(root: HTMLElement): () => string[] {
  const image = root.querySelector('img')!;
  const observer = new MutationObserver(() => undefined);
  observer.observe(image, { attributeFilter: ['src'], attributeOldValue: true });
  return () => {
    const records = observer.takeRecords();
    observer.disconnect();
    const values = [...records.map((record) => record.oldValue), image.getAttribute('src')];
    return values.filter((value): value is string => value !== null);
  };
}
