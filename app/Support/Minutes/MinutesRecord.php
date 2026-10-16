<?php

/**
 * --------------------------------------------------------------------------
 * File path + filename: app/Support/Minutes/MinutesRecord.php
 * --------------------------------------------------------------------------
 * Purpose:
 * - Read side of the Minutes ↔ Leadership link, used by the view composers.
 *
 * How the data is stored (written by MinutesEditor on save):
 * - ACF fields hold Leadership post IDs (attendee_leaders, presided_by,
 *   recorded_by, motions.*_leader, action_items.owner_leader).
 * - `_sccc_minutes_people` (post meta) holds a copy of each referenced
 *   leader's name, role and user ID as they were when the minutes were
 *   saved. Minutes are a historical record, so later role changes or a
 *   deleted Leadership entry do not rewrite old minutes.
 * - `_sccc_minutes_roll` (post meta) holds the absent list and quorum
 *   numbers for Board / Committee meetings, also captured at save time.
 *
 * Photos are not copied: they are resolved live (Leadership override →
 * user avatar/Gravatar → initials) so updated photos show everywhere.
 *
 * Backwards compatibility:
 * - Minutes without `attendee_leaders` keep using the old typed attendee
 *   rows; the composers check hasLeaderAttendance() first.
 */

namespace App\Support\Minutes;

use App\Support\Leadership\Leaders;

defined('ABSPATH') || exit;

class MinutesRecord
{
    public const PEOPLE_META = '_sccc_minutes_people';
    public const ROLL_META   = '_sccc_minutes_roll';

    /**
     * Leadership IDs ticked in "Leaders Present".
     *
     * @return array<int, int>
     */
    public static function attendeeIds(int $postId): array
    {
        $value = get_post_meta($postId, 'attendee_leaders', true);

        if (!is_array($value)) {
            $value = $value === '' || $value === null ? [] : [$value];
        }

        return array_values(array_unique(array_filter(array_map('intval', $value))));
    }

    public static function hasLeaderAttendance(int $postId): bool
    {
        return self::attendeeIds($postId) !== [];
    }

    /**
     * Saved snapshot map: leaderId => [name, role, user_id].
     *
     * @return array<int, array<string, mixed>>
     */
    public static function people(int $postId): array
    {
        $map = get_post_meta($postId, self::PEOPLE_META, true);

        return is_array($map) ? $map : [];
    }

    /**
     * Current details for one Leadership entry, in the shape stored in the
     * snapshot. Returns null if the entry no longer exists.
     *
     * @return array<string, mixed>|null
     */
    public static function snapshotLeader(int $leaderId): ?array
    {
        if ($leaderId <= 0 || get_post_type($leaderId) !== Leaders::postType()) {
            return null;
        }

        $userId = Leaders::linkedUserId($leaderId);

        return [
            'name'    => Leaders::displayName($leaderId, $userId),
            'role'    => Leaders::minutesRole($leaderId),
            'user_id' => $userId,
        ];
    }

    /**
     * Person data for one leader on these minutes: saved snapshot first,
     * live Leadership data as a fallback.
     *
     * @return array<string, mixed>|null
     */
    public static function person(int $postId, int $leaderId): ?array
    {
        if ($leaderId <= 0) {
            return null;
        }

        $people = self::people($postId);

        $person = isset($people[$leaderId]) && is_array($people[$leaderId])
            ? $people[$leaderId]
            : self::snapshotLeader($leaderId);

        if (!$person || trim((string) ($person['name'] ?? '')) === '') {
            return null;
        }

        return [
            'leader_id' => $leaderId,
            'name'      => (string) $person['name'],
            'role'      => (string) ($person['role'] ?? ''),
            'user_id'   => (int) ($person['user_id'] ?? 0),
        ];
    }

    public static function personName(int $postId, $leaderId): string
    {
        $person = self::person($postId, (int) $leaderId);

        return $person ? $person['name'] : '';
    }

    /**
     * "Name (Role)" or just "Name".
     */
    public static function personLabel(int $postId, $leaderId): string
    {
        $person = self::person($postId, (int) $leaderId);

        if (!$person) {
            return '';
        }

        return $person['role'] !== ''
            ? $person['name'] . ' (' . $person['role'] . ')'
            : $person['name'];
    }

    /**
     * Per-meeting role overrides: leaderId => role text.
     *
     * @return array<int, string>
     */
    public static function roleOverrides(int $postId): array
    {
        $count = (int) get_post_meta($postId, 'attendee_role_overrides', true);
        $out   = [];

        for ($i = 0; $i < $count; $i++) {
            $leader = (int) get_post_meta($postId, "attendee_role_overrides_{$i}_leader", true);
            $role   = trim((string) get_post_meta($postId, "attendee_role_overrides_{$i}_role", true));

            if ($leader > 0 && $role !== '') {
                $out[$leader] = $role;
            }
        }

        return $out;
    }

    /**
     * Attendees selected from Leadership, with role overrides applied and
     * a live photo URL.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function attendees(int $postId, int $avatarSize = 64): array
    {
        $overrides = self::roleOverrides($postId);
        $out       = [];

        foreach (self::attendeeIds($postId) as $leaderId) {
            $person = self::person($postId, $leaderId);

            if (!$person) {
                continue;
            }

            if (isset($overrides[$leaderId])) {
                $person['role'] = $overrides[$leaderId];
            }

            $person['avatar_url'] = Leaders::avatarUrl($leaderId, $person['user_id'], $avatarSize);

            $out[] = $person;
        }

        return $out;
    }

    /**
     * Absent list + quorum captured at save time (Board / Committee only).
     *
     * @return array<string, mixed>|null
     */
    public static function roll(int $postId): ?array
    {
        $roll = get_post_meta($postId, self::ROLL_META, true);

        if (!is_array($roll) || empty($roll['type'])) {
            return null;
        }

        $absent = [];

        foreach ((array) ($roll['absent'] ?? []) as $leaderId) {
            $label = self::personLabel($postId, (int) $leaderId);

            if ($label !== '') {
                $absent[] = $label;
            }
        }

        $groupSize = (int) ($roll['group_size'] ?? 0);

        return [
            'type'             => (string) $roll['type'],
            'group_size'       => $groupSize,
            'present_in_group' => (int) ($roll['present_in_group'] ?? 0),
            'quorum_required'  => (int) ($roll['quorum_required'] ?? 0),
            'quorum_met'       => $groupSize > 0 ? (bool) ($roll['quorum_met'] ?? false) : null,
            'absent'           => $absent,
        ];
    }
}
