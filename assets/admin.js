/* Zeplanix Flow – beheer: dubbel versturen tegenhouden op alle Flow-schermen (de server is toch idempotent).
 * Luistert op window: draait na de eigen handlers op document (bv. workorder.js met bevestiging en handtekening) en doet
 * niets als die het versturen al tegenhielden. Een knop met onclick="return confirm()" verstuurt bij Annuleren niet.
 * Niet bewaakt: GET-formulieren (zoeken, filters), formulieren naar een ander venster en downloads (data-zf-repeat).
 */
(function () {
	'use strict';
	var AGAIN = 8000; // Geen antwoord (download, netwerk weg)? Na 8 s mag het opnieuw.

	function guarded(form) {
		return 'post' === String(form.getAttribute('method') || '').toLowerCase() &&
			!form.hasAttribute('data-zf-repeat') &&
			(!form.target || '_self' === form.target);
	}

	function release(form) {
		form.removeAttribute('data-zf-busy');
		form.querySelectorAll('[data-zf-off]').forEach(function (b) { b.disabled = false; b.removeAttribute('data-zf-off'); });
	}

	window.addEventListener('submit', function (e) {
		var form = e.target;
		if (e.defaultPrevented || !form || 'FORM' !== form.nodeName || !guarded(form)) { return; }
		if (form.hasAttribute('data-zf-busy')) { e.preventDefault(); return; }
		form.setAttribute('data-zf-busy', '1');
		var btn = e.submitter || form.querySelector('button:not([type="button"]), input[type="submit"]');
		// Na het versturen uitschakelen: een uitgeschakelde knop zou zijn naam/waarde niet meer meesturen.
		setTimeout(function () { if (btn && !btn.disabled) { btn.disabled = true; btn.setAttribute('data-zf-off', '1'); } }, 0);
		setTimeout(function () { release(form); }, AGAIN);
	});

	// Link uit een e-mail (0.15.1): #zf-open-<soort>-<id> wordt de beheerlink met nonce van de ingelogde gebruiker.
	// Zonder JavaScript blijft de standaardweergave staan (lijst of agenda van vandaag).
	// Ook bij een ander anker op dezelfde pagina (hashchange): dan laadt de browser de pagina niet opnieuw.
	function openFromHash() {
		var nav = window.zeplanixFlowNav, m = /^#zf-open-([a-z]+)-([0-9-]{1,10})$/.exec(window.location.hash || '');
		if (!m || !nav || !nav.open || !Object.prototype.hasOwnProperty.call(nav.open, m[1])) { return; }
		window.location.replace(String(nav.open[m[1]]).replace('__ID__', encodeURIComponent(m[2])));
	}
	openFromHash();
	window.addEventListener('hashchange', openFromHash);

	// Import in stappen (0.15.1, was een inline script): het formulier "Verder importeren" gaat na een korte pauze vanzelf.
	// Zonder JavaScript klikt de gebruiker zelf; dubbel versturen wordt hierboven en op de server tegengehouden.
	document.querySelectorAll('form[data-zf-autonext]').forEach(function (f) {
		var ms = parseInt(f.getAttribute('data-zf-autonext'), 10) || 800;
		setTimeout(function () {
			if (f.dataset.zfSent) { return; }
			f.dataset.zfSent = '1';
			f.submit();
		}, ms);
	});

	// Dienst: foto kiezen uit de mediabibliotheek (wp.media wordt in de footer geladen: pas bij de klik nakijken).
	document.querySelectorAll('[data-zfa-img-pick]').forEach(function (b) {
		var frame;
		b.addEventListener('click', function () {
			if (!window.wp || !window.wp.media) { return; }
			if (!frame) {
				frame = window.wp.media({ multiple: false, library: { type: 'image' } });
				frame.on('select', function () {
					var a = frame.state().get('selection').first().toJSON();
					var form = b.closest('form') || document;
					var input = form.querySelector('[data-zfa-img]');
					var prev = form.querySelector('[data-zfa-img-prev]');
					if (input) { input.value = a.id; }
					if (prev) {
						prev.innerHTML = '';
						var img = document.createElement('img');
						img.src = (a.sizes && a.sizes.thumbnail ? a.sizes.thumbnail.url : a.url);
						img.width = 96;
						prev.appendChild(img);
					}
				});
			}
			frame.open();
		});
	});

	// Uitval: een andere oplossing kiezen zet het bijhorende concept (onderwerp + bericht) in het formulier.
	// Een zelf aangepast bericht wordt pas vervangen na bevestiging.
	document.querySelectorAll('.zfa-cover-form').forEach(function (f) {
		var d = {}, dirty = false;
		var s = f.querySelector('[name=subject]'), t = f.querySelector('[name=message]');
		var T = (window.zeplanixFlowNav && window.zeplanixFlowNav.i18n) || {};
		try { d = JSON.parse(f.getAttribute('data-drafts')) || {}; } catch (e) { d = {}; }
		if (!s || !t) { return; }
		s.addEventListener('input', function () { dirty = true; });
		t.addEventListener('input', function () { dirty = true; });
		f.querySelectorAll('[name=choice]').forEach(function (r) {
			r.addEventListener('change', function () {
				var x = d[r.value];
				if (!x) { return; }
				if (dirty && !window.confirm(T.replaceDraft || '')) { return; }
				s.value = x.s;
				t.value = x.t;
				dirty = false;
			});
		});
	});

	// Terugknop (pagina uit de bfcache): knoppen weer bruikbaar maken.
	window.addEventListener('pageshow', function (e) {
		if (e.persisted) { document.querySelectorAll('form[data-zf-busy]').forEach(release); }
	});
}());
