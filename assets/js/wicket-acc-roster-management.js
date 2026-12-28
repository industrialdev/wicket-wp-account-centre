/**
 * ACC Roster Management block runtime (WWID-3033, plan M5 T2).
 *
 * Vanilla JS on wp-api-fetch. Every string comes from the server-rendered
 * config attribute; the script only paints. One instance per block root.
 */
(function () {
	'use strict';

	function fieldValue(member, field, labels, fields) {
		var fieldLabel = (labels && labels[field]) || fields[field] || '';
		var prefix = fieldLabel ? fieldLabel + ': ' : '';

		switch (field) {
			case 'name':
				return member.full_name || [member.first_name, member.last_name].filter(Boolean).join(' ');
			case 'email':
				return member.email || '';
			case 'roles':
				return member.roles && member.roles.length
					? prefix + member.roles.join(', ')
					: '';
			case 'relationship_type':
				return member.relationship_types && member.relationship_types.length
					? prefix + member.relationship_types.join(', ')
					: '';
			default:
				return member[field] ? prefix + String(member[field]) : '';
		}
	}

	function memberInitials(name) {
		var parts = String(name || '').trim().split(/\s+/).filter(Boolean);
		if (!parts.length) {
			return '?';
		}
		if (parts.length === 1) {
			return parts[0].slice(0, 2).toUpperCase();
		}
		return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
	}

	function createIcon(pathD) {
		var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
		svg.setAttribute('width', '13');
		svg.setAttribute('height', '13');
		svg.setAttribute('viewBox', '0 0 24 24');
		svg.setAttribute('fill', 'none');
		svg.setAttribute('stroke', 'currentColor');
		svg.setAttribute('stroke-width', '2.1');
		svg.setAttribute('stroke-linecap', 'round');
		svg.setAttribute('stroke-linejoin', 'round');
		svg.setAttribute('aria-hidden', 'true');
		svg.setAttribute('class', 'wicket-acc-roster__btn-ico');
		var path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
		path.setAttribute('d', pathD);
		svg.appendChild(path);
		return svg;
	}

	function buildCard(member, config, strings, index, actions) {
		var fields = Array.isArray(config.settings.card_fields) ? config.settings.card_fields : [];
		var expandedByDefault = config.settings.card_default_state === 'expanded';
		var fieldLabels = (strings && strings.fields) || {};
		var memberName = member.full_name || [member.first_name, member.last_name].filter(Boolean).join(' ') || member.email || '';
		var card = document.createElement('li');
		card.className = 'wicket-acc-roster__card' + (expandedByDefault ? ' is-expanded' : '');

		var avatar = document.createElement('div');
		avatar.className = 'wicket-acc-roster__avatar';
		avatar.setAttribute('aria-hidden', 'true');
		avatar.textContent = memberInitials(memberName);
		card.appendChild(avatar);

		var main = document.createElement('div');
		main.className = 'wicket-acc-roster__card-main';

		var top = document.createElement('div');
		top.className = 'wicket-acc-roster__card-top';

		var ident = document.createElement('div');
		ident.className = 'wicket-acc-roster__card-ident';

		var nameLine = document.createElement('div');
		nameLine.className = 'wicket-acc-roster__card-name-line';
		var title = document.createElement('strong');
		title.className = 'wicket-acc-roster__card-name';
		title.textContent = memberName;
		nameLine.appendChild(title);
		ident.appendChild(nameLine);

		if (fields.indexOf('relationship_type') !== -1 && member.relationship_types && member.relationship_types.length) {
			var relEl = document.createElement('div');
			relEl.className = 'wicket-acc-roster__card-rel';
			relEl.textContent = member.relationship_types.join(', ');
			ident.appendChild(relEl);
		}

		if (member.status) {
			var statusEl = document.createElement('div');
			statusEl.className = 'wicket-acc-roster__card-status';
			var dot = document.createElement('span');
			dot.className = 'wicket-acc-roster__status-dot';
			dot.setAttribute('aria-hidden', 'true');
			statusEl.appendChild(dot);
			statusEl.appendChild(document.createTextNode(String(member.status)));
			ident.appendChild(statusEl);
		}

		if (fields.indexOf('email') !== -1 && member.email) {
			var emailWrap = document.createElement('div');
			emailWrap.className = 'wicket-acc-roster__card-email';
			var emailLink = document.createElement('a');
			emailLink.href = 'mailto:' + String(member.email);
			emailLink.textContent = String(member.email);
			emailWrap.appendChild(emailLink);
			ident.appendChild(emailWrap);
		}

		top.appendChild(ident);

		if (fields.indexOf('roles') !== -1 && member.roles && member.roles.length) {
			var rolesCol = document.createElement('div');
			rolesCol.className = 'wicket-acc-roster__card-roles';
			var badges = document.createElement('div');
			badges.className = 'wicket-acc-roster__badges';
			member.roles.forEach(function (role) {
				var badge = document.createElement('span');
				badge.className = 'wicket-acc-roster__badge';
				badge.textContent = String(role);
				badges.appendChild(badge);
			});
			rolesCol.appendChild(badges);
			top.appendChild(rolesCol);
		}

		main.appendChild(top);

		var rows = [];
		fields.forEach(function (field) {
			if (field === 'name' || field === 'email') {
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
			toggle.className = 'wicket-acc-roster__card-toggle';
			toggle.setAttribute('aria-expanded', expandedByDefault ? 'true' : 'false');
			toggle.setAttribute('aria-controls', detailsId);
			toggle.setAttribute('aria-label', (expandedByDefault ? strings.hide_details : strings.show_details) + ': ' + memberName);
			var toggleText = document.createElement('span');
			toggleText.textContent = expandedByDefault ? strings.hide_details : strings.show_details;
			var chev = document.createElement('span');
			chev.className = 'wicket-acc-roster__chev';
			chev.setAttribute('aria-hidden', 'true');
			toggle.appendChild(toggleText);
			toggle.appendChild(chev);
			toggle.addEventListener('click', function () {
				var open = details.hidden;
				details.hidden = !open;
				card.classList.toggle('is-expanded', open);
				toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
				toggleText.textContent = open ? strings.hide_details : strings.show_details;
				toggle.setAttribute('aria-label', (open ? strings.hide_details : strings.show_details) + ': ' + memberName);
			});

			main.appendChild(details);
			main.appendChild(toggle);
		}

		card.appendChild(main);

		if (actions) {
			var actionsEl = document.createElement('div');
			actionsEl.className = 'wicket-acc-roster__card-actions';

			if (actions.edit) {
				var editBtn = document.createElement('button');
				editBtn.type = 'button';
				editBtn.className = 'wicket-acc-roster__button wicket-acc-roster__edit-btn';
				editBtn.appendChild(createIcon('M12 20h9M16.5 3.5a2.12 2.12 0 1 1 3 3L7 19l-4 1 1-4Z'));
				var editLabel = document.createElement('span');
				editLabel.textContent = strings.edit_member || 'Edit';
				editBtn.appendChild(editLabel);
				editBtn.setAttribute('aria-label', (strings.edit_member || 'Edit') + ': ' + memberName);
				editBtn.addEventListener('click', function () {
					actions.edit(member);
				});
				actionsEl.appendChild(editBtn);
			}

			if (actions.remove) {
				var removeBtn = document.createElement('button');
				removeBtn.type = 'button';
				removeBtn.className = 'wicket-acc-roster__button wicket-acc-roster__remove-btn';
				removeBtn.appendChild(createIcon('M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6'));
				var removeLabel = document.createElement('span');
				removeLabel.textContent = strings.remove_member || 'Remove';
				removeBtn.appendChild(removeLabel);
				removeBtn.setAttribute('aria-label', (strings.remove_member || 'Remove') + ': ' + memberName);
				removeBtn.addEventListener('click', function () {
					actions.remove(member);
				});
				actionsEl.appendChild(removeBtn);
			}

			if (actionsEl.childNodes.length) {
				card.appendChild(actionsEl);
			}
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
		var confirmationMsg = root.querySelector('[data-roster-confirmation]');
		var live = root.querySelector('.wicket-acc-roster__live');
		var searchForm = root.querySelector('.wicket-acc-roster__search');
		var searchInput = root.querySelector('.wicket-acc-roster__search-input');
		var countEl = root.querySelector('[data-roster-count]');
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

		function setConfirmation(text) {
			if (confirmationMsg) {
				confirmationMsg.textContent = text || '';
				confirmationMsg.hidden = !text;
			}
		}

		function confirmationFor(base, memberName, data) {
			var names = ((data && data.notifications) || []).map(function (n) {
				return n && n.name ? n.name : '';
			}).filter(function (name) {
				return name !== '';
			});
			var text = (base || '').replace('%s', function () {
				return memberName || '';
			});
			if (names.length) {
				text += ' ' + (strings.notifications_sent || '%s').replace('%s', function () {
					return names.join(', ');
				});
			}
			return text;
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
				list.appendChild(buildCard(member, config, strings, index, cardActions));
			});

			var isEmpty = !!states.empty;
			var noResults = !!states.no_results;
			var isMax = !!states.max_assignment;
			var totalCount = typeof paginationData.total === 'number'
				? paginationData.total
				: (data.members || []).length;

			if (countEl) {
				if (isEmpty) {
					countEl.textContent = '';
				} else {
					countEl.textContent = totalCount === 1
						? '1 member'
						: String(totalCount) + ' members';
				}
			}

			if (isEmpty) {
				setMessage(emptyMsg, config.settings.empty_state_message, true);
			} else if (noResults) {
				setMessage(emptyMsg, strings.no_results || '', true);
			} else {
				setMessage(emptyMsg, '', false);
			}
			setMessage(
				maxMsg,
				strings.max_assignment || config.settings.max_assignment_message || '',
				isMax && !isEmpty
			);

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
			setConfirmation('');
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

		var cfg = config.config || {};
		var blockId = config.block_id || '';
		var selectedPersonUuid = '';
		var editingUuid = '';
		var editingRelationship = '';
		var removingUuid = '';
		var removingName = '';

		function baseParams() {
			var option = selector.options[selector.selectedIndex];
			if (!option) {
				return null;
			}

			return {
				config_id: String(config.config_id),
				org_uuid: option.value,
				settings: JSON.stringify(config.settings),
				settings_token: option.getAttribute('data-token') || ''
			};
		}

		function apiCall(method, path, params) {
			if (!window.wp || typeof window.wp.apiFetch !== 'function') {
				return Promise.reject(new Error(strings.action_error || 'Unavailable'));
			}

			if (method === 'GET' || method === 'DELETE') {
				// DELETE rides the query string: proxies and WAFs often strip
				// DELETE bodies.
				var query = new URLSearchParams(params || {});
				return window.wp.apiFetch({ path: path + '?' + query.toString(), method: method });
			}

			return window.wp.apiFetch({ path: path, method: method, data: params || {} });
		}

		function apiError(err) {
			if (err && typeof err.message === 'string' && err.message !== '') {
				return err.message;
			}
			return strings.action_error || '';
		}

		function dialog(id) {
			return document.getElementById(id);
		}

		function modalError(dialogEl, text) {
			var el = dialogEl ? dialogEl.querySelector('[data-roster-modal-error]') : null;
			if (el) {
				el.textContent = text || '';
				el.hidden = !text;
			}
		}

		function closeDialogs() {
			root.querySelectorAll('dialog[open]').forEach(function (d) {
				d.close();
			});
		}

		root.addEventListener('click', function (event) {
			var cancel = event.target.closest('[data-roster-modal-cancel]');
			if (cancel) {
				closeDialogs();
			}
		});

		function openAdd() {
			var dlg = dialog(blockId + '-add');
			if (!dlg) {
				return;
			}
			selectedPersonUuid = '';
			modalError(dlg, '');
			var results = dlg.querySelector('[data-roster-search-results]');
			if (results) {
				results.innerHTML = '';
			}
			dlg.querySelectorAll('input[type="text"], input[type="email"], input[type="search"]').forEach(function (input) {
				input.value = '';
			});
			dlg.querySelectorAll('input[type="checkbox"]').forEach(function (cb) {
				cb.checked = false;
			});
			dlg.querySelectorAll('select').forEach(function (sel) {
				sel.selectedIndex = 0;
			});
			dlg.showModal();
		}

		function bindAddSubmitGuard(button, busyText) {
			if (!button) {
				return null;
			}
			var original = button.textContent;
			return {
				start: function () {
					button.disabled = true;
					button.textContent = busyText || original;
				},
				stop: function () {
					button.disabled = false;
					button.textContent = original;
				}
			};
		}

		var addBtn = root.querySelector('[data-roster-add]');
		if (addBtn) {
			addBtn.addEventListener('click', openAdd);
		}

		var addDlg = dialog(blockId + '-add');
		if (addDlg) {
			['first_name', 'last_name', 'email'].forEach(function (field) {
				var input = addDlg.querySelector('input[name="' + field + '"]');
				if (input) {
					input.addEventListener('input', function () {
						selectedPersonUuid = '';
					});
				}
			});
		}

		var searchTimer = null;
		var searchSeq = 0;
		var modalSearch = root.querySelector('.wicket-acc-roster__modal-search');
		if (modalSearch) {
			modalSearch.addEventListener('input', function () {
				var term = modalSearch.value.trim();
				var dlg = dialog(blockId + '-add');
				var results = dlg ? dlg.querySelector('[data-roster-search-results]') : null;
				if (!results) {
					return;
				}
				window.clearTimeout(searchTimer);
				if (term.length < 2) {
					results.innerHTML = '';
					return;
				}
				searchTimer = window.setTimeout(function () {
					var base = baseParams();
					if (!base) {
						return;
					}
					var seq = ++searchSeq;
					var params = Object.assign({}, base, { q: term });
					apiCall('GET', '/wicket-acc/v1/roster-management/search', params)
						.then(function (data) {
							if (seq !== searchSeq) {
								return;
							}
							results.innerHTML = '';
							var list = (data && data.results) || [];
							if (!list.length) {
								var none = document.createElement('li');
								none.textContent = strings.search_no_results || '';
								results.appendChild(none);
								return;
							}
							list.forEach(function (item) {
								var li = document.createElement('li');
								var btn = document.createElement('button');
								btn.type = 'button';
								btn.className = 'wicket-acc-roster__button wicket-acc-roster__search-result';
								btn.textContent = (item.full_name || '') + (item.email ? ' — ' + item.email : '');
								btn.addEventListener('click', function () {
									selectedPersonUuid = item.person_uuid || '';
									var names = (item.full_name || '').split(' ');
									var first = dlg.querySelector('input[name="first_name"]');
									var last = dlg.querySelector('input[name="last_name"]');
									var email = dlg.querySelector('input[name="email"]');
									if (first) {
										first.value = names.shift() || '';
									}
									if (last) {
										last.value = names.join(' ');
									}
									if (email) {
										email.value = item.email || '';
									}
								});
								li.appendChild(btn);
								results.appendChild(li);
							});
						})
						.catch(function (err) {
							modalError(dlg, apiError(err));
						});
				}, 300);
			});
		}

		var addSubmit = root.querySelector('[data-roster-add-submit]');
		var addSubmitGuard = bindAddSubmitGuard(addSubmit, strings.saving || '');
		if (addSubmit) {
			addSubmit.addEventListener('click', function () {
				var dlg = dialog(blockId + '-add');
				var base = baseParams();
				if (!dlg || !base) {
					return;
				}
				modalError(dlg, '');
				var roles = [];
				dlg.querySelectorAll('input[name="roles[]"]:checked').forEach(function (cb) {
					roles.push(cb.value);
				});
				var payload = Object.assign({}, base, {
					person_uuid: selectedPersonUuid,
					first_name: (dlg.querySelector('input[name="first_name"]') || {}).value || '',
					last_name: (dlg.querySelector('input[name="last_name"]') || {}).value || '',
					email: (dlg.querySelector('input[name="email"]') || {}).value || '',
					roles: roles,
					relationship_type: (dlg.querySelector('select[name="relationship_type"]') || {}).value || '',
					start_date: (dlg.querySelector('input[name="start_date"]') || {}).value || '',
					end_date: (dlg.querySelector('input[name="end_date"]') || {}).value || ''
				});
				var guard = addSubmitGuard;
				guard.start();
				var addName = ((payload.first_name || '') + ' ' + (payload.last_name || '')).trim() || payload.email || '';
				setConfirmation('');
				apiCall('POST', '/wicket-acc/v1/roster-management/members', payload)
					.then(function (data) {
						guard.stop();
						dlg.close();
						load();
						setConfirmation(confirmationFor(strings.added || '%s', addName, data));
					})
					.catch(function (err) {
						guard.stop();
						modalError(dlg, apiError(err));
					});
			});
		}

		function openEdit(member) {
			var dlg = dialog(blockId + '-edit');
			if (!dlg) {
				return;
			}
			editingUuid = member.person_uuid || '';
			modalError(dlg, '');
			var nameEl = dlg.querySelector('[data-roster-edit-member]');
			if (nameEl) {
				nameEl.textContent = member.full_name || member.email || '';
			}
			var normRole = function (r) {
				return String(r || '').trim().toLowerCase().replace(/[\s-]+/g, '_');
			};
			var memberRoles = (member.roles || []).map(normRole);
			dlg.querySelectorAll('input[name="roles[]"]').forEach(function (cb) {
				cb.checked = memberRoles.indexOf(normRole(cb.value)) !== -1;
			});
			var rel = dlg.querySelector('select[name="relationship_type"]');
			editingRelationship = '';
			if (rel) {
				var slug = (member.relationship_slugs && member.relationship_slugs[0]) || '';
				rel.value = slug;
				if (rel.value !== slug) {
					rel.selectedIndex = 0;
				}
				editingRelationship = rel.value || '';
			}
			dlg.showModal();
		}

		var editSubmit = root.querySelector('[data-roster-edit-submit]');
		var editSubmitGuard = bindAddSubmitGuard(editSubmit, strings.saving || '');
		if (editSubmit) {
			editSubmit.addEventListener('click', function () {
				var dlg = dialog(blockId + '-edit');
				var base = baseParams();
				if (!dlg || !base || !editingUuid) {
					return;
				}
				modalError(dlg, '');
				var payload = Object.assign({}, base, { person_uuid: editingUuid });
				var roleBoxes = dlg.querySelectorAll('input[name="roles[]"]');
				if (roleBoxes.length) {
					var roles = [];
					dlg.querySelectorAll('input[name="roles[]"]:checked').forEach(function (cb) {
						roles.push(cb.value);
					});
					payload.roles = roles;
				}
				var rel = dlg.querySelector('select[name="relationship_type"]');
				if (rel && (rel.value || '') !== editingRelationship) {
					payload.relationship_type = rel.value || '';
				}
				setConfirmation('');
				editSubmitGuard.start();
				apiCall('PATCH', '/wicket-acc/v1/roster-management/members/' + encodeURIComponent(editingUuid), payload)
					.then(function () {
						editSubmitGuard.stop();
						dlg.close();
						load();
					})
					.catch(function (err) {
						editSubmitGuard.stop();
						modalError(dlg, apiError(err));
					});
			});
		}

		function openRemove(member) {
			var dlg = dialog(blockId + '-remove');
			if (!dlg) {
				return;
			}
			removingUuid = member.person_uuid || '';
			removingName = member.full_name || member.email || '';
			modalError(dlg, '');
			var nameEl = dlg.querySelector('[data-roster-remove-member]');
			if (nameEl) {
				nameEl.textContent = removingName;
			}
			dlg.showModal();
		}

		var removeSubmit = root.querySelector('[data-roster-remove-submit]');
		var removeSubmitGuard = bindAddSubmitGuard(removeSubmit, strings.saving || '');
		if (removeSubmit) {
			removeSubmit.addEventListener('click', function () {
				var dlg = dialog(blockId + '-remove');
				var base = baseParams();
				if (!dlg || !base || !removingUuid) {
					return;
				}
				modalError(dlg, '');
				var payload = Object.assign({}, base, { person_uuid: removingUuid });
				removeSubmitGuard.start();
				var removeName = removingName || '';
				setConfirmation('');
				apiCall('DELETE', '/wicket-acc/v1/roster-management/members/' + encodeURIComponent(removingUuid), payload)
					.then(function (data) {
						removeSubmitGuard.stop();
						dlg.close();
						load();
						setConfirmation(confirmationFor(strings.removed || '%s', removeName, data));
					})
					.catch(function (err) {
						removeSubmitGuard.stop();
						modalError(dlg, apiError(err));
					});
			});
		}

		var cardActions = {
			edit: cfg.can_edit ? openEdit : null,
			remove: cfg.allow_remove ? openRemove : null
		};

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
