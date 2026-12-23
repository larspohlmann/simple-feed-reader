import {
  ENTRY_STATE_KEYS,
  EntryDto,
  EntryListRowDto,
  EntryStateDto,
  EntryStateKey,
} from '../models';

type StateFields = Omit<EntryStateDto, 'id'>;
type HeldState = StateFields & Pick<EntryDto, 'stateLoaded'>;

const NEUTRAL_STATE: HeldState = {
  isFavorite: false,
  isKept: false,
  keptAt: null,
  isLiked: false,
  isShared: false,
  savedSearches: [],
  story: null,
  labels: [],
  social: null,
  myVote: null,
  isOwnLemmyPost: false,
  score: null,
  likeCount: null,
  commentCount: null,
  stateLoaded: false,
};

export function pickEntryState(entry: EntryDto): EntryStateDto {
  return { id: entry.id, ...stateFields(entry) };
}

/** `row` with the state its cached record `held` last had, `stateLoaded` included, or neutral and unloaded when
 *  nothing holds it yet: a reload keeps what the row showed (#2779). */
export function withHeldState(row: EntryListRowDto, held: EntryDto | undefined): EntryDto {
  const state = held ? { ...stateFields(held), stateLoaded: held.stateLoaded } : NEUTRAL_STATE;
  return { ...row, ...state };
}

/** `entry` loaded, with `state` laid over each field not on the wire; with no `state`, its fields as they are.
 *  A loaded `entry` the answer leaves unchanged is handed back as it is. */
export function withAdoptedState(
  entry: EntryDto,
  state: EntryStateDto | undefined,
  isOnTheWire: (key: EntryStateKey) => boolean,
): EntryDto {
  const keys = ENTRY_STATE_KEYS.filter((key) => !isOnTheWire(key));
  const unchanged = state === undefined || keys.every((key) => isSameStateField(key, entry, state));
  if (entry.stateLoaded && unchanged) return entry;
  const adopted: EntryDto = { ...entry, stateLoaded: true };
  if (state === undefined) return adopted;
  for (const key of keys) Object.assign(adopted, { [key]: state[key] });
  return adopted;
}

function isSameStateField(key: EntryStateKey, entry: EntryDto, state: EntryStateDto): boolean {
  switch (key) {
    case 'savedSearches':
    case 'labels':
      return hasSameIds(entry[key], state[key]);
    case 'social':
      return isShallowEqual(entry.social, state.social);
    case 'story':
      return isShallowEqual(entry.story, state.story);
    default:
      return entry[key] === state[key];
  }
}

function hasSameIds(
  left: readonly { id: number }[] | undefined,
  right: readonly { id: number }[] | undefined,
): boolean {
  if (left === undefined || right === undefined) return left === right;
  return left.length === right.length && left.every((item, index) => item.id === right[index].id);
}

function isShallowEqual<T extends object>(
  left: T | null | undefined,
  right: T | null | undefined,
): boolean {
  if (left === right) return true;
  if (!left || !right) return false;
  const keys = new Set([...Object.keys(left), ...Object.keys(right)]) as Set<keyof T>;
  return [...keys].every((key) => left[key] === right[key]);
}

function stateFields(entry: EntryDto): StateFields {
  return Object.fromEntries(ENTRY_STATE_KEYS.map((key) => [key, entry[key]])) as StateFields;
}
