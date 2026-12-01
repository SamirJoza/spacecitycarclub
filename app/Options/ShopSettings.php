<?php
/**
 * File path + filename: app/Options/ShopSettings.php
 *
 * Purpose:
 * - Register the Shop Settings child page under Theme Settings.
 * - Store SCCC-specific shop values that should be editable by admins.
 *
 * Why this file exists:
 * - Printify will push merchandise products into WooCommerce.
 * - Those pushed prices may already include the vendor/creative cost recovery.
 * - The club also needs a separate editable markup percentage that can later be
 *   used by the WooCommerce pricing layer.
 * - Keeping this value in Theme Settings avoids hardcoding the markup in PHP.
 *
 * Members-only note (added 1.44):
 * - Member-only products are visible to everyone, but non-members see a note
 *   instead of the add-to-cart form (App\Support\Woo\ProductAccess).
 * - The note's heading, message and the "Become a member" page are edited here
 *   so copy changes don't need code. Empty values fall back to the defaults
 *   below; the sign-up link falls back to /signup/.
 *
 * Important notes:
 * - This file only registers the setting and provides helper methods for reading
 *   it later.
 * - This file does not change WooCommerce product prices yet.
 * - Future pricing code should use ShopSettings::getMarkupPercent() or
 *   ShopSettings::getMarkupMultiplier() instead of reading the ACF field directly.
 */

declare(strict_types=1);

namespace App\Options;

use Log1x\AcfComposer\Builder;
use Log1x\AcfComposer\Options as Field;

class ShopSettings extends Field
{
    /**
     * ACF option field name used for the club markup percentage.
     *
     * Why this is a constant:
     * - Future pricing code can reference one source of truth.
     * - It avoids mismatched field names when we build the WooCommerce price layer.
     */
    public const MARKUP_FIELD = 'sccc_shop_markup_percent';

    /**
     * Default markup percentage.
     *
     * Why 25:
     * - This matches the current club decision.
     * - A saved admin value can override it later.
     */
    public const DEFAULT_MARKUP_PERCENT = 25.0;

    /**
     * Members-only note fields (see ProductAccess::memberOnlyNoticeFor()).
     */
    public const MEMBER_ONLY_HEADING_FIELD = 'sccc_member_only_heading';

    public const MEMBER_ONLY_MESSAGE_FIELD = 'sccc_member_only_message';

    public const MEMBER_ONLY_SIGNUP_FIELD = 'sccc_member_only_signup_page';

    /**
     * Fallback path for the "Become a member" / "Renew membership" button.
     */
    public const DEFAULT_SIGNUP_PATH = '/signup/';

    /**
     * The child page menu label.
     *
     * @var string
     */
    public $name = 'Shop Settings';

    /**
     * The child page document title.
     *
     * @var string
     */
    public $title = 'Shop Settings | Theme Settings';

    /**
     * Stable child page slug.
     *
     * Why this matters:
     * - ThemeSettings.php uses this slug in the shared left-side navigation.
     * - Existing admin links should not break later.
     *
     * @var string
     */
    public $slug = 'theme-settings-shop-settings';

    /**
     * Attach this page under the Theme Settings parent page.
     *
     * @var string
     */
    public $parent = 'theme-settings';

    /**
     * The option page field group.
     *
     * @return array
     */
    public function fields(): array
    {
        $fields = Builder::make('shop_settings');

        $fields
            ->addNumber(self::MARKUP_FIELD, [
                'label' => 'Club Merchandise Markup Percentage',
                'instructions' => 'Default is 25%. This percentage will later be used to calculate the club markup on top of the stored base merchandise price. This is not displayed as a charitable donation.',
                'default_value' => self::DEFAULT_MARKUP_PERCENT,
                'min' => 0,
                'max' => 100,
                'step' => 0.01,
                'append' => '%',
                'required' => 1,
                'wrapper' => [
                    'width' => '33',
                ],
            ])
            ->addMessage('member_only_intro', 'Shown on member-only products (tag "sccc-member" or "member") to visitors who are not members. They can see the product and its price, but instead of the add-to-cart button they get this note with Sign in / Become a member (or Renew membership) buttons.', [
                'label' => 'Members-only products',
            ])
            ->addText(self::MEMBER_ONLY_HEADING_FIELD, [
                'label' => 'Note heading',
                'placeholder' => self::defaultMemberOnlyHeading(),
                'instructions' => 'Leave empty to use the default shown in the field.',
                'wrapper' => [
                    'width' => '50',
                ],
            ])
            ->addPageLink(self::MEMBER_ONLY_SIGNUP_FIELD, [
                'label' => '"Become a member" page',
                'instructions' => 'Where the Become a member / Renew membership button goes. Leave empty to use /signup/.',
                'post_type' => ['page'],
                'allow_null' => 1,
                'allow_archives' => 0,
                'multiple' => 0,
                'wrapper' => [
                    'width' => '50',
                ],
            ])
            ->addTextarea(self::MEMBER_ONLY_MESSAGE_FIELD, [
                'label' => 'Note message',
                'placeholder' => self::defaultMemberOnlyMessage(),
                'instructions' => 'Plain text. A short line for the visitor\'s situation (sign in / join / renew) is added below it automatically. Leave empty to use the default shown in the field.',
                'rows' => 3,
                'new_lines' => '',
            ]);

        return $fields->build();
    }

    /**
     * Read the saved markup percentage from Theme Settings.
     *
     * Why this helper exists:
     * - Future WooCommerce pricing code should not need to know the ACF field name.
     * - We can safely normalize the value in one place.
     * - If ACF is unavailable for any reason, pricing code can still fall back to
     *   the current default instead of breaking.
     */
    public static function getMarkupPercent(): float
    {
        if (! \function_exists('get_field')) {
            return self::DEFAULT_MARKUP_PERCENT;
        }

        $value = \get_field(self::MARKUP_FIELD, 'option');

        if ($value === null || $value === '' || ! is_numeric($value)) {
            return self::DEFAULT_MARKUP_PERCENT;
        }

        /**
         * The ACF field itself limits the UI to 0–100, but this clamp protects us
         * if a value is changed directly in the database or imported incorrectly.
         */
        $percent = round((float) $value, 2);

        return max(0.0, min(100.0, $percent));
    }

    /**
     * Return the saved markup as a price multiplier.
     *
     * Example:
     * - 25% becomes 1.25.
     * - 30% becomes 1.30.
     *
     * Why this helper exists:
     * - Future pricing code can calculate the final price cleanly from the stored
     *   Printify/WooCommerce base price.
     */
    public static function getMarkupMultiplier(): float
    {
        return 1 + (self::getMarkupPercent() / 100);
    }

    /**
     * Members-only note heading (saved value or default).
     */
    public static function getMemberOnlyHeading(): string
    {
        $value = self::getOptionText(self::MEMBER_ONLY_HEADING_FIELD);

        return $value !== '' ? $value : self::defaultMemberOnlyHeading();
    }

    /**
     * Members-only note message (saved value or default).
     */
    public static function getMemberOnlyMessage(): string
    {
        $value = self::getOptionText(self::MEMBER_ONLY_MESSAGE_FIELD);

        return $value !== '' ? $value : self::defaultMemberOnlyMessage();
    }

    /**
     * URL for the Become a member / Renew membership button.
     */
    public static function getMemberOnlySignupUrl(): string
    {
        if (\function_exists('get_field')) {
            $value = \get_field(self::MEMBER_ONLY_SIGNUP_FIELD, 'option');

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return \home_url(self::DEFAULT_SIGNUP_PATH);
    }

    private static function defaultMemberOnlyHeading(): string
    {
        return \__('Members-only item', 'sccc');
    }

    private static function defaultMemberOnlyMessage(): string
    {
        return \__('This item is reserved for active Space City Car Club members.', 'sccc');
    }

    /**
     * Read a plain-text option, trimmed and stripped of tags.
     */
    private static function getOptionText(string $field): string
    {
        if (! \function_exists('get_field')) {
            return '';
        }

        $value = \get_field($field, 'option');

        return is_string($value) ? trim(\wp_strip_all_tags($value)) : '';
    }
}