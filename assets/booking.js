/* Zeplanix Flow – online boeken, Mijn afspraak en aanmelden. Zonder afhankelijkheden. */
(function () {
	'use strict';
	var C = window.zeplanixFlowBooking || {};
	var T = C.i18n || {};

	function el(tag, cls, text) {
		var e = document.createElement(tag);
		if (cls) { e.className = cls; }
		if (text !== undefined) { e.textContent = text; }
		return e;
	}
	function qs(obj) {
		return Object.keys(obj).map(function (k) { return encodeURIComponent(k) + '=' + encodeURIComponent(obj[k]); }).join('&');
	}
	function post(action, data) {
		data.action = 'zeplanix_flow_' + action;
		return fetch(C.ajax, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: qs(data)
		}).then(function (r) { return r.json().catch(function () { return { success: false, data: {} }; }); });
	}
	function get(action, data) {
		data.action = 'zeplanix_flow_' + action;
		return fetch(C.ajax + '?' + qs(data), { credentials: 'same-origin' }).then(function (r) { return r.json(); });
	}
	function fresh() {
		return get('btoken', {}).then(function (j) { return j && j.success ? j.data : null; });
	}
	// Lezen en acties met de geheime link (vrije momenten, Mijn afspraak, wachtlijst): POST met een verse nonce (0.15.1, geen
	// $_GET en geen POST zonder nonce). Eén nonce per 10 minuten (ook op een pagina uit een cache); verlopen → één keer opnieuw.
	var nTok = null, nTokAt = 0;
	function freshNonce(force) {
		if (force || !nTok || Date.now() - nTokAt > 600000) {
			nTokAt = Date.now();
			nTok = fresh();
		}
		return nTok;
	}
	function nonced(action, q) {
		function ask(t) {
			var data = { _zfnonce: t ? t.nonce : '' };
			Object.keys(q).forEach(function (k) { data[k] = q[k]; });
			return post(action, data);
		}
		return freshNonce(false).then(ask).then(function (j) {
			if (j && !j.success && j.data && 'nonce' === j.data.code) {
				return freshNonce(true).then(ask);
			}
			return j;
		});
	}
	function addDays(ymd, n) {
		var p = ymd.split('-');
		var d = new Date(Date.UTC(+p[0], +p[1] - 1, +p[2] + n));
		return d.toISOString().slice(0, 10);
	}
	function dayLabel(ymd) {
		var p = ymd.split('-');
		var d = new Date(Date.UTC(+p[0], +p[1] - 1, +p[2], 12));
		var loc = C.locale || undefined;
		return {
			wd: d.toLocaleDateString(loc, { weekday: 'short', timeZone: 'UTC' }),
			day: d.toLocaleDateString(loc, { day: 'numeric', timeZone: 'UTC' }),
			mon: d.toLocaleDateString(loc, { month: 'short', timeZone: 'UTC' }),
			full: d.toLocaleDateString(loc, { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' })
		};
	}
	function clearErrors(form) {
		var alert = form.querySelector('.zf-alert');
		form.querySelectorAll('.zf-invalid').forEach(function (f) { f.classList.remove('zf-invalid'); });
		if (alert) { alert.textContent = ''; alert.hidden = true; }
	}

	function showErrors(form, j) {
		var alert = form.querySelector('.zf-alert');
		form.querySelectorAll('.zf-invalid').forEach(function (f) { f.classList.remove('zf-invalid'); });
		var d = (j && j.data) || {};
		(d.fields || []).forEach(function (name) {
			var f = form.querySelector('[data-zf-field="' + name + '"]');
			if (f) { f.classList.add('zf-invalid'); }
		});
		if (alert) {
			alert.textContent = d.message || T.failed || '';
			alert.hidden = false;
		}
		var first = form.querySelector('.zf-invalid input, .zf-invalid textarea');
		if (first) { first.focus(); }
	}

	/* Dag- en momentkiezer, gedeeld door boeken en verzetten. */
	function Picker(root, opts) {
		var days = root.querySelector('.zf-days');
		var slots = root.querySelector('.zf-slots');
		var from = opts.today;
		var cache = {};
		var current = null;
		function render(map, full) {
			full = full || [];
			days.innerHTML = '';
			var prev = el('button', 'zf-nav', '‹');
			prev.type = 'button';
			prev.setAttribute('aria-label', T.earlier || '');
			prev.disabled = from <= opts.today;
			prev.addEventListener('click', function () { from = addDays(from, -14); load(); });
			days.appendChild(prev);
			var firstFree = null;
			for (var i = 0; i < 14; i++) {
				var ymd = addDays(from, i);
				var lab = dayLabel(ymd);
				var b = el('button', 'zf-day');
				b.type = 'button';
				b.dataset.day = ymd;
				b.appendChild(el('small', '', lab.wd));
				b.appendChild(el('b', '', lab.day));
				b.appendChild(el('small', '', lab.mon));
				b.setAttribute('aria-label', lab.full);
				var n = (map[ymd] || []).length;
				var isFull = !n && opts.onFull && full.indexOf(ymd) !== -1;
				if (isFull) {
					b.classList.add('zf-full');
					b.appendChild(el('small', 'zf-full-l', T.full));
				} else if (!n) { b.disabled = true; } else if (!firstFree) { firstFree = ymd; }
				b.addEventListener('click', function () { pick(this.dataset.day, map, full); });
				days.appendChild(b);
			}
			var next = el('button', 'zf-nav', '›');
			next.type = 'button';
			next.setAttribute('aria-label', T.later || '');
			next.addEventListener('click', function () { from = addDays(from, 14); load(); });
			days.appendChild(next);
			if (current && (map[current] || full.indexOf(current) !== -1)) { pick(current, map, full); } else if (firstFree) { pick(firstFree, map, full); } else { slots.innerHTML = ''; slots.appendChild(el('p', 'zf-small', T.noSlots)); }
		}
		function pick(ymd, map, full) {
			current = ymd;
			days.querySelectorAll('.zf-day').forEach(function (b) { b.setAttribute('aria-pressed', b.dataset.day === ymd ? 'true' : 'false'); });
			slots.innerHTML = '';
			var list = map[ymd] || [];
			if (!list.length) {
				if (opts.onFull && (full || []).indexOf(ymd) !== -1) {
					slots.appendChild(el('p', 'zf-small', T.fullDay));
					var w = el('button', 'zf-btn zf-sub', T.joinWait);
					w.type = 'button';
					w.addEventListener('click', function () { opts.onFull(ymd, dayLabel(ymd).full); });
					slots.appendChild(w);
					return;
				}
				slots.appendChild(el('p', 'zf-small', T.noSlots));
				return;
			}
			list.forEach(function (s) {
				var txt = s.time + (s.left && opts.showLeft && opts.showLeft() ? ' · ' + (T.left || '%d').replace('%d', s.left) : '');
				var b = el('button', 'zf-slot', txt);
				b.type = 'button';
				b.addEventListener('click', function () { opts.onPick(s, dayLabel(ymd).full); });
				slots.appendChild(b);
			});
		}
		function load() {
			var key = opts.key() + '|' + from;
			slots.innerHTML = '';
			slots.appendChild(el('p', 'zf-small', T.loading));
			if (cache[key]) { render(cache[key].days, cache[key].full); return; }
			var q = opts.query();
			q.from = from;
			nonced('slots', q).then(function (j) {
				var map = j && j.success ? (j.data.days || {}) : {};
				if (Array.isArray(map)) { map = {}; }
				var full = j && j.success && Array.isArray(j.data.full) ? j.data.full : [];
				cache[key] = { days: map, full: full };
				render(map, full);
			}).catch(function () { slots.innerHTML = ''; slots.appendChild(el('p', 'zf-small', T.failed)); });
		}
		return {
			load: function () { current = null; load(); },
			reset: function () { cache = {}; },
			// Direct naar een dag (link uit de wachtlijstmail).
			show: function (ymd) { from = ymd < opts.today ? opts.today : ymd; current = ymd; load(); }
		};
	}

	/* ---------- boeken ---------- */
	document.querySelectorAll('[data-zf-book]').forEach(function (root) {
		var D = JSON.parse(root.getAttribute('data-zf-book'));
		var state = { item: null, staff: 0, where: 'shop', location: 0, slot: null, label: '', party: 1, waitDay: '', part: 'any' };
		var notice = root.querySelector('[data-notice]');
		function say(msg) { if (notice && msg) { notice.textContent = msg; notice.hidden = false; } }
		// "Net geboekt": de klant staat weer bij de uren en het gegevensblad is verborgen, dus de melding moet hier staan (b16).
		var warned = null;
		function warn(msg) {
			if (!notice || !msg) { return; }
			if (!warned) { warned = { text: notice.textContent, hidden: notice.hidden }; }
			notice.setAttribute('role', 'alert');
			notice.classList.remove('zf-info');
			notice.hidden = false;
			notice.textContent = msg;
		}
		function unwarn() {
			if (!warned) { return; }
			notice.textContent = warned.text; // Een eerdere melding (planlink, wachtlijst) komt terug.
			notice.hidden = warned.hidden;
			warned = null;
			notice.classList.add('zf-info');
			notice.removeAttribute('role');
			clearErrors(panes.details.querySelector('form'));
		}
		var panes = {};
		root.querySelectorAll('[data-pane]').forEach(function (p) { panes[p.dataset.pane] = p; });
		var steps = root.querySelectorAll('.zf-steps li');
		function go(name) {
			Object.keys(panes).forEach(function (k) { panes[k].hidden = k !== name; });
			steps.forEach(function (li) { li.classList.toggle('on', li.dataset.step === name); });
			var h = panes[name].querySelector('h3, .zf-chosen, button');
			if (name !== 'service' && root.getBoundingClientRect().top < 0) { root.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
			if (h && (name === 'done' || name === 'waited')) { panes[name].focus(); }
		}
		root.querySelectorAll('[data-back]').forEach(function (b) { b.addEventListener('click', function () { go(b.dataset.back); }); });

		var list = root.querySelector('.zf-services');
		D.services.forEach(function (s) {
			var b = el('button', 'zf-svc');
			b.type = 'button';
			b.setAttribute('role', 'listitem');
			if (s.image) { var im = el('img'); im.src = s.image; im.alt = ''; im.loading = 'lazy'; b.appendChild(im); }
			var tx = el('span', 'zf-svc-t');
			tx.appendChild(el('b', '', s.name));
			if (s.desc) { tx.appendChild(el('span', 'zf-svc-d', s.desc)); }
			var meta = el('span', 'zf-svc-m', s.duration + ' ' + (T.minutes || 'min') + (s.price ? ' · ' + s.price + (s.perPerson ? ' ' + T.perPerson : '') : ''));
			tx.appendChild(meta);
			if (s.pay) { tx.appendChild(el('span', 'zf-svc-p', s.pay)); }
			b.appendChild(tx);
			b.addEventListener('click', function () { choose(s); });
			list.appendChild(b);
		});

		function chips(name, items, value, onChange) {
			var wrap = root.querySelector('[data-chips="' + name + '"]');
			wrap.innerHTML = '';
			items.forEach(function (it) {
				var b = el('button', 'zf-chip', it.label);
				b.type = 'button';
				b.setAttribute('aria-pressed', String(it.value) === String(value) ? 'true' : 'false');
				b.addEventListener('click', function () {
					wrap.querySelectorAll('.zf-chip').forEach(function (x) { x.setAttribute('aria-pressed', 'false'); });
					b.setAttribute('aria-pressed', 'true');
					onChange(it.value);
				});
				wrap.appendChild(b);
			});
		}

		var picker = Picker(panes.time, {
			today: D.today,
			key: function () { return state.item.id + '|' + state.staff + '|' + state.party + '|' + state.where; },
			query: function () { return { item: state.item.id, staff: state.staff, party: state.party, where: state.where }; },
			showLeft: function () { return state.item && state.item.group; },
			onFull: D.waitlist ? function (ymd, label) {
				state.waitDay = ymd;
				panes.wait.querySelector('.zf-chosen').textContent = state.item.name + ' · ' + label + (state.party > 1 ? ' · ' + T.persons.replace('%d', state.party) : '');
				var parts = T.parts || {};
				state.part = 'any';
				chips('part', Object.keys(parts).map(function (k) { return { value: k, label: parts[k] }; }), 'any', function (v) { state.part = v; });
				go('wait');
			} : null,
			onPick: function (slot, label) {
				unwarn();
				state.slot = slot;
				state.label = label + ' · ' + slot.time + (state.party > 1 ? ' · ' + T.persons.replace('%d', state.party) : '');
				var who = state.staff ? state.item.staff.filter(function (m) { return m.id === state.staff; })[0] : null;
				panes.details.querySelector('.zf-chosen').textContent = state.item.name + ' · ' + state.label + (who ? ' · ' + who.name : '');
				panes.details.querySelector('.zf-addr').hidden = state.where !== 'onsite';
				var pn = panes.details.querySelector('.zf-pay-note');
				pn.textContent = state.item.pay || '';
				pn.hidden = !state.item.pay;
				go('details');
			}
		});

		function choose(s) {
			unwarn();
			state.item = s;
			state.staff = 0;
			state.party = 1;
			state.where = s.where === 'onsite' ? 'onsite' : 'shop';
			panes.time.querySelector('.zf-chosen').textContent = s.name + ' · ' + s.duration + ' ' + (T.minutes || 'min') + (s.price ? ' · ' + s.price + (s.perPerson ? ' ' + T.perPerson : '') : '');
			var optParty = panes.time.querySelector('[data-opt="party"]');
			optParty.hidden = !(s.maxParty > 1);
			optParty.querySelector('.zf-party').textContent = '1';
			var optStaff = panes.time.querySelector('[data-opt="staff"]');
			optStaff.hidden = s.staff.length < 2;
			if (s.staff.length > 1) {
				chips('staff', [{ value: 0, label: T.any }].concat(s.staff.map(function (m) { return { value: m.id, label: m.name }; })), 0, function (v) { state.staff = +v; picker.load(); });
			}
			var optWhere = panes.time.querySelector('[data-opt="where"]');
			var whereItems = [];
			if (s.where !== 'onsite') {
				if (D.locations.length > 1) {
					D.locations.forEach(function (l) { whereItems.push({ value: 'loc' + l.id, label: l.name }); });
				} else {
					whereItems.push({ value: 'shop', label: D.locations[0] ? D.locations[0].name : T.atShop });
				}
			}
			if (s.where !== 'shop') { whereItems.push({ value: 'onsite', label: T.onsite }); }
			optWhere.hidden = whereItems.length < 2;
			state.location = D.locations.length === 1 ? D.locations[0].id : 0;
			if (whereItems.length > 1) {
				var first = whereItems[0].value;
				setWhere(first);
				chips('where', whereItems, first, setWhere);
			}
			go('time');
			picker.load();
		}
		function setWhere(v) {
			var before = state.where;
			if (v === 'onsite') { state.where = 'onsite'; state.location = 0; } else {
				state.where = 'shop';
				if (String(v).indexOf('loc') === 0) { state.location = +String(v).slice(3); }
			}
			// Op locatie kan reistijd gelden: vrije momenten opnieuw ophalen.
			if (before !== state.where && !panes.time.hidden) { picker.load(); }
		}
		if (D.services.length === 1) { choose(D.services[0]); }

		// Aantal personen (groepsles, tafel).
		panes.time.querySelectorAll('[data-party]').forEach(function (b) {
			b.addEventListener('click', function () {
				var max = (state.item && state.item.maxParty) || 1;
				state.party = Math.max(1, Math.min(max, state.party + (+b.dataset.party)));
				panes.time.querySelector('.zf-party').textContent = String(state.party);
				picker.load();
			});
		});

		// Wachtlijst: inschrijven.
		var wform = panes.wait.querySelector('form');
		wform.addEventListener('submit', function (e) {
			e.preventDefault();
			var btn = wform.querySelector('.zf-btn');
			if (btn.disabled) { return; }
			var label = btn.textContent;
			btn.disabled = true;
			btn.textContent = T.sending;
			clearErrors(wform);
			fresh().then(function (tok) {
				var data = { do: 'join', _zfnonce: tok ? tok.nonce : '', zf_t: tok ? tok.t : '', item_id: state.item.id, staff_id: state.staff, day: state.waitDay, part: state.part, party: state.party };
				new FormData(wform).forEach(function (v, k) { data[k] = v; });
				return new Promise(function (res) { setTimeout(res, 3100); }).then(function () { return post('waitlist', data); });
			}).then(function (j) {
				btn.disabled = false;
				btn.textContent = label;
				if (j && j.success) {
					panes.waited.querySelector('.zf-chosen').textContent = panes.wait.querySelector('.zf-chosen').textContent;
					go('waited');
					return;
				}
				if (j && j.data && j.data.code === 'free') { picker.reset(); go('time'); picker.show(state.waitDay); }
				if (j && j.data && j.data.code === 'optout') { var rs = wform.querySelector('[data-zf-field="resubscribe"]'); if (rs) { rs.hidden = false; } }
				showErrors(wform, j);
			}).catch(function () { btn.disabled = false; btn.textContent = label; showErrors(wform, null); });
		});

		var form = panes.details.querySelector('form');
		form.addEventListener('input', function (e) {
			var f = e.target.closest('.zf-invalid');
			if (f) { f.classList.remove('zf-invalid'); }
		});
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			var btn = form.querySelector('.zf-btn');
			if (btn.disabled) { return; }
			var label = btn.textContent;
			btn.disabled = true;
			btn.textContent = T.sending;
			fresh().then(function (tok) {
				var data = {
					_zfnonce: tok ? tok.nonce : '',
					zf_t: tok ? tok.t : '',
					idem: D.idem,
					party: state.party,
					item_id: state.item.id,
					staff_id: state.slot.staff_id,
					start: state.slot.start,
					where: state.where,
					location_id: state.location
				};
				if (D.series) { data.series = D.series; }
				new FormData(form).forEach(function (v, k) { data[k] = v; });
				// Minimale invultijd: het tijdstempel moet minstens 3 s oud zijn.
				return new Promise(function (res) { setTimeout(res, 3100); }).then(function () { return post('book', data); });
			}).then(function (j) {
				if (j && j.success) {
					if (j.data.redirect) { window.location.href = j.data.redirect; return; }
					panes.done.querySelector('.zf-chosen').textContent = state.item.name + ' · ' + state.label;
					panes.done.querySelector('.zf-ref').textContent = j.data.number || '';
					var m = panes.done.querySelector('[data-manage]');
					if (j.data.manage) { m.href = j.data.manage; } else { m.hidden = true; }
					go('done');
					return;
				}
				btn.disabled = false;
				btn.textContent = label;
				showErrors(form, j);
				if (j && j.data && j.data.code === 'taken') { picker.reset(); go('time'); picker.load(); warn(j.data.message || T.failed); }
			}).catch(function () {
				btn.disabled = false;
				btn.textContent = label;
				showErrors(form, null);
			});
		});
		go(D.services.length === 1 ? 'time' : 'service');

		// Link uit een wachtlijstmail.
		say(D.notice);
		if (D.leave) {
			go('leave');
			var lb = panes.leave.querySelector('[data-leave]');
			lb.addEventListener('click', function () {
				lb.disabled = true;
				nonced('waitlist', { do: 'leave', t: D.leave }).then(function (j) {
					var a = panes.leave.querySelector('.zf-alert');
					a.textContent = (j && j.data && j.data.message) || T.failed;
					a.hidden = false;
					if (j && j.success) { lb.hidden = true; } else { lb.disabled = false; }
				});
			});
		} else if (D.stop) {
			go('stop');
			var sb = panes.stop.querySelector('[data-stop]');
			sb.addEventListener('click', function () {
				sb.disabled = true;
				nonced('waitlist', { do: 'stop', t: D.stop }).then(function (j) {
					var a = panes.stop.querySelector('.zf-alert');
					a.textContent = (j && j.data && j.data.message) || T.failed;
					a.hidden = false;
					if (j && j.success) { sb.hidden = true; } else { sb.disabled = false; }
				});
			});
		} else if (D.accept) {
			// Aanbod met vastgehouden plaats: één knop bevestigt precies die afspraak (dubbelklik veilig).
			go('accept');
			panes.accept.querySelector('.zf-chosen').textContent = D.accept.what;
			panes.accept.querySelector('[data-until]').textContent = D.accept.until;
			var pn2 = panes.accept.querySelector('.zf-pay-note');
			pn2.textContent = D.accept.pay || '';
			pn2.hidden = !D.accept.pay;
			var ab = panes.accept.querySelector('[data-accept]');
			var db = panes.accept.querySelector('[data-decline]');
			var aa = panes.accept.querySelector('.zf-alert');
			ab.addEventListener('click', function () {
				if (ab.disabled) { return; }
				ab.disabled = true; db.disabled = true;
				var label = ab.textContent;
				ab.textContent = T.sending;
				nonced('waitlist', { do: 'accept', t: D.accept.token }).then(function (j) {
					if (j && j.success) {
						if (j.data.redirect) { window.location.href = j.data.redirect; return; }
						panes.done.querySelector('.zf-chosen').textContent = D.accept.what;
						var m = panes.done.querySelector('[data-manage]');
						if (j.data.manage) { m.href = j.data.manage; } else { m.hidden = true; }
						go('done');
						return;
					}
					ab.textContent = label;
					aa.textContent = (j && j.data && j.data.message) || T.failed;
					aa.hidden = false;
					var gone = j && j.data && (j.data.code === 'expired' || j.data.code === 'token' || j.data.code === 'gone');
					ab.hidden = !!gone; db.hidden = !!gone;
					if (!gone) { ab.disabled = false; db.disabled = false; }
				}).catch(function () { ab.textContent = label; ab.disabled = false; db.disabled = false; aa.textContent = T.failed; aa.hidden = false; });
			});
			db.addEventListener('click', function () {
				if (db.disabled) { return; }
				ab.disabled = true; db.disabled = true;
				nonced('waitlist', { do: 'leave', t: D.accept.token }).then(function (j) {
					aa.textContent = (j && j.data && j.data.message) || T.failed;
					aa.hidden = false;
					if (j && j.success) { ab.hidden = true; db.hidden = true; } else { ab.disabled = false; db.disabled = false; }
				});
			});
		} else if (D.pick) {
			var ps = D.services.filter(function (x) { return x.id === D.pick; })[0];
			if (ps) { choose(ps); }
		} else if (D.offer) {
			var svc = D.services.filter(function (x) { return x.id === D.offer.item; })[0];
			if (svc) {
				choose(svc);
				if (D.offer.staff && svc.staff.length > 1) {
					state.staff = D.offer.staff;
					chips('staff', [{ value: 0, label: T.any }].concat(svc.staff.map(function (m) { return { value: m.id, label: m.name }; })), D.offer.staff, function (v) { state.staff = +v; picker.load(); });
				}
				state.party = Math.max(1, Math.min(svc.maxParty || 1, D.offer.party || 1));
				panes.time.querySelector('.zf-party').textContent = String(state.party);
				picker.show(D.offer.day);
				say(D.offer.until);
			}
		}
	});

	/* ---------- Mijn afspraak ---------- */
	document.querySelectorAll('[data-zf-manage]').forEach(function (root) {
		var alert = root.querySelector('.zf-alert[role=alert]');
		function act(data) {
			data.t = C.token;
			return nonced('manage', data).then(function (j) {
				if (j && j.success) { window.location.reload(); return; }
				alert.textContent = (j && j.data && j.data.message) || T.failed;
				alert.hidden = false;
			});
		}
		var move = root.querySelector('.zf-move');
		var picker = move ? Picker(move, {
			today: C.today,
			key: function () { return 'm'; },
			query: function () { return { item: C.item, t: C.token }; },
			onPick: function (slot, day) {
				// Eén tik mag een afspraak niet ongemerkt verplaatsen.
				if (!window.confirm((T.confirmMove || '').replace('%s', (day || '') + ' · ' + slot.time))) { return; }
				act({ do: 'move', start: slot.start });
			}
		}) : null;
		root.querySelectorAll('[data-do]').forEach(function (b) {
			b.addEventListener('click', function () {
				var d = b.dataset.do;
				if (d === 'cancel' && !window.confirm(T.confirmCxl)) { return; }
				if (d === 'move') { move.hidden = false; picker.load(); return; }
				b.disabled = true;
				act({ do: d }).then(function () { b.disabled = false; });
			});
		});
	});

	/* ---------- aanmelden aan de balie ---------- */
	document.querySelectorAll('[data-zf-checkin]').forEach(function (root) {
		var form = root.querySelector('form');
		var done = root.querySelector('.zf-done');
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			var btn = form.querySelector('.zf-btn');
			btn.disabled = true;
			clearErrors(form);
			fresh().then(function (tok) {
				return post('checkin',{ _zfnonce: tok ? tok.nonce : '', who: form.who.value, zf_website: form.zf_website.value });
			}).then(function (j) {
				btn.disabled = false;
				if (j && j.success) {
					form.hidden = true;
					done.querySelector('h3').textContent = j.data.message;
					done.hidden = false;
					done.focus();
					// Kiosk: de volgende klant krijgt een leeg formulier zonder melding van de vorige.
					setTimeout(function () { form.reset(); clearErrors(form); form.hidden = false; done.hidden = true; }, 12000);
					return;
				}
				showErrors(form, j);
			});
		});
	});
}());
