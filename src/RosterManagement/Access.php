<?php

declare(strict_types=1);

namespace WicketAcc\RosterManagement;

// No direct access
defined('ABSPATH') || exit;

/**
 * Shared access checks for the Roster Management block (WWID-3033, M5).
 *
 * @see atlas://plans/feature-roster-manager-block.md
 */
final class Access
{
    /**
     * True while a guest-payment or admin-pay session is active. Those
     * sessions must never mint or use a roster token (plan security
     * requirements).
     */
    public static function blockedSession(): bool
    {
        $guestCore = '\\Wicket\\GuestPayment\\WicketGuestPaymentCore';

        if (class_exists($guestCore) && method_exists($guestCore, 'is_guest_payment_session')) {
            if ((new $guestCore())->is_guest_payment_session()) {
                return true;
            }
        }

        if (!empty($_COOKIE['wgp_admin_pay'])) {
            return true;
        }

        return false;
    }

    /**
     * True while an admin user-switch session is active. Mutations fail
     * closed then (same guard as the Manage Employer routes).
     */
    public static function userSwitching(): bool
    {
        if (class_exists('user_switching') && method_exists('user_switching', 'get_old_user')) {
            return (bool) \user_switching::get_old_user();
        }

        return false;
    }

    /**
     * Current viewer person UUID (lowercase), or '' when absent/invalid.
     */
    public static function viewerUuid(): string
    {
        if (function_exists('wicket_current_person_uuid')) {
            $uuid = strtolower(trim((string) (wicket_current_person_uuid() ?? '')));

            if ($uuid !== '' && wp_is_uuid($uuid)) {
                return $uuid;
            }
        }

        $user = wp_get_current_user();

        if ($user && $user->ID > 0) {
            $login = strtolower(trim((string) $user->user_login));

            if (wp_is_uuid($login)) {
                return $login;
            }
        }

        return '';
    }
}
