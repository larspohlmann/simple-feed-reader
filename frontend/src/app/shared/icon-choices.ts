// The one curated palette shared by every icon/colour picker (reader tags and
// the admin feed catalog), so both offer the same glyphs.
//
// Data, not stylesheet colours: the Stylelint color-no-hex guard globs only
// *.scss. These are the values the backend's /^#[0-9a-fA-F]{6}$/ tag-colour
// rule accepts, offered as a quick palette next to a native colour input.
export const TAG_COLORS: string[] = [
  '#3f8676', // teal (accent)
  '#4f7cac', // blue
  '#5a9367', // green
  '#c08a3e', // amber
  '#b3403a', // rose
  '#8a6bbf', // violet
  '#6b7280', // slate
  '#b06a4f', // clay
  '#4c8ca3', // cyan
  '#a34c7a', // magenta
  '#2f6b4f', // forest
  '#34507a', // navy
  '#7d8a3a', // olive
  '#b5952a', // mustard
  '#9e3550', // crimson
  '#5d5fb3', // indigo
  '#7a5a44', // brown
  '#d4762c', // orange
  '#3a8fc9', // sky
  '#c2577f', // pink
];

// The picker's shortlist; ICON_GROUPS holds every icon the overlay offers.
export const TAG_ICONS: string[] = [
  'label',
  'tag',
  'bookmark',
  'folder',
  'flag',
  'star',
  'favorite',
  'rss_feed',
  'newspaper',
  'podcasts',
  'movie',
  'code',
  'science',
  'work',
  'sports_soccer',
  'restaurant',
  'flight',
];

export type IconGroupKey =
  | 'general'
  | 'reading'
  | 'media'
  | 'tech'
  | 'energy'
  | 'work'
  | 'society'
  | 'health'
  | 'food'
  | 'sport'
  | 'travel'
  | 'nature'
  | 'home'
  | 'messages'
  | 'moods'
  | 'time';

export interface IconGroup {
  readonly key: IconGroupKey;
  readonly icons: readonly string[];
}

const iconGroup = (key: IconGroupKey, icons: string): IconGroup => ({
  key,
  icons: icons.trim().split(/\s+/),
});

export const ICON_GROUPS: readonly IconGroup[] = [
  iconGroup(
    'general',
    `
      label tag bookmark folder flag star favorite verified keep asterisk numbers target
      crown diamond_shine special_character match_case shape_line looks all_inclusive 360
      for_you genres emoji_objects
    `,
  ),
  iconGroup(
    'reading',
    `
      rss_feed feed dynamic_feed newspaper breaking_news article book menu_book auto_stories
      local_library dictionary format_quote lyrics stylus stylus_note reviews language
      translate
    `,
  ),
  iconGroup(
    'media',
    `
      podcasts headphones mic music_note movie theaters live_tv tv tv_gen tv_remote
      smart_display camera photo_camera image palette brush artist theater_comedy festival
      nightlife speaker speaker_2 speaker_group subwoofer music_cast volume_up play_circle
      pause_circle playlist_add_check_circle record_voice_over text_to_speech
    `,
  ),
  iconGroup(
    'tech',
    `
      code code_xml terminal data_object php sql sdk devices computer smartphone keyboard
      mouse print fax cable wifi cell_tower sensors cloud cloud_done database storage save
      bug_report troubleshoot simulation android memory smart_toy robot_2 neurology hub
      network_node lock key shield security fingerprint passkey vpn_key vpn_lock_2 lightbulb
      psychology science experiment biotech genetics microbiology rocket_launch rocket
      planet satellite_alt
    `,
  ),
  iconGroup(
    'energy',
    `
      electric_bolt power power_settings_circle energy solar_power wind_power oil_barrel
      valve factory manufacturing precision_manufacturing agriculture wheat
    `,
  ),
  iconGroup(
    'work',
    `
      work business_center school gavel analytics show_chart trending_up finance pie_chart
      podium attach_money paid payments savings account_balance credit_card currency_bitcoin
      euro universal_currency sell shopping_cart shopping_bag trolley grocery storefront
      local_mall inventory_2 package_2 cases workspaces tenancy
    `,
  ),
  iconGroup(
    'society',
    `
      person account_circle group groups man woman male female elderly elderly_woman
      family_restroom family_group family_star child_hat stroller pregnancy accessible
      accessibility_new waving_hand folded_hands handshake balance volunteer_activism
      crowdsource communication military_tech guardian deceased lips barefoot footprint
    `,
  ),
  iconGroup(
    'health',
    `
      health_and_safety medical_services health_cross health_metrics stethoscope cardiology
      dentistry hearing visibility masks coronavirus vaccines syringe pill thermometer
      psychiatry psychology_alt menstrual_health nutrition self_improvement mindfulness spa
      massage smoking_rooms smoke_free cannabis do_not_touch soap wc
    `,
  ),
  iconGroup(
    'food',
    `
      restaurant flatware cooking skillet stockpot blender microwave oven_gen room_service
      local_pizza lunch_dining ramen_dining soba udon washoku tapas cake icecream
      celebration local_cafe coffee glass_cup local_bar sports_bar wine_bar liquor
    `,
  ),
  iconGroup(
    'sport',
    `
      sports sports_and_outdoors sports_soccer sports_football sports_basketball
      sports_baseball sports_volleyball sports_handball sports_rugby sports_cricket
      sports_hockey sports_kabaddi sports_tennis padel pickleball sports_golf golf_course
      sports_martial_arts sports_mma sports_gymnastics fitness_center directions_run
      run_circle sprint hiking pedal_bike sports_motorsports roller_skating skateboarding
      downhill_skiing snowboarding sledding snowshoeing snowmobile surfing kitesurfing
      kayaking rowing paragliding stadium sports_score trophy cheer sports_esports
      stadia_controller joystick chess casino toys extension
    `,
  ),
  iconGroup(
    'travel',
    `
      flight helicopter train directions_railway_2 subway tram trolley_cable_car
      directions_bus local_taxi directions_car two_wheeler moped motorcycle scooter
      directions_bike commute transportation traffic traffic_jam parking_meter
      directions_boat sailing anchor travel trip tour travel_explore things_to_do map place
      location_on signpost luggage hotel night_shelter camping beach_access landscape
      mountain_flag home store museum local_activity church mosque temple_buddhist
      temple_hindu
    `,
  ),
  iconGroup(
    'nature',
    `
      public eco nest_eco_leaf temp_preferences_eco compost recycling nature nature_people
      forest park yard potted_plant local_florist emoji_nature cruelty_free pets
      pet_supplies snail water_drop water water_full waves air wb_sunny sunny clear_day
      partly_cloudy_day rainy thunderstorm umbrella ac_unit snowflake mode_cool
      local_fire_department
    `,
  ),
  iconGroup(
    'home',
    `
      chair bed single_bed floor_lamp table_lamp candle flashlight_on iron vacuum styler
      shades diamond watch aod_watch handyman build construction tools_ladder
      tools_power_drill
    `,
  ),
  iconGroup(
    'messages',
    `
      mail alternate_email send chat forum comment mode_comment notifications campaign
      broadcast_on_personal voicemail video_chat attach_file
    `,
  ),
  iconGroup(
    'moods',
    `
      sentiment_very_satisfied sentiment_satisfied sentiment_content sentiment_excited
      sentiment_calm sentiment_neutral sentiment_worried sentiment_stressed
      sentiment_frustrated sentiment_sad sentiment_dissatisfied sentiment_very_dissatisfied
      sentiment_extremely_dissatisfied emoticon taunt thumb_up thumb_down thumbs_up_double
      recommend
    `,
  ),
  iconGroup(
    'time',
    `
      calendar_month today schedule alarm timer hourglass update refresh undo cycle settings
      touch_app check_circle done_all question_mark error warning release_alert crisis_alert
      watch_alert bigtop_updates siren e911_emergency local_police bomb skull
    `,
  ),
];
