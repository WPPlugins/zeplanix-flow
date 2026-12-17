/* Zeplanix Flow – werkbon op de gsm: handtekening (vinger, pen of muis), bevestigingen, lopende klok, dubbel tikken. */
(function () {
	'use strict';
	var T = window.zeplanixFlowWo || {};
	var SW = 600, SH = 200; // Logische grootte van het handtekeningvlak (zelfde als op de server).

	/* ---------- handtekening: streken in logische coördinaten → verborgen veld (JSON) */
	function pad(box) {
		var canvas = box.querySelector('canvas'), input = box.querySelector('input[name="signature"]'), ctx = canvas.getContext('2d');
		var strokes = [], cur = null;
		function size() {
			var w = box.clientWidth || 300, h = Math.round(w * SH / SW), r = window.devicePixelRatio || 1;
			canvas.style.width = w + 'px'; canvas.style.height = h + 'px';
			canvas.width = Math.round(w * r); canvas.height = Math.round(h * r);
			ctx.setTransform(r * w / SW, 0, 0, r * h / SH, 0, 0);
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
			input.value = strokes.length ? JSON.stringify(strokes) : '';
		}
		function pos(e) {
			var b = canvas.getBoundingClientRect();
			return [Math.max(0, Math.min(SW, Math.round((e.clientX - b.left) * SW / b.width))), Math.max(0, Math.min(SH, Math.round((e.clientY - b.top) * SH / b.height)))];
		}
		canvas.addEventListener('pointerdown', function (e) {
			e.preventDefault();
			if (canvas.setPointerCapture) { try { canvas.setPointerCapture(e.pointerId); } catch (x) { /* oudere browsers */ } }
			cur = pos(e); strokes.push(cur); box.classList.remove('zf-invalid'); redraw();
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
		var clear = box.querySelector('[data-zfw-clear]');
		if (clear) { clear.addEventListener('click', function () { strokes = []; redraw(); }); }
		window.addEventListener('resize', size);
		size();
		box.zfwInk = function () {
			var len = 0;
			strokes.forEach(function (s) { for (var i = 2; i < s.length; i += 2) { len += Math.sqrt(Math.pow(s[i] - s[i - 2], 2) + Math.pow(s[i + 1] - s[i - 1], 2)); } });
			return len;
		};
	}
	document.querySelectorAll('[data-zfw-sig]').forEach(pad);

	/* ---------- "klant niet aanwezig": handtekening verbergen */
	document.querySelectorAll('[data-zfw-absent]').forEach(function (cb) {
		var block = cb.form.querySelector('[data-zfw-sigblock]');
		function sync() { if (block) { block.hidden = cb.checked; } }
		cb.addEventListener('change', sync); sync();
	});

	/* ---------- versturen: controle vooraf, bevestiging, knop blokkeren (de server is toch idempotent) */
	document.addEventListener('submit', function (e) {
		var form = e.target, btn = e.submitter || form.querySelector('button:not([type="button"])');
		if (btn && btn.hasAttribute('data-zfw-needsig')) {
			var absent = form.querySelector('[data-zfw-absent]');
			if (!(absent && absent.checked)) {
				var name = form.querySelector('[name="name"]'), box = form.querySelector('[data-zfw-sig]');
				if (name && name.value.trim().length < 2) { e.preventDefault(); name.focus(); name.setCustomValidity(T.noName || ''); name.reportValidity(); name.setCustomValidity(''); return; }
				if (box && box.zfwInk && box.zfwInk() < 40) { e.preventDefault(); box.classList.add('zf-invalid'); box.scrollIntoView({ block: 'center', behavior: 'smooth' }); window.alert(T.noSign || ''); return; }
			}
		}
		var msg = btn && btn.getAttribute('data-confirm');
		if (msg && !window.confirm(msg)) { e.preventDefault(); return; }
		if (btn) {
			if (btn.dataset.zfwBusy) { e.preventDefault(); return; }
			btn.dataset.zfwBusy = '1';
			setTimeout(function () { btn.disabled = true; if (btn.textContent.length > 2) { btn.textContent = T.sending || btn.textContent; } }, 0);
		}
	});

	/* ---------- lopende klok */
	document.querySelectorAll('[data-zfw-since]').forEach(function (el) {
		var since = parseInt(el.getAttribute('data-zfw-since'), 10);
		function tick() {
			var m = Math.max(0, Math.floor((Date.now() - since) / 60000)), h = Math.floor(m / 60), mm = m % 60;
			el.textContent = (T.running || '%s').replace('%s', h + ':' + (mm < 10 ? '0' : '') + mm);
		}
		tick(); setInterval(tick, 20000);
	});
})();
