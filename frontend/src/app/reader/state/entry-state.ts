import {
  ENTRY_STATE_KEYS,
  EntryDto,
  EntryListRowDto,
  EntryStateDto,
  EntryStateKey,
} from '../models';

type StateFields = Omit<EntryStateDto, 'id'>;
type HeldState = StateFields & Pick<EntryDto, 'stateLoaded'>;

/** What a row shows before its state call answers: nothing marked, nothing counted. */
const NEUTRAL_STATE: HeldState = {
  isFavorite: false,
  isKept: false,
  isLiked: false,
  isShared: false,
  savedSearches: [],
  labels: [],
  social: null,
  myVote: null,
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
  return { ...stripEntryState(row), ...(held ? pickHeldState(held) : NEUTRAL_STATE) };
}

function pickHeldState(entry: EntryDto): HeldState {
  return { ...stateFields(entry), stateLoaded: entry.stateLoaded };
}

/** A row's list fields alone, whatever state its sender put on it. */
function stripEntryState(row: EntryListRowDto): EntryListRowDto {
  const fields: Partial<EntryDto> = { ...row };
  for (const key of ENTRY_STATE_KEYS) delete fields[key];
  delete fields.stateLoaded;
  return fields as EntryListRowDto;
}

/** `entry` loaded, with `state` laid over each field not on the wire; with no `state`, its fields as they are. */
export function withAdoptedState(
  entry: EntryDto,
  state: EntryStateDto | undefined,
  isOnTheWire: (key: EntryStateKey) => boolean,
): EntryDto {
  const adopted: EntryDto = { ...entry, stateLoaded: true };
  if (state === undefined) return adopted;
  for (const key of ENTRY_STATE_KEYS) {
    if (!isOnTheWire(key)) Object.assign(adopted, { [key]: state[key] });
  }
  return adopted;
}

function stateFields(entry: EntryDto): StateFields {
  return Object.fromEntries(ENTRY_STATE_KEYS.map((key) => [key, entry[key]])) as StateFields;
}
