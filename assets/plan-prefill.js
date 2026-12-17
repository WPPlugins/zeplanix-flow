/* Zeplanix Flow – "Afspraak plannen" vanuit een aanvaarde offerte: de plansleutel gaat mee in elk boekingsformulier
 * en, voor een ingelogde planner, worden lege klantvelden ingevuld met de gegevens van het dossier.
 * Gegevens: window.zeplanixFlowPlan = { plan, fill?, notice? } (wp_localize_script).
 */
(function () {
	'use strict';
	var D = window.zeplanixFlowPlan;
	var root = document.querySelector('.zf-book');
	if (!D || !D.plan || !root) { return; }

	root.querySelectorAll('form').forEach(function (form) {
		var h = document.createElement('input');
		h.type = 'hidden';
		h.name = 'plan';
		h.value = D.plan;
		form.appendChild(h);
		Object.keys(D.fill || {}).forEach(function (k) {
			var f = form.querySelector('[name="' + k + '"]');
			if (f && !f.value) { f.value = D.fill[k]; }
		});
	});

	if (D.notice) {
		var n = document.createElement('p');
		n.className = 'zf-alert zf-info';
		n.textContent = D.notice;
		root.insertBefore(n, root.firstChild);
	}
}());
