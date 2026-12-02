# More icons in a grouped overlay (#2708)

## Intent

Tags, labels and admin catalog categories pick their icon from a curated grid of 111
Material Symbols. Lars wants far more choice — 351 further icons he picked from the full
font — without bloating that grid. The grid stays as it is; a link opens an overlay with
all 462 icons, grouped, named and searchable.

## Goals

- The picker grid shrinks to two rows in the 460px form dialogs: "no icon" plus 17
  icons. `TAG_ICONS` becomes exactly, in this order: `label`, `tag`, `bookmark`,
  `folder`, `flag`, `star`, `favorite`, `rss_feed`, `newspaper`, `podcasts`, `movie`,
  `code`, `science`, `work`, `sports_soccer`, `restaurant`, `flight`. The other 94 icons
  of today's picker stay reachable in the overlay. (On a phone the 18 tiles wrap to more
  rows; that is accepted.)
- A "More icons" link under the picker opens an overlay with all 462 icons (the 111 plus
  the 351) in the 16 groups below, each icon shown with its name underneath.
- A search field filters the icons by name; groups with no match hide.
- The icon currently set is highlighted. Picking an icon sets it and closes the overlay.
- When the set icon is not in `TAG_ICONS`, the picker grid shows it highlighted in the
  first slot after "no icon", and the last curated icon drops out, so the grid keeps
  its 18 tiles.
- Applies wherever `app-icon-picker` is used: tag form, label form, admin category form.
- More colours (added on Lars's ask, colours his to delegate): `TAG_COLORS` gains a second
  row of 10, each under a related first-row colour: `#2f6b4f` forest, `#34507a` navy,
  `#7d8a3a` olive, `#b5952a` mustard, `#9e3550` crimson, `#5d5fb3` indigo, `#7a5a44`
  brown, `#d4762c` orange, `#3a8fc9` sky, `#c2577f` pink. The colour field shows the
  presets in rows of 10 at the 460px form width; the custom picker and "None" follow
  on their own line.

## Non-goals

- No backend change: icon names are already validated only by `/^[a-z0-9_]+$/`, and the
  full font is already loaded (`material-symbols/outlined.css`).
- No "no icon" option in the overlay; it stays in the picker grid.
- No translated icon names; search matches the English Material Symbol names.

## Approaches

1. **Shared overlay dialog (picked).** A new `shared/` component on `<app-overlay-panel>`,
   opened with CDK `Dialog` from the picker, returning the chosen name. The groups live as
   data next to `TAG_ICONS` in `shared/icon-choices.ts`.
2. Expand the picker in place to a grouped grid. Rejected: Lars asked for an overlay, and
   the inline grid is capped at 216px (#85) to keep the form usable on a phone.
3. Serve the list from the backend. Rejected: nothing to gain, any name already works.

## Design

- **Data.** `ICON_GROUPS` in `shared/icon-choices.ts`: an ordered list of
  `{ key, icons }`, the 16 groups below in this order and icon order. `key` is a
  transloco key suffix for the heading. A spec checks every name matches
  `/^[a-z0-9_]+$/`, no name appears twice, and every `TAG_ICONS` name is in a group.
- **Overlay.** Built on `<app-overlay-panel>`, `--panel-w: 760px`, `fillOnMobile`
  (462 tiles need the room; same exception class as OPML import). Search field in the
  `[subheader]` slot so it never scrolls away. Body: per group a heading and a grid of
  tiles — glyph above, name below in the mono face, wrapping. The current icon's tile
  uses the picker's `.on` treatment (accent rim and soft fill). Escape and Cancel close
  without a change. Record the new width exception in `docs/design-language.md`.
- **Link.** A text link "More icons" under the grid, in both picker modes (inline, and
  inside the popover). Opening the overlay from the popover closes the popover. The
  overlay sits on top of the form dialog; Escape closes only the overlay.
- **Out-of-list icon.** If `value()` is non-empty and not in `TAG_ICONS`, the grid
  shows it right after "no icon", marked `.on`, followed by the first 16 curated icons.
  Existing tags whose icon was one of the 94 dropped ones render this way.
- **i18n.** The link, the overlay heading, the search placeholder, the empty-search text
  and the 16 group names in en, de, fr and es.
- **Looks** follow the agreed preview page (search on top, section headings, icon with
  its name), mapped to the app's tokens per `docs/design-language.md`; no hex values.

## Left to the builder

Tile size and grid column width, the exact link styling, focus handling inside the
overlay, and the translation wording.

## The 16 groups

**Labels & general** (23): `label`, `tag`, `bookmark`, `folder`, `flag`, `star`, `favorite`, `verified`, `keep`, `asterisk`, `numbers`, `target`, `crown`, `diamond_shine`, `special_character`, `match_case`, `shape_line`, `looks`, `all_inclusive`, `360`, `for_you`, `genres`, `emoji_objects`

**Reading & news** (18): `rss_feed`, `feed`, `dynamic_feed`, `newspaper`, `breaking_news`, `article`, `book`, `menu_book`, `auto_stories`, `local_library`, `dictionary`, `format_quote`, `lyrics`, `stylus`, `stylus_note`, `reviews`, `language`, `translate`

**Media & art** (31): `podcasts`, `headphones`, `mic`, `music_note`, `movie`, `theaters`, `live_tv`, `tv`, `tv_gen`, `tv_remote`, `smart_display`, `camera`, `photo_camera`, `image`, `palette`, `brush`, `artist`, `theater_comedy`, `festival`, `nightlife`, `speaker`, `speaker_2`, `speaker_group`, `subwoofer`, `music_cast`, `volume_up`, `play_circle`, `pause_circle`, `playlist_add_check_circle`, `record_voice_over`, `text_to_speech`

**Tech & science** (52): `code`, `code_xml`, `terminal`, `data_object`, `php`, `sql`, `sdk`, `devices`, `computer`, `smartphone`, `keyboard`, `mouse`, `print`, `fax`, `cable`, `wifi`, `cell_tower`, `sensors`, `cloud`, `cloud_done`, `database`, `storage`, `save`, `bug_report`, `troubleshoot`, `simulation`, `android`, `memory`, `smart_toy`, `robot_2`, `neurology`, `hub`, `network_node`, `lock`, `key`, `shield`, `security`, `fingerprint`, `passkey`, `vpn_key`, `vpn_lock_2`, `lightbulb`, `psychology`, `science`, `experiment`, `biotech`, `genetics`, `microbiology`, `rocket_launch`, `rocket`, `planet`, `satellite_alt`

**Energy & industry** (13): `electric_bolt`, `power`, `power_settings_circle`, `energy`, `solar_power`, `wind_power`, `oil_barrel`, `valve`, `factory`, `manufacturing`, `precision_manufacturing`, `agriculture`, `wheat`

**Work, money & shopping** (31): `work`, `business_center`, `school`, `gavel`, `analytics`, `show_chart`, `trending_up`, `finance`, `pie_chart`, `podium`, `attach_money`, `paid`, `payments`, `savings`, `account_balance`, `credit_card`, `currency_bitcoin`, `euro`, `universal_currency`, `sell`, `shopping_cart`, `shopping_bag`, `trolley`, `grocery`, `storefront`, `local_mall`, `inventory_2`, `package_2`, `cases`, `workspaces`, `tenancy`

**Society & people** (31): `person`, `account_circle`, `group`, `groups`, `man`, `woman`, `male`, `female`, `elderly`, `elderly_woman`, `family_restroom`, `family_group`, `family_star`, `child_hat`, `stroller`, `pregnancy`, `accessible`, `accessibility_new`, `waving_hand`, `folded_hands`, `handshake`, `balance`, `volunteer_activism`, `crowdsource`, `communication`, `military_tech`, `guardian`, `deceased`, `lips`, `barefoot`, `footprint`

**Health & body** (29): `health_and_safety`, `medical_services`, `health_cross`, `health_metrics`, `stethoscope`, `cardiology`, `dentistry`, `hearing`, `visibility`, `masks`, `coronavirus`, `vaccines`, `syringe`, `pill`, `thermometer`, `psychiatry`, `psychology_alt`, `menstrual_health`, `nutrition`, `self_improvement`, `mindfulness`, `spa`, `massage`, `smoking_rooms`, `smoke_free`, `cannabis`, `do_not_touch`, `soap`, `wc`

**Food & drink** (26): `restaurant`, `flatware`, `cooking`, `skillet`, `stockpot`, `blender`, `microwave`, `oven_gen`, `room_service`, `local_pizza`, `lunch_dining`, `ramen_dining`, `soba`, `udon`, `washoku`, `tapas`, `cake`, `icecream`, `celebration`, `local_cafe`, `coffee`, `glass_cup`, `local_bar`, `sports_bar`, `wine_bar`, `liquor`

**Sport & play** (50): `sports`, `sports_and_outdoors`, `sports_soccer`, `sports_football`, `sports_basketball`, `sports_baseball`, `sports_volleyball`, `sports_handball`, `sports_rugby`, `sports_cricket`, `sports_hockey`, `sports_kabaddi`, `sports_tennis`, `padel`, `pickleball`, `sports_golf`, `golf_course`, `sports_martial_arts`, `sports_mma`, `sports_gymnastics`, `fitness_center`, `directions_run`, `run_circle`, `sprint`, `hiking`, `pedal_bike`, `sports_motorsports`, `roller_skating`, `skateboarding`, `downhill_skiing`, `snowboarding`, `sledding`, `snowshoeing`, `snowmobile`, `surfing`, `kitesurfing`, `kayaking`, `rowing`, `paragliding`, `stadium`, `sports_score`, `trophy`, `cheer`, `sports_esports`, `stadia_controller`, `joystick`, `chess`, `casino`, `toys`, `extension`

**Travel & places** (47): `flight`, `helicopter`, `train`, `directions_railway_2`, `subway`, `tram`, `trolley_cable_car`, `directions_bus`, `local_taxi`, `directions_car`, `two_wheeler`, `moped`, `motorcycle`, `scooter`, `directions_bike`, `commute`, `transportation`, `traffic`, `traffic_jam`, `parking_meter`, `directions_boat`, `sailing`, `anchor`, `travel`, `trip`, `tour`, `travel_explore`, `things_to_do`, `map`, `place`, `location_on`, `signpost`, `luggage`, `hotel`, `night_shelter`, `camping`, `beach_access`, `landscape`, `mountain_flag`, `home`, `store`, `museum`, `local_activity`, `church`, `mosque`, `temple_buddhist`, `temple_hindu`

**Nature & weather** (34): `public`, `eco`, `nest_eco_leaf`, `temp_preferences_eco`, `compost`, `recycling`, `nature`, `nature_people`, `forest`, `park`, `yard`, `potted_plant`, `local_florist`, `emoji_nature`, `cruelty_free`, `pets`, `pet_supplies`, `snail`, `water_drop`, `water`, `water_full`, `waves`, `air`, `wb_sunny`, `sunny`, `clear_day`, `partly_cloudy_day`, `rainy`, `thunderstorm`, `umbrella`, `ac_unit`, `snowflake`, `mode_cool`, `local_fire_department`

**Home & objects** (19): `chair`, `bed`, `single_bed`, `floor_lamp`, `table_lamp`, `candle`, `flashlight_on`, `iron`, `vacuum`, `styler`, `shades`, `diamond`, `watch`, `aod_watch`, `handyman`, `build`, `construction`, `tools_ladder`, `tools_power_drill`

**Messages & calls** (13): `mail`, `alternate_email`, `send`, `chat`, `forum`, `comment`, `mode_comment`, `notifications`, `campaign`, `broadcast_on_personal`, `voicemail`, `video_chat`, `attach_file`

**Moods & reactions** (19): `sentiment_very_satisfied`, `sentiment_satisfied`, `sentiment_content`, `sentiment_excited`, `sentiment_calm`, `sentiment_neutral`, `sentiment_worried`, `sentiment_stressed`, `sentiment_frustrated`, `sentiment_sad`, `sentiment_dissatisfied`, `sentiment_very_dissatisfied`, `sentiment_extremely_dissatisfied`, `emoticon`, `taunt`, `thumb_up`, `thumb_down`, `thumbs_up_double`, `recommend`

**Time & alerts** (26): `calendar_month`, `today`, `schedule`, `alarm`, `timer`, `hourglass`, `update`, `refresh`, `undo`, `cycle`, `settings`, `touch_app`, `check_circle`, `done_all`, `question_mark`, `error`, `warning`, `release_alert`, `crisis_alert`, `watch_alert`, `bigtop_updates`, `siren`, `e911_emergency`, `local_police`, `bomb`, `skull`
