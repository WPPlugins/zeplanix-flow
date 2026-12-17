/* Zeplanix Flow – aanvraagformulier. Zonder afhankelijkheden. */
(function () {
	'use strict';
	var cfg = window.zeplanixFlowForm || {};
	var t = cfg.i18n || {};

	function fmt(s, n) {
		return String(s || '').replace('%d', n);
	}

	document.querySelectorAll('.zf').forEach(function (root) {
		var form = root.querySelector('.zf-form');
		if (!form) {
			return;
		}
		var input = form.querySelector('input[type=file]');
		var thumbs = form.querySelector('.zf-thumbs');
		var alertBox = form.querySelector('.zf-alert');
		var button = form.querySelector('.zf-btn');
		var files = [];

		/* Verse nonce en tijdstempel: werkt ook als de pagina uit een cache komt. */
		if (cfg.tokenUrl && window.fetch) {
			fetch(cfg.tokenUrl, { credentials: 'same-origin' })
				.then(function (r) { return r.json(); })
				.then(function (j) {
					if (j && j.success) {
						form.querySelector('[name=_zfnonce]').value = j.data.nonce;
						form.querySelector('[name=zf_t]').value = j.data.t;
					}
				})
				.catch(function () {});
		}

		function fieldError(name, msg) {
			var box = form.querySelector('[data-zf-field="' + name + '"]');
			if (!box) {
				return;
			}
			var err = box.querySelector('.zf-err');
			box.classList.toggle('zf-invalid', !!msg);
			if (err) {
				err.textContent = msg || '';
				err.hidden = !msg;
			}
		}

		function clearErrors() {
			form.querySelectorAll('.zf-invalid').forEach(function (el) { el.classList.remove('zf-invalid'); });
			form.querySelectorAll('.zf-err').forEach(function (el) { el.hidden = true; el.textContent = ''; });
			alertBox.hidden = true;
		}

		function renderThumbs() {
			thumbs.innerHTML = '';
			files.forEach(function (f, i) {
				var li = document.createElement('li');
				if (/^image\//.test(f.type)) {
					var img = document.createElement('img');
					img.alt = '';
					img.src = URL.createObjectURL(f);
					img.onload = function () { URL.revokeObjectURL(img.src); };
					li.appendChild(img);
				} else {
					var doc = document.createElement('span');
					doc.className = 'zf-doc';
					doc.textContent = 'PDF';
					li.appendChild(doc);
				}
				var rm = document.createElement('button');
				rm.type = 'button';
				rm.className = 'zf-rm';
				rm.setAttribute('aria-label', (t.remove || 'Remove') + ': ' + f.name);
				rm.textContent = '×';
				rm.addEventListener('click', function () {
					files.splice(i, 1);
					renderThumbs();
				});
				li.appendChild(rm);
				thumbs.appendChild(li);
			});
		}

		if (input) {
			input.addEventListener('change', function () {
				fieldError('files', '');
				Array.prototype.forEach.call(input.files, function (f) {
					if (f.size > (cfg.maxMb || 10) * 1048576) {
						fieldError('files', fmt(t.tooBig, cfg.maxMb || 10));
						return;
					}
					if (files.length >= (cfg.maxFiles || 8)) {
						fieldError('files', fmt(t.tooMany, cfg.maxFiles || 8));
						return;
					}
					files.push(f);
				});
				input.value = '';
				renderThumbs();
			});
		}

		/* Foutmelding van een veld verdwijnt zodra de klant het aanpast. */
		form.addEventListener('input', function (e) {
			var box = e.target.closest('[data-zf-field]');
			if (box && box.classList.contains('zf-invalid')) {
				fieldError(box.getAttribute('data-zf-field'), '');
				if (!form.querySelector('.zf-invalid')) {
					alertBox.hidden = true;
				}
			}
		});

		form.addEventListener('submit', function (e) {
			if (!window.fetch || !window.FormData) {
				return; /* Gewone verzending. */
			}
			e.preventDefault();
			if (button.disabled) {
				return;
			}
			clearErrors();
			var data = new FormData(form);
			data.delete('zf_files[]');
			files.forEach(function (f) { data.append('zf_files[]', f, f.name); });
			var label = button.textContent;
			button.disabled = true;
			button.textContent = t.sending || '…';
			fetch(form.getAttribute('action'), { method: 'POST', body: data, credentials: 'same-origin', headers: { Accept: 'application/json' } })
				.then(function (r) { return r.json().catch(function () { return { success: false, data: {} }; }); })
				.then(function (j) {
					if (j && j.success) {
						var done = root.querySelector('.zf-done');
						done.querySelector('[data-zf-number]').textContent = j.data.number;
						form.hidden = true;
						done.hidden = false;
						done.focus();
						return;
					}
					var d = (j && j.data) || {};
					Object.keys(d.fields || {}).forEach(function (k) { fieldError(k, d.fields[k]); });
					alertBox.textContent = d.message || t.failed;
					alertBox.hidden = false;
					var first = form.querySelector('.zf-invalid input, .zf-invalid textarea');
					(first || alertBox).focus && (first || alertBox).focus();
					button.disabled = false;
					button.textContent = label;
				})
				.catch(function () {
					/* Netwerkfout: zelfde sleutel blijft staan, dus opnieuw proberen maakt geen dubbele aanvraag. */
					alertBox.textContent = t.failed;
					alertBox.hidden = false;
					button.disabled = false;
					button.textContent = label;
				});
		});
	});
})();
