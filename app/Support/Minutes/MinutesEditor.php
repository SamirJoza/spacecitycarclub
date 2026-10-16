<?php

/**
 * --------------------------------------------------------------------------
 * File path + filename: app/Support/Minutes/MinutesEditor.php
 * --------------------------------------------------------------------------
 * Purpose:
 * - Editor + save behaviour for the Minutes CPT field group
 *   (app/Fields/Minutes.php).
 *
 * What it does:
 * 1) Fills the leader selectors with Leadership entries.
 *    - "Leaders Present" lists Active leaders (plus any Former leader already
 *      ticked on the minutes being edited).
 *    - Single selectors (Presided By, Recorded By, Moved/Seconded By, Owner,
 *      Role Override) list everyone; Former leaders are labelled.
 * 2) Admin script: on Board meetings, Committee-only leaders are hidden; on
 *    Committee meetings, Committee members are listed first.
 * 3) Defaults "Recorded By" to the active Secretary on new minutes.
 * 4) Validation by meeting type (attendees for Board/Committee, a count for
 *    Membership). Old minutes with typed attendees still pass.
 * 5) On save:
 *    - carries ticked open action items forward from the previous meeting
 *    - copies name/role of every referenced leader into the minutes
 *      (existing copies are kept so re-saving never rewrites history)
 *    - captures absent list + quorum for Board/Committee meetings
 *    - fills an empty title from meeting type + date
 * 6) Hides the legacy typed "Attendees" repeater when it is empty.
 *
 * Read side for the templates: MinutesRecord.
 */

namespace App\Support\Minutes;

use App\Fields\Minutes as MinutesFields;
use App\Support\Leadership\Leaders;
use WP_Post;
use WP_Query;

defined('ABSPATH') || exit;

class MinutesEditor
{
    public const POST_TYPE = 'minutes';
    public const GROUP_KEY = 'group_minutes_main';

    public const TYPE_LABELS = [
        'board'      => 'Board Meeting',
        'committee'  => 'Committee Meeting',
        'membership' => 'Membership Meeting',
    ];

    /**
     * Single-value leader selectors (choices = all leaders).
     */
    private const LEADER_SELECT_KEYS = [
        'field_minutes_presided_by',
        'field_minutes_recorded_by',
        'field_minutes_role_override_leader',
        'field_minutes_motion_moved_by_leader',
        'field_minutes_motion_seconded_by_leader',
        'field_minutes_action_owner_leader',
    ];

    private static bool $saving = false;

    public static function boot(): void
    {
        foreach (self::LEADER_SELECT_KEYS as $key) {
            add_filter('acf/load_field/key=' . $key, [self::class, 'populateLeaderChoices']);
        }

        add_filter('acf/load_field/key=field_minutes_attendee_leaders', [self::class, 'populateAttendeeChoices']);
        add_filter('acf/load_field/key=field_minutes_carry_forward_items', [self::class, 'populateCarryForwardChoices']);
        add_filter('acf/prepare_field/key=field_minutes_carry_forward_items', [self::class, 'hideEmptyChoiceField']);
        add_filter('acf/prepare_field/name=attendees', [self::class, 'hideEmptyLegacyAttendees']);
        add_filter('acf/load_value/key=field_minutes_recorded_by', [self::class, 'defaultRecordedBy'], 10, 3);

        add_action('acf/validate_save_post', [self::class, 'validate'], 10);
        add_action('acf/save_post', [self::class, 'afterSave'], 25);

        add_action('acf/input/admin_enqueue_scripts', [self::class, 'enqueueEditorScript']);
    }

    /* ====================================================================== */
    /* Group configuration                                                     */
    /* ====================================================================== */

    /**
     * Leadership categories that make up each meeting body (used for the
     * absent list and quorum).
     *
     * @return array<string, array<int, string>>
     */
    public static function groupCategories(): array
    {
        return (array) apply_filters('sccc/minutes/group_categories', [
            'board'     => ['leadership-team', 'officer', 'board-member'],
            'committee' => ['committee'],
        ]);
    }

    /**
     * Quorum: a majority of the body's members unless filtered.
     */
    public static function quorumRequired(int $groupSize, string $type): int
    {
        $default = $groupSize > 0 ? intdiv($groupSize, 2) + 1 : 0;

        return max(0, (int) apply_filters('sccc/minutes/quorum_required', $default, $groupSize, $type));
    }

    /* ====================================================================== */
    /* Choices                                                                 */
    /* ====================================================================== */

    private static function inEditor(): bool
    {
        return is_admin() || wp_doing_ajax();
    }

    private static function leaderLabel(array $leader): string
    {
        $role  = Leaders::minutesRole((int) $leader['id']);
        $label = (string) $leader['name'] . ($role !== '' ? ' — ' . $role : '');

        if (!empty($leader['former'])) {
            $label .= ' (former)';
        }

        return $label;
    }

    /**
     * @param array<string, mixed> $field
     * @return array<string, mixed>
     */
    public static function populateLeaderChoices(array $field): array
    {
        if (!self::inEditor()) {
            return $field;
        }

        $choices = [];

        foreach (Leaders::all() as $leader) {
            $choices[(string) $leader['id']] = self::leaderLabel($leader);
        }

        $field['choices'] = $choices;

        return $field;
    }

    /**
     * @param array<string, mixed> $field
     * @return array<string, mixed>
     */
    public static function populateAttendeeChoices(array $field): array
    {
        if (!self::inEditor()) {
            return $field;
        }

        $postId   = self::currentPostId();
        $selected = $postId > 0 ? MinutesRecord::attendeeIds($postId) : [];
        $choices  = [];

        foreach (Leaders::all() as $leader) {
            if (!empty($leader['former']) && !in_array((int) $leader['id'], $selected, true)) {
                continue;
            }

            $choices[(string) $leader['id']] = self::leaderLabel($leader);
        }

        // A ticked leader whose entry was deleted: keep the value visible.
        foreach ($selected as $leaderId) {
            if (!isset($choices[(string) $leaderId])) {
                $choices[(string) $leaderId] = MinutesRecord::personName($postId, $leaderId) ?: ('#' . $leaderId);
            }
        }

        $field['choices'] = $choices;

        return $field;
    }

    /**
     * @param array<string, mixed>|false $field
     * @return array<string, mixed>|false
     */
    public static function hideEmptyChoiceField($field)
    {
        if (is_array($field) && empty($field['choices'])) {
            return false;
        }

        return $field;
    }

    /**
     * Legacy typed attendees: show only on minutes that already have rows.
     *
     * @param array<string, mixed>|false $field
     * @return array<string, mixed>|false
     */
    public static function hideEmptyLegacyAttendees($field)
    {
        if (!is_array($field) || ($field['parent'] ?? '') !== self::GROUP_KEY) {
            return $field;
        }

        return empty($field['value']) ? false : $field;
    }

    /**
     * Default "Recorded By" to the active Secretary on brand-new minutes.
     *
     * @param mixed $value
     * @param mixed $postId
     * @return mixed
     */
    public static function defaultRecordedBy($value, $postId, $field)
    {
        if (!empty($value) || !is_numeric($postId) || get_post_status((int) $postId) !== 'auto-draft') {
            return $value;
        }

        foreach (Leaders::all() as $leader) {
            if (!empty($leader['former'])) {
                continue;
            }

            foreach ((array) $leader['positions'] as $position) {
                if (strcasecmp(trim((string) $position), 'Secretary') === 0) {
                    return (string) $leader['id'];
                }
            }
        }

        return $value;
    }

    private static function currentPostId(): int
    {
        if (isset($_GET['post'])) {
            return (int) $_GET['post'];
        }

        global $post;

        return $post instanceof WP_Post ? (int) $post->ID : 0;
    }

    /* ====================================================================== */
    /* Carry forward                                                           */
    /* ====================================================================== */

    /**
     * Open / in-progress action items from the latest previous meeting of
     * each type. Value format: "{sourcePostId}:{rowIndex}:{typeSlug}".
     *
     * @param array<string, mixed> $field
     * @return array<string, mixed>
     */
    public static function populateCarryForwardChoices(array $field): array
    {
        if (!self::inEditor()) {
            return $field;
        }

        $postId      = self::currentPostId();
        $currentDate = $postId > 0 ? (string) get_post_meta($postId, 'meeting_details_meeting_date', true) : '';
        $existing    = $postId > 0 ? self::actionTasks($postId) : [];
        $choices     = [];

        foreach (self::TYPE_LABELS as $slug => $label) {
            $sourceId = self::previousMeetingId($slug, $postId, $currentDate);

            if ($sourceId <= 0) {
                continue;
            }

            $date  = self::formatYmd((string) get_post_meta($sourceId, 'meeting_details_meeting_date', true), 'M j, Y');
            $count = (int) get_post_meta($sourceId, 'action_items', true);

            for ($i = 0; $i < $count; $i++) {
                $row = self::actionRow($sourceId, $i);

                if ($row['task'] === '' || !in_array($row['status'], ['open', 'in_progress'], true)) {
                    continue;
                }

                if (in_array(self::normalizeTask($row['task']), $existing, true)) {
                    continue;
                }

                $owner = $row['owner_leader'] > 0
                    ? MinutesRecord::personName($sourceId, $row['owner_leader'])
                    : $row['owner'];

                $text = $label . ($date !== '' ? ' · ' . $date : '') . ' — ' . $row['task'];

                if ($owner !== '') {
                    $text .= ' (Owner: ' . $owner . ')';
                }

                if ($row['status'] === 'in_progress') {
                    $text .= ' [In Progress]';
                }

                $choices[$sourceId . ':' . $i . ':' . $slug] = $text;
            }
        }

        $field['choices'] = $choices;

        return $field;
    }

    private static function previousMeetingId(string $typeSlug, int $excludeId, string $beforeYmd): int
    {
        $args = [
            'post_type'           => self::POST_TYPE,
            'post_status'         => ['publish', 'private'],
            'posts_per_page'      => 1,
            'fields'              => 'ids',
            'no_found_rows'       => true,
            'ignore_sticky_posts' => true,
            'meta_key'            => 'meeting_details_meeting_date',
            'orderby'             => 'meta_value_num',
            'order'               => 'DESC',
            'tax_query'           => [[
                'taxonomy' => 'meeting_type',
                'field'    => 'slug',
                'terms'    => [$typeSlug],
            ]],
        ];

        if ($excludeId > 0) {
            $args['post__not_in'] = [$excludeId];
        }

        if ($beforeYmd !== '' && is_numeric($beforeYmd)) {
            $args['meta_query'] = [[
                'key'     => 'meeting_details_meeting_date',
                'value'   => (int) $beforeYmd,
                'compare' => '<',
                'type'    => 'NUMERIC',
            ]];
        }

        $query = new WP_Query($args);

        return !empty($query->posts[0]) ? (int) $query->posts[0] : 0;
    }

    /**
     * Raw action item row (DB format).
     *
     * @return array<string, mixed>
     */
    private static function actionRow(int $postId, int $i): array
    {
        $status = (string) get_post_meta($postId, "action_items_{$i}_status", true);

        return [
            'task'         => trim((string) get_post_meta($postId, "action_items_{$i}_task", true)),
            'owner_leader' => (int) get_post_meta($postId, "action_items_{$i}_owner_leader", true),
            'owner'        => trim((string) get_post_meta($postId, "action_items_{$i}_owner", true)),
            'due_date'     => (string) get_post_meta($postId, "action_items_{$i}_due_date", true),
            'status'       => $status !== '' ? $status : 'open',
        ];
    }

    /**
     * @return array<int, string>
     */
    private static function actionTasks(int $postId): array
    {
        $count = (int) get_post_meta($postId, 'action_items', true);
        $tasks = [];

        for ($i = 0; $i < $count; $i++) {
            $tasks[] = self::normalizeTask((string) get_post_meta($postId, "action_items_{$i}_task", true));
        }

        return $tasks;
    }

    private static function normalizeTask(string $task): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/', ' ', $task) ?? ''));
    }

    private static function carryForward(int $postId): void
    {
        $selected = get_post_meta($postId, 'carry_forward_items', true);

        // The checkbox is a one-time action: never keep its value.
        if (function_exists('delete_field')) {
            delete_field('carry_forward_items', $postId);
        } else {
            delete_post_meta($postId, 'carry_forward_items');
        }

        if (!is_array($selected) || $selected === [] || !function_exists('add_row')) {
            return;
        }

        $existing = self::actionTasks($postId);

        foreach ($selected as $value) {
            $parts = explode(':', (string) $value);

            if (count($parts) < 2) {
                continue;
            }

            $sourceId = (int) $parts[0];
            $index    = (int) $parts[1];

            if ($sourceId <= 0 || $sourceId === $postId || get_post_type($sourceId) !== self::POST_TYPE) {
                continue;
            }

            $row = self::actionRow($sourceId, $index);

            if ($row['task'] === '' || in_array(self::normalizeTask($row['task']), $existing, true)) {
                continue;
            }

            add_row('action_items', [
                'task'         => $row['task'],
                'owner_leader' => $row['owner_leader'] > 0 ? (string) $row['owner_leader'] : '',
                'owner'        => $row['owner'],
                'due_date'     => $row['due_date'],
                'status'       => $row['status'],
            ], $postId);

            $existing[] = self::normalizeTask($row['task']);
        }
    }

    /* ====================================================================== */
    /* Validation                                                              */
    /* ====================================================================== */

    public static function validate(): void
    {
        $postId = isset($_POST['_acf_post_id']) ? (int) $_POST['_acf_post_id'] : (int) ($_POST['post_ID'] ?? 0);

        if ($postId <= 0 || get_post_type($postId) !== self::POST_TYPE || empty($_POST['acf']) || !is_array($_POST['acf'])) {
            return;
        }

        $acf  = wp_unslash($_POST['acf']);
        $type = sanitize_key((string) ($acf[MinutesFields::MEETING_TYPE_KEY] ?? ''));

        if (in_array($type, ['board', 'committee'], true)) {
            $leaders   = array_filter((array) ($acf['field_minutes_attendee_leaders'] ?? []));
            $legacyKey = self::topFieldKey('attendees');
            $legacy    = $legacyKey !== '' ? (array) ($acf[$legacyKey] ?? []) : [];
            unset($legacy['acfcloneindex']);

            if ($leaders === [] && $legacy === []) {
                acf_add_validation_error(
                    'acf[field_minutes_attendee_leaders]',
                    __('Tick at least one leader under Attendance → Leaders Present.', 'sccc')
                );
            }
        }

        if ($type === 'membership') {
            $countKey = self::topFieldKey('attendance_count');
            $count    = $countKey !== '' ? trim((string) ($acf[$countKey] ?? '')) : '1';

            if ($count === '') {
                acf_add_validation_error(
                    'acf[' . $countKey . ']',
                    __('Enter the total number of members present under Attendance.', 'sccc')
                );
            }
        }
    }

    /**
     * Resolve the key of a top-level field in the Minutes group by name.
     */
    private static function topFieldKey(string $name): string
    {
        static $map = null;

        if ($map === null) {
            $map    = [];
            $fields = function_exists('acf_get_fields') ? acf_get_fields(self::GROUP_KEY) : [];

            foreach ((array) $fields as $field) {
                if (!empty($field['name'])) {
                    $map[(string) $field['name']] = (string) $field['key'];
                }
            }
        }

        return $map[$name] ?? '';
    }

    /* ====================================================================== */
    /* Save                                                                    */
    /* ====================================================================== */

    /**
     * @param mixed $postId
     */
    public static function afterSave($postId): void
    {
        if (self::$saving || !is_numeric($postId)) {
            return;
        }

        $postId = (int) $postId;

        if (get_post_type($postId) !== self::POST_TYPE || wp_is_post_autosave($postId) || wp_is_post_revision($postId)) {
            return;
        }

        self::$saving = true;

        try {
            $type = self::meetingType($postId);

            self::carryForward($postId);
            $absent = self::updateRoll($postId, $type);
            self::updatePeopleSnapshot($postId, $absent);
            self::maybeSetTitle($postId, $type);
        } finally {
            self::$saving = false;
        }
    }

    private static function meetingType(int $postId): string
    {
        $type = sanitize_key((string) get_post_meta($postId, 'meeting_type_select', true));

        if (isset(self::TYPE_LABELS[$type])) {
            return $type;
        }

        $slugs = wp_get_object_terms($postId, 'meeting_type', ['fields' => 'slugs']);

        return (!is_wp_error($slugs) && !empty($slugs[0])) ? (string) $slugs[0] : '';
    }

    /**
     * Capture absent list + quorum for Board / Committee meetings.
     *
     * Recomputed only when the meeting type or the ticked attendees change,
     * so re-saving old minutes later (e.g. to fix a typo) keeps the roll as
     * it was at the time.
     *
     * @return array<int, int> Absent leader IDs
     */
    private static function updateRoll(int $postId, string $type): array
    {
        $groups  = self::groupCategories();
        $present = MinutesRecord::attendeeIds($postId);

        // Membership meetings, or minutes with only legacy typed attendees.
        if (!isset($groups[$type]) || $present === []) {
            delete_post_meta($postId, MinutesRecord::ROLL_META);
            return [];
        }

        sort($present);
        $signature = md5($type . '|' . implode(',', $present));
        $existing  = get_post_meta($postId, MinutesRecord::ROLL_META, true);

        if (is_array($existing) && ($existing['signature'] ?? '') === $signature) {
            return array_map('intval', (array) ($existing['absent'] ?? []));
        }

        $members        = array_map(static fn(array $l): int => (int) $l['id'], Leaders::activeInCategories((array) $groups[$type]));
        $absent         = array_values(array_diff($members, $present));
        $presentInGroup = count(array_intersect($members, $present));
        $groupSize      = count($members);
        $required       = self::quorumRequired($groupSize, $type);

        update_post_meta($postId, MinutesRecord::ROLL_META, [
            'signature'        => $signature,
            'type'             => $type,
            'group_size'       => $groupSize,
            'present_in_group' => $presentInGroup,
            'quorum_required'  => $required,
            'quorum_met'       => $groupSize > 0 && $presentInGroup >= $required,
            'absent'           => $absent,
        ]);

        return $absent;
    }

    /**
     * Copy name/role/user of every referenced leader into the minutes.
     * Existing copies are kept as-is (historical record); only leaders that
     * are new to these minutes are looked up.
     *
     * @param array<int, int> $absent
     */
    private static function updatePeopleSnapshot(int $postId, array $absent): void
    {
        $ids = array_merge(
            MinutesRecord::attendeeIds($postId),
            $absent,
            [
                (int) get_post_meta($postId, 'presided_by', true),
                (int) get_post_meta($postId, 'recorded_by', true),
            ],
            self::repeaterLeaderIds($postId, 'motions', ['moved_by_leader', 'seconded_by_leader']),
            self::repeaterLeaderIds($postId, 'action_items', ['owner_leader']),
            self::repeaterLeaderIds($postId, 'attendee_role_overrides', ['leader'])
        );

        $ids      = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $previous = MinutesRecord::people($postId);
        $people   = [];

        foreach ($ids as $leaderId) {
            if (isset($previous[$leaderId]) && is_array($previous[$leaderId])) {
                $people[$leaderId] = $previous[$leaderId];
                continue;
            }

            $snapshot = MinutesRecord::snapshotLeader($leaderId);

            if ($snapshot) {
                $people[$leaderId] = $snapshot;
            }
        }

        if ($people === []) {
            delete_post_meta($postId, MinutesRecord::PEOPLE_META);
            return;
        }

        update_post_meta($postId, MinutesRecord::PEOPLE_META, $people);
    }

    /**
     * @param array<int, string> $subFields
     * @return array<int, int>
     */
    private static function repeaterLeaderIds(int $postId, string $repeater, array $subFields): array
    {
        $count = (int) get_post_meta($postId, $repeater, true);
        $ids   = [];

        for ($i = 0; $i < $count; $i++) {
            foreach ($subFields as $sub) {
                $ids[] = (int) get_post_meta($postId, "{$repeater}_{$i}_{$sub}", true);
            }
        }

        return $ids;
    }

    /**
     * Fill an empty title as "Board Meeting — January 15, 2026".
     * A title typed by hand is never changed.
     */
    private static function maybeSetTitle(int $postId, string $type): void
    {
        $post = get_post($postId);

        if (!$post instanceof WP_Post || trim((string) $post->post_title) !== '' || !isset(self::TYPE_LABELS[$type])) {
            return;
        }

        $date  = self::formatYmd((string) get_post_meta($postId, 'meeting_details_meeting_date', true), 'F j, Y');
        $title = self::TYPE_LABELS[$type] . ($date !== '' ? ' — ' . $date : '');

        $update = [
            'ID'         => $postId,
            'post_title' => $title,
        ];

        // Published without a title, WordPress uses the post ID as the slug.
        if (in_array($post->post_status, ['publish', 'private', 'future'], true)
            && ($post->post_name === '' || $post->post_name === (string) $postId)) {
            $update['post_name'] = sanitize_title($title);
        }

        wp_update_post(wp_slash($update));
    }

    private static function formatYmd(string $ymd, string $format): string
    {
        $ymd = trim($ymd);

        if ($ymd === '') {
            return '';
        }

        $date = \DateTimeImmutable::createFromFormat('!Ymd', $ymd, wp_timezone())
            ?: \DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, wp_timezone());

        return $date ? wp_date($format, $date->getTimestamp(), wp_timezone()) : '';
    }

    /* ====================================================================== */
    /* Editor script                                                           */
    /* ====================================================================== */

    public static function enqueueEditorScript(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        if (!$screen || ($screen->post_type ?? '') !== self::POST_TYPE) {
            return;
        }

        $leaders = [];

        foreach (Leaders::all() as $leader) {
            $leaders[(string) $leader['id']] = ['categories' => array_values((array) $leader['categories'])];
        }

        $config = [
            'typeKey' => MinutesFields::MEETING_TYPE_KEY,
            'groups'  => self::groupCategories(),
            'leaders' => $leaders,
        ];

        $js = 'window.SCCC_MINUTES = ' . wp_json_encode($config) . ';' . <<<'JS'

(function ($) {
  if (typeof acf === 'undefined') return;

  var CFG = window.SCCC_MINUTES || {};

  function currentType() {
    return $('.acf-field[data-key="' + CFG.typeKey + '"] input:checked').val() || '';
  }

  function categoriesFor(id) {
    var info = (CFG.leaders || {})[id];
    return info && info.categories ? info.categories : [];
  }

  function inGroup(id, type) {
    var group = (CFG.groups || {})[type] || [];
    return categoriesFor(id).some(function (c) { return group.indexOf(c) !== -1; });
  }

  // Board: hide Committee-only leaders (unless already ticked).
  // Committee: list Committee members first, everyone else after.
  function applyAttendees() {
    var type = currentType();
    var $list = $('.acf-field[data-key="field_minutes_attendee_leaders"] ul.acf-checkbox-list').first();
    if (!$list.length) return;

    var $items = $list.children('li');

    $items.each(function (i) {
      var $li = $(this);
      if ($li.attr('data-sccc-index') === undefined) $li.attr('data-sccc-index', i);
    });

    $items.sort(function (a, b) {
      var ia = parseInt($(a).attr('data-sccc-index'), 10);
      var ib = parseInt($(b).attr('data-sccc-index'), 10);
      if (type === 'committee') {
        var ga = inGroup($(a).find('input').val(), 'committee') ? 0 : 1;
        var gb = inGroup($(b).find('input').val(), 'committee') ? 0 : 1;
        if (ga !== gb) return ga - gb;
      }
      return ia - ib;
    }).appendTo($list);

    $items.each(function () {
      var $li = $(this);
      var $input = $li.find('input[type="checkbox"]');
      var cats = categoriesFor($input.val());
      var committeeOnly = cats.length > 0 && cats.every(function (c) { return c === 'committee'; });
      var hide = type === 'board' && committeeOnly && !$input.prop('checked');
      $li.toggle(!hide);
    });
  }

  // Carry forward: only items from the previous meeting of the same type.
  function applyCarryForward() {
    var type = currentType();
    var $field = $('.acf-field[data-key="field_minutes_carry_forward_items"]');
    if (!$field.length) return;

    var visible = 0;
    $field.find('ul.acf-checkbox-list > li').each(function () {
      var $li = $(this);
      var $input = $li.find('input[type="checkbox"]');
      var itemType = String($input.val() || '').split(':')[2] || '';
      var show = !type || itemType === type;
      if (!show) $input.prop('checked', false);
      $li.toggle(show);
      if (show) visible++;
    });

    $field.toggle(visible > 0);
  }

  function applyAll() {
    applyAttendees();
    applyCarryForward();
  }

  acf.addAction('ready', applyAll);
  $(document).on('change', '.acf-field[data-key="' + CFG.typeKey + '"] input', applyAll);
})(jQuery);
JS;

        wp_add_inline_script('acf-input', $js);
    }
}
