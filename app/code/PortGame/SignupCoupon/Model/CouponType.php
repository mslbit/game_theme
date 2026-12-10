<?php
declare(strict_types=1);
/**
 * Coupon type and distribution status constants for signup coupons.
 */
namespace PortGame\SignupCoupon\Model;

final class CouponType
{
    /** Additional sales rule coupon type rendered in the "Coupon" dropdown. */
    public const REGISTER = 4;

    /** Distribution statuses stored in portgame_signup_coupon.status. */
    public const STATUS_ACTIVE = 1;
    public const STATUS_USED = 2;
    public const STATUS_EXPIRED = 3;

    /** Distribution sources stored in portgame_signup_coupon.source. */
    public const SOURCE_AUTO_SIGNUP = 'auto_signup';
    public const SOURCE_REDEEMED = 'redeemed';
}