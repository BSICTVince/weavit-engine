/* Weavit > Google Reviews: live preview, saving and the Connect Reviews window. */
(function () {
	var C = window.weavitGR, $ = function (s, r) { return (r || document).querySelector(s); }, $$ = function (s, r) { return [].slice.call((r || document).querySelectorAll(s)); };
	var msg = $('.wvgr-msg'), dlg = $('.wvgr-dialog'), build = $('.wvgr-build'), frame = $('.wvgr-view iframe'), dirty = false;

	function send(what, data) {
		data = data || new FormData();
		data.set('action', 'weavit_gr'); data.set('nonce', C.nonce); data.set('do', what);
		return fetch(C.ajax, { method: 'POST', body: data, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (r) {
			if (!r || !r.success) throw new Error(typeof (r && r.data) === 'string' ? r.data : 'That did not save. Reload the page and try again.');
			return r.data;
		});
	}
	function say(text, bad) { msg.textContent = text; msg.hidden = !text; msg.classList.toggle('wvgr-err', !!bad); }
	// After a reload the message is shown once. While building, the page is not reloaded, so unsaved settings stay.
	function done(d) {
		if (build) { if (dlg.open) dlg.close(); say(d.message || 'Saved.'); preview(); return; }
		try { sessionStorage.setItem('wvgr', d.message || 'Saved.'); } catch (e) {}
		location.reload();
	}
	try { var note = sessionStorage.getItem('wvgr'); if (note) { say(note); sessionStorage.removeItem('wvgr'); } } catch (e) {}

	/* window */
	function pane(name) {
		$$('[data-pane]', dlg).forEach(function (el) { if (el.closest('nav')) el.classList.toggle('on', el.dataset.pane === name); else el.hidden = el.dataset.pane !== name; });
		$('.wvgr-err', dlg).hidden = true;
	}
	function open(name, values) {
		var f = $('form[data-pane=manual]', dlg); f.reset(); f.elements.review.value = '';
		if (values) Object.keys(values).forEach(function (k) { if (f.elements[k]) f.elements[k].value = values[k]; });
		pane(name); dlg.showModal();
	}
	$$('nav [data-pane]', dlg).forEach(function (b) { b.onclick = function () { pane(b.dataset.pane); }; });
	$('.wvgr-x').onclick = function () { dlg.close(); };
	$$('form', dlg).forEach(function (f) {
		f.onsubmit = function (e) {
			e.preventDefault(); var b = $('.button-primary', f), err = $('.wvgr-err', dlg); b.disabled = true; err.hidden = true;
			send(f.dataset.do, new FormData(f)).then(done).catch(function (x) { err.textContent = x.message; err.hidden = false; }).then(function () { b.disabled = false; });
		};
	});

	document.addEventListener('click', function (e) {
		var b = e.target.closest('.wvgr button'); if (!b) return;
		if (b.dataset.connect) open(b.dataset.connect);
		if (b.dataset.edit) open('manual', JSON.parse(b.dataset.edit));
		if ('copy' in b.dataset) {
			var input = b.parentNode.querySelector('.wvgr-code'); input.select();
			(navigator.clipboard ? navigator.clipboard.writeText(input.value) : Promise.reject()).catch(function () { document.execCommand('copy'); }).then(function () { b.textContent = 'Copied'; setTimeout(function () { b.textContent = 'Copy'; }, 1500); });
		}
		if (b.dataset.do) {
			if (b.dataset.sure && !confirm(b.dataset.sure)) return;
			var d = new FormData(); if (b.dataset.id) d.set('id', b.dataset.id); if (b.dataset.review) d.set('review', b.dataset.review);
			b.disabled = true; send(b.dataset.do, d).then(done).catch(function (x) { if (dlg.open) dlg.close(); say(x.message, true); }).then(function () { b.disabled = false; });
		}
	});

	/* builder */
	if (!build) return;
	var turn = 0, timer;
	function fit() {
		var layout = $('#wvgr-layout').value;
		$$('[data-only]', build).forEach(function (p) { p.hidden = p.dataset.only.split(' ').indexOf(layout) < 0; });
		$$('.wvgr-panel details').forEach(function (d) { d.hidden = !$('.wvgr-field:not([hidden])', d); });
	}
	function preview() {
		var n = ++turn;
		send('preview', new FormData(build)).then(function (d) { if (n !== turn) return; frame.srcdoc = d.html; $('.wvgr-sample').hidden = !d.sample; }).catch(function (x) { say(x.message, true); });
	}
	build.addEventListener('input', function (e) {
		var box = e.target.closest('.wvgr-colour');
		if (box) { var c = box.children; if (e.target === c[0]) c[1].value = c[0].value; else if (/^#[0-9a-f]{6}$/i.test(c[1].value)) c[0].value = c[1].value; }
		dirty = true; if (e.target.name === 'name') return;
		fit(); clearTimeout(timer); timer = setTimeout(preview, 250);
	});
	addEventListener('message', function (e) { if (e.source === frame.contentWindow && e.data && e.data.weavitGR) frame.style.height = Math.min(2400, Math.max(120, +e.data.weavitGR || 0)) + 'px'; });
	addEventListener('beforeunload', function (e) { if (dirty) e.preventDefault(); });
	$$('.wvgr-sizes button').forEach(function (b) { b.onclick = function () { $$('.wvgr-sizes button').forEach(function (x) { x.classList.toggle('on', x === b); }); frame.style.width = b.dataset.size ? b.dataset.size + 'px' : ''; }; });
	build.onsubmit = function (e) {
		e.preventDefault(); var d = new FormData(build); d.set('id', build.dataset.id);
		send('save_widget', d).then(function (r) {
			dirty = false; build.dataset.id = r.id; $('.wvgr-bar .wvgr-code').value = '[weavit_google_reviews id="' + r.id + '"]'; $('.wvgr-bar [data-copy]').disabled = false;
			history.replaceState(null, '', C.edit + r.id); say(r.message + ' Paste its shortcode into any page.');
		}).catch(function (x) { say(x.message, true); });
	};
	fit(); preview();
})();
