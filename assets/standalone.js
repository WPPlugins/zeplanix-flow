/* Zeplanix Flow – eigen pagina's bij de klant (betaalverzoek, klantomgeving): één klik per formulier.
 * De knop wordt na het versturen gemarkeerd als bezig; een tweede klik verstuurt niet opnieuw.
 * De server beschermt zich daarnaast zelf (formuliersleutel, snelheidsgrens).
 * Welke knop: <body data-zf-busy="[data-zf-pay]">; zonder attribuut de eerste knop van het formulier.
 */
(function () {
	'use strict';
	var sel = (document.body && document.body.getAttribute('data-zf-busy')) || 'button';

	document.addEventListener('submit', function (e) {
		var b = e.target && e.target.querySelector ? e.target.querySelector(sel) : null;
		if (!b) { return; }
		if (b.dataset.busy) {
			e.preventDefault();
			return;
		}
		b.dataset.busy = '1';
		b.setAttribute('aria-busy', 'true');
	});
}());
