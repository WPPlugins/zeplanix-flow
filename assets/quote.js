/* Zeplanix Flow – offerte bij de klant: keuze, live totaal, handtekening (muis, pen of vinger), akkoord of weigeren. */
(function () {
	'use strict';
	var root = document.querySelector('[data-zf-quote]');
	if (!root) { return; }
	var C = JSON.parse(root.getAttribute('data-zf-quote') || '{}');
	var T = C.i18n || {};
	var SW = 600, SH = 200; // Logische grootte van het handtekeningvlak (zelfde als op de server).

	/* ---------- bedragen: zelfde rekenregels als de server (centen, btw per tarief, half weg van nul) */
	function divRound(n, d) { var s = n < 0 ? -1 : 1; return s * Math.floor((Math.abs(n) + Math.floor(d / 2)) / d); }
	function money(c) {
		var neg = c < 0, a = Math.abs(c), int = Math.floor(a / 100), dec = String(a % 100);
		if (dec.length < 2) { dec = '0' + dec; }
		var s = String(int).replace(/\B(?=(\d{3})+(?!\d))/g, C.fmt.th);
		return (neg ? '−' : '') + '€ ' + s + C.fmt.dec + dec;
	}
	function totals(lines) {
		var by = {}, rates = [];
		lines.forEach(function (l) { var r = String(l[1]); if (!(r in by)) { by[r] = 0; rates.push(+r); } by[r] += l[0]; });
		rates.sort(function (a, b) { return b - a; });
		var excl = 0, vt = 0, vat = [];
		rates.forEach(function (r) { var b = by[String(r)], v = divRound(b * r, 100); excl += b; vt += v; vat.push([r, v]); });
		return { excl: excl, vat: vat, incl: excl + vt };
	}
	function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }

	var box = root.querySelector('[data-total]');
	function chosen() {
		var r = root.querySelector('input[name="option"]:checked');
		var key = r ? r.value : (C.options.length === 1 ? C.options[0].key : '');
		var ex = []; root.querySelectorAll('input[name="extras[]"]:checked').forEach(function (x) { ex.push(x.value); });
		return { option: key, extras: ex };
	}
	function render() {
		root.querySelectorAll('.zfq-opt, .zfq-x').forEach(function (l) { var i = l.querySelector('input'); l.classList.toggle('is-on', !!(i && i.checked)); });
		if (!box) { return; }
		var ch = chosen(), opt = C.options.filter(function (o) { return o.key === ch.option; })[0];
		if (!opt) { box.innerHTML = '<p class="zfq-choose">' + esc(T.choose) + '</p>'; return; }
		var lines = opt.lines.slice();
		C.extras.forEach(function (x) { if (ch.extras.indexOf(x.key) > -1) { lines.push([x.total, x.vat]); } });
		var t = totals(lines), h = '<dl class="zfq-sum"><dt>' + esc(T.excl) + '</dt><dd>' + money(t.excl) + '</dd>';
		t.vat.forEach(function (v) { h += '<dt>' + esc(T.vat.replace('%s', v[0]).replace('%%', '%')) + '</dt><dd>' + money(v[1]) + '</dd>'; });
		box.innerHTML = h + '<dt class="zfq-incl">' + esc(T.incl) + '</dt><dd class="zfq-incl">' + money(t.incl) + '</dd></dl>';
	}
	root.addEventListener('change', function (e) {
		if (e.target.name === 'option' || e.target.name === 'extras[]') { render(); clearField('option'); }
	});
	render();
	if (!C.open) { return; }

	/* ---------- handtekening */
	var canvas = root.querySelector('.zfq-pad canvas'), ctx = canvas.getContext('2d');
	var strokes = [], cur = null;
	function size() {
		var w = canvas.parentNode.clientWidth, h = Math.round(w * SH / SW), r = window.devicePixelRatio || 1;
		canvas.style.width = w + 'px'; canvas.style.height = h + 'px';
		canvas.width = Math.round(w * r); canvas.height = Math.round(h * r);
		ctx.setTransform(r * w / SW, 0, 0, r * h / SH, 0, 0); // Tekenen in logische coördinaten.
		redraw();
	}
	function redraw() {
		ctx.save(); ctx.setTransform(1, 0, 0, 1, 0, 0); ctx.clearRect(0, 0, canvas.width, canvas.height); ctx.restore();
		ctx.lineWidth = 3; ctx.lineCap = 'round'; ctx.lineJoin = 'round'; ctx.strokeStyle = '#14203c';
		strokes.forEach(function (s) {
			ctx.beginPath(); ctx.moveTo(s[0], s[1]);
			if (s.length === 2) { ctx.lineTo(s[0] + 0.5, s[1]); }
			for (var i = 2; i < s.length; i += 2) { ctx.lineTo(s[i], s[i + 1]); }
			ctx.stroke();
		});
	}
	function pos(e) {
		var b = canvas.getBoundingClientRect();
		return [Math.max(0, Math.min(SW, Math.round((e.clientX - b.left) * SW / b.width))), Math.max(0, Math.min(SH, Math.round((e.clientY - b.top) * SH / b.height)))];
	}
	canvas.addEventListener('pointerdown', function (e) {
		e.preventDefault();
		if (canvas.setPointerCapture) { try { canvas.setPointerCapture(e.pointerId); } catch (x) { /* oudere browsers */ } }
		cur = pos(e); strokes.push(cur); redraw(); clearField('signature');
	});
	canvas.addEventListener('pointermove', function (e) {
		if (!cur) { return; }
		e.preventDefault();
		var p = pos(e), n = cur.length;
		if (Math.abs(p[0] - cur[n - 2]) + Math.abs(p[1] - cur[n - 1]) < 2) { return; }
		cur.push(p[0], p[1]);
		if (cur.length > 3990) { cur = null; return; }
		redraw();
	});
	['pointerup', 'pointercancel', 'pointerleave'].forEach(function (t) { canvas.addEventListener(t, function () { cur = null; }); });
	root.querySelector('[data-clear]').addEventListener('click', function () { strokes = []; redraw(); });
	window.addEventListener('resize', size);
	size();
	function inkLength() {
		var len = 0;
		strokes.forEach(function (s) { for (var i = 2; i < s.length; i += 2) { len += Math.sqrt(Math.pow(s[i] - s[i - 2], 2) + Math.pow(s[i + 1] - s[i - 1], 2)); } });
		return len;
	}

	/* ---------- fouten tonen */
	var alertBox = root.querySelector('[data-sign] > .zf-alert');
	function setField(name, msg) {
		var f = root.querySelector('[data-zf-field="' + name + '"]');
		if (!f) { return false; }
		f.classList.add('zf-invalid');
		var e = f.querySelector('.zf-err'); if (e) { e.textContent = msg; e.hidden = false; }
		return true;
	}
	function clearField(name) {
		var f = root.querySelector('[data-zf-field="' + name + '"]');
		if (f) { f.classList.remove('zf-invalid'); var e = f.querySelector('.zf-err'); if (e) { e.hidden = true; } }
	}
	function clearAll() { root.querySelectorAll('.zf-invalid').forEach(function (f) { f.classList.remove('zf-invalid'); var e = f.querySelector('.zf-err'); if (e) { e.hidden = true; } }); alertBox.hidden = true; alertBox.innerHTML = ''; }
	function say(msg, reload) {
		alertBox.textContent = msg; alertBox.hidden = false;
		if (reload) { var b = document.createElement('button'); b.type = 'button'; b.className = 'zf-btn zf-sub'; b.textContent = T.reload; b.onclick = function () { location.reload(); }; alertBox.appendChild(document.createElement('br')); alertBox.appendChild(b); }
		alertBox.scrollIntoView({ block: 'center', behavior: 'smooth' });
	}
	root.addEventListener('input', function (e) { if (e.target.name) { clearField(e.target.name); } });
	root.querySelector('[name="agree"]').addEventListener('change', function () { clearField('agree'); });

	/* ---------- versturen */
	function post(data) {
		var body = new URLSearchParams();
		Object.keys(data).forEach(function (k) {
			if (Array.isArray(data[k])) { data[k].forEach(function (v) { body.append(k + '[]', v); }); } else { body.append(k, data[k]); }
		});
		body.append('action', 'zeplanix_flow_quote_decide');
		body.append('_zfnonce', C.nonce);
		body.append('t', C.token);
		body.append('v', C.version);
		return fetch(C.ajax, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) { return r.json().catch(function () { return { success: false }; }); });
	}
	function handle(btn, label, j) {
		if (j && j.success) { location.reload(); return; }
		btn.disabled = false; btn.textContent = label;
		var d = (j && j.data) || {};
		(d.fields || []).forEach(function (f) { setField(f, d.message); });
		say(d.message || T.failed, d.code === 'stale' || d.code === 'decided');
	}
	var accept = root.querySelector('[data-accept]');
	accept.addEventListener('click', function () {
		clearAll();
		var ch = chosen(), name = root.querySelector('[name="name"]').value.trim(), bad = false;
		if (!ch.option) { say(T.noOption); bad = true; root.querySelector('.zfq-options').scrollIntoView({ block: 'center', behavior: 'smooth' }); return; }
		if (name.length < 2) { setField('name', T.noName); bad = true; }
		if (inkLength() < 40) { setField('signature', T.noSign); bad = true; }
		if (!root.querySelector('[name="agree"]').checked) { setField('agree', T.noAgree); bad = true; }
		if (bad) { var f = root.querySelector('.zf-invalid'); if (f) { f.scrollIntoView({ block: 'center', behavior: 'smooth' }); } return; }
		var label = accept.textContent;
		accept.disabled = true; accept.textContent = T.sending; // Dubbelklik: de server maakt toch maar één akkoord.
		post({ 'do': 'accept', option: ch.option, extras: ch.extras, name: name, signature: JSON.stringify(strokes) })
			.then(function (j) { handle(accept, label, j); })
			.catch(function () { handle(accept, label, null); });
	});
	root.querySelector('[data-decline-open]').addEventListener('click', function () {
		var d = root.querySelector('[data-decline]'); d.hidden = !d.hidden;
		if (!d.hidden) { d.querySelector('textarea').focus(); }
	});
	var decline = root.querySelector('[data-decline-send]');
	decline.addEventListener('click', function () {
		clearAll();
		var reason = root.querySelector('[name="reason"]').value.trim();
		if (reason.length < 3) { setField('reason', T.noReason); return; }
		if (!window.confirm(T.confirmNo)) { return; }
		var label = decline.textContent;
		decline.disabled = true; decline.textContent = T.sending;
		post({ 'do': 'decline', reason: reason, name: root.querySelector('[name="name"]').value.trim() })
			.then(function (j) { handle(decline, label, j); })
			.catch(function () { handle(decline, label, null); });
	});
})();
