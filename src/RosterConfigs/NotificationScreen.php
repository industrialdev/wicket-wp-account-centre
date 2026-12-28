<?php

declare(strict_types=1);

namespace WicketAcc\RosterConfigs;

use WP_Error;

// No direct access
defined('ABSPATH') || exit;

/**
 * Wicket Notifications admin screen (WWID-3033, plan M2 T2).
 *
 * List and per-email form under the Wicket Notifications tab of the Roster
 * Management menu. Storage goes through NotificationStore; every write
 * checks manage_options and a nonce. The form carries the trigger, config
 * scoping (archived configs never offered), sender (defaults to the site
 * admin email), subject, rich-text body with the tag panel, template, and
 * the master enable toggle. No email sends until M8.
 *
 * @see atlas://plans/feature-roster-manager-block.md
 */
final class NotificationScreen
{
    public const ACTION_SAVE = 'wicket_acc_roster_notification_save';
    public const ACTION_DELETE = 'wicket_acc_roster_notification_delete';
    public const ACTION_SAVE_CAPS = 'wicket_acc_roster_notification_caps';
    public const NONCE_SAVE = 'wicket_acc_roster_notification_save';
    public const NONCE_CAPS = 'wicket_acc_roster_notification_caps';
    public const NONCE_DELETE_PREFIX = 'wicket_acc_roster_notification_delete_';

    private const NOTICE_TRANSIENT_PREFIX = 'wicket_acc_roster_email_notice_';

    public function __construct(
        private ?NotificationStore $store = null,
        private ?ConfigService $configs = null,
    ) {
    }

    /**
     * Hook the admin-post handlers. Call once at plugin boot.
     */
    public function register(): void
    {
        add_action('admin_post_' . self::ACTION_SAVE, [$this, 'handleSave']);
        add_action('admin_post_' . self::ACTION_DELETE, [$this, 'handleDelete']);
        add_action('admin_post_' . self::ACTION_SAVE_CAPS, [$this, 'handleSaveCaps']);
    }

    public static function deleteNonceAction(int $id): string
    {
        return self::NONCE_DELETE_PREFIX . $id;
    }

    /**
     * List view.
     */
    public function renderList(): void
    {
        $store = $this->store();
        $emails = $store->all();
        $baseUrl = admin_url('admin.php?page=' . AdminMenu::MENU_SLUG . '&tab=notifications');
        $sources = NotificationStore::sources();
        $triggers = NotificationStore::triggers();
        $templates = NotificationStore::templates();
        $configNames = $this->configNameMap();

        $this->renderNotice();
        ?>
        <div class="wp-headrow" style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin:12px 0;">
            <h2><?php esc_html_e('Wicket Notifications', 'wicket-acc'); ?></h2>
            <a class="button button-primary" href="<?php echo esc_url(add_query_arg(['view' => 'form', 'email_id' => 0], $baseUrl)); ?>">
                <?php esc_html_e('Add New Email', 'wicket-acc'); ?>
            </a>
        </div>
        <p class="description">
            <?php esc_html_e('Emails stored here send on roster add and remove events, within the delivery limits below.', 'wicket-acc'); ?>
        </p>
        <table class="widefat striped" style="margin-top:12px;">
            <thead>
                <tr>
                    <th><?php esc_html_e('Name', 'wicket-acc'); ?></th>
                    <th><?php esc_html_e('Source', 'wicket-acc'); ?></th>
                    <th><?php esc_html_e('Trigger', 'wicket-acc'); ?></th>
                    <th><?php esc_html_e('Configurations', 'wicket-acc'); ?></th>
                    <th><?php esc_html_e('Template', 'wicket-acc'); ?></th>
                    <th><?php esc_html_e('Enabled', 'wicket-acc'); ?></th>
                    <th><?php esc_html_e('Actions', 'wicket-acc'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if ($emails === []) : ?>
                    <tr><td colspan="7"><?php esc_html_e('No emails yet.', 'wicket-acc'); ?></td></tr>
                <?php endif; ?>
                <?php foreach ($emails as $email) : ?>
                    <?php
                    $id = (int) $email['id'];
                    $scope = $this->scopeLabel($email, $configNames);
                    ?>
                    <tr>
                        <td><strong><?php echo esc_html((string) $email['name']); ?></strong></td>
                        <td><?php echo esc_html($sources[(string) $email['source']] ?? (string) $email['source']); ?></td>
                        <td><?php echo esc_html($triggers[(string) $email['trigger_type']] ?? (string) $email['trigger_type']); ?></td>
                        <td><?php echo esc_html($scope); ?></td>
                        <td><?php echo esc_html($templates[(string) $email['template']] ?? (string) $email['template']); ?></td>
                        <td><?php echo $email['enabled'] ? esc_html__('Enabled', 'wicket-acc') : esc_html__('Disabled', 'wicket-acc'); ?></td>
                        <td>
                            <a class="button button-small" href="<?php echo esc_url(add_query_arg(['view' => 'form', 'email_id' => $id], $baseUrl)); ?>">
                                <?php esc_html_e('Edit', 'wicket-acc'); ?>
                            </a>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline;"
                                onsubmit="return confirm('<?php echo esc_js(__('Delete this email? This cannot be undone.', 'wicket-acc')); ?>');">
                                <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION_DELETE); ?>" />
                                <input type="hidden" name="email_id" value="<?php echo esc_attr((string) $id); ?>" />
                                <input type="hidden" name="_wpnonce" value="<?php echo esc_attr(wp_create_nonce(self::deleteNonceAction($id))); ?>" />
                                <button type="submit" class="button button-small button-link-delete"><?php esc_html_e('Delete', 'wicket-acc'); ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php $this->renderCapsForm(); ?>
        <?php
    }

    /**
     * Per-site delivery limits form (plan M8, open question 6).
     */
    private function renderCapsForm(): void
    {
        $caps = NotificationDispatcher::caps();
        ?>
        <h2 style="margin-top:24px;"><?php esc_html_e('Delivery limits', 'wicket-acc'); ?></h2>
        <p class="description">
            <?php
            echo esc_html(sprintf(
                /* translators: 1: per-org minimum, 2: per-org maximum, 3: per-recipient minimum, 4: per-recipient maximum. */
                __('Cap queued notification emails per hour. Allowed ranges: %1$d to %2$d per organization, %3$d to %4$d per recipient.', 'wicket-acc'),
                NotificationDispatcher::CAP_ORG_MIN,
                NotificationDispatcher::CAP_ORG_MAX,
                NotificationDispatcher::CAP_USER_MIN,
                NotificationDispatcher::CAP_USER_MAX,
            ));
            ?>
        </p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:8px;">
            <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION_SAVE_CAPS); ?>" />
            <input type="hidden" name="_wpnonce" value="<?php echo esc_attr(wp_create_nonce(self::NONCE_CAPS)); ?>" />
            <label for="wicket-acc-roster-cap-per-org" style="margin-right:12px;">
                <?php esc_html_e('Per organization per hour', 'wicket-acc'); ?>
                <input id="wicket-acc-roster-cap-per-org" type="number" name="per_org" min="<?php echo esc_attr((string) NotificationDispatcher::CAP_ORG_MIN); ?>" max="<?php echo esc_attr((string) NotificationDispatcher::CAP_ORG_MAX); ?>" step="1" required value="<?php echo esc_attr((string) $caps['per_org']); ?>" class="small-text" />
            </label>
            <label for="wicket-acc-roster-cap-per-user" style="margin-right:12px;">
                <?php esc_html_e('Per recipient per hour', 'wicket-acc'); ?>
                <input id="wicket-acc-roster-cap-per-user" type="number" name="per_user" min="<?php echo esc_attr((string) NotificationDispatcher::CAP_USER_MIN); ?>" max="<?php echo esc_attr((string) NotificationDispatcher::CAP_USER_MAX); ?>" step="1" required value="<?php echo esc_attr((string) $caps['per_user']); ?>" class="small-text" />
            </label>
            <button type="submit" class="button"><?php esc_html_e('Save limits', 'wicket-acc'); ?></button>
        </form>
        <?php
    }

    /**
     * Form view.
     */
    public function renderForm(int $emailId): void
    {
        $store = $this->store();
        $email = $emailId > 0 ? $store->get($emailId) : null;

        if ($emailId > 0 && $email === null) {
            echo '<p>' . esc_html__('Email not found.', 'wicket-acc') . '</p>';

            return;
        }

        $notice = $this->pullNotice();
        $isNew = $email === null;
        $baseUrl = admin_url('admin.php?page=' . AdminMenu::MENU_SLUG . '&tab=notifications');
        $values = [
            'name' => (string) ($email['name'] ?? ''),
            'trigger_type' => (string) ($email['trigger_type'] ?? NotificationStore::TRIGGER_ADDED),
            'sender' => (string) ($email['sender'] ?? $store->defaultSender()),
            'subject' => (string) ($email['subject'] ?? ''),
            'body' => (string) ($email['body'] ?? ''),
            'template' => (string) ($email['template'] ?? NotificationStore::TEMPLATE_PLAIN),
            'enabled' => (bool) ($email['enabled'] ?? false),
            'scope_all' => (bool) ($email['scope_all'] ?? false),
            'config_ids' => is_array($email['config_ids'] ?? null) ? $email['config_ids'] : [],
        ];

        // A failed save flashes the submitted values so nothing typed is lost.
        $flashed = is_array($notice['form'] ?? null) ? $notice['form'] : null;

        if ($flashed !== null) {
            foreach (['name', 'trigger_type', 'sender', 'subject', 'body', 'template'] as $field) {
                if (isset($flashed[$field]) && is_string($flashed[$field])) {
                    $values[$field] = $field === 'body' ? wp_kses_post($flashed[$field]) : $flashed[$field];
                }
            }
            $values['enabled'] = !empty($flashed['enabled']);
            $values['scope_all'] = !empty($flashed['scope_all']);
            $values['config_ids'] = is_array($flashed['config_ids'] ?? null)
                ? array_map('intval', array_filter($flashed['config_ids'], 'is_numeric'))
                : [];
        }

        $selectableConfigs = $this->selectableConfigs();
        $templates = NotificationStore::selectableTemplates();

        if (!array_key_exists($values['template'], $templates)) {
            $templates[$values['template']] = NotificationStore::templates()[$values['template']] ?? $values['template'];
        }

        $this->renderNotice($notice);
        ?>
        <p>
            <a href="<?php echo esc_url($baseUrl); ?>">&larr; <?php esc_html_e('Back to Wicket Notifications', 'wicket-acc'); ?></a>
        </p>
        <h2>
            <?php
            echo $isNew
                ? esc_html__('Add New Email', 'wicket-acc')
                /* translators: %s: email name. */
                : esc_html(sprintf(__('Edit Email: %s', 'wicket-acc'), (string) $email['name']));
            ?>
        </h2>
        <?php if (!$isNew && !$values['scope_all'] && ($store->hasStaleScope($emailId) || $values['config_ids'] === [])) : ?>
            <div class="notice notice-warning"><p>
                <?php esc_html_e('This email is scoped to a configuration that is archived or gone. Choose a replacement configuration before saving.', 'wicket-acc'); ?>
            </p></div>
        <?php endif; ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION_SAVE); ?>" />
            <input type="hidden" name="email_id" value="<?php echo esc_attr((string) ($email['id'] ?? 0)); ?>" />
            <?php wp_nonce_field(self::NONCE_SAVE); ?>

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="wicket-email-name"><?php esc_html_e('Name', 'wicket-acc'); ?></label></th>
                    <td><input type="text" class="regular-text" id="wicket-email-name" name="name" maxlength="191" required value="<?php echo esc_attr($values['name']); ?>" /></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Source', 'wicket-acc'); ?></th>
                    <td><code><?php echo esc_html__('Roster Manager', 'wicket-acc'); ?></code></td>
                </tr>
                <tr>
                    <th scope="row"><label for="wicket-email-trigger"><?php esc_html_e('Trigger', 'wicket-acc'); ?></label></th>
                    <td>
                        <select id="wicket-email-trigger" name="trigger_type">
                            <?php foreach (NotificationStore::triggers() as $trigger => $label) : ?>
                                <option value="<?php echo esc_attr($trigger); ?>" <?php selected($values['trigger_type'], $trigger); ?>>
                                    <?php echo esc_html($label); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="wicket-email-configs"><?php esc_html_e('Configurations', 'wicket-acc'); ?></label></th>
                    <td>
                        <label style="display:block;margin-bottom:6px;">
                            <input type="hidden" name="scope_all" value="0" />
                            <input type="checkbox" id="wicket-email-scope-all" name="scope_all" value="1" <?php checked($values['scope_all'], true); ?> />
                            <?php esc_html_e('All configurations', 'wicket-acc'); ?>
                        </label>
                        <select id="wicket-email-configs" name="config_ids[]" multiple size="5" style="min-width:280px;">
                            <?php foreach ($selectableConfigs as $config) : ?>
                                <option value="<?php echo esc_attr((string) $config['id']); ?>" <?php echo in_array((int) $config['id'], $values['config_ids'], true) ? 'selected' : ''; ?>>
                                    <?php echo esc_html((string) $config['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description"><?php esc_html_e('Pick one or more configurations, or tick All configurations. Archived configurations are never listed.', 'wicket-acc'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="wicket-email-sender"><?php esc_html_e('Sender', 'wicket-acc'); ?></label></th>
                    <td>
                        <input type="email" class="regular-text" id="wicket-email-sender" name="sender" maxlength="191" value="<?php echo esc_attr($values['sender']); ?>" />
                        <p class="description"><?php esc_html_e('Defaults to the site admin email.', 'wicket-acc'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="wicket-email-subject"><?php esc_html_e('Subject', 'wicket-acc'); ?></label></th>
                    <td><input type="text" class="large-text" id="wicket-email-subject" name="subject" maxlength="255" value="<?php echo esc_attr($values['subject']); ?>" /></td>
                </tr>
                <tr>
                    <th scope="row"><label for="wicket-email-body"><?php esc_html_e('Body', 'wicket-acc'); ?></label></th>
                    <td>
                        <div class="wicket-email-tags" style="margin-bottom:8px;">
                            <span style="margin-right:6px;font-weight:600;"><?php esc_html_e('Insert tag:', 'wicket-acc'); ?></span>
                            <?php foreach (NotificationStore::tagLabels() as $tag => $label) : ?>
                                <button type="button" class="button button-small wicket-email-tag" data-tag="<?php echo esc_attr('{{' . $tag . '}}'); ?>">
                                    <?php echo esc_html($label); ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                        <?php
                        if (function_exists('wp_editor')) {
                            wp_editor($values['body'], 'wicket-email-body', [
                                'textarea_name' => 'body',
                                'textarea_rows' => 10,
                                'media_buttons' => false,
                                'teeny' => true,
                            ]);
                        } else {
                            printf(
                                '<textarea class="large-text" rows="8" id="wicket-email-body" name="body">%s</textarea>',
                                esc_textarea($values['body']),
                            );
                        }
                        ?>
                        <p class="description"><?php esc_html_e('Tags resolve at send time. HTML is filtered to safe markup on save.', 'wicket-acc'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="wicket-email-template"><?php esc_html_e('Template', 'wicket-acc'); ?></label></th>
                    <td>
                        <select id="wicket-email-template" name="template">
                            <?php foreach ($templates as $template => $label) : ?>
                                <option value="<?php echo esc_attr($template); ?>" <?php selected($values['template'], $template); ?>>
                                    <?php echo esc_html($label); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="wicket-email-enabled"><?php esc_html_e('Master toggle', 'wicket-acc'); ?></label></th>
                    <td>
                        <input type="hidden" name="enabled" value="0" />
                        <label>
                            <input type="checkbox" id="wicket-email-enabled" name="enabled" value="1" <?php checked($values['enabled'], true); ?> />
                            <?php esc_html_e('Enabled', 'wicket-acc'); ?>
                        </label>
                    </td>
                </tr>
            </table>

            <p class="submit">
                <button type="submit" class="button button-primary"><?php esc_html_e('Save email', 'wicket-acc'); ?></button>
                <a class="button" href="<?php echo esc_url($baseUrl); ?>"><?php esc_html_e('Cancel', 'wicket-acc'); ?></a>
            </p>
        </form>
        <script>
        (function () {
            function insertTag(tag) {
                var editor = window.tinymce && window.tinymce.get('wicket-email-body');
                if (editor && !editor.isHidden()) {
                    editor.execCommand('mceInsertContent', false, tag);
                    editor.focus();
                    return;
                }
                var body = document.getElementById('wicket-email-body');
                if (!body) { return; }
                var start = body.selectionStart || 0;
                var end = body.selectionEnd || 0;
                body.value = body.value.slice(0, start) + tag + body.value.slice(end);
                body.focus();
                body.selectionStart = body.selectionEnd = start + tag.length;
            }
            document.querySelectorAll('.wicket-email-tag').forEach(function (btn) {
                btn.addEventListener('click', function () { insertTag(btn.getAttribute('data-tag') || ''); });
            });
            var scopeAll = document.getElementById('wicket-email-scope-all');
            var scopeSelect = document.getElementById('wicket-email-configs');
            function syncScope() {
                if (!scopeAll || !scopeSelect) { return; }
                scopeSelect.disabled = scopeAll.checked;
            }
            if (scopeAll) { scopeAll.addEventListener('change', syncScope); syncScope(); }
        })();
        </script>
        <?php
    }

    public function handleSave(): void
    {
        $this->guardPost();
        check_admin_referer(self::NONCE_SAVE);

        $emailId = self::parseId($_POST['email_id'] ?? null);
        $raw = [
            'name' => isset($_POST['name']) && is_string($_POST['name']) ? wp_unslash($_POST['name']) : '',
            'trigger_type' => isset($_POST['trigger_type']) && is_string($_POST['trigger_type']) ? wp_unslash($_POST['trigger_type']) : '',
            'sender' => isset($_POST['sender']) && is_string($_POST['sender']) ? wp_unslash($_POST['sender']) : '',
            'subject' => isset($_POST['subject']) && is_string($_POST['subject']) ? wp_unslash($_POST['subject']) : '',
            'body' => isset($_POST['body']) && is_string($_POST['body']) ? wp_unslash($_POST['body']) : '',
            'template' => isset($_POST['template']) && is_string($_POST['template']) ? wp_unslash($_POST['template']) : NotificationStore::TEMPLATE_PLAIN,
            'enabled' => isset($_POST['enabled']) && is_scalar($_POST['enabled']) ? (int) $_POST['enabled'] : 0,
            'scope_all' => isset($_POST['scope_all']) && is_scalar($_POST['scope_all']) ? (int) $_POST['scope_all'] : 0,
            'config_ids' => isset($_POST['config_ids']) && is_array($_POST['config_ids']) ? wp_unslash($_POST['config_ids']) : [],
        ];

        $result = $this->processSave($emailId, $raw);

        if ($result instanceof WP_Error) {
            $this->setNotice('error', $result->get_error_message(), $raw);
            $this->redirectTo(['tab' => 'notifications', 'view' => 'form', 'email_id' => $emailId]);

            return;
        }

        $this->setNotice('success', __('Email saved.', 'wicket-acc'));
        $this->redirectTo(['tab' => 'notifications', 'view' => 'form', 'email_id' => $result['id']]);
    }

    public function handleSaveCaps(): void
    {
        $this->guardPost();
        check_admin_referer(self::NONCE_CAPS);

        $perOrg = isset($_POST['per_org']) && is_string($_POST['per_org']) ? sanitize_text_field(wp_unslash($_POST['per_org'])) : '';
        $perUser = isset($_POST['per_user']) && is_string($_POST['per_user']) ? sanitize_text_field(wp_unslash($_POST['per_user'])) : '';

        $result = $this->processSaveCaps($perOrg, $perUser);

        if ($result instanceof WP_Error) {
            $this->setNotice('error', $result->get_error_message());
        } else {
            $this->setNotice('success', __('Delivery limits saved.', 'wicket-acc'));
        }

        $this->redirectTo(['tab' => 'notifications']);
    }

    /**
     * @return array{per_org: int, per_user: int}|WP_Error
     */
    public function processSaveCaps(mixed $perOrg, mixed $perUser): array|WP_Error
    {
        return NotificationDispatcher::saveCaps($perOrg, $perUser);
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>|WP_Error
     */
    public function processSave(int $emailId, array $raw): array|WP_Error
    {
        return $this->store()->save($raw, $emailId);
    }

    public function handleDelete(): void
    {
        $this->guardPost();

        $emailId = self::parseId($_POST['email_id'] ?? null);
        check_admin_referer(self::deleteNonceAction($emailId));

        $result = $this->processDelete($emailId);

        if ($result instanceof WP_Error) {
            $this->setNotice('error', $result->get_error_message());
        } else {
            $this->setNotice('success', __('Email deleted.', 'wicket-acc'));
        }

        $this->redirectTo(['tab' => 'notifications']);
    }

    public function processDelete(int $emailId): true|WP_Error
    {
        $result = $this->store()->delete($emailId);

        return $result instanceof WP_Error ? $result : true;
    }

    /**
     * Parse a positive integer id from request input; arrays and junk yield 0.
     */
    public static function parseId(mixed $raw): int
    {
        if (is_int($raw)) {
            return $raw > 0 ? $raw : 0;
        }

        if (is_string($raw) && ctype_digit(trim($raw))) {
            return (int) trim($raw);
        }

        return 0;
    }

    /**
     * Configs selectable for scoping: every config except archived ones.
     *
     * @return array<int, array<string, mixed>>
     */
    private function selectableConfigs(): array
    {
        $service = $this->configs ?? new ConfigService();

        return array_values(array_filter(
            $service->all(),
            static fn (array $config): bool => $config['status'] !== ConfigService::STATUS_ARCHIVED,
        ));
    }

    /**
     * One query for every config name, used by the list's scope column.
     *
     * @return array<int, string>
     */
    private function configNameMap(): array
    {
        $service = $this->configs ?? new ConfigService();
        $map = [];

        foreach ($service->all() as $config) {
            $map[(int) $config['id']] = (string) $config['name'];
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $email
     * @param array<int, string>   $configNames
     */
    private function scopeLabel(array $email, array $configNames): string
    {
        if (!empty($email['scope_all'])) {
            return __('All configurations', 'wicket-acc');
        }

        $configIds = is_array($email['config_ids'] ?? null) ? $email['config_ids'] : [];

        if ($configIds === []) {
            return __('None', 'wicket-acc');
        }

        $names = [];

        foreach ($configIds as $configId) {
            $names[] = $configNames[(int) $configId] ?? '#' . (int) $configId;
        }

        return implode(', ', $names);
    }

    private function guardPost(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die(esc_html__('This action requires POST.', 'wicket-acc'), '', ['response' => 405]);
        }

        if (!current_user_can(AdminMenu::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to manage Wicket Notifications.', 'wicket-acc'), '', ['response' => 403]);
        }
    }

    /**
     * @param array<string, mixed>|null $form Submitted values to flash back into the form.
     */
    private function setNotice(string $type, string $message, ?array $form = null): void
    {
        set_transient(
            self::NOTICE_TRANSIENT_PREFIX . get_current_user_id(),
            ['type' => $type, 'message' => $message, 'form' => $form],
            5 * MINUTE_IN_SECONDS,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function pullNotice(): ?array
    {
        $key = self::NOTICE_TRANSIENT_PREFIX . get_current_user_id();
        $notice = get_transient($key);

        if (!is_array($notice)) {
            return null;
        }

        delete_transient($key);

        return $notice;
    }

    /**
     * @param array<string, mixed>|null $notice
     */
    private function renderNotice(?array $notice = null): void
    {
        $notice ??= $this->pullNotice();

        if (!is_array($notice)) {
            return;
        }

        $type = in_array($notice['type'] ?? '', ['success', 'warning', 'error'], true) ? (string) $notice['type'] : 'info';

        printf(
            '<div class="notice notice-%s"><p>%s</p></div>',
            esc_attr($type),
            esc_html((string) ($notice['message'] ?? '')),
        );
    }

    /**
     * @param array<string, mixed> $args
     */
    private function redirectTo(array $args): void
    {
        wp_safe_redirect(add_query_arg(array_merge(['page' => AdminMenu::MENU_SLUG], $args), admin_url('admin.php')));
        exit;
    }

    private function store(): NotificationStore
    {
        return $this->store ??= new NotificationStore();
    }
}
