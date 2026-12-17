/* Zeplanix Flow – offerte opstellen: regels, keuzepakketten, extra's en live totalen (zelfde rekenregels als de server). */
(function () {
	'use strict';
	var form = document.querySelector('[data-zfq-editor]');
	if (!form) { return; }
	var C = JSON.parse(form.getAttribute('data-zfq-editor') || '{}');
	var T = C.i18n, F = C.fmt;
	var state = {
		lines: (C.draft.lines || []).map(fromLine),
		packages: (C.draft.packages || []).map(function (p) { return { name: p.name, desc: p.desc || '', lines: (p.lines || []).map(fromLine) }; }),
		extras: (C.draft.extras || []).map(fromLine)
	};

	/* ---------- getallen */
	function divRound(n, d) { var s = n < 0 ? -1 : 1; return s * Math.floor((Math.abs(n) + Math.floor(d / 2)) / d); }
	function parseCents(v) {
		var s = String(v == null ? '' : v).replace(/[\s €]/g, ''), neg = /^[-−]/.test(s);
		s = s.replace(/[^0-9,.]/g, '');
		if (!s) { return 0; }
		if (s.indexOf(',') > -1) { s = s.replace(/\./g, '').replace(',', '.'); } else if (/^\d{1,3}(\.\d{3})+$/.test(s)) { s = s.replace(/\./g, ''); }
		var m = /^(\d{0,10})(?:\.(\d*))?$/.exec(s);
		if (!m) { return 0; }
		var d = ((m[2] || '') + '000').slice(0, 3), c = (+m[1] || 0) * 100 + +d.slice(0, 2) + (+d[2] >= 5 ? 1 : 0);
		return neg ? -c : c;
	}
	function parseQty(v) {
		var m = /^(\d{1,5})(?:\.(\d{1,2}))?$/.exec(String(v == null ? '' : v).replace(/\s/g, '').replace(',', '.'));
		if (!m) { return 0; }
		var q = +m[1] * 100 + +((m[2] || '') + '00').slice(0, 2);
		return q > 0 && q <= 1000000 ? q : 0;
	}
	function money(c) {
		var neg = c < 0, a = Math.abs(c), d = String(a % 100);
		if (d.length < 2) { d = '0' + d; }
		return (neg ? '−' : '') + '€ ' + String(Math.floor(a / 100)).replace(/\B(?=(\d{3})+(?!\d))/g, F.th) + F.dec + d;
	}
	function centsInput(c) { var neg = c < 0, a = Math.abs(c), d = String(a % 100); if (d.length < 2) { d = '0' + d; } return (neg ? '-' : '') + Math.floor(a / 100) + F.dec + d; }
	function qtyInput(q) { return String(q == null ? '1' : q).replace('.', F.dec); }
	function lineTotal(l) { var q = parseQty(l.qty) || 100; return divRound(q * parseCents(l.price), 100); }
	function totals(lines) {
		var by = {}, rates = [];
		lines.forEach(function (l) { if (!String(l.desc).trim()) { return; } var r = String(+l.vat); if (!(r in by)) { by[r] = 0; rates.push(+r); } by[r] += lineTotal(l); });
		rates.sort(function (a, b) { return b - a; });
		var excl = 0, vt = 0;
		rates.forEach(function (r) { var b = by[String(r)]; excl += b; vt += divRound(b * r, 100); });
		return { excl: excl, vat: vt, incl: excl + vt };
	}
	function fromLine(l) { return { item_id: l.item_id || 0, desc: l.desc || '', qty: qtyInput(l.qty), unit: l.unit || 'pc', price: centsInput(+l.price || 0), vat: +l.vat, cost: l.cost == null ? '' : centsInput(+l.cost) }; }
	function blank() { return { item_id: 0, desc: '', qty: '1', unit: 'pc', price: '', vat: 21, cost: '' }; }
	/* C5: interne kostprijs per eenheid (alleen met recht op kosten; de server bewaart ze buiten het ontwerp) */
	function lineCost(l) { if (!C.costs || !String(l.desc).trim() || String(l.cost == null ? '' : l.cost).trim() === '') { return null; } var q = parseQty(l.qty) || 100; return divRound(q * Math.max(0, parseCents(l.cost)), 100); }
	function costSum(lines) { var c = 0, miss = 0; lines.forEach(function (l) { if (!String(l.desc).trim()) { return; } var v = lineCost(l); if (v === null) { miss++; } else { c += v; } }); return { cost: c, missing: miss }; }
	function el(tag, attrs, kids) {
		var e = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) { if (k === 'text') { e.textContent = attrs[k]; } else if (k.indexOf('on') === 0) { e.addEventListener(k.slice(2), attrs[k]); } else { e.setAttribute(k, attrs[k]); } });
		(kids || []).forEach(function (k) { if (k) { e.appendChild(k); } });
		return e;
	}

	/* ---------- eenheden-lijst (vrije tekst blijft mogelijk) */
	var dl = el('datalist', { id: 'zfq-units' });
	Object.keys(C.units).forEach(function (k) { dl.appendChild(el('option', { value: k, label: C.units[k] })); });
	form.appendChild(dl);

	/* ---------- regeltabel */
	function table(list, onChange) {
		var wrap = el('div', { 'class': 'zfq-lines-ed' });
		function draw() {
			wrap.innerHTML = '';
			var t = el('table', { 'class': 'zfa-table zfq-ed' });
			var heads = C.costs ? [T.desc, T.qty, T.unit, T.price, T.vat, T.total, T.costTotal, ''] : [T.desc, T.qty, T.unit, T.price, T.vat, T.total, ''];
			if (C.costs) { t.className += ' zfq-has-cost'; }
			t.appendChild(el('thead', {}, [el('tr', {}, heads.map(function (h, i) { var a = { text: h, 'class': i > 0 && i < heads.length - 1 ? 'zfq-n' : '' }; if (C.costs && i === 6) { a.title = T.cost; a['class'] += ' zfq-c'; } return el('th', a); }))]));
			var tb = el('tbody');
			if (!list.length) { tb.appendChild(el('tr', {}, [el('td', { colspan: String(heads.length), 'class': 'zfa-meta', text: T.empty })])); }
			list.forEach(function (l, i) {
				var tot = el('td', { 'class': 'zfq-n zfq-tot', text: String(l.desc).trim() ? money(lineTotal(l)) : '' });
				function upd(k) { return function (e) { l[k] = e.target.value; tot.textContent = String(l.desc).trim() ? money(lineTotal(l)) : ''; onChange(); }; }
				var vat = el('select', { 'aria-label': T.vat, onchange: upd('vat') });
				C.rates.forEach(function (r) { var o = el('option', { value: r, text: r + '%' }); if (+l.vat === r) { o.selected = true; } vat.appendChild(o); });
				var desc = el('textarea', { rows: String(Math.min(4, Math.max(1, String(l.desc).split('\n').length))), 'aria-label': T.desc, maxlength: '1000', oninput: upd('desc') }); desc.value = l.desc;
				var qty = el('input', { type: 'text', inputmode: 'decimal', 'aria-label': T.qty, oninput: upd('qty') }); qty.value = l.qty;
				var unit = el('input', { type: 'text', list: 'zfq-units', maxlength: '12', 'aria-label': T.unit, oninput: upd('unit') }); unit.value = l.unit;
				var price = el('input', { type: 'text', inputmode: 'decimal', 'aria-label': T.price, oninput: upd('price') }); price.value = l.price;
				var cost = null;
				if (C.costs) { cost = el('input', { type: 'text', inputmode: 'decimal', placeholder: '0' + F.dec + '00', 'aria-label': T.cost, 'data-zfq-cost': '1', oninput: function (e) { l.cost = e.target.value; onChange(); } }); cost.value = l.cost == null ? '' : l.cost; }
				var rm = el('button', { type: 'button', 'class': 'zfq-rm', title: T.remove, 'aria-label': T.remove, text: '×', onclick: function () { list.splice(i, 1); draw(); onChange(); } });
				tb.appendChild(el('tr', {}, [el('td', { 'class': 'zfq-desc' }, [desc]), el('td', { 'class': 'zfq-q' }, [qty]), el('td', { 'class': 'zfq-u' }, [unit]), el('td', { 'class': 'zfq-p' }, [price]), el('td', { 'class': 'zfq-v' }, [vat]), tot, cost ? el('td', { 'class': 'zfq-c' }, [cost]) : null, el('td', {}, [rm])]));
			});
			t.appendChild(tb);
			wrap.appendChild(el('div', { 'class': 'zfa-table-wrap' }, [t]));
			var add = el('button', { type: 'button', 'class': 'zfa-btn zfa-sub', text: T.addLine, onclick: function () { if (list.length < C.max.lines) { list.push(blank()); draw(); onChange(); wrap.querySelector('tbody tr:last-child textarea').focus(); } } });
			var bar = el('div', { 'class': 'zfq-addbar' }, [add]);
			if (C.catalog.length) {
				var cat = el('select', { 'aria-label': T.fromCat, onchange: function (e) {
					var it = C.catalog.filter(function (x) { return String(x.id) === e.target.value; })[0];
					if (it && list.length < C.max.lines) { list.push({ item_id: it.id, desc: it.name, qty: '1', unit: it.unit, price: centsInput(it.price), vat: C.rates.indexOf(it.vat) > -1 ? it.vat : 21, cost: '' }); draw(); onChange(); }
					e.target.value = '';
				} });
				cat.appendChild(el('option', { value: '', text: T.fromCat }));
				C.catalog.forEach(function (it) { cat.appendChild(el('option', { value: it.id, text: it.name + (it.price ? ' · ' + money(it.price) : '') })); });
				bar.appendChild(cat);
			}
			wrap.appendChild(bar);
		}
		draw();
		return wrap;
	}

	/* ---------- secties */
	var totalsBox = form.querySelector('[data-zfq-totals]');
	function refresh() {
		var rows = [];
		var common = state.lines;
		if (state.packages.length) {
			state.packages.forEach(function (p, i) { rows.push([p.name || (T.option + ' ' + (i + 1)), totals(common.concat(p.lines)), costSum(common.concat(p.lines))]); });
		} else {
			rows.push([T.base, totals(common), costSum(common)]);
		}
		var t = el('table', { 'class': 'zfa-table zfq-totals' });
		t.appendChild(el('thead', {}, [el('tr', {}, [el('th', { text: T.option }), el('th', { 'class': 'zfq-n', text: T.excl }), el('th', { 'class': 'zfq-n', text: T.vatAmt }), el('th', { 'class': 'zfq-n', text: T.incl }), C.costs ? el('th', { 'class': 'zfq-n', text: T.costTotal }) : null, C.costs ? el('th', { 'class': 'zfq-n', text: T.margin }) : null])]));
		var tb = el('tbody');
		rows.forEach(function (r) {
			var cells = [el('td', { text: r[0] }), el('td', { 'class': 'zfq-n', text: money(r[1].excl) }), el('td', { 'class': 'zfq-n', text: money(r[1].vat) }), el('td', { 'class': 'zfq-n' }, [el('strong', { text: money(r[1].incl) })])];
			if (C.costs) { var m = r[1].excl - r[2].cost; cells.push(el('td', { 'class': 'zfq-n', 'data-zfq-costsum': '1', text: money(r[2].cost) + (r[2].missing ? ' *' : '') })); cells.push(el('td', { 'class': 'zfq-n', 'data-zfq-margin': '1', text: money(m) + (r[1].excl ? ' (' + (Math.round(m * 1000 / r[1].excl) / 10).toFixed(1).replace('.', F.dec) + '%)' : '') })); }
			tb.appendChild(el('tr', {}, cells));
		});
		t.appendChild(tb);
		totalsBox.innerHTML = '';
		totalsBox.appendChild(t);
		if (C.costs && rows.some(function (r) { return r[2].missing; })) { totalsBox.appendChild(el('p', { 'class': 'zfa-meta', 'data-zfq-costnote': '1', text: T.costMissing })); }
		if (state.extras.some(function (x) { return String(x.desc).trim(); })) {
			var x = totals(state.extras);
			totalsBox.appendChild(el('p', { 'class': 'zfa-meta', text: T.extrasNote + ' + ' + money(x.excl) + ' ' + T.exclShort + ' / + ' + money(x.incl) + ' ' + T.inclShort }));
		}
	}
	if (!state.lines.length && !state.packages.length) { state.lines.push(blank()); }
	form.querySelector('[data-zfq-lines="lines"]').appendChild(table(state.lines, refresh));
	form.querySelector('[data-zfq-lines="extras"]').appendChild(table(state.extras, refresh));
	var pkWrap = form.querySelector('[data-zfq-packages]');
	var addPkg = form.querySelector('[data-zfq-add-pkg]');
	function drawPackages() {
		pkWrap.innerHTML = '';
		state.packages.forEach(function (p, i) {
			var name = el('input', { type: 'text', maxlength: '60', 'aria-label': T.pkgName, placeholder: T.pkgName, oninput: function (e) { p.name = e.target.value; refresh(); } }); name.value = p.name;
			var desc = el('textarea', { rows: '2', maxlength: '1000', 'aria-label': T.pkgDesc, placeholder: T.pkgDesc, oninput: function (e) { p.desc = e.target.value; } }); desc.value = p.desc;
			var rm = el('button', { type: 'button', 'class': 'button-link zfq-rmpkg', text: T.rmPkg, onclick: function () { if (window.confirm(T.confirmRm)) { state.packages.splice(i, 1); drawPackages(); refresh(); } } });
			pkWrap.appendChild(el('div', { 'class': 'zfq-pkg' }, [el('div', { 'class': 'zfq-pkg-h' }, [el('span', { 'class': 'zfq-pkg-n', text: String(i + 1) }), name, rm]), desc, table(p.lines, refresh)]));
		});
		addPkg.hidden = state.packages.length >= C.max.packages;
	}
	addPkg.addEventListener('click', function () {
		if (state.packages.length >= C.max.packages) { return; }
		state.packages.push({ name: C.names[state.packages.length] || '', desc: '', lines: [blank()] });
		drawPackages(); refresh();
		var inputs = pkWrap.querySelectorAll('.zfq-pkg-h input'); inputs[inputs.length - 1].focus();
	});
	drawPackages();
	refresh();

	/* ---------- bewaren: alles als JSON; de server normaliseert en rekent opnieuw */
	var doBtn = null;
	form.querySelectorAll('button[name="do"]').forEach(function (b) { b.addEventListener('click', function () { doBtn = b; }); });
	form.addEventListener('submit', function (e) {
		if (doBtn && doBtn.hasAttribute('data-zfq-send') && !window.confirm(T.confirmSend)) { e.preventDefault(); return; }
		function out(l) { var o = { item_id: l.item_id, desc: l.desc, qty: l.qty, unit: l.unit, price: l.price, vat: +l.vat }; if (C.costs) { o.cost = l.cost == null ? '' : String(l.cost); } return o; }
		form.querySelector('[name="draft_json"]').value = JSON.stringify({
			lines: state.lines.map(out),
			packages: state.packages.map(function (p) { return { name: p.name, desc: p.desc, lines: p.lines.map(out) }; }),
			extras: state.extras.map(out)
		});
		form.querySelectorAll('button[name="do"]').forEach(function (b) { if (b !== doBtn) { b.disabled = true; } });
		setTimeout(function () { if (doBtn) { doBtn.disabled = true; } }, 0); // Geen dubbele verzending; de waarde van de knop gaat nog mee.
	});
})();
