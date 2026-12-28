<?php

declare(strict_types=1);

namespace WicketAcc\RosterConfigs;

use WicketORM\Services\MembershipService;

// No direct access
defined('ABSPATH') || exit;

/**
 * Wicket Notifications dispatcher (WWID-3033, plan M8).
 *
 * Consumes the wicket/roster/notify action fired by account-centre mutations
 * and AORM sync. Dispatch resolves matching emails (enabled, trigger match,
 * scope = all configs or the payload's live config id), applies soft caps and
 * duplicate suppression at queue time, and queues a send. Tags resolve at
 * send time with MDP lookups (no PII goes into the queue args). Sends are
 * idempotent (sent marker set after a successful wp_mail), retry a bounded
 * number of times on failure, re-check the email row (enabled, trigger,
 * scope), pass an explicit wp_kses allow-list, run wpautop() before tag
 * substitution, and validate sender and recipient with is_email().
 *
 * Caps are soft: transient read/write is not atomic, so concurrent requests
 * can exceed a cap slightly. A failed or disabled-at-send email does not
 * refund its slot.
 *
 * @see atlas://plans/feature-roster-manager-block.md
 */
class NotificationDispatcher
{
    public const SEND_HOOK = 'wicket_acc_roster_send_email';

    /** Default per-org sends per hour (option: wicket_acc_roster_notify_caps). */
    public const CAP_PER_ORG = 50;

    /** Default per-recipient sends per hour (option: wicket_acc_roster_notify_caps). */
    public const CAP_PER_USER = 5;

    /** Per-site delivery limits option (per_org, per_user). */
    public const CAPS_OPTION = 'wicket_acc_roster_notify_caps';

    public const CAP_ORG_MIN = 1;
    public const CAP_ORG_MAX = 500;
    public const CAP_USER_MIN = 1;
    public const CAP_USER_MAX = 100;

    /** Duplicate (email, person, action, org) suppression window. */
    public const DEDUPE_TTL = 3600;

    /** Successful-send marker lifetime (idempotency across retries). */
    public const SENT_TTL = 86400;

    /** Bounded retry attempts on wp_mail failure. */
    public const MAX_ATTEMPTS = 3;

    private const WINDOW = 3600;

    /**
     * Queued (actually enqueued) emails from the most recent dispatch in this
     * request, for the mutation response confirmation.
     *
     * @var array<int, array{id: int, name: string}>
     */
    private static array $lastMatched = [];

    /**
     * @param callable|null $tagResolver (string $personUuid, string $orgUuid, string $action, array $context) => array<string, string>
     * @param callable|null $queue       (int $emailId, string $personUuid, string $orgUuid, string $action, array $context) => void
     * @param callable|null $mailer      (string $to, string $subject, string $body, array $headers) => bool
     */
    public function __construct(
        private $tagResolver = null,
        private $queue = null,
        private $mailer = null,
    ) {}

    /**
     * Hook the notify action and the queued send handler.
     */
    public function register(): void
    {
        add_action('wicket/roster/notify', [$this, 'handle'], 10, 1);
        add_action(self::SEND_HOOK, [$this, 'send'], 10, 5);
    }

    /**
     * Action callback for wicket/roster/notify.
     */
    public function handle(mixed $payload): void
    {
        self::resetLastMatched();

        if (!is_array($payload)) {
            return;
        }

        try {
            $this->dispatch($payload);
        } catch (\Throwable $e) {
            $this->log('warning', 'roster notification dispatch failed: ' . $e->getMessage());
        }
    }

    public static function resetLastMatched(): void
    {
        self::$lastMatched = [];
    }

    /**
     * Queued emails from the most recent dispatch in this request.
     *
     * @return array<int, array{id: int, name: string}>
     */
    public static function lastMatched(): array
    {
        return self::$lastMatched;
    }

    /**
     * Resolve matching emails and queue one send per match.
     *
     * @param array<string, mixed> $payload org_uuid, person_uuid, action, config_id, membership_uuid?
     * @return array<int, array{id: int, name: string}> Queued emails (also stored for lastMatched()).
     */
    public function dispatch(array $payload): array
    {
        self::$lastMatched = [];

        $orgUuid = strtolower(trim((string) ($payload['org_uuid'] ?? '')));
        $personUuid = strtolower(trim((string) ($payload['person_uuid'] ?? '')));
        $action = (string) ($payload['action'] ?? '');
        $configId = isset($payload['config_id']) && is_numeric($payload['config_id']) ? (int) $payload['config_id'] : null;
        $membershipUuid = strtolower(trim((string) ($payload['membership_uuid'] ?? '')));

        if ($orgUuid === '' || $personUuid === '' || !in_array($action, ['member_added', 'member_removed'], true)) {
            return [];
        }

        $store = new NotificationStore();
        $candidates = [];

        foreach ($store->all() as $email) {
            if (empty($email['enabled'])) {
                continue;
            }

            if ((string) ($email['trigger_type'] ?? '') !== $action) {
                continue;
            }

            if (!$this->inScope($email, $configId)) {
                continue;
            }

            $candidates[] = ['id' => (int) $email['id'], 'name' => (string) $email['name']];
        }

        if ($candidates === []) {
            return [];
        }

        $user = wp_get_current_user();
        $context = [
            'config_id' => $configId,
            'membership_uuid' => $membershipUuid !== '' ? $membershipUuid : null,
            'manager_name' => $user && $user->ID > 0 ? (string) ($user->display_name ?? '') : '',
            'action_date' => $this->formatDate((string) current_time('mysql')),
            'attempt' => 0,
            // Unique per dispatch so the 24h sent marker never collides with
            // the 1h dedupe window on a later add/remove/add sequence.
            'event_id' => function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : uniqid('', true),
        ];

        $queued = [];

        foreach ($candidates as $entry) {
            $emailId = $entry['id'];

            if (!$this->allowSend($emailId, $orgUuid, $personUuid, $action)) {
                $this->log('info', 'roster notification capped or duplicate', ['email_id' => $emailId, 'org_uuid' => $orgUuid]);
                continue;
            }

            if (!$this->enqueue($emailId, $personUuid, $orgUuid, $action, $context)) {
                $this->refundSlots($orgUuid, $personUuid);
                $this->log('warning', 'roster notification enqueue failed', ['email_id' => $emailId]);
                continue;
            }

            set_transient($this->dedupeKey($emailId, $personUuid, $action, $orgUuid), 1, self::DEDUPE_TTL);
            $queued[] = $entry;
        }

        self::$lastMatched = $queued;

        return $queued;
    }

    /**
     * Queued send handler: re-checks the email row and scope, resolves tags at
     * send time, renders, and sends. Idempotent across retries.
     *
     * @param array<string, mixed> $context config_id, membership_uuid, manager_name, action_date, attempt
     */
    public function send(int $emailId, string $personUuid, string $orgUuid, string $action, array $context = []): bool
    {
        if ($emailId <= 0 || $personUuid === '' || $orgUuid === '' || !in_array($action, ['member_added', 'member_removed'], true)) {
            return false;
        }

        $eventId = isset($context['event_id']) && is_string($context['event_id']) ? $context['event_id'] : '';
        $sentKey = $this->sentKey($emailId, $personUuid, $action, $orgUuid, $eventId);

        if (get_transient($sentKey) !== false) {
            return true;
        }

        $store = new NotificationStore();
        $email = $store->get($emailId);

        // Re-check at send time: a disabled, deleted, re-triggered, or
        // re-scoped email never sends.
        if ($email === null || empty($email['enabled'])) {
            return false;
        }

        if ((string) ($email['trigger_type'] ?? '') !== $action) {
            return false;
        }

        $configId = isset($context['config_id']) && is_numeric($context['config_id']) ? (int) $context['config_id'] : null;

        if (!$this->inScope($email, $configId)) {
            return false;
        }

        $tags = $this->resolveTags($personUuid, $orgUuid, $action, $context);
        $recipient = trim((string) ($tags['member_email'] ?? ''));

        // A non-empty invalid address is a data error: never retry it. An
        // empty address usually means the MDP lookup failed, so it takes the
        // bounded retry path below.
        if ($recipient !== '' && !is_email($recipient)) {
            return false;
        }

        $sender = trim((string) ($email['sender'] ?? ''));

        if ($sender === '' || !is_email($sender)) {
            return false;
        }

        $ok = false;

        if ($recipient !== '') {
            $subject = $this->substitute((string) ($email['subject'] ?? ''), $tags, false);
            $body = wpautop((string) ($email['body'] ?? ''));
            $body = $this->substitute($body, $tags, true);
            // Explicit allow-list: wp_kses_post trusts runtime filters that may
            // permit script for privileged users; email bodies must not.
            $body = wp_kses($body, self::emailAllowedHtml());

            if ((string) ($email['template'] ?? NotificationStore::TEMPLATE_PLAIN) === NotificationStore::TEMPLATE_WOOCOMMERCE) {
                $body = $this->wrapWooCommerce(esc_html($subject), $body);
            }

            $headers = [
                'Content-Type: text/html; charset=UTF-8',
                'From: ' . $sender,
            ];

            $ok = $this->mailer !== null
                ? (bool) ($this->mailer)($recipient, $subject, $body, $headers)
                : (bool) wp_mail($recipient, $subject, $body, $headers);
        } else {
            $this->log('warning', 'roster notification has no recipient email; retrying', ['email_id' => $emailId, 'person_uuid' => $personUuid]);
        }

        if ($ok) {
            set_transient($sentKey, 1, self::SENT_TTL);

            return true;
        }

        // Bounded retry: reschedule with a growing delay, same context.
        $attempt = (int) ($context['attempt'] ?? 0) + 1;

        if ($attempt < self::MAX_ATTEMPTS) {
            $context['attempt'] = $attempt;
            $delay = 60 * $attempt;

            if (!$this->enqueue($emailId, $personUuid, $orgUuid, $action, $context, $delay)) {
                $this->log('error', 'roster notification retry enqueue failed', ['email_id' => $emailId, 'attempt' => $attempt]);
            }
        } else {
            $this->log('error', 'roster notification send failed after retries', ['email_id' => $emailId, 'attempts' => $attempt]);
        }

        return false;
    }

    /**
     * @param array<string, mixed> $email
     */
    private function inScope(array $email, ?int $configId): bool
    {
        if (!empty($email['scope_all'])) {
            return true;
        }

        if ($configId === null || $configId <= 0) {
            return false;
        }

        // Live (non-archived) scoped configs only.
        $configIds = is_array($email['config_ids'] ?? null) ? $email['config_ids'] : [];

        return in_array($configId, array_map('intval', $configIds), true);
    }

    /**
     * Per-org cap, per-recipient cap, and duplicate suppression. Increments
     * the caps; the caller sets the dedupe marker only after a successful
     * enqueue.
     */
    private function allowSend(int $emailId, string $orgUuid, string $personUuid, string $action): bool
    {
        if (get_transient($this->dedupeKey($emailId, $personUuid, $action, $orgUuid)) !== false) {
            return false;
        }

        if (!$this->incrementWithinCap($this->orgCapKey($orgUuid), $this->capPerOrg())) {
            return false;
        }

        if (!$this->incrementWithinCap($this->userCapKey($personUuid), $this->capPerUser())) {
            $this->decrement($this->orgCapKey($orgUuid));

            return false;
        }

        return true;
    }

    private function refundSlots(string $orgUuid, string $personUuid): void
    {
        $this->decrement($this->orgCapKey($orgUuid));
        $this->decrement($this->userCapKey($personUuid));
    }

    /**
     * Stored per-site delivery limits with defaults and bounds applied.
     *
     * @return array{per_org: int, per_user: int}
     */
    public static function caps(): array
    {
        $stored = get_option(self::CAPS_OPTION, []);
        $stored = is_array($stored) ? $stored : [];

        // Non-numeric stored values fall back to the defaults, never to the
        // minimum (a corrupted option must not throttle mail to 1/hour).
        $perOrg = self::parseCap($stored['per_org'] ?? null) ?? self::CAP_PER_ORG;
        $perUser = self::parseCap($stored['per_user'] ?? null) ?? self::CAP_PER_USER;

        return [
            'per_org' => self::clamp($perOrg, self::CAP_ORG_MIN, self::CAP_ORG_MAX),
            'per_user' => self::clamp($perUser, self::CAP_USER_MIN, self::CAP_USER_MAX),
        ];
    }

    /**
     * Validate and store the per-site delivery limits.
     *
     * @return array{per_org: int, per_user: int}|\WP_Error
     */
    public static function saveCaps(mixed $perOrg, mixed $perUser): array|\WP_Error
    {
        $org = self::parseCap($perOrg);
        $user = self::parseCap($perUser);

        if ($org === null || $org < self::CAP_ORG_MIN || $org > self::CAP_ORG_MAX) {
            return new \WP_Error(
                'roster_caps_out_of_range',
                sprintf(
                    /* translators: 1: minimum, 2: maximum. */
                    __('Emails per organization per hour must be a whole number from %1$d to %2$d.', 'wicket-acc'),
                    self::CAP_ORG_MIN,
                    self::CAP_ORG_MAX,
                ),
            );
        }

        if ($user === null || $user < self::CAP_USER_MIN || $user > self::CAP_USER_MAX) {
            return new \WP_Error(
                'roster_caps_out_of_range',
                sprintf(
                    /* translators: 1: minimum, 2: maximum. */
                    __('Emails per recipient per hour must be a whole number from %1$d to %2$d.', 'wicket-acc'),
                    self::CAP_USER_MIN,
                    self::CAP_USER_MAX,
                ),
            );
        }

        $caps = ['per_org' => $org, 'per_user' => $user];
        update_option(self::CAPS_OPTION, $caps, false);

        return $caps;
    }

    private static function parseCap(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return $raw;
        }

        if (is_string($raw) && ctype_digit(trim($raw))) {
            return (int) trim($raw);
        }

        return null;
    }

    private static function clamp(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }

    protected function capPerOrg(): int
    {
        $stored = self::caps()['per_org'];
        $filtered = (int) apply_filters('wicket_acc_roster_cap_per_org', $stored);

        return self::clamp($filtered, self::CAP_ORG_MIN, self::CAP_ORG_MAX);
    }

    protected function capPerUser(): int
    {
        $stored = self::caps()['per_user'];
        $filtered = (int) apply_filters('wicket_acc_roster_cap_per_user', $stored);

        return self::clamp($filtered, self::CAP_USER_MIN, self::CAP_USER_MAX);
    }

    private function dedupeKey(int $emailId, string $personUuid, string $action, string $orgUuid): string
    {
        return 'wicket_acc_roster_notify_dedupe_' . md5($emailId . '|' . $personUuid . '|' . $action . '|' . $orgUuid);
    }

    private function sentKey(int $emailId, string $personUuid, string $action, string $orgUuid, string $eventId = ''): string
    {
        return 'wicket_acc_roster_notify_sent_' . md5($emailId . '|' . $personUuid . '|' . $action . '|' . $orgUuid . '|' . $eventId);
    }

    private function orgCapKey(string $orgUuid): string
    {
        return 'wicket_acc_roster_notify_org_' . md5($orgUuid);
    }

    private function userCapKey(string $personUuid): string
    {
        return 'wicket_acc_roster_notify_user_' . md5($personUuid);
    }

    private function incrementWithinCap(string $key, int $cap): bool
    {
        $now = time();
        $stored = get_transient($key);

        if (is_array($stored) && (int) ($stored['window_end'] ?? 0) > $now) {
            $count = (int) ($stored['count'] ?? 0);
            $windowEnd = (int) $stored['window_end'];
        } else {
            $count = 0;
            $windowEnd = $now + self::WINDOW;
        }

        if ($count >= $cap) {
            return false;
        }

        set_transient($key, ['count' => $count + 1, 'window_end' => $windowEnd], max(1, $windowEnd - $now));

        return true;
    }

    private function decrement(string $key): void
    {
        $stored = get_transient($key);

        if (!is_array($stored)) {
            return;
        }

        $stored['count'] = max(0, (int) ($stored['count'] ?? 1) - 1);
        set_transient($key, $stored, max(1, (int) ($stored['window_end'] ?? time()) - time()));
    }

    /**
     * Queue one send. Returns false when the queue refused the job.
     *
     * @param array<string, mixed> $context
     */
    private function enqueue(int $emailId, string $personUuid, string $orgUuid, string $action, array $context, int $delay = 0): bool
    {
        if ($this->queue !== null) {
            ($this->queue)($emailId, $personUuid, $orgUuid, $action, $context);

            return true;
        }

        $args = [$emailId, $personUuid, $orgUuid, $action, $context];

        $useActionScheduler = function_exists('as_enqueue_async_action')
            && (bool) apply_filters('wicket_acc_roster_use_action_scheduler', true);

        if ($useActionScheduler) {
            if ($delay > 0 && function_exists('as_schedule_single_action')) {
                return (int) as_schedule_single_action(time() + $delay, self::SEND_HOOK, $args, 'wicket-acc') > 0;
            }

            return (int) as_enqueue_async_action(self::SEND_HOOK, $args, 'wicket-acc') > 0;
        }

        return (bool) wp_schedule_single_event(time() + $delay, self::SEND_HOOK, $args);
    }

    /**
     * Resolve the tag values at send time.
     *
     * @param array<string, mixed> $context
     * @return array<string, string>
     */
    private function resolveTags(string $personUuid, string $orgUuid, string $action, array $context): array
    {
        if ($this->tagResolver !== null) {
            return ($this->tagResolver)($personUuid, $orgUuid, $action, $context);
        }

        $personAttr = $this->fetchPersonAttributes($personUuid);
        $orgAttr = $this->fetchOrganizationAttributes($orgUuid);

        $given = (string) ($personAttr['given_name'] ?? '');
        $family = (string) ($personAttr['family_name'] ?? '');
        $memberName = trim((string) ($personAttr['full_name'] ?? ''));
        if ($memberName === '') {
            $memberName = trim($given . ' ' . $family);
        }

        $memberEmail = (string) ($personAttr['primary_email_address'] ?? $personAttr['email'] ?? '');
        $orgName = (string) ($orgAttr['legal_name_en'] ?? $orgAttr['name'] ?? '');

        $membershipUuid = isset($context['membership_uuid']) && is_string($context['membership_uuid'])
            ? trim($context['membership_uuid'])
            : '';

        if ($membershipUuid === '') {
            try {
                $membershipUuid = (string) ((new MembershipService())->getOrganizationMembershipUuid($orgUuid) ?? '');
            } catch (\Throwable) {
                $membershipUuid = '';
            }
        }

        $membership = $this->fetchMembershipData($membershipUuid);

        $manager = (string) ($context['manager_name'] ?? '');
        $actionDate = (string) ($context['action_date'] ?? '');
        if ($actionDate === '') {
            $actionDate = $this->formatDate((string) current_time('mysql'));
        }

        return [
            'member_name' => $memberName,
            'member_email' => $memberEmail,
            'org_name' => $orgName,
            'tier' => (string) ($membership['tier'] ?? ''),
            'membership_end_date' => (string) ($membership['end_date'] ?? ''),
            'association_name' => wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES),
            'manager_name' => $manager,
            'action_date' => $actionDate,
        ];
    }

    /**
     * Person attribute array from the MDP. Overridable for tests.
     *
     * @return array<string, mixed>
     */
    protected function fetchPersonAttributes(string $personUuid): array
    {
        try {
            if (function_exists('wicket_get_person_profile')) {
                $profile = wicket_get_person_profile($personUuid);

                if (is_array($profile)) {
                    return is_array($profile['attributes'] ?? null) ? $profile['attributes'] : $profile;
                }
            }

            if (function_exists('wicket_get_person_by_id')) {
                $person = wicket_get_person_by_id($personUuid);

                if (is_object($person)) {
                    return [
                        'full_name' => (string) ($person->full_name ?? ''),
                        'given_name' => (string) ($person->given_name ?? ''),
                        'family_name' => (string) ($person->family_name ?? ''),
                        'primary_email_address' => (string) ($person->primary_email_address ?? ''),
                        'email' => (string) ($person->email ?? ''),
                    ];
                }

                if (is_array($person)) {
                    return is_array($person['attributes'] ?? null) ? $person['attributes'] : $person;
                }
            }
        } catch (\Throwable) {
            // Fall through to empty attributes.
        }

        return [];
    }

    /**
     * Organization attribute array from the MDP (JSON:API envelope). Overridable for tests.
     *
     * @return array<string, mixed>
     */
    protected function fetchOrganizationAttributes(string $orgUuid): array
    {
        try {
            if (function_exists('wicket_get_organization')) {
                $org = wicket_get_organization($orgUuid);

                if (is_array($org)) {
                    if (is_array($org['data']['attributes'] ?? null)) {
                        return $org['data']['attributes'];
                    }

                    if (is_array($org['attributes'] ?? null)) {
                        return $org['attributes'];
                    }

                    return $org;
                }
            }
        } catch (\Throwable) {
            // Fall through to empty attributes.
        }

        return [];
    }

    /**
     * Membership tier and end date for a membership UUID. Overridable for tests.
     *
     * @return array{tier: string, end_date: string}
     */
    protected function fetchMembershipData(string $membershipUuid): array
    {
        if ($membershipUuid === '') {
            return ['tier' => '', 'end_date' => ''];
        }

        try {
            $service = new MembershipService();
            $data = $service->getOrgMembershipData($membershipUuid);

            if (!is_array($data)) {
                return ['tier' => '', 'end_date' => ''];
            }

            $endRaw = (string) ($data['data']['attributes']['ends_at'] ?? '');

            return [
                'tier' => (string) $service->getMembershipTierName($data),
                'end_date' => $endRaw !== '' ? $this->formatDate($endRaw) : '',
            ];
        } catch (\Throwable) {
            return ['tier' => '', 'end_date' => ''];
        }
    }

    private function formatDate(string $value): string
    {
        $ts = strtotime($value);

        if ($ts === false) {
            return $value;
        }

        $format = get_option('date_format') ?: 'Y-m-d';

        // MDP timestamps are UTC; wp_date formats in the site timezone.
        return function_exists('wp_date')
            ? (string) wp_date($format, $ts)
            : (string) gmdate($format, $ts);
    }

    /**
     * Single-pass substitution so a tag value can never expand another tag.
     *
     * @param array<string, string> $tags
     */
    private function substitute(string $text, array $tags, bool $escape): string
    {
        $map = [];

        foreach ($tags as $tag => $value) {
            $value = (string) $value;

            if ($escape) {
                $value = esc_html($value);
            } else {
                // Subject tags: strip tags and line breaks, keep text plain
                // (no entity decode: the WooCommerce heading is HTML).
                $value = wp_strip_all_tags($value, true);
                $value = str_replace(["\r", "\n", "\0"], ' ', $value);
            }

            $map['{{' . $tag . '}}'] = $value;
        }

        return $map === [] ? $text : strtr($text, $map);
    }

    /**
     * Tags permitted in an outgoing notification email body.
     *
     * @return array<string, array<string, bool>>
     */
    private static function emailAllowedHtml(): array
    {
        $attrs = ['class' => true, 'style' => true];

        return [
            'p' => $attrs,
            'br' => [],
            'hr' => [],
            'a' => ['href' => true, 'title' => true, 'target' => true, 'rel' => true] + $attrs,
            'strong' => $attrs,
            'b' => $attrs,
            'em' => $attrs,
            'i' => $attrs,
            'u' => $attrs,
            's' => $attrs,
            'span' => $attrs,
            'div' => $attrs,
            'ul' => $attrs,
            'ol' => $attrs,
            'li' => $attrs,
            'blockquote' => $attrs,
            'code' => $attrs,
            'pre' => $attrs,
            'h1' => $attrs,
            'h2' => $attrs,
            'h3' => $attrs,
            'h4' => $attrs,
            'h5' => $attrs,
            'h6' => $attrs,
            'table' => $attrs,
            'thead' => [],
            'tbody' => [],
            'tr' => [],
            'th' => $attrs,
            'td' => $attrs,
            'img' => ['src' => true, 'alt' => true, 'width' => true, 'height' => true] + $attrs,
        ];
    }

    private function wrapWooCommerce(string $subject, string $body): string
    {
        try {
            if (function_exists('WC') && WC() && method_exists(WC(), 'mailer')) {
                $mailer = WC()->mailer();

                if (is_object($mailer) && method_exists($mailer, 'wrap_message')) {
                    return (string) $mailer->wrap_message($subject, $body);
                }
            }
        } catch (\Throwable) {
            // Fall through to the plain body.
        }

        return $body;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function log(string $level, string $message, array $context = []): void
    {
        if (function_exists('Wicket') && class_exists('\\WicketWP\\Log')) {
            try {
                $logger = \Wicket()->log();

                if (is_object($logger) && method_exists($logger, $level)) {
                    $logger->{$level}($message, ['source' => 'wicket-acc'] + $context);
                }
            } catch (\Throwable) {
                // Logging must never break dispatch or send.
            }
        }
    }
}
