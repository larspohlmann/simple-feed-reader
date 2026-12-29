/** Clicks the summary and waits for `toggle`, which `<details>` fires in a later task. */
export async function toggleByHand(details: HTMLDetailsElement): Promise<void> {
  const toggled = new Promise((resolve) =>
    details.addEventListener('toggle', resolve, { once: true }),
  );
  details.querySelector('summary')!.click();
  await toggled;
}
