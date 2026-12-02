<?php

/**
 * HyperBlocks template: ACC Manage Employer (wicket-acc/manage-employer).
 *
 * Server-rendered chrome (title, tabs, pagination, feedback, empty states)
 * plus the vanilla-JS runtime that fills cards over REST. The hb_sample
 * branch is the editor's sample-data preview. It MUST return before any
 * MDP access: the editor renders as the author's own person, and the
 * sample toggle exists to show fake data instead of real employers.
 * Renderer context provides $hb_sample; it is never a block attribute.
 *
 * Variables extracted from block attributes (see ManageEmployer\Settings::schema()):
 *
 * @var string $org_name_singular
 * @var string $org_name_plural
 * @var bool   $hb_sample
 */
$singular = $org_name_singular ?? 'Employer';
$plural = $org_name_plural ?? 'Employers';

// The REST routes refuse payloads without a verified token, so this embed is
// what makes the block runtime usable at all. resolve() applies defaults for
// attribute keys Gutenberg never serialized. Sample previews get neither the
// settings nor a token: they never talk to the API.
$me_settings = empty($hb_sample)
    ? WicketAcc\ManageEmployer\Settings::resolve(
        WicketAcc\ManageEmployer\Settings::pick(get_defined_vars())
    )
    : [];
$me_token = empty($hb_sample) ? WicketAcc\ManageEmployer\Settings::sign($me_settings) : '';

// M4 list UI. The instance id and per-render REST nonce drive the vanilla JS
// runtime; settings and token ride every REST call as signed query params.
$me_sfx = (string) wp_unique_id();
$me_id = 'me-' . $me_sfx;
$me_nonce = empty($hb_sample) ? (string) wp_create_nonce('wp_rest') : '';
$me_mode = (string) ($me_settings['relationship_status_filter'] ?? 'all');
WicketAcc\ManageEmployer\Frontend::boot();

// Titles per story 2.1: My {Singular}(s) / My Current {Singular}(s) /
// My Past {Singular}(s).
$me_title = match ($me_mode) {
    /* translators: %s: singular organization label. */
    'active' => sprintf(_x('My Current %s(s)', 'label', 'wicket-acc'), $singular),
    /* translators: %s: singular organization label. */
    'inactive' => sprintf(_x('My Past %s(s)', 'label', 'wicket-acc'), $singular),
    /* translators: %s: singular organization label. */
    default => sprintf(_x('My %s(s)', 'label', 'wicket-acc'), $singular),
};

$me_add_label = _x('Add employer', 'button label', 'wicket-acc');
$me_end_label = _x('End', 'button label', 'wicket-acc');
$me_create_heading = sprintf(
    /* translators: %s: singular organization label. */
    _x("Can't find your %s?", 'message', 'wicket-acc'),
    $singular
);

// Create-org type options: the dedicated create list wins, else the org-type
// allow-list (same fallback the REST layer enforces). One option hides the
// dropdown per story 2.5; zero renders an empty dropdown the required check
// catches.
$me_create_types = !empty($me_settings['create_org_types'])
    ? $me_settings['create_org_types']
    : $me_settings['org_types'];

// Labels live in one config attribute: PHP does the translation, the script
// only paints. The plugin has no JS translation pipeline.
$me_config = [
    'id' => $me_id,
    // Cache keys ride this hash so a user switch in the same tab never
    // paints the previous member's employers. A truncated md5 stays
    // non-identifying while separating sessionStorage entries.
    'user' => substr(md5((string) wicket_current_person_uuid()), 0, 8),
    'singular' => $singular,
    'plural' => $plural,
    'mode' => $me_mode,
    'display_org_type' => !empty($me_settings['display_org_type']),
    'display_org_address' => !empty($me_settings['display_org_address']),
    'org_address_format' => (string) ($me_settings['org_address_format'] ?? 'full'),
    'display_membership_status' => !empty($me_settings['display_membership_status']),
    'display_relationship_dates' => !empty($me_settings['display_relationship_dates']),
    'hide_end_button' => !empty($me_settings['hide_end_button']),
    'enable_primary' => !empty($me_settings['enable_primary']),
    'hide_primary_tag' => !empty($me_settings['hide_primary_tag']),
    'hide_set_primary_button' => !empty($me_settings['hide_set_primary_button']),
    'removal_alert_enabled' => !empty($me_settings['removal_alert_enabled']),
    'disable_create' => !empty($me_settings['disable_create']),
    'labels' => [
        'prev' => _x('Previous', 'button label', 'wicket-acc'),
        'next' => _x('Next', 'button label', 'wicket-acc'),
        /* translators: 1: current page number, 2: total number of pages. */
        'page_of' => _x('Page %1$s of %2$s', 'count label', 'wicket-acc'),
        'primary' => _x('Primary', 'label', 'wicket-acc'),
        'present' => _x('Present', 'label', 'wicket-acc'),
        'dismiss' => _x('Dismiss', 'button label', 'wicket-acc'),
        'add' => $me_add_label,
        'adding' => _x('Adding…', 'message', 'wicket-acc'),
        'added' => _x('Employer added.', 'message', 'wicket-acc'),
        'already' => _x('Already connected.', 'message', 'wicket-acc'),
        /* translators: %s: error details. */
        'added_with_errors' => _x('Added with errors: %s', 'message', 'wicket-acc'),
        'end' => $me_end_label,
        'ending' => _x('Ending…', 'message', 'wicket-acc'),
        /* translators: %1$s: organization name. */
        'ended' => __('%1$s has been removed from your current employers.', 'wicket-acc'),
        'confirm_cancel' => _x('Cancel', 'button label', 'wicket-acc'),
        'end_date_label' => _x('End date', 'label', 'wicket-acc'),
        'set_primary' => _x('Set as Primary', 'button label', 'wicket-acc'),
        'setting_primary' => _x('Updating…', 'message', 'wicket-acc'),
        /* translators: %1$s: organization name. */
        'primary_set' => __('%1$s is now your primary employer.', 'wicket-acc'),
        'primary_set_note' => __('This updates your primary organization in MDP.', 'wicket-acc'),
        'rejoin' => _x('Rejoin', 'button label', 'wicket-acc'),
        'rejoining' => _x('Rejoining…', 'message', 'wicket-acc'),
        /* translators: %1$s: organization name. */
        'rejoined' => __('%1$s was added back to your current employers.', 'wicket-acc'),
        'create_heading' => $me_create_heading,
        'create_name_label' => _x('Organization name', 'label', 'wicket-acc'),
        'create_type_label' => _x('Organization type', 'label', 'wicket-acc'),
        'create_submit' => _x('Create', 'button label', 'wicket-acc'),
        'creating' => _x('Creating…', 'message', 'wicket-acc'),
        /* translators: %1$s: organization name. */
        'created' => __('%1$s has been created and added to your current employers.', 'wicket-acc'),
        /* translators: %1$s: organization name. */
        'duplicate_org' => __('An organization named %1$s already exists, so you were connected to that one.', 'wicket-acc'),
        'name_and_type_required' => __('Please enter both an organization name and type.', 'wicket-acc'),
        'stale_update' => __('Saved. The list below is still updating.', 'wicket-acc'),
        'no_results' => _x('No organizations found.', 'message', 'wicket-acc'),
        /* translators: %1$s: number of results. */
        'results_found' => _x('%1$s results found.', 'count label', 'wicket-acc'),
        'search_failed' => _x('Search failed.', 'message', 'wicket-acc'),
        'load_failed' => __('Your employers could not be loaded.', 'wicket-acc'),
        'session_expired' => __('Session expired. Reload the page.', 'wicket-acc'),
        'request_failed' => _x('Request failed.', 'message', 'wicket-acc'),
        'unknown_employer' => _x('Unknown employer', 'value placeholder', 'wicket-acc'),
        'empty_current' => sprintf(
            /* translators: 1: plural organization label, 2: add button label. */
            __('You have no current %1$s. Use the "%2$s" button above to search for your organization, or create a new record if it doesn\'t exist yet.', 'wicket-acc'),
            $plural,
            $me_add_label
        ),
        'empty_past' => sprintf(
            /* translators: %s: plural organization label. */
            __('You have no past %s on record.', 'wicket-acc'),
            $plural
        ),
    ],
];

?>

<div
	class="wicket-acc-manage-employer"
	data-wicket-acc-manage-employer
	<?php if (empty($hb_sample)) : ?>
		data-wicket-me-id="<?php echo esc_attr($me_id); ?>"
		data-wicket-me-config="<?php echo esc_attr((string) wp_json_encode($me_config)); ?>"
		data-wicket-me-rest="<?php echo esc_url_raw(rest_url('wicket-acc/v1/manage-employer')); ?>"
		data-wicket-me-nonce="<?php echo esc_attr($me_nonce); ?>"
		data-wicket-me-settings="<?php echo esc_attr((string) wp_json_encode($me_settings)); ?>"
		data-wicket-me-token="<?php echo esc_attr($me_token); ?>"
	<?php endif; ?>
>

	<?php if (!empty($hb_sample)) : ?>
		<div class="wicket-acc-manage-employer__sample-note">
			<?php
            printf(
                /* translators: %s: plural organization label. */
                esc_html__('Sample preview — no real %s are shown here.', 'wicket-acc'),
                esc_html($plural)
            );
	    ?>
		</div>
		<div class="wicket-acc-manage-employer__empty">
			<p><?php echo esc_html_x('No employers found.', 'message', 'wicket-acc'); ?></p>
		</div>
	<?php else : ?>

		<h2 class="wicket-acc-me__title"><?php echo esc_html($me_title); ?></h2>

		<div class="wicket-acc-me__feedback" data-me-feedback role="status" aria-live="polite" hidden>
			<span class="wicket-acc-me__feedback-text"></span>
			<button type="button" class="wicket-acc-me__feedback-dismiss" aria-label="<?php echo esc_attr_x('Dismiss', 'accessibility label', 'wicket-acc'); ?>">&times;</button>
		</div>

		<?php if ($me_mode === 'all') : ?>
		<div class="wicket-acc-me__tabs">
			<button type="button" class="wicket-acc-me__tab is-active" data-me-tab="current" aria-pressed="true">
				<?php printf(/* translators: %s: plural organization label. */ esc_html_x('Current %s', 'label', 'wicket-acc'), esc_html($plural)); ?>
				<span class="wicket-acc-me__tab-count" data-me-count="current"></span>
			</button>
			<button type="button" class="wicket-acc-me__tab" data-me-tab="past" aria-pressed="false">
				<?php printf(/* translators: %s: plural organization label. */ esc_html_x('Past %s', 'label', 'wicket-acc'), esc_html($plural)); ?>
				<span class="wicket-acc-me__tab-count" data-me-count="past"></span>
			</button>
		</div>
		<?php endif; ?>

		<ul id="<?php echo esc_attr($me_id); ?>-list" class="wicket-acc-me__cards" aria-busy="true">
			<?php for ($me_sk = 0; $me_sk < 3; $me_sk++) : ?>
			<li class="wicket-acc-me__sk" aria-hidden="true"><span class="wicket-acc-me__sk-line"></span><span class="wicket-acc-me__sk-line wicket-acc-me__sk-line--short"></span></li>
			<?php endfor; ?>
		</ul>

		<nav class="wicket-acc-me__pagination" data-me-pagination hidden>
			<?php get_component('button', ['variant' => 'secondary', 'label' => esc_html_x('Previous', 'button label', 'wicket-acc'), 'classes' => ['wicket-acc-me__page-btn'], 'atts' => ['data-me-page-prev' => true]]); ?>
			<p class="wicket-acc-me__page-status" data-me-page-status aria-live="polite"></p>
			<?php get_component('button', ['variant' => 'secondary', 'label' => esc_html_x('Next', 'button label', 'wicket-acc'), 'classes' => ['wicket-acc-me__page-btn'], 'atts' => ['data-me-page-next' => true]]); ?>
		</nav>

		<?php if ($me_mode !== 'inactive') : ?>
		<?php get_component('modal-trigger', [
		    'modal_id' => $me_id . '-dialog',
		    'label' => $me_add_label,
		    'variant' => 'primary',
		    'classes' => ['wicket-acc-me__trigger'],
		]); ?>

		<?php ob_start(); ?>
		<div class="wicket-acc-me__combobox">
			<label for="<?php echo esc_attr($me_id); ?>-search"><?php echo esc_html_x('Find an organization', 'label', 'wicket-acc'); ?></label>
			<input
				type="text"
				id="<?php echo esc_attr($me_id); ?>-search"
				class="wicket-acc-me__search"
				role="combobox"
				aria-expanded="false"
				aria-haspopup="listbox"
				aria-controls="<?php echo esc_attr($me_id); ?>-results"
				aria-describedby="<?php echo esc_attr($me_id); ?>-add-error"
				aria-autocomplete="list"
				autocomplete="off"
				placeholder="<?php esc_attr_e('Type at least 3 characters', 'wicket-acc'); ?>"
			>
			<ul
				id="<?php echo esc_attr($me_id); ?>-results"
				class="wicket-acc-me__options"
				role="listbox"
				aria-label="<?php echo esc_attr_x('Search results', 'accessibility label', 'wicket-acc'); ?>"
			></ul>
			<p class="wicket-acc-me__results-status" data-me-results-status role="status" aria-live="polite"></p>
			<input
				type="hidden"
				name="org_uuid"
				id="<?php echo esc_attr($me_id); ?>-selected"
				value=""
			>
			<?php
		    // atts-disabled, not the component disabled mode: its pointer-events-none
		    // class survives the JS re-enable.
		    get_component('button', [
		        'variant' => 'primary',
		        'label' => esc_html($me_add_label),
		        'classes' => ['wicket-acc-me__add'],
		        'atts' => ['id' => esc_attr($me_id) . '-add', 'disabled' => true],
		    ]); ?>
		</div>
		<p class="wicket-acc-me__create-error" data-me-add-error id="<?php echo esc_attr($me_id); ?>-add-error" hidden></p>
		<?php if (empty($me_settings['disable_create'])) : ?>
		<div class="wicket-acc-me__create" data-me-create>
			<p class="wicket-acc-me__create-heading"><?php echo esc_html($me_create_heading); ?></p>
			<label for="<?php echo esc_attr($me_id); ?>-create-name"><?php echo esc_html_x('Organization name', 'label', 'wicket-acc'); ?></label>
			<input
				type="text"
				id="<?php echo esc_attr($me_id); ?>-create-name"
				class="wicket-acc-me__create-name"
				aria-describedby="<?php echo esc_attr($me_id); ?>-create-error"
				autocomplete="off"
				maxlength="200"
			>
			<?php if (count($me_create_types) !== 1) : ?>
			<label for="<?php echo esc_attr($me_id); ?>-create-type"><?php echo esc_html_x('Organization type', 'label', 'wicket-acc'); ?></label>
			<select id="<?php echo esc_attr($me_id); ?>-create-type" class="wicket-acc-me__create-type" aria-describedby="<?php echo esc_attr($me_id); ?>-create-error">
				<option value=""><?php echo esc_html_x('Select a type', 'field placeholder', 'wicket-acc'); ?></option>
				<?php foreach ($me_create_types as $me_create_type) : ?>
				<option value="<?php echo esc_attr((string) $me_create_type); ?>"><?php echo esc_html(ucwords(str_replace(['_', '-'], ' ', (string) $me_create_type))); ?></option>
				<?php endforeach; ?>
			</select>
			<?php endif; ?>
			<p class="wicket-acc-me__create-error" data-me-create-error id="<?php echo esc_attr($me_id); ?>-create-error" hidden></p>
			<?php get_component('button', [
		        'variant' => 'primary',
		        'label' => esc_html_x('Create', 'button label', 'wicket-acc'),
		        'classes' => ['wicket-acc-me__create-submit'],
		        'atts' => ['id' => esc_attr($me_id) . '-create-submit'],
		    ]); ?>
		</div>
		<?php endif; ?>
		<?php
	    $me_modal_body = ob_get_clean();

		    get_component('modal', [
		        'id' => $me_id . '-dialog',
		        'title' => _x('Add an employer', 'label', 'wicket-acc'),
		        'body' => $me_modal_body,
		        'width' => 'md',
		        'close_label' => _x('Close', 'button label', 'wicket-acc'),
		        'classes' => ['wicket-acc-me-dialog'],
		        'atts' => ['aria-modal' => 'true'],
		    ]);

		    // End confirmation (story 3.3): JS names the organization at open time
		    // and the body carries the end-date field. Rendered only when the removal
		    // alert is on and the End button can exist; alert off means End applies
		    // immediately.
		    if (empty($me_settings['hide_end_button']) && !empty($me_settings['removal_alert_enabled'])) :
		        ob_start(); ?>
		<div class="wicket-acc-me__confirm-body">
			<p><?php echo esc_html((string) $me_settings['removal_alert_description']); ?></p>
			<label for="<?php echo esc_attr($me_id); ?>-end-date"><?php echo esc_html_x('End date', 'label', 'wicket-acc'); ?></label>
			<input
				type="date"
				id="<?php echo esc_attr($me_id); ?>-end-date"
				class="wicket-acc-me__end-date"
			>
		</div>
		<?php
		        $me_confirm_body = ob_get_clean();

		        ob_start(); ?>
		<div class="wicket-acc-me__confirm-footer">
			<?php get_component('button', [
		        'variant' => 'secondary',
		        'label' => esc_html_x('Cancel', 'button label', 'wicket-acc'),
		        'atts' => ['id' => esc_attr($me_id) . '-confirm-cancel'],
		    ]); ?>
			<?php get_component('button', [
		        'variant' => 'secondary',
		        'label' => esc_html($me_end_label),
		        'classes' => ['wicket-acc-me__confirm-end'],
		        'atts' => ['id' => esc_attr($me_id) . '-confirm-end'],
		    ]); ?>
		</div>
		<?php
		        $me_confirm_footer = ob_get_clean();

		        get_component('modal', [
		            'id' => $me_id . '-confirm',
		            'title' => (string) $me_settings['removal_alert_title'],
		            'body' => $me_confirm_body,
		            'footer' => $me_confirm_footer,
		            'width' => 'md',
		            'close_label' => _x('Close', 'button label', 'wicket-acc'),
		            'classes' => ['wicket-acc-me-dialog', 'wicket-acc-me-dialog--confirm'],
		            'atts' => ['aria-modal' => 'true'],
		        ]);
		    endif;
		    ?>
		<?php endif; ?>
	<?php endif; ?>
</div>
