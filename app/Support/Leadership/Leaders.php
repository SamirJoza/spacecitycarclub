<?php

/**
 * --------------------------------------------------------------------------
 * File path + filename: app/Support/Leadership/Leaders.php
 * --------------------------------------------------------------------------
 * Purpose:
 * - Shared read helpers for Leadership CPT entries.
 * - Used by the Leadership Band block and by the Minutes module, so both
 *   resolve names, positions, status and photos the same way.
 *
 * Status (Active / Former):
 * - Stored in the ACF field `leadership_status`.
 * - Entries saved before this field existed have no value and are treated as
 *   Active, so nothing changes for existing records.
 *
 * Photo priority (avatarUrl):
 * 1) Leadership CPT photo override (`leadership_photo_override`)
 * 2) Linked user's avatar (local profile image via LocalAvatar, else Gravatar)
 * 3) WordPress initials avatar
 */

namespace App\Support\Leadership;

use WP_Post;
use WP_Query;
use WP_Term;

defined('ABSPATH') || exit;

class Leaders
{
    public const STATUS_FIELD    = 'leadership_status';
    public const STATUS_ACTIVE   = 'active';
    public const STATUS_FORMER   = 'former';
    public const TERM_END_FIELD  = 'leadership_term_end';

    /**
     * Category display order (matches the Leadership Band block).
     */
    public const CATEGORY_ORDER = [
        'leadership-team',
        'officer',
        'board-member',
        'committee',
    ];

    /** @var array<int, array<string, mixed>>|null */
    private static ?array $cache = null;

    public static function postType(): string
    {
        return defined('App\\LEADERSHIP_CPT') ? (string) constant('App\\LEADERSHIP_CPT') : 'leadership';
    }

    public static function categoryTaxonomy(): string
    {
        return defined('App\\LEADERSHIP_GROUP_TAX') ? (string) constant('App\\LEADERSHIP_GROUP_TAX') : 'leadership_group';
    }

    /* ====================================================================== */
    /* Status                                                                  */
    /* ====================================================================== */

    public static function isFormer(int $postId): bool
    {
        return (string) get_post_meta($postId, self::STATUS_FIELD, true) === self::STATUS_FORMER;
    }

    /**
     * Meta query clause that matches Active entries, including entries that
     * were saved before the status field existed (no meta row).
     *
     * @return array<string, mixed>
     */
    public static function activeMetaQuery(): array
    {
        return [
            'relation' => 'OR',
            [
                'key'     => self::STATUS_FIELD,
                'compare' => 'NOT EXISTS',
            ],
            [
                'key'     => self::STATUS_FIELD,
                'value'   => self::STATUS_FORMER,
                'compare' => '!=',
            ],
        ];
    }

    /* ====================================================================== */
    /* Directory                                                               */
    /* ====================================================================== */

    /**
     * All published Leadership entries (Active and Former), sorted by
     * category order, then display order, then name.
     *
     * Each item: id, user_id, name, positions, categories, former, display_order
     *
     * @return array<int, array<string, mixed>>
     */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $query = new WP_Query([
            'post_type'              => self::postType(),
            'post_status'            => 'publish',
            'posts_per_page'         => -1,
            'no_found_rows'          => true,
            'ignore_sticky_posts'    => true,
            'update_post_meta_cache' => true,
            'update_post_term_cache' => true,
        ]);

        $items = [];

        foreach ($query->posts as $post) {
            if ($post instanceof WP_Post) {
                $items[] = self::describe($post->ID);
            }
        }

        usort($items, static function (array $a, array $b): int {
            $aCat = self::categoryRank($a['categories']);
            $bCat = self::categoryRank($b['categories']);

            if ($aCat !== $bCat) {
                return $aCat <=> $bCat;
            }

            $aOrder = $a['display_order'] ?? PHP_INT_MAX;
            $bOrder = $b['display_order'] ?? PHP_INT_MAX;

            if ($aOrder !== $bOrder) {
                return $aOrder <=> $bOrder;
            }

            return strcasecmp((string) $a['name'], (string) $b['name']);
        });

        self::$cache = $items;

        return $items;
    }

    /**
     * Active entries whose Leadership Category is one of $categorySlugs.
     *
     * @param array<int, string> $categorySlugs
     * @return array<int, array<string, mixed>>
     */
    public static function activeInCategories(array $categorySlugs): array
    {
        return array_values(array_filter(
            self::all(),
            static fn(array $leader): bool => !$leader['former']
                && array_intersect($leader['categories'], $categorySlugs) !== []
        ));
    }

    /**
     * Describe one Leadership entry.
     *
     * @return array<string, mixed>
     */
    public static function describe(int $postId): array
    {
        $userId = self::linkedUserId($postId);

        $order = get_post_meta($postId, 'leadership_display_order', true);

        return [
            'id'            => $postId,
            'user_id'       => $userId,
            'name'          => self::displayName($postId, $userId),
            'positions'     => self::positions($postId),
            'categories'    => self::categorySlugs($postId),
            'former'        => self::isFormer($postId),
            'display_order' => ($order === '' || $order === null) ? null : (int) $order,
        ];
    }

    public static function linkedUserId(int $postId): int
    {
        $value = function_exists('get_field')
            ? get_field('leadership_user', $postId, false)
            : get_post_meta($postId, 'leadership_user', true);

        if (is_array($value)) {
            $value = $value['ID'] ?? $value['id'] ?? 0;
        }

        return max(0, (int) $value);
    }

    public static function displayName(int $postId, ?int $userId = null): string
    {
        $userId = $userId ?? self::linkedUserId($postId);
        $user   = $userId > 0 ? get_userdata($userId) : false;

        $name = $user ? trim((string) $user->display_name) : '';

        return $name !== '' ? $name : trim((string) get_the_title($postId));
    }

    /**
     * Position titles from `leadership_position_titles` (one per line).
     *
     * @return array<int, string>
     */
    public static function positions(int $postId): array
    {
        $value = get_post_meta($postId, 'leadership_position_titles', true);

        if (is_array($value)) {
            $items = $value;
        } else {
            $value = trim(str_replace(['<br />', '<br/>', '<br>'], "\n", (string) $value));

            if ($value === '') {
                return [];
            }

            $items = str_contains($value, "\n")
                ? (preg_split('/\r\n|\r|\n/', $value) ?: [])
                : (preg_split('/\s*,\s*/', $value) ?: []);
        }

        $items = array_map(static fn($item) => trim(wp_strip_all_tags((string) $item)), $items);
        $items = array_filter($items, static fn($item) => $item !== '');

        return array_values(array_unique($items));
    }

    /**
     * Positions as they should read in meeting minutes.
     *
     * "Founder" is an honorific shown in the Leadership block, not an office
     * someone attends a meeting in, so it is left out here. The Leadership
     * entry itself is not changed.
     */
    public static function minutesRole(int $postId): string
    {
        $excluded = (array) apply_filters('sccc/minutes/excluded_positions', ['founder', 'co-founder', 'cofounder']);
        $excluded = array_map('strtolower', $excluded);

        $positions = array_filter(
            self::positions($postId),
            static fn(string $position): bool => !in_array(strtolower(trim($position)), $excluded, true)
        );

        return implode(', ', $positions);
    }

    /**
     * @return array<int, string>
     */
    public static function categorySlugs(int $postId): array
    {
        $terms = get_the_terms($postId, self::categoryTaxonomy());

        if (!is_array($terms)) {
            return [];
        }

        return array_values(array_map(
            static fn(WP_Term $term): string => (string) $term->slug,
            array_filter($terms, static fn($term) => $term instanceof WP_Term)
        ));
    }

    /**
     * @param array<int, string> $slugs
     */
    private static function categoryRank(array $slugs): int
    {
        $rank = count(self::CATEGORY_ORDER);

        foreach ($slugs as $slug) {
            $index = array_search($slug, self::CATEGORY_ORDER, true);

            if ($index !== false && $index < $rank) {
                $rank = (int) $index;
            }
        }

        return $rank;
    }

    /* ====================================================================== */
    /* Photo                                                                   */
    /* ====================================================================== */

    /**
     * Resolve a photo URL with the Leadership override first.
     *
     * @param int $postId  Leadership post ID (0 if unknown / deleted)
     * @param int $userId  Linked user ID (0 if unknown)
     */
    public static function avatarUrl(int $postId, int $userId, int $size = 192): string
    {
        if ($postId > 0 && get_post_type($postId) === self::postType()) {
            $override = function_exists('get_field')
                ? get_field('leadership_photo_override', $postId)
                : get_post_meta($postId, 'leadership_photo_override', true);

            $overrideUrl = self::imageValueToUrl($override);

            if ($overrideUrl !== '') {
                return $overrideUrl;
            }

            if ($userId <= 0) {
                $userId = self::linkedUserId($postId);
            }
        }

        if ($userId > 0) {
            $avatar = get_avatar_url($userId, [
                'size'    => $size,
                'default' => 'initials',
            ]);

            if (is_string($avatar) && $avatar !== '') {
                return $avatar;
            }
        }

        $fallback = get_avatar_url(0, [
            'size'          => $size,
            'default'       => 'initials',
            'force_default' => true,
        ]);

        return is_string($fallback) ? $fallback : '';
    }

    /**
     * Convert an ACF image value (array, ID or URL) into a thumbnail URL.
     *
     * @param mixed $image
     */
    public static function imageValueToUrl($image): string
    {
        if (is_array($image)) {
            if (!empty($image['sizes']['thumbnail'])) {
                return esc_url_raw((string) $image['sizes']['thumbnail']);
            }

            if (!empty($image['url'])) {
                return esc_url_raw((string) $image['url']);
            }

            $id = (int) ($image['ID'] ?? $image['id'] ?? 0);

            if ($id > 0) {
                $url = wp_get_attachment_image_url($id, 'thumbnail');

                return is_string($url) ? $url : '';
            }

            return '';
        }

        if (is_numeric($image) && (int) $image > 0) {
            $url = wp_get_attachment_image_url((int) $image, 'thumbnail');

            return is_string($url) ? $url : '';
        }

        if (is_string($image) && filter_var($image, FILTER_VALIDATE_URL)) {
            return esc_url_raw($image);
        }

        return '';
    }
}
