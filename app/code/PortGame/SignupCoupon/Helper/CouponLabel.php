<?php
declare(strict_types=1);
/**
 * Presentation helpers shared by the popup block and the customer-data section.
 *
 * Both render the same coupon card, so the discount label and the expiry label
 * are resolved in one place to keep the two payload shapes identical.
 */
namespace PortGame\SignupCoupon\Helper;

use Magento\Framework\Stdlib\DateTime\TimezoneInterface;

class CouponLabel
{
    /**
     * @var TimezoneInterface
     */
    private TimezoneInterface $timezone;

    /**
     * @param TimezoneInterface $timezone
     */
    public function __construct(TimezoneInterface $timezone)
    {
        $this->timezone = $timezone;
    }

    /**
     * Render a discount label for a card stub ("8%", "0.85%", '' when n/a).
     *
     * @param string|null $simpleAction
     * @param float|string|null $discountAmount
     * @return string
     */
    public function discount(?string $simpleAction, $discountAmount): string
    {
        if ($simpleAction === 'by_percent' || $simpleAction === 'to_percent') {
            return (string) round((float) $discountAmount, 2) . '%';
        }

        if ($simpleAction === 'by_fixed' || $simpleAction === 'cart_fixed') {
            return (string) round((float) $discountAmount, 2);
        }

        return '';
    }

    /**
     * Terms line of a card: the rule description, or the rule name when the
     * description field was left empty.
     *
     * @param string|null $description
     * @param string|null $name
     * @return string
     */
    public function terms(?string $description, ?string $name): string
    {
        $description = trim((string) $description);

        return $description !== '' ? $description : trim((string) $name);
    }

    /**
     * Card terms line derived from the rule itself, aligned with the reference
     * site: "Up to 77 HKD ; Valid for orders over 0.01 HKD;"
     *
     * Either half is dropped when the rule carries no such setting, and the
     * whole line is empty when neither does - the caller then falls back to the
     * free-text description, so a rule nobody configured still reads sensibly.
     *
     * Note on $maxDiscountAmount: core salesrule has no maximum-discount column,
     * so today both callers pass null and only the subtotal half can render.
     *
     * @param float|string|null $maxDiscountAmount discount cap, null/0 = uncapped
     * @param float|null $minSubtotal lowest "orders over" threshold on the rule
     * @param string|null $currencyCode store display currency, e.g. HKD
     * @return string
     */
    public function usageLimits($maxDiscountAmount, ?float $minSubtotal, ?string $currencyCode): string
    {
        $suffix = trim((string) $currencyCode) !== '' ? ' ' . trim((string) $currencyCode) : '';
        $parts = [];

        if ((float) $maxDiscountAmount > 0) {
            $parts[] = (string) __('Up to %1%2', $this->amount((float) $maxDiscountAmount), $suffix);
        }

        if ($minSubtotal !== null && $minSubtotal > 0) {
            $parts[] = (string) __('Valid for orders over %1%2', $this->amount($minSubtotal), $suffix);
        }

        return $parts === [] ? '' : implode(' ; ', $parts) . ';';
    }

    /**
     * Pull the order-subtotal threshold out of a rule's serialized condition tree.
     *
     * The tree is walked over an array instead of the condition model objects so
     * the same code works from a loaded rule and from a joined collection row.
     * When several subtotal conditions exist the highest threshold wins (that is
     * the one a customer actually has to reach).
     *
     * @param string|null $conditionsSerialized salesrule.conditions_serialized
     * @return float|null
     */
    public function minSubtotalFromConditions(?string $conditionsSerialized): ?float
    {
        if (!$conditionsSerialized) {
            return null;
        }

        $tree = json_decode((string) $conditionsSerialized, true);
        if (!is_array($tree)) {
            return null;
        }

        $thresholds = [];
        $stack = [$tree];

        while ($stack) {
            $node = array_shift($stack);
            if (!is_array($node)) {
                continue;
            }

            if (isset($node['conditions']) && is_array($node['conditions'])) {
                foreach ($node['conditions'] as $child) {
                    $stack[] = $child;
                }
            }

            $attribute = $node['attribute'] ?? null;
            $operator = $node['operator'] ?? null;

            if (in_array($attribute, ['base_subtotal', 'subtotal'], true)
                && in_array($operator, ['>=', '>'], true)
            ) {
                $thresholds[] = (float) ($node['value'] ?? 0);
            }
        }

        return $thresholds === [] ? null : max($thresholds);
    }

    /**
     * Money without trailing cents: 77.00 -> "77", 0.01 -> "0.01", 116.50 -> "116.5".
     *
     * @param float $value
     * @return string
     */
    private function amount(float $value): string
    {
        $text = number_format($value, 2, '.', '');

        return rtrim(rtrim($text, '0'), '.');
    }

    /**
     * Localised "Expires in N days" line, aligned with the reference site.
     *
     * Days are rounded up from the store-timezone "now" so a coupon expiring
     * later today still reads as expiring today. A null date means the rule has
     * no To date and renders no expiry line at all.
     *
     * @param string|null $datetime GMT datetime (rule to_date / distribution expires_at)
     * @return string
     */
    public function expiry(?string $datetime): string
    {
        if (!$datetime) {
            return '';
        }

        $expiresAt = strtotime((string) $datetime);
        if ($expiresAt === false) {
            return '';
        }

        //  date() with no argument is "now" in the store timezone, which is
        //  directly comparable with the GMT datetimes stored on the rule.
        $days = (int) ceil(($expiresAt - $this->timezone->date()->getTimestamp()) / 86400);

        if ($days <= 0) {
            return (string) __('Expired');
        }

        return (string) __('Expires in %1 day%2', $days, $days === 1 ? '' : 's');
    }
}
