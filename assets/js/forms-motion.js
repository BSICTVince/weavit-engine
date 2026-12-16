/**
 * Weavit Forms motion. Optional polish driven by each form's settings (Forms > edit > Motion), using GSAP when the
 * theme has loaded it. No GSAP, or "reduce motion" set in the visitor's system: nothing animates and nothing breaks.
 *
 * A form opts in through data attributes (bootg_form_motion_attrs() prints them):
 *   data-anim-entrance="none|fade-up|stagger"   how the form arrives
 *   data-anim-invalid="1"                       shake the fields that need attention
 *   data-anim-success="1"                       pop the thank-you message
 *
 * Themes that submit by AJAX call: weavitForms.invalid( form, elements ), weavitForms.success( form, element ).
 */
(function () {
	'use strict';
	var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
	var G = function () { return window.gsap || null; };
	var on = function (form, attr) { return form && form.getAttribute(attr) === '1'; };

	function entrance(form) {
		var mode = form.getAttribute('data-anim-entrance');
		if (!mode || mode === 'none' || reduce || !G() || form.__wvIn) { return; }
		form.__wvIn = true;
		if (mode === 'stagger') {
			var items = form.querySelectorAll('label, fieldset, button[type=submit], button:not([type]), h2, p');
			G().from(items, { y: 14, opacity: 0, duration: 0.45, ease: 'power2.out', stagger: 0.045, clearProps: 'transform,opacity' });
		} else {
			G().from(form, { y: 22, opacity: 0, duration: 0.6, ease: 'power2.out', clearProps: 'transform,opacity' });
		}
	}

	window.weavitForms = {
		invalid: function (form, els) {
			if (reduce || !G() || !on(form, 'data-anim-invalid') || !els || !els.length) { return; }
			G().fromTo(els, { x: -7 }, { x: 0, duration: 0.55, ease: 'elastic.out(1,.3)', clearProps: 'transform' });
		},
		success: function (form, el) {
			if (reduce || !G() || !on(form, 'data-anim-success') || !el) { return; }
			G().fromTo(el, { scale: 0.94, opacity: 0 }, { scale: 1, opacity: 1, duration: 0.5, ease: 'back.out(1.6)', clearProps: 'transform,opacity' });
		},
		entrance: entrance
	};

	function init() {
		document.querySelectorAll('form[data-anim-entrance]').forEach(entrance);
		document.querySelectorAll('form[data-anim-success="1"] .bootg-form-msg--success').forEach(function (el) {
			window.weavitForms.success(el.closest('form'), el);
		});
	}
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
	window.addEventListener('load', init); // GSAP may arrive late (deferred); entrance only runs once per form.
})();
