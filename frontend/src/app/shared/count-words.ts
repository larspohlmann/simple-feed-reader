/** How many runs of non-space the text holds, counting no further than `cap`. */
export function countWords(text: string, cap = Number.POSITIVE_INFINITY): number {
  const word = /\S+/g;
  let count = 0;
  while (count < cap && word.exec(text) !== null) count++;
  return count;
}
