/**
 * ACC Roster Management block runtime (WWID-3033, plan M5 T2).
 *
 * Vanilla JS on wp-api-fetch. Every string comes from the server-rendered
 * config attribute; the script only paints. One instance per block root.
 */
(function () {
	'use strict';

	function fieldValue(member, field, labels, fields) {
		var prefix = fields[field] ? fields[field] + ': ' : '';

		switch (field) {
			case 'name':
				return member.full_name || [member.first_name, member.last_name].filter(Boolean).join(' ');
			case 'email':
				return member.email || '';
			case 'roles':
				return member.roles && member.roles.length ? prefix + member.roles.join(', ') : '';
			case 'relationship_type':
				return member.relationship_types && member.relationship_types.length
					? prefix + member.relationship_types.join(', ')
					: '';
			default:
				return member[field] ? prefix + String(member[field]) : '';
		}
	}

	function buildCard(member, config, strings, index) {
		var fields = Array.isArray(config.settings.card_fields) ? config.settings.card_fields : [];
		var expandedByDefault = config.settings.card_default_state === 'expanded';
		var fieldLabels = (strings && strings.fields) || {};
		var memberName = member.full_name || [member.first_name, member.last_name].filter(Boolean).join(' ') || member.email || '';
		var card = document.createElement('li');
		card.className = 'wicket-acc-roster__card';

		var title = document.createElement('strong');
		title.className = 'wicket-acc-roster__card-name';
		title.textContent = memberName;
		card.appendChild(title);

		var rows = [];
		fields.forEach(function (field) {
			if (field === 'name') {
				return;
			}
			var value = fieldValue(member, field, config.labels || {}, fieldLabels);
			if (!value) {
				return;
			}
			var row = document.createElement('div');
			row.className = 'wicket-acc-roster__card-field';
			row.textContent = value;
			rows.push(row);
		});

		if (rows.length) {
			var detailsId = 'wicket-roster-card-' + index + '-' + Math.random().toString(36).slice(2, 8);
			var details = document.createElement('div');
			details.className = 'wicket-acc-roster__card-details';
			details.id = detailsId;
			details.hidden = !expandedByDefault;
			rows.forEach(function (row) {
				details.appendChild(row);
			});

			var toggle = document.createElement('button');
			toggle.type = 'button';
			toggle.className = 'wicket-acc-roster__button wicket-acc-roster__card-toggle';
			toggle.setAttribute('aria-expanded', expandedByDefault ? 'true' : 'false');
			toggle.setAttribute('aria-controls', detailsId);
			toggle.setAttribute('aria-label', (expandedByDefault ? strings.hide_details : strings.show_details) + ': ' + memberName);
			toggle.textContent = expandedByDefault ? strings.hide_details : strings.show_details;
			toggle.addEventListener('click', function () {
				var open = details.hidden;
				details.hidden = !open;
				toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
				toggle.textContent = open ? strings.hide_details : strings.show_details;
				toggle.setAttribute('aria-label', (open ? strings.hide_details : strings.show_details) + ': ' + memberName);
			});

			card.appendChild(toggle);
			card.appendChild(details);
		}

		return card;
	}

	function init(root) {
		var config = {};
		try {
			config = JSON.parse(root.getAttribute('data-roster-config') || '{}');
		} catch (e) {
			return;
		}
		if (!config.config_id || !config.settings) {
			return;
		}

		var strings = config.strings || {};
		var selector = root.querySelector('.wicket-acc-roster__org-select');
		var list = root.querySelector('[data-roster-list]');
		var emptyMsg = root.querySelector('.wicket-acc-roster__empty');
		var maxMsg = root.querySelector('.wicket-acc-roster__max');
		var errorMsg = root.querySelector('[data-roster-error]');
		var live = root.querySelector('.wicket-acc-roster__live');
		var searchForm = root.querySelector('.wicket-acc-roster__search');
		var searchInput = root.querySelector('.wicket-acc-roster__search-input');
		var pagination = root.querySelector('[data-roster-pagination]');
		var prevBtn = root.querySelector('[data-roster-prev]');
		var nextBtn = root.querySelector('[data-roster-next]');
		var pageStatus = root.querySelector('[data-roster-page-status]');
		var state = { page: 1, q: '', totalPages: 1, seq: 0 };

		if (!selector || !list) {
			return;
		}

		function announce(text) {
			if (live) {
				live.textContent = text || '';
			}
		}

		function setMessage(el, text, show) {
			if (!el) {
				return;
			}
			var span = el.querySelector('[data-roster-message-text]');
			if (span) {
				span.textContent = text || '';
			} else {
				el.textContent = text || '';
			}
			el.hidden = !show;
		}

		function setError(text) {
			if (errorMsg) {
				errorMsg.textContent = text || '';
				errorMsg.hidden = !text;
			}
		}

		function setBusy(busy) {
			if (busy) {
				list.setAttribute('aria-busy', 'true');
			} else {
				list.removeAttribute('aria-busy');
			}
		}

		function load() {
			var option = selector.options[selector.selectedIndex];
			if (!option) {
				return;
			}

			var seq = ++state.seq;
			var requestedPage = state.page;
			setBusy(true);
			setError('');
			announce(strings.loading || '');

			var params = new URLSearchParams({
				config_id: String(config.config_id),
				org_uuid: option.value,
				settings: JSON.stringify(config.settings),
				settings_token: option.getAttribute('data-token') || '',
				page: String(requestedPage),
				q: state.q
			});

			if (!window.wp || typeof window.wp.apiFetch !== 'function') {
				setBusy(false);
				setError(strings.load_error || '');
				return;
			}

			window.wp.apiFetch({ path: '/wicket-acc/v1/roster-management/state?' + params.toString() })
				.then(function (data) {
					if (seq !== state.seq) {
						return;
					}
					setBusy(false);
					render(data);
				})
				.catch(function () {
					if (seq !== state.seq) {
						return;
					}
					setBusy(false);
					state.page = requestedPage;
					list.innerHTML = '';
					setMessage(emptyMsg, '', false);
					setMessage(maxMsg, '', false);
					if (pagination) {
						pagination.hidden = true;
					}
					setError(strings.load_error || '');
					announce(strings.load_error || '');
				});
		}

		function render(data) {
			var paginationData = data.pagination || { page: 1, total_pages: 1, total: 0 };
			var states = data.states || {};

			// Keep local state in sync with the server's effective values.
			state.page = paginationData.page || 1;
			state.totalPages = Math.max(1, paginationData.total_pages || 1);
			state.q = typeof data.query === 'string' ? data.query : state.q;
			if (searchInput && state.q === '') {
				searchInput.value = '';
			}

			list.innerHTML = '';
			(data.members || []).forEach(function (member, index) {
				list.appendChild(buildCard(member, config, strings, index));
			});

			var isEmpty = !!states.empty;
			var noResults = !!states.no_results;
			var isMax = !!states.max_assignment;

			if (isEmpty) {
				setMessage(emptyMsg, config.settings.empty_state_message, true);
			} else if (noResults) {
				setMessage(emptyMsg, strings.no_results || '', true);
			} else {
				setMessage(emptyMsg, '', false);
			}
			setMessage(maxMsg, '', isMax && !isEmpty);

			if (searchForm) {
				searchForm.hidden = isEmpty && state.q === '';
			}

			if (pagination) {
				pagination.hidden = isEmpty || state.totalPages <= 1;
				if (prevBtn) {
					prevBtn.disabled = state.page <= 1;
				}
				if (nextBtn) {
					nextBtn.disabled = state.page >= state.totalPages;
				}
				if (pageStatus) {
					pageStatus.textContent = (strings.page_status || '')
						.replace('%1$d', String(state.page))
						.replace('%2$d', String(state.totalPages));
				}
			}

			if (isEmpty) {
				announce(config.settings.empty_state_message || '');
			} else if (noResults) {
				announce(strings.no_results || '');
			} else {
				announce((strings.updated || '').replace('%d', String(paginationData.total || 0)));
			}
		}

		selector.addEventListener('change', function () {
			state.page = 1;
			state.q = '';
			if (searchInput) {
				searchInput.value = '';
			}
			load();
		});

		if (searchForm) {
			searchForm.addEventListener('submit', function (event) {
				event.preventDefault();
				var q = searchInput ? searchInput.value.trim() : '';
				state.q = q.length < 2 ? '' : q;
				state.page = 1;
				load();
			});
		}

		if (prevBtn) {
			prevBtn.addEventListener('click', function () {
				if (state.page > 1) {
					state.page -= 1;
					load();
				}
			});
		}

		if (nextBtn) {
			nextBtn.addEventListener('click', function () {
				if (state.page < state.totalPages) {
					state.page += 1;
					load();
				}
			});
		}

		load();
	}

	function start() {
		document.querySelectorAll('.wicket-acc-roster-management').forEach(init);
	}

	if (window.wp && typeof window.wp.domReady === 'function') {
		window.wp.domReady(start);
	} else if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', start);
	} else {
		start();
	}
})();
