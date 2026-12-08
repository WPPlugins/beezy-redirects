/* Beezy Redirects screen. */
(function () {
	'use strict';
	var D = document;
	var __ = wp.i18n.__, sprintf = wp.i18n.sprintf, _n = wp.i18n._n;
	var hooks = wp.hooks;
	var NS = '/beezy-redirects/v1';
	var DOMAIN = 'beezy-redirects';
	var app = D.getElementById('beezy-redirects-app');
	if (!app) { return; }

	var state = null, route = 'overview', draft = null, saved = '';
	var list = { search: '', status: '', type: '', orderby: 'newest', page: 1, rows: null, total: 0, selected: {} };
	var errs = { group: 'visitors', search: '', orderby: 'hits', page: 1, rows: null, total: 0, open: {} };
	var editing = null; // null | {} new | rule
	var testResult = null;

	/* ---------- helpers ---------- */

	function h(tag, attrs, kids) {
		var n = D.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			var v = attrs[k];
			if (v === null || v === undefined || v === false) { return; }
			if (k === 'text') { n.textContent = v; } else if (k === 'html') { n.innerHTML = v; } else if (k.indexOf('on') === 0 && typeof v === 'function') { n.addEventListener(k.slice(2), v); } else if (k === 'value') { n.value = v; } else if (k === 'checked') { n.checked = !!v; } else { n.setAttribute(k, v === true ? '' : v); }
		});
		[].concat(kids || []).forEach(function (c) { if (c === null || c === undefined || c === false) { return; } n.appendChild(typeof c === 'string' ? D.createTextNode(c) : c); });
		return n;
	}
	function api(path, data, method) { return wp.apiFetch(data === undefined ? { path: NS + path } : { path: NS + path, method: method || 'POST', data: data }); }
	function q(params) { return '?' + Object.keys(params).filter(function (k) { return params[k] !== '' && params[k] !== null && params[k] !== undefined; }).map(function (k) { return encodeURIComponent(k) + '=' + encodeURIComponent(params[k]); }).join('&'); }
	function errMsg(e) { return (e && e.message) ? e.message : __('Something went wrong. Reload the page and try again.', DOMAIN); }
	function card(title, sub, kids, cls) { return h('section', { class: 'bzr-card' + (cls ? ' ' + cls : '') }, [title ? h('h3', { text: title }) : null, sub ? h('p', { class: 'sub', text: sub }) : null].concat(kids || [])); }
	function btn(label, fn, cls, attrs) { var b = h('button', Object.assign({ type: 'button', class: 'bzr-btn ' + (cls || '') }, attrs || {}), [label]); b.addEventListener('click', fn); return b; }
	function num(n) { return Number(n || 0).toLocaleString(); }
	function when(mysql) {
		if (!mysql) { return __('never', DOMAIN); }
		var ts = Date.parse(mysql.replace(' ', 'T') + 'Z') / 1000;
		var diff = Math.round(Date.now() / 1000 - ts);
		if (diff < 60) { return __('just now', DOMAIN); }
		if (diff < 3600) { return sprintf(_n('%d minute ago', '%d minutes ago', Math.round(diff / 60), DOMAIN), Math.round(diff / 60)); }
		if (diff < 86400) { return sprintf(_n('%d hour ago', '%d hours ago', Math.round(diff / 3600), DOMAIN), Math.round(diff / 3600)); }
		if (diff < 86400 * 30) { return sprintf(_n('%d day ago', '%d days ago', Math.round(diff / 86400), DOMAIN), Math.round(diff / 86400)); }
		return new Date(ts * 1000).toLocaleDateString();
	}
	function short(url) {
		if (!url) { return ''; }
		var home = state ? state.home.replace(/\/$/, '') : '';
		return home && url.indexOf(home) === 0 ? (url.slice(home.length) || '/') : url;
	}
	function host(url) { try { return new URL(url).host; } catch (e) { return url; } }
	var toastEl, toastT;
	function toast(msg, bad) {
		if (!toastEl) { toastEl = h('div', { class: 'bzr-toast', role: 'status', 'aria-live': 'polite' }); D.body.appendChild(toastEl); }
		toastEl.textContent = msg;
		toastEl.className = 'bzr-toast is-on' + (bad ? ' is-bad' : '');
		clearTimeout(toastT);
		toastT = setTimeout(function () { toastEl.className = 'bzr-toast' + (bad ? ' is-bad' : ''); }, 4000);
	}
	function ask(title, text, okLabel, danger) {
		return new Promise(function (resolve) {
			var dlg = h('dialog', { class: 'bzr-dialog', 'aria-labelledby': 'bzr-dlg-title' });
			var done = function (v) { dlg.close(); dlg.remove(); resolve(v); };
			dlg.appendChild(h('h3', { id: 'bzr-dlg-title', text: title }));
			if (text) { dlg.appendChild(h('p', { text: text })); }
			dlg.appendChild(h('div', { class: 'bzr-row bzr-dialog-actions' }, [
				btn(__('Cancel', DOMAIN), function () { done(false); }, 'bzr-btn--ghost'),
				btn(okLabel, function () { done(true); }, danger ? 'bzr-btn--danger' : '')
			]));
			dlg.addEventListener('cancel', function (e) { e.preventDefault(); done(false); });
			D.body.appendChild(dlg);
			dlg.showModal();
		});
	}
	function switchEl(on, label, fn, disabled) {
		var b = h('button', { type: 'button', role: 'switch', class: 'bzr-switch', 'aria-checked': on ? 'true' : 'false', 'aria-label': label, disabled: !!disabled });
		b.addEventListener('click', function () { var v = b.getAttribute('aria-checked') !== 'true'; b.setAttribute('aria-checked', v ? 'true' : 'false'); fn(v, b); });
		return b;
	}
	function empty(title, text, kids) { return h('div', { class: 'bzr-empty' }, [h('strong', { text: title }), text ? h('p', { text: text }) : null].concat(kids || [])); }

	var CODES = {
		301: [__('301 Permanent', DOMAIN), __('The page moved for good. Search engines move its ranking to the new address.', DOMAIN)],
		302: [__('302 Temporary', DOMAIN), __('For a short time, such as a sale page. Search engines keep the old address.', DOMAIN)],
		307: [__('307 Temporary', DOMAIN), __('Like 302, and the browser keeps the request method.', DOMAIN)],
		308: [__('308 Permanent', DOMAIN), __('Like 301, and the browser keeps the request method.', DOMAIN)],
		410: [__('410 Gone', DOMAIN), __('The page was removed on purpose. Search engines drop it faster than a 404.', DOMAIN)],
		451: [__('451 Unavailable for legal reasons', DOMAIN), __('Removed because of a legal request.', DOMAIN)]
	};
	var TYPES = {
		exact: __('Exact', DOMAIN),
		wildcard: __('Wildcard', DOMAIN),
		regex: __('Regex', DOMAIN)
	};
	var ORIGINS = { auto: __('Automatic', DOMAIN), import: __('Imported', DOMAIN), '404': __('From 404 log', DOMAIN) };

	/* ---------- data ---------- */

	function reload() {
		return api('/state').then(function (s) {
			state = s;
			draft = JSON.parse(JSON.stringify(s.settings));
			saved = JSON.stringify(draft);
			render();
		}).catch(function (e) { app.textContent = ''; app.appendChild(h('div', { class: 'notice notice-error' }, [h('p', { text: errMsg(e) })])); });
	}
	function refreshState() { return api('/state').then(function (s) { state = s; draft = JSON.parse(saved = JSON.stringify(s.settings)); }); }
	function loadList() {
		return api('/redirects' + q({ search: list.search, status: list.status, type: list.type, orderby: list.orderby, page: list.page, per_page: 50 })).then(function (r) { list.rows = r.rows; list.total = r.total; });
	}
	function loadErrors() {
		return api('/404s' + q({ group: errs.group, search: errs.search, orderby: errs.orderby, page: errs.page, per_page: 25 })).then(function (r) { errs.rows = r.rows; errs.total = r.total; state.log = r.log; });
	}

	/* ---------- layout ---------- */

	function logo() {
		return h('span', { class: 'bzr-logo', html: '<svg viewBox="0 0 64 64" aria-hidden="true"><path d="M32 2.8a6 6 0 0 1 3 .8l20.3 11.7a6 6 0 0 1 3 5.2v23a6 6 0 0 1-3 5.2L35 60.4a6 6 0 0 1-6 0L8.7 48.7a6 6 0 0 1-3-5.2v-23a6 6 0 0 1 3-5.2L29 3.6a6 6 0 0 1 3-.8z" fill="#FFB400"/><g fill="none" stroke="#16123A" stroke-width="3.6" stroke-linecap="round" stroke-linejoin="round"><path d="M17 26h24"/><path d="M35 19l7 7-7 7"/><path d="M47 39H23"/><path d="M29 32l-7 7 7 7"/></g></svg>' });
	}

	function tester() {
		var input = h('input', { type: 'text', class: 'bzr-test-input', placeholder: __('Paste an address to see where it goes, such as /old-page/', DOMAIN), 'aria-label': __('Address to test', DOMAIN), autocomplete: 'off', spellcheck: 'false' });
		var out = h('div', { class: 'bzr-test-out', 'aria-live': 'polite' });
		function show(r) {
			out.textContent = '';
			if (!r) { return; }
			var path = h('ol', { class: 'bzr-path' });
			path.appendChild(h('li', { class: 'bzr-path-start' }, [h('code', { text: r.input })]));
			r.hops.forEach(function (hop) {
				path.appendChild(h('li', {}, [
					h('span', { class: 'bzr-code bzr-code--' + hop.code, text: hop.code }),
					hop.to ? h('code', { text: short(hop.to) }) : h('em', { text: CODES[hop.code] ? CODES[hop.code][0] : '' }),
					btn(sprintf(__('Rule #%d', DOMAIN), hop.rule), function () { openRule(hop.rule); }, 'bzr-btn--text bzr-btn--small')
				]));
			});
			if (!r.hops.length) {
				path.appendChild(h('li', { class: 'bzr-path-none' }, [h('span', { text: r.exists ? __('No redirect. The page opens normally.', DOMAIN) : __('No redirect. If this page does not exist, visitors get a 404.', DOMAIN) }),
					!r.exists ? btn(__('Add a redirect for it', DOMAIN), function () { newRule({ source: r.input }); }, 'bzr-btn--text bzr-btn--small') : null]));
			}
			out.appendChild(path);
			if (r.loop) { out.appendChild(h('p', { class: 'bzr-test-warn', text: __('These redirects go round in a loop. Browsers stop with an error. Edit one of the rules.', DOMAIN) })); }
			else if (r.hops.length > 1) { out.appendChild(h('p', { class: 'bzr-test-warn is-soft', text: sprintf(__('%d redirects in a row. Visitors wait for each one; point the first rule straight at the last address in Tools → Chains.', DOMAIN), r.hops.length) })); }
		}
		var go = btn(__('Test', DOMAIN), function () {
			if (!input.value.trim()) { input.focus(); return; }
			go.disabled = true;
			api('/test', { url: input.value.trim() }).then(function (r) { testResult = r; show(r); }).catch(function (e) { toast(errMsg(e), true); }).then(function () { go.disabled = false; });
		}, 'bzr-btn--honey');
		input.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); go.click(); } });
		if (testResult) { input.value = testResult.input; show(testResult); }
		return h('div', { class: 'bzr-tester' }, [h('div', { class: 'bzr-test-row' }, [h('span', { class: 'bzr-test-icon', 'aria-hidden': 'true', html: '<svg viewBox="0 0 24 24"><path d="M4 12h13M12 6l6 6-6 6" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>' }), input, go]), out]);
	}

	function stats() {
		var c = state.counts, l = state.log;
		var problems = state.chains + 0;
		var tiles = [
			[num(c.enabled), _n('active redirect', 'active redirects', c.enabled, DOMAIN), 'redirects'],
			[num(c.hits), _n('visit redirected', 'visits redirected', c.hits, DOMAIN), 'redirects'],
			[num(l.week), _n('missing page this week', 'missing pages this week', l.week, DOMAIN), '404', l.week ? 'is-warn' : ''],
			[num(problems), _n('chain or loop', 'chains or loops', problems, DOMAIN), 'tools', problems ? 'is-bad' : '']
		];
		return h('div', { class: 'bzr-stats' }, tiles.map(function (t) {
			return h('a', { class: 'bzr-stat ' + (t[3] || ''), href: '#' + t[2] }, [h('strong', { text: t[0] }), h('span', { text: t[1] })]);
		}));
	}

	function tabs() {
		var l = state.log;
		var list = hooks.applyFilters('beezyRedirects.tabs', [
			['overview', __('Overview', DOMAIN)],
			['redirects', __('Redirects', DOMAIN), state.counts.total],
			['404', __('404 errors', DOMAIN), l.visitors],
			['tools', __('Import & tools', DOMAIN)],
			['settings', __('Settings', DOMAIN)]
		].concat(state.pro ? [] : [['pro', 'Pro']]));
		return h('div', { class: 'bzr-tabs', role: 'tablist' }, list.map(function (t) {
			var b = h('button', { type: 'button', role: 'tab', 'aria-selected': route === t[0] ? 'true' : 'false' }, [t[1], t[2] ? h('span', { class: 'bzr-count', text: num(t[2]) }) : null]);
			b.addEventListener('click', function () { go(t[0]); });
			return b;
		}));
	}

	function go(r) { if (location.hash !== '#' + r) { location.hash = r; } else { route = r; render(); } }

	var VIEWS;
	function render() {
		var y = window.scrollY;
		app.textContent = '';
		app.appendChild(h('div', { class: 'bzr-head' }, [logo(), h('h2', { text: __('Redirects', DOMAIN) }), h('span', { class: 'bzr-spacer' }), btn(__('Add redirect', DOMAIN), function () { newRule({}); }, 'bzr-btn--honey')]));
		app.appendChild(tester());
		app.appendChild(stats());
		app.appendChild(tabs());
		var views = hooks.applyFilters('beezyRedirects.views', VIEWS);
		var view = views[route] || views.overview;
		var body = h('div', { class: 'bzr-body', role: 'tabpanel' });
		[].concat(view()).forEach(function (n) { if (n) { body.appendChild(n); } });
		app.appendChild(body);
		window.scrollTo(0, y);
	}

	/* ---------- rule editor ---------- */

	function newRule(pre) { editing = Object.assign({ match_type: 'exact', code: state.settings.default_code, enabled: 1, target: '', source: '', note: '', query_mode: '' }, pre || {}); route = 'redirects'; if (location.hash !== '#redirects') { location.hash = 'redirects'; } else { render(); } setTimeout(function () { var i = D.getElementById('bzr-f-source'); if (i) { i.focus(); } }, 30); }
	function openRule(id) {
		api('/redirects/' + Number(id)).then(function (rule) { editing = rule; route = 'redirects'; if (location.hash !== '#redirects') { location.hash = 'redirects'; } render(); window.scrollTo({ top: 0 }); }).catch(function (e) { toast(errMsg(e), true); });
	}

	function example(e) {
		var src = (e.source || '').trim(), to = (e.target || '').trim();
		if (e.match_type === 'wildcard' && src.indexOf('*') !== -1) {
			var sample = src.replace('*', 'example-page');
			var out = to.replace('$1', 'example-page').replace('*', 'example-page');
			return sprintf(__('Example: %1$s goes to %2$s', DOMAIN), sample, out || '…');
		}
		if (e.match_type === 'wildcard') { return __('Use * for “anything here”, such as /shop/*. Put * or $1 in the destination to keep that part.', DOMAIN); }
		if (e.match_type === 'regex') { return __('A regular expression matched against the path, such as ^/(\\d{4})/(.*)$. Use $1, $2… in the destination.', DOMAIN); }
		return __('The address on this site that should send visitors elsewhere. A full address like https://yoursite.com/old/ works too.', DOMAIN);
	}

	function editor() {
		var e = editing;
		var isNew = !e.id;
		var errBox = h('div', { class: 'bzr-form-err', role: 'alert', hidden: true });
		var hint = h('small', { class: 'bzr-hint', text: example(e) });
		var src = h('input', { id: 'bzr-f-source', type: 'text', class: 'bzr-mono', value: e.source, placeholder: e.match_type === 'regex' ? '^/old/(.*)$' : '/old-page/', autocomplete: 'off', spellcheck: 'false' });
		var tgt = h('input', { id: 'bzr-f-target', type: 'text', class: 'bzr-mono', value: e.target, placeholder: '/new-page/', autocomplete: 'off', spellcheck: 'false' });
		var gone = e.code >= 400;
		var tgtField = h('label', { class: 'bzr-field bzr-field--to', hidden: gone }, [h('span', { text: __('To', DOMAIN) }), tgt]);
		src.addEventListener('input', function () { e.source = src.value; hint.textContent = example(e); });
		tgt.addEventListener('input', function () { e.target = tgt.value; hint.textContent = example(e); });

		var seg = h('div', { class: 'bzr-seg', role: 'radiogroup', 'aria-label': __('How to match', DOMAIN) }, Object.keys(TYPES).map(function (k) {
			var b = h('button', { type: 'button', role: 'radio', 'aria-checked': e.match_type === k ? 'true' : 'false', text: TYPES[k] });
			b.addEventListener('click', function () {
				e.match_type = k;
				seg.querySelectorAll('button').forEach(function (x) { x.setAttribute('aria-checked', x === b ? 'true' : 'false'); });
				src.placeholder = k === 'regex' ? '^/old/(.*)$' : (k === 'wildcard' ? '/old-folder/*' : '/old-page/');
				hint.textContent = example(e);
			});
			return b;
		}));

		var codeSel = h('select', { id: 'bzr-f-code' }, Object.keys(CODES).map(function (c) { return h('option', { value: c, text: CODES[c][0], selected: Number(c) === Number(e.code) }); }));
		var codeHelp = h('small', { text: CODES[e.code] ? CODES[e.code][1] : '' });
		codeSel.addEventListener('change', function () { e.code = Number(codeSel.value); codeHelp.textContent = CODES[e.code][1]; tgtField.hidden = e.code >= 400; });

		var qsel = h('select', {}, [
			h('option', { value: '', text: __('As in Settings', DOMAIN) }),
			h('option', { value: 'ignore', text: __('Ignore it', DOMAIN) }),
			h('option', { value: 'pass', text: __('Ignore it and pass it on', DOMAIN) }),
			h('option', { value: 'exact', text: __('Must match exactly', DOMAIN) })
		]);
		qsel.value = e.query_mode || '';
		qsel.addEventListener('change', function () { e.query_mode = qsel.value; });
		var note = h('input', { type: 'text', value: e.note || '', placeholder: __('Why this redirect exists (only you see this)', DOMAIN) });
		note.addEventListener('input', function () { e.note = note.value; });

		var adv = h('details', { class: 'bzr-adv', open: !!(e.query_mode || e.note) ? true : null }, [
			h('summary', { text: __('More options', DOMAIN) }),
			h('div', { class: 'bzr-grid2' }, [
				h('label', { class: 'bzr-field' }, [h('span', { text: __('Query string (?utm_source=…)', DOMAIN) }), qsel]),
				h('label', { class: 'bzr-field' }, [h('span', { text: __('Note', DOMAIN) }), note])
			])
		]);
		var extra = hooks.applyFilters('beezyRedirects.editor', [], e);

		var save = btn(isNew ? __('Add redirect', DOMAIN) : __('Save changes', DOMAIN), function () {
			errBox.hidden = true;
			save.disabled = true;
			var rule = { source: e.source, target: e.target, match_type: e.match_type, code: e.code, query_mode: e.query_mode || '', note: e.note || '', enabled: e.enabled === 0 ? 0 : 1 };
			if (e.origin === '404') { rule.origin = '404'; }
			if (e.extra) { rule.extra = e.extra; }
			rule = hooks.applyFilters('beezyRedirects.beforeSave', rule, e);
			api('/redirects', { id: e.id || 0, rule: rule }).then(function (r) {
				toast(isNew ? __('Redirect added.', DOMAIN) : __('Redirect saved.', DOMAIN));
				editing = null;
				return Promise.all([refreshState(), loadList()]).then(function () { list.flash = r.id; render(); });
			}).catch(function (er) {
				save.disabled = false;
				errBox.hidden = false;
				errBox.textContent = errMsg(er);
				if (er && er.data && er.data.existing) {
					errBox.appendChild(D.createTextNode(' '));
					errBox.appendChild(btn(__('Open it', DOMAIN), function () { openRule(er.data.existing); }, 'bzr-btn--text bzr-btn--small'));
				}
			});
		}, 'bzr-btn--honey');

		var form = card(isNew ? __('New redirect', DOMAIN) : sprintf(__('Edit redirect #%d', DOMAIN), e.id), null, [
			h('div', { class: 'bzr-ft' }, [
				h('label', { class: 'bzr-field bzr-field--from' }, [h('span', { text: __('From', DOMAIN) }), src]),
				h('span', { class: 'bzr-ft-arrow', 'aria-hidden': 'true', html: '<svg viewBox="0 0 24 24"><path d="M4 12h15M13 6l6 6-6 6" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>' }),
				tgtField
			]),
			hint,
			h('div', { class: 'bzr-row bzr-form-row' }, [
				h('div', { class: 'bzr-field' }, [h('span', { text: __('Match', DOMAIN) }), seg]),
				h('label', { class: 'bzr-field' }, [h('span', { text: __('Type', DOMAIN) }), codeSel, codeHelp])
			]),
			adv
		].concat(extra, [errBox, h('div', { class: 'bzr-row bzr-form-actions' }, [save, btn(__('Cancel', DOMAIN), function () { editing = null; render(); }, 'bzr-btn--ghost')])]), 'bzr-editor');
		form.addEventListener('keydown', function (ev) { if (ev.key === 'Enter' && ev.target.tagName === 'INPUT') { ev.preventDefault(); save.click(); } if (ev.key === 'Escape') { editing = null; render(); } });
		return form;
	}

	/* ---------- Redirects ---------- */

	function ruleRow(r) {
		var sel = h('input', { type: 'checkbox', checked: !!list.selected[r.id], 'aria-label': sprintf(__('Select %s', DOMAIN), r.source) });
		sel.addEventListener('change', function () { if (sel.checked) { list.selected[r.id] = true; } else { delete list.selected[r.id]; } render(); });
		var tog = switchEl(!!r.enabled, __('Active', DOMAIN), function (v) {
			api('/redirects/bulk', { ids: [r.id], action: v ? 'enable' : 'disable' }).then(function () { r.enabled = v ? 1 : 0; toast(v ? __('Redirect turned on.', DOMAIN) : __('Redirect turned off.', DOMAIN)); refreshState(); }).catch(function (e) { toast(errMsg(e), true); });
		});
		var to = r.code >= 400 ? h('span', { class: 'bzr-gone', text: CODES[r.code][0] }) : h('code', { class: 'bzr-to', text: short(r.target), title: r.target });
		var badges = [h('span', { class: 'bzr-code bzr-code--' + r.code, text: r.code })];
		if (r.match_type !== 'exact') { badges.push(h('span', { class: 'bzr-badge', text: TYPES[r.match_type] })); }
		if (ORIGINS[r.origin]) { badges.push(h('span', { class: 'bzr-badge is-soft', text: ORIGINS[r.origin], title: r.note || '' })); }
		badges = hooks.applyFilters('beezyRedirects.badges', badges, r);
		return h('div', { class: 'bzr-rule' + (r.enabled ? '' : ' is-off') + (list.flash === r.id ? ' is-flash' : '') }, [
			sel,
			tog,
			h('div', { class: 'bzr-rule-main' }, [
				h('div', { class: 'bzr-rule-path' }, [h('code', { class: 'bzr-from', text: r.source }), h('span', { class: 'bzr-arrow', 'aria-hidden': 'true', text: '→' }), to]),
				h('div', { class: 'bzr-rule-meta' }, badges.concat([r.note && r.origin === 'manual' ? h('span', { class: 'bzr-note', text: r.note }) : null]))
			]),
			h('div', { class: 'bzr-rule-hits' }, [h('strong', { text: num(r.hits) }), h('small', { text: r.hits ? sprintf(__('used %s', DOMAIN), when(r.last_hit)) : __('no visits yet', DOMAIN) })]),
			h('div', { class: 'bzr-rule-actions' }, [
				btn(__('Edit', DOMAIN), function () { editing = JSON.parse(JSON.stringify(r)); render(); window.scrollTo({ top: app.querySelector('.bzr-body').offsetTop - 40 }); }, 'bzr-btn--ghost bzr-btn--small'),
				btn(__('Delete', DOMAIN), function () {
					ask(__('Delete this redirect?', DOMAIN), sprintf(__('Visitors to %s will no longer be sent on.', DOMAIN), r.source), __('Delete', DOMAIN), true).then(function (ok) {
						if (!ok) { return; }
						api('/redirects/bulk', { ids: [r.id], action: 'delete' }).then(function () { toast(__('Redirect deleted.', DOMAIN)); return Promise.all([refreshState(), loadList()]); }).then(render).catch(function (e) { toast(errMsg(e), true); });
					});
				}, 'bzr-btn--text bzr-btn--small bzr-btn--danger-text')
			])
		]);
	}

	function pager(total, per, page, fn) {
		var pages = Math.ceil(total / per);
		if (pages < 2) { return null; }
		return h('div', { class: 'bzr-pager' }, [
			btn(__('Previous', DOMAIN), function () { fn(page - 1); }, 'bzr-btn--ghost bzr-btn--small', { disabled: page <= 1 }),
			h('span', { text: sprintf(__('Page %1$d of %2$d', DOMAIN), page, pages) }),
			btn(__('Next', DOMAIN), function () { fn(page + 1); }, 'bzr-btn--ghost bzr-btn--small', { disabled: page >= pages })
		]);
	}

	function viewRedirects() {
		var out = [];
		if (editing) { out.push(editor()); }
		if (list.rows === null) {
			loadList().then(render).catch(function (e) { toast(errMsg(e), true); });
			return out.concat([h('p', { class: 'bzr-loading', text: __('Loading…', DOMAIN) })]);
		}
		var search = h('input', { type: 'search', value: list.search, placeholder: __('Search addresses and notes', DOMAIN), 'aria-label': __('Search redirects', DOMAIN) });
		var t;
		search.addEventListener('input', function () { clearTimeout(t); t = setTimeout(function () { list.search = search.value; list.page = 1; loadList().then(function () { render(); var s = app.querySelector('.bzr-filters input[type=search]'); if (s) { s.focus(); s.setSelectionRange(s.value.length, s.value.length); } }); }, 300); });
		function sel(key, opts, label) {
			var s = h('select', { 'aria-label': label }, opts.map(function (o) { return h('option', { value: o[0], text: o[1], selected: list[key] === o[0] }); }));
			s.addEventListener('change', function () { list[key] = s.value; list.page = 1; loadList().then(render); });
			return s;
		}
		var filters = h('div', { class: 'bzr-filters' }, [
			search,
			sel('status', [['', __('All redirects', DOMAIN)], ['enabled', __('Active', DOMAIN)], ['disabled', __('Turned off', DOMAIN)], ['auto', __('Added automatically', DOMAIN)], ['unused', __('No visits for a year', DOMAIN)]], __('Show', DOMAIN)),
			sel('type', [['', __('Any match', DOMAIN)], ['exact', TYPES.exact], ['wildcard', TYPES.wildcard], ['regex', TYPES.regex]], __('Match', DOMAIN)),
			sel('orderby', [['newest', __('Newest first', DOMAIN)], ['hits', __('Most visits', DOMAIN)], ['recent', __('Last used', DOMAIN)], ['source', __('Address A–Z', DOMAIN)]], __('Sort', DOMAIN))
		]);
		out.push(filters);

		var ids = Object.keys(list.selected).map(Number);
		if (ids.length) {
			var bulk = function (action) {
				var run = function () { api('/redirects/bulk', { ids: ids, action: action }).then(function (r) { list.selected = {}; toast(sprintf(_n('%d redirect changed.', '%d redirects changed.', r.changed, DOMAIN), r.changed)); return Promise.all([refreshState(), loadList()]); }).then(render).catch(function (e) { toast(errMsg(e), true); }); };
				if (action === 'delete') { ask(sprintf(_n('Delete %d redirect?', 'Delete %d redirects?', ids.length, DOMAIN), ids.length), null, __('Delete', DOMAIN), true).then(function (ok) { if (ok) { run(); } }); } else { run(); }
			};
			out.push(h('div', { class: 'bzr-bulk' }, [
				h('strong', { text: sprintf(_n('%d selected', '%d selected', ids.length, DOMAIN), ids.length) }),
				btn(__('Turn on', DOMAIN), function () { bulk('enable'); }, 'bzr-btn--ghost bzr-btn--small'),
				btn(__('Turn off', DOMAIN), function () { bulk('disable'); }, 'bzr-btn--ghost bzr-btn--small'),
				btn(__('Delete', DOMAIN), function () { bulk('delete'); }, 'bzr-btn--danger bzr-btn--small'),
				btn(__('Clear selection', DOMAIN), function () { list.selected = {}; render(); }, 'bzr-btn--text bzr-btn--small')
			]));
		}

		if (!list.rows.length) {
			var filtered = list.search || list.status || list.type;
			out.push(card(null, null, [filtered
				? empty(__('No redirects match.', DOMAIN), __('Try another search or show all redirects.', DOMAIN))
				: empty(__('No redirects yet.', DOMAIN), __('Add one when a page moves, or import the redirects you already have from another plugin.', DOMAIN), [h('div', { class: 'bzr-row bzr-center' }, [btn(__('Add redirect', DOMAIN), function () { newRule({}); }, 'bzr-btn--honey'), h('a', { class: 'bzr-btn bzr-btn--ghost', href: '#tools', text: __('Import', DOMAIN) })])])]));
			return out;
		}
		var all = h('input', { type: 'checkbox', 'aria-label': __('Select all on this page', DOMAIN), checked: list.rows.every(function (r) { return list.selected[r.id]; }) });
		all.addEventListener('change', function () { list.rows.forEach(function (r) { if (all.checked) { list.selected[r.id] = true; } else { delete list.selected[r.id]; } }); render(); });
		out.push(h('div', { class: 'bzr-table' }, [
			h('div', { class: 'bzr-rule bzr-rule--head' }, [all, h('span', { text: __('On', DOMAIN) }), h('span', { text: sprintf(_n('%s redirect', '%s redirects', list.total, DOMAIN), num(list.total)) }), h('span', { text: __('Visits', DOMAIN) }), h('span')])
		].concat(list.rows.map(ruleRow))));
		out.push(pager(list.total, 50, list.page, function (p) { list.page = p; loadList().then(render); }));
		list.flash = null;
		return out;
	}

	/* ---------- 404 errors ---------- */

	var KINDS = { human: __('Visitor', DOMAIN), search: __('Search engine', DOMAIN), file: __('File', DOMAIN), bot: __('Bot', DOMAIN), probe: __('Probe', DOMAIN) };

	function redirect404(row, target, code) {
		var rule = { source: row.url, target: target || '', code: code || state.settings.default_code, match_type: 'exact', origin: '404' };
		return api('/redirects', { id: 0, rule: rule }).then(function () {
			toast(code === 410 ? __('Marked as gone.', DOMAIN) : __('Redirect added. The address left the 404 list.', DOMAIN));
			list.rows = null;
			return Promise.all([refreshState(), route === '404' ? loadErrors() : Promise.resolve()]);
		}).then(render).catch(function (e) { toast(errMsg(e), true); });
	}

	function errRow(row, compact) {
		var actions = [];
		var openBox = errs.open[row.id];
		if (row.covered) {
			actions.push(h('span', { class: 'bzr-pill is-ok', text: sprintf(__('Redirects now (rule #%d)', DOMAIN), row.covered) }));
		} else if (row.suggest) {
			actions.push(btn('', function () { redirect404(row, row.suggest.url); }, 'bzr-suggest', { title: sprintf(__('Redirect to “%s”', DOMAIN), row.suggest.title) }));
			var sb = actions[actions.length - 1];
			sb.textContent = '';
			sb.appendChild(h('span', { class: 'bzr-suggest-label', text: __('Redirect to', DOMAIN) }));
			sb.appendChild(h('code', { text: row.suggest.url }));
			sb.appendChild(h('span', { class: 'bzr-suggest-score', text: row.suggest.score + '%', title: __('How close the addresses are', DOMAIN) }));
		}
		if (!row.covered) {
			actions.push(btn(__('Redirect to…', DOMAIN), function () { errs.open[row.id] = !openBox; render(); }, 'bzr-btn--ghost bzr-btn--small', { 'aria-expanded': openBox ? 'true' : 'false' }));
		}
		if (!compact) {
			if (!row.covered) { actions.push(btn(__('Gone (410)', DOMAIN), function () { redirect404(row, '', 410); }, 'bzr-btn--text bzr-btn--small', { title: __('Tell visitors and search engines the page was removed on purpose', DOMAIN) })); }
			actions.push(btn(row.status === 'ignored' ? __('Restore', DOMAIN) : __('Ignore', DOMAIN), function () {
				api('/404s/action', { ids: [row.id], action: row.status === 'ignored' ? 'restore' : 'ignore' }).then(function () { return Promise.all([loadErrors(), refreshState()]); }).then(render).catch(function (e) { toast(errMsg(e), true); });
			}, 'bzr-btn--text bzr-btn--small'));
		}
		var box = null;
		if (openBox && !row.covered) {
			var inp = h('input', { type: 'text', class: 'bzr-mono', placeholder: '/new-page/', 'aria-label': __('New address', DOMAIN), value: row.suggest ? row.suggest.url : '' });
			var ok = btn(__('Add redirect', DOMAIN), function () { if (inp.value.trim()) { errs.open[row.id] = false; redirect404(row, inp.value.trim()); } else { inp.focus(); } }, 'bzr-btn--honey bzr-btn--small');
			inp.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); ok.click(); } });
			box = h('div', { class: 'bzr-inline-form' }, [inp, ok]);
			setTimeout(function () { inp.focus(); inp.select(); }, 20);
		}
		return h('div', { class: 'bzr-err' }, [
			h('div', { class: 'bzr-err-hits' }, [h('strong', { text: num(row.hits) }), h('small', { text: _n('visit', 'visits', row.hits, DOMAIN) })]),
			h('div', { class: 'bzr-err-main' }, [
				h('code', { class: 'bzr-from', text: row.url }),
				h('div', { class: 'bzr-rule-meta' }, [
					h('span', { text: sprintf(__('seen %s', DOMAIN), when(row.last_seen)) }),
					row.kind !== 'human' ? h('span', { class: 'bzr-badge is-soft', text: KINDS[row.kind] || row.kind }) : null,
					row.referrer ? h('span', { class: 'bzr-ref', title: row.referrer }, [__('from ', DOMAIN), h('a', { href: row.referrer, target: '_blank', rel: 'noopener noreferrer', text: host(row.referrer) === host(state.home) ? short(row.referrer) : host(row.referrer) })]) : null
				]),
				box
			]),
			h('div', { class: 'bzr-err-actions' }, actions)
		]);
	}

	function view404() {
		if (errs.rows === null) {
			loadErrors().then(render).catch(function (e) { toast(errMsg(e), true); });
			return [h('p', { class: 'bzr-loading', text: __('Loading…', DOMAIN) })];
		}
		var l = state.log;
		var groups = [['visitors', __('Visitors & search engines', DOMAIN), l.visitors], ['files', __('Missing files', DOMAIN), l.files], ['noise', __('Bots & probes', DOMAIN), l.noise], ['ignored', __('Ignored', DOMAIN), l.ignored]];
		var seg = h('div', { class: 'bzr-seg bzr-seg--big', role: 'tablist' }, groups.map(function (g) {
			var b = h('button', { type: 'button', role: 'tab', 'aria-selected': errs.group === g[0] ? 'true' : 'false' }, [g[1], h('span', { class: 'bzr-count', text: num(g[2]) })]);
			b.addEventListener('click', function () { errs.group = g[0]; errs.page = 1; errs.open = {}; loadErrors().then(render); });
			return b;
		}));
		var search = h('input', { type: 'search', value: errs.search, placeholder: __('Search addresses', DOMAIN), 'aria-label': __('Search 404 errors', DOMAIN) });
		var t;
		search.addEventListener('input', function () { clearTimeout(t); t = setTimeout(function () { errs.search = search.value; errs.page = 1; loadErrors().then(function () { render(); var s = app.querySelector('.bzr-filters input[type=search]'); if (s) { s.focus(); s.setSelectionRange(s.value.length, s.value.length); } }); }, 300); });
		var sort = h('select', { 'aria-label': __('Sort', DOMAIN) }, [h('option', { value: 'hits', text: __('Most visits', DOMAIN), selected: errs.orderby === 'hits' }), h('option', { value: 'recent', text: __('Most recent', DOMAIN), selected: errs.orderby === 'recent' })]);
		sort.addEventListener('change', function () { errs.orderby = sort.value; errs.page = 1; loadErrors().then(render); });
		var clear = errs.total ? btn(__('Clear this list', DOMAIN), function () {
			ask(__('Clear this list?', DOMAIN), __('The addresses are removed from the log. If they are visited again, they come back.', DOMAIN), __('Clear', DOMAIN), true).then(function (ok) {
				if (ok) { api('/404s/clear', { group: errs.group }).then(function () { return Promise.all([loadErrors(), refreshState()]); }).then(render); }
			});
		}, 'bzr-btn--text bzr-btn--small bzr-btn--danger-text') : null;

		var out = [seg, h('div', { class: 'bzr-filters' }, [search, sort, h('span', { class: 'bzr-spacer' }), clear])];
		if (!state.settings.log) {
			out.unshift(card(null, null, [h('p', { class: 'bzr-inline-note' }, [__('The 404 log is turned off, so new missing pages are not recorded.', DOMAIN), ' ', h('a', { href: '#settings', text: __('Turn it on in Settings', DOMAIN) })])], 'is-honey'));
		}
		if (errs.group === 'noise' && !state.settings.log_noise) {
			out.push(h('p', { class: 'bzr-muted', text: __('Bots and probes (requests for files like wp-config.php or .env) are not logged. You can turn that on in Settings.', DOMAIN) }));
		}
		if (!errs.rows.length) {
			out.push(card(null, null, [errs.search ? empty(__('Nothing matches.', DOMAIN)) : empty(__('No missing pages here.', DOMAIN), errs.group === 'visitors' ? __('When someone opens an address that does not exist, it shows up here with a suggested page to send them to.', DOMAIN) : null)]));
			return out;
		}
		out.push(h('div', { class: 'bzr-table' }, errs.rows.map(function (r) { return errRow(r); })));
		out.push(pager(errs.total, 25, errs.page, function (p) { errs.page = p; loadErrors().then(render); }));
		return out;
	}

	/* ---------- Overview ---------- */

	function viewOverview() {
		var out = [];
		var c = state.counts;
		if (state.sources.length && c.total === 0) {
			out.push(card(__('Bring your redirects with you', DOMAIN), __('Another redirect plugin is on this site. Copy its rules here in one click; it keeps its own copy.', DOMAIN), state.sources.map(importButton), 'is-honey'));
		}
		if (state.chains) {
			out.push(card(state.loops ? __('Some redirects go round in a loop', DOMAIN) : __('Some redirects lead to another redirect', DOMAIN),
				sprintf(_n('%d redirect sends visitors through more than one hop. Point it straight at the final page so it loads faster and search engines follow it.', '%d redirects send visitors through more than one hop. Point them straight at the final page so they load faster and search engines follow them.', state.chains, DOMAIN), state.chains),
				[h('a', { class: 'bzr-btn', href: '#tools', text: __('Review and fix', DOMAIN) })], state.loops ? 'is-bad' : 'is-warn'));
		}
		var top = state.top404 || [];
		out.push(card(__('Missing pages to fix', DOMAIN), top.length ? __('The addresses visitors and search engines asked for most. Each fix sends them to a real page.', DOMAIN) : null,
			top.length ? [h('div', { class: 'bzr-table' }, top.map(function (r) { return errRow(r, true); })), h('a', { class: 'bzr-more', href: '#404', text: sprintf(__('See all %s', DOMAIN), num(state.log.visitors)) })]
				: [empty(__('No missing pages so far.', DOMAIN), state.settings.log ? __('Visits to addresses that do not exist will show up here.', DOMAIN) : __('The 404 log is turned off in Settings.', DOMAIN))]));
		var recent = state.recent || [];
		out.push(card(__('Added automatically', DOMAIN), __('When you change the address of a published post, page, category or tag, the old address now sends visitors to the new one.', DOMAIN),
			recent.length ? [h('div', { class: 'bzr-mini' }, recent.map(function (r) {
				return h('div', { class: 'bzr-mini-row' }, [h('code', { text: r.source }), h('span', { class: 'bzr-arrow', 'aria-hidden': 'true', text: '→' }), h('code', { text: short(r.target) }), h('small', { text: r.note })]);
			}))] : [h('p', { class: 'bzr-muted', text: state.settings.auto_posts ? __('Nothing yet. Try changing the slug of a post: the redirect appears here.', DOMAIN) : __('Turned off in Settings.', DOMAIN) })]));
		return hooks.applyFilters('beezyRedirects.overview', out, state);
	}

	/* ---------- Tools ---------- */

	function importButton(s) {
		var b = btn(sprintf(_n('Import %1$s redirect from %2$s', 'Import %1$s redirects from %2$s', s.count, DOMAIN), num(s.count), s.name), function () {
			b.disabled = true;
			api('/import/plugin', { source: s.key }).then(function (r) { showImport(r); list.rows = null; return refreshState(); }).then(render).catch(function (e) { b.disabled = false; toast(errMsg(e), true); });
		}, 'bzr-btn--honey');
		return h('div', { class: 'bzr-import-row' }, [b]);
	}
	function showImport(r) {
		var msg = sprintf(_n('%d redirect imported.', '%d redirects imported.', r.added, DOMAIN), r.added);
		if (r.skipped) { msg += ' ' + sprintf(_n('%d skipped (already here or not valid).', '%d skipped (already here or not valid).', r.skipped, DOMAIN), r.skipped); }
		if (r.unknown) { msg += ' ' + sprintf(_n('%d line not understood.', '%d lines not understood.', r.unknown, DOMAIN), r.unknown); }
		toast(msg, !r.added && (r.skipped || r.unknown));
		lastImport = r;
	}
	var lastImport = null, chains = null;

	function viewTools() {
		var out = [];
		var srcs = state.sources;
		out.push(card(__('Import from another plugin', DOMAIN), srcs.length ? __('Rules are copied; the other plugin keeps its own. Addresses that already have a redirect here are skipped, so you can import more than once.', DOMAIN) : __('No other redirect plugin data found. Supported: Redirection, Rank Math, Yoast SEO Premium, 301 Redirects, Safe Redirect Manager and Simple 301 Redirects.', DOMAIN), srcs.map(importButton)));

		var ta = h('textarea', { rows: 6, class: 'bzr-mono', placeholder: 'source,target,code\n/old-page/,/new-page/,301\n/old-folder/*,/new-folder/$1,301', 'aria-label': __('CSV lines', DOMAIN) });
		var file = h('input', { type: 'file', accept: '.csv,text/csv,text/plain', 'aria-label': __('CSV file', DOMAIN) });
		file.addEventListener('change', function () { var f = file.files[0]; if (!f) { return; } if (f.size > 5 * 1024 * 1024) { toast(__('The file is larger than 5 MB.', DOMAIN), true); return; } var rd = new FileReader(); rd.onload = function () { ta.value = String(rd.result); }; rd.readAsText(f); });
		var fmt = 'csv';
		var fmtSeg = h('div', { class: 'bzr-seg', role: 'radiogroup', 'aria-label': __('Format', DOMAIN) }, [['csv', 'CSV'], ['htaccess', '.htaccess']].map(function (o) {
			var b = h('button', { type: 'button', role: 'radio', 'aria-checked': o[0] === fmt ? 'true' : 'false', text: o[1] });
			b.addEventListener('click', function () { fmt = o[0]; fmtSeg.querySelectorAll('button').forEach(function (x) { x.setAttribute('aria-checked', x === b ? 'true' : 'false'); }); ta.placeholder = fmt === 'csv' ? 'source,target,code\n/old-page/,/new-page/,301' : 'Redirect 301 /old-page/ /new-page/\nRedirectMatch 301 ^/blog/(.*)$ /news/$1'; file.hidden = fmt !== 'csv'; });
			return b;
		}));
		var run = btn(__('Import', DOMAIN), function () {
			if (!ta.value.trim()) { ta.focus(); return; }
			run.disabled = true;
			api('/import/text', { format: fmt, text: ta.value }).then(function (r) { showImport(r); ta.value = ''; list.rows = null; return refreshState(); }).then(render).catch(function (e) { run.disabled = false; toast(errMsg(e), true); });
		}, 'bzr-btn--honey');
		var errsBox = lastImport && lastImport.errors && lastImport.errors.length ? h('ul', { class: 'bzr-errlist' }, lastImport.errors.map(function (x) { return h('li', { text: x }); })) : null;
		out.push(card(__('Import a list', DOMAIN), __('CSV columns: old address, new address, type (301, 302, 307, 308, 410), match (exact, wildcard, regex), on (1 or 0), note. Only the first two are needed. Or paste Redirect and RedirectMatch lines from an .htaccess file.', DOMAIN), [fmtSeg, file, ta, errsBox, h('div', { class: 'bzr-row' }, [run])]));

		out.push(card(__('Export', DOMAIN), __('All redirects as a CSV file you can open in a spreadsheet or import on another site.', DOMAIN), [btn(__('Download CSV', DOMAIN), function () {
			api('/export').then(function (r) {
				var a = h('a', { href: URL.createObjectURL(new Blob([r.csv], { type: 'text/csv' })), download: r.name });
				D.body.appendChild(a); a.click(); setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
			}).catch(function (e) { toast(errMsg(e), true); });
		}, 'bzr-btn--ghost')]));

		var chainBody = h('div', {}, [h('p', { class: 'bzr-loading', text: __('Checking…', DOMAIN) })]);
		function drawChains() {
			chainBody.textContent = '';
			if (!chains.length) { chainBody.appendChild(h('p', { class: 'bzr-ok-line', text: __('No chains or loops. Every redirect goes straight to its page.', DOMAIN) })); return; }
			var fixable = chains.filter(function (c) { return !c.loop; }).length;
			chains.forEach(function (c) {
				chainBody.appendChild(h('div', { class: 'bzr-chain' + (c.loop ? ' is-loop' : '') }, [
					h('ol', { class: 'bzr-path' }, c.steps.map(function (s) { return h('li', {}, [h('code', { text: s })]); }).concat([h('li', {}, [c.loop ? h('strong', { class: 'bzr-loop', text: __('back to the start', DOMAIN) }) : h('code', { text: short(c.final) })])])),
					c.loop ? btn(__('Edit first rule', DOMAIN), function () { openRule(c.id); }, 'bzr-btn--ghost bzr-btn--small') : btn(__('Go straight there', DOMAIN), function () { api('/chains/flatten', { ids: [c.id] }).then(function () { toast(__('Fixed.', DOMAIN)); return Promise.all([api('/chains'), refreshState()]); }).then(function (r) { chains = r[0].chains; render(); }); }, 'bzr-btn--ghost bzr-btn--small')
				]));
			});
			if (fixable > 1) {
				chainBody.appendChild(h('div', { class: 'bzr-row' }, [btn(sprintf(__('Fix all %d', DOMAIN), fixable), function () { api('/chains/flatten', { ids: [] }).then(function (r) { toast(sprintf(_n('%d redirect fixed.', '%d redirects fixed.', r.changed, DOMAIN), r.changed)); return Promise.all([api('/chains'), refreshState()]); }).then(function (r) { chains = r[0].chains; render(); }); }, 'bzr-btn--honey')]));
			}
		}
		if (chains === null) { api('/chains').then(function (r) { chains = r.chains; drawChains(); }); } else { drawChains(); }
		out.push(card(__('Chains and loops', DOMAIN), __('A chain is a redirect to an address that redirects again. A loop never ends. Only exact redirects are checked.', DOMAIN), [chainBody], 'bzr-chains'));
		return hooks.applyFilters('beezyRedirects.tools', out, state);
	}

	/* ---------- Settings ---------- */

	var bar = null;
	function dirty() { return JSON.stringify(draft) !== saved; }
	function showBar() { if (bar) { bar.hidden = !dirty(); } }
	function toggle(label, k, help) {
		return h('div', { class: 'bzr-toggle' }, [switchEl(!!draft[k], label, function (v) { draft[k] = v ? 1 : 0; showBar(); }), h('div', {}, [h('strong', { text: label }), help ? h('small', { text: help }) : null])]);
	}
	function field(label, control, help) { return h('label', { class: 'bzr-field' }, [h('span', { text: label }), control, help ? h('small', { text: help }) : null]); }
	function select(k, opts) { var s = h('select', {}, opts.map(function (o) { return h('option', { value: o[0], text: o[1], selected: String(draft[k]) === String(o[0]) }); })); s.addEventListener('change', function () { draft[k] = isNaN(Number(s.value)) ? s.value : Number(s.value); showBar(); }); return s; }
	function number(k, min, max) { var i = h('input', { type: 'number', min: min, max: max, value: draft[k], class: 'small-text' }); i.addEventListener('input', function () { draft[k] = Number(i.value); showBar(); }); return i; }

	function viewSettings() {
		var ign = h('textarea', { rows: 4, class: 'bzr-mono', value: draft.ignore, placeholder: '/wp-content/uploads/old/*\n/favicon.ico' });
		ign.value = draft.ignore || '';
		ign.addEventListener('input', function () { draft.ignore = ign.value; showBar(); });
		var save = btn(__('Save settings', DOMAIN), function () {
			save.disabled = true;
			api('/settings', { settings: draft }).then(function (r) { state.settings = r.settings; draft = JSON.parse(saved = JSON.stringify(r.settings)); save.disabled = false; toast(__('Settings saved.', DOMAIN)); list.rows = null; render(); }).catch(function (e) { save.disabled = false; toast(errMsg(e), true); });
		}, 'bzr-btn--honey');
		bar = h('div', { class: 'bzr-savebar', hidden: true }, [h('span', { text: __('You have unsaved changes.', DOMAIN) }), btn(__('Discard', DOMAIN), function () { draft = JSON.parse(saved); render(); }, 'bzr-btn--ghost'), save]);
		var out = [
			card(__('Matching addresses', DOMAIN), null, [
				toggle(__('Ignore upper and lower case', DOMAIN), 'case', __('/About-Us and /about-us count as the same address.', DOMAIN)),
				toggle(__('Ignore a slash at the end', DOMAIN), 'slash', __('/page and /page/ count as the same address.', DOMAIN)),
				h('div', { class: 'bzr-grid2' }, [
					field(__('Query strings such as ?utm_source=…', DOMAIN), select('query', [['ignore', __('Ignore them', DOMAIN)], ['pass', __('Ignore them and pass them on', DOMAIN)], ['exact', __('Must match exactly', DOMAIN)]]), __('“Pass them on” keeps campaign tags on the new address.', DOMAIN)),
					field(__('Type for new redirects', DOMAIN), select('default_code', [[301, CODES[301][0]], [302, CODES[302][0]], [307, CODES[307][0]], [308, CODES[308][0]]]))
				]),
				toggle(__('Count visits', DOMAIN), 'count', __('Shows how often each redirect is used and when it was last used.', DOMAIN))
			]),
			card(__('Automatic redirects', DOMAIN), __('When the address of something published changes, the old address sends visitors to the new one. Rules that pointed to the old address are updated, so no chains appear.', DOMAIN), [
				toggle(__('Posts, pages and other content', DOMAIN), 'auto_posts', __('Includes child pages when a parent page moves.', DOMAIN)),
				toggle(__('Categories, tags and other terms', DOMAIN), 'auto_terms')
			]),
			card(__('404 log', DOMAIN), __('Records addresses that do not exist, grouped, with how often they were asked for and the page that linked to them. IP addresses are never stored.', DOMAIN), [
				toggle(__('Keep a 404 log', DOMAIN), 'log'),
				toggle(__('Also log bots and probes', DOMAIN), 'log_noise', __('Scanners asking for wp-config.php, .env and similar files. Off keeps the log short.', DOMAIN)),
				h('div', { class: 'bzr-grid2' }, [
					field(__('Forget addresses not seen for', DOMAIN), h('span', { class: 'bzr-row' }, [number('keep_days', 1, 3650), __('days', DOMAIN)])),
					field(__('Keep at most', DOMAIN), h('span', { class: 'bzr-row' }, [number('max_rows', 100, 100000), __('addresses', DOMAIN)]))
				]),
				field(__('Never log these addresses', DOMAIN), ign, __('One per line. * means anything, for example /old-uploads/*.', DOMAIN))
			]),
			card(__('When you delete the plugin', DOMAIN), null, [toggle(__('Also delete all redirects and the 404 log', DOMAIN), 'delete', __('Off keeps your redirects, so they come back if you install the plugin again.', DOMAIN))]),
			bar
		];
		showBar();
		return hooks.applyFilters('beezyRedirects.settings', out, draft, showBar);
	}

	function viewPro() {
		var rows = [
			[__('Redirects with 301, 302, 307, 308, 410 and 451', DOMAIN), true],
			[__('Wildcards and regular expressions', DOMAIN), true],
			[__('404 log, URL tester, chains and loops check', DOMAIN), true],
			[__('Automatic redirects when a slug changes', DOMAIN), true],
			[__('CSV import and export, import from other redirect plugins', DOMAIN), true],
			[__('Conditions: country, device, browser language, login status, user role, referrer, days, hours, cookie', DOMAIN), false],
			[__('Site migration assistant (from a sitemap or CSV of old addresses)', DOMAIN), false],
			[__('Automatic 404 repair (old slugs, close matches)', DOMAIN), false],
			[__('Broken link scanner that fixes links inside your content', DOMAIN), false],
			[__('Email and webhook alerts, weekly report', DOMAIN), false],
			[__('Export rules for Apache (.htaccess) and Nginx', DOMAIN), false],
			[__('Priority support', DOMAIN), false]
		];
		var table = h('table', { class: 'bzr-compare' }, [
			h('thead', {}, [h('tr', {}, [h('th', { text: '' }), h('th', { text: __('Free', DOMAIN) }), h('th', { text: 'Pro' })])]),
			h('tbody', {}, rows.map(function (r) {
				return h('tr', {}, [h('td', { text: r[0] }), h('td', { text: r[1] ? '✓' : '—' }), h('td', { text: '✓' })]);
			}))
		]);
		var link = h('a', { class: 'bzr-btn bzr-btn--honey', href: state.proUrl, target: '_blank', rel: 'noopener', text: __('See plans on beezycode.com', DOMAIN) });
		return h('div', { class: 'bzr-card' }, [
			h('h3', { text: 'Beezy Redirects Pro' }),
			h('p', { class: 'sub', text: __('Everything in the free version, plus rules that depend on the visitor, migration help and automatic fixes for broken links.', DOMAIN) }),
			table,
			h('p', {}, [link])
		]);
	}

	VIEWS = { overview: viewOverview, redirects: viewRedirects, '404': view404, tools: viewTools, settings: viewSettings, pro: viewPro };

	window.addEventListener('hashchange', function () {
		var r = location.hash.replace('#', '') || 'overview';
		if (r !== route) { route = r; if (r === '404') { errs.rows = null; } if (r === 'redirects') { list.rows = null; } if (r === 'tools') { chains = null; } if (state) { render(); } }
	});
	window.addEventListener('beforeunload', function (e) { if (draft && dirty()) { e.preventDefault(); e.returnValue = ''; } });

	route = location.hash.replace('#', '') || 'overview';
	window.beezyRedirectsAdmin = { reload: reload, render: render, newRule: newRule, go: go, api: api, h: h, card: card, btn: btn, toast: toast, ask: ask, switchEl: switchEl, field: field, state: function () { return state; }, draft: function () { return draft; }, showBar: function () { showBar(); } };
	reload();
}());
