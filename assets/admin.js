(function () {
	'use strict';

	var cfg = window.SS || {};
	var $ = function (sel, root) { return (root || document).querySelector(sel); };
	var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };

	function post(fd) {
		if (!(fd instanceof FormData)) {
			var o = fd;
			fd = new FormData();
			Object.keys(o).forEach(function (k) { fd.append(k, o[k]); });
		}
		fd.append('nonce', cfg.nonce);
		return fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: fd }).then(function (r) {
			return r.json().catch(function () { throw new Error('Respons server bukan JSON (HTTP ' + r.status + '). Kemungkinan timeout atau error PHP.'); });
		});
	}

	/* ---------- Tabs, show-if, secret ---------- */
	var form = $('#ss-form');

	function showTab(name) {
		var tabs = $$('.ss-tab'), panels = $$('.ss-panel');
		if (!tabs.length) { return; }
		if (!panels.some(function (p) { return p.dataset.panel === name; })) { name = tabs[0].dataset.tab; }
		tabs.forEach(function (t) {
			var on = t.dataset.tab === name;
			t.classList.toggle('is-active', on);
			t.setAttribute('aria-selected', on ? 'true' : 'false');
			t.tabIndex = on ? 0 : -1;
		});
		panels.forEach(function (p) { p.hidden = p.dataset.panel !== name; });
		var f = $('#ss_tab');
		if (f) { f.value = name; }
		if (history.replaceState) { history.replaceState(null, '', '#' + name); }
	}

	function applyShowIf() {
		if (!form) { return; }
		$$('[data-showif]').forEach(function (el) {
			var ok = el.dataset.showif.split('&').every(function (cond) {
				var parts = cond.split('=');
				var input = form.querySelector('[name="s[' + parts[0] + ']"]');
				var cur = '';
				if (input) { cur = input.type === 'checkbox' ? (input.checked ? '1' : '0') : input.value; }
				return cur === parts[1];
			});
			el.hidden = !ok;
		});
	}

	if (form) {
		$$('.ss-tab').forEach(function (t, i, all) {
			t.addEventListener('click', function () { showTab(t.dataset.tab); });
			// Panah kiri/kanan, Home, End: pola tablist standar.
			t.addEventListener('keydown', function (e) {
				var j = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: all.length - 1 }[e.key];
				if (j === undefined) { return; }
				e.preventDefault();
				var n = all[(j + all.length) % all.length];
				showTab(n.dataset.tab);
				n.focus();
			});
		});
		showTab((location.hash || '').replace('#', ''));
		form.addEventListener('change', applyShowIf);
		applyShowIf();
	}

	document.addEventListener('click', function (e) {
		var eye = e.target.closest('[data-ss-eye]');
		if (!eye) { return; }
		var input = eye.parentNode.querySelector('input');

		function reveal() { input.type = 'text'; eye.textContent = 'Sembunyi'; eye.disabled = false; }

		if (input.type === 'text') {
			input.type = 'password';
			eye.textContent = 'Lihat';
			return;
		}
		// Nilai tersimpan tidak pernah dicetak di HTML; ambil dari server saat diminta.
		if (input.value === '' && eye.dataset.stored === '1') {
			eye.disabled = true;
			eye.textContent = 'Memuat...';
			post({ action: 'shortsmith_reveal_secret', key: eye.dataset.key }).then(function (res) {
				if (res && res.success) { input.value = res.data.value; }
				reveal();
			}).catch(function () { eye.disabled = false; eye.textContent = 'Lihat'; alert('Gagal mengambil nilai tersimpan.'); });
			return;
		}
		reveal();
	});

	/* ---------- Tombol tes ---------- */
	function renderResult(out, res) {
		out.hidden = false;
		out.textContent = '';
		if (!res || !res.success) {
			out.className = 'ss-result is-fail';
			out.textContent = (res && res.data && res.data.message) || 'Permintaan ditolak.';
			return;
		}
		var d = res.data;
		out.className = 'ss-result ' + (d.ok ? 'is-ok' : 'is-fail');
		var t = document.createElement('strong');
		t.textContent = (d.ok ? 'OK: ' : 'Gagal: ') + d.title;
		out.appendChild(t);
		var ul = document.createElement('ul');
		(d.lines || []).forEach(function (l) {
			var li = document.createElement('li');
			li.textContent = l;
			ul.appendChild(li);
		});
		out.appendChild(ul);
		if (d.details) {
			var pre = document.createElement('pre');
			pre.textContent = d.details;
			out.appendChild(pre);
		}
	}

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('[data-ss-test]');
		if (!btn || !form) { return; }
		var box = btn.closest('.ss-test');
		var out = $('.ss-result', box);

		var data = new FormData();
		new FormData(form).forEach(function (v, k) { if (k.indexOf('s[') === 0) { data.append(k, v); } });
		data.append('action', 'shortsmith_' + btn.dataset.ssTest);
		if (btn.dataset.mode) { data.append('mode', btn.dataset.mode); }
		var vid = $('[data-ss-video]', box);
		if (vid) { data.append('video_id', vid.value.trim()); }

		btn.disabled = true;
		out.hidden = false;
		out.className = 'ss-result is-loading';
		out.textContent = 'Menguji... (tes video bisa memakan waktu 30-90 detik)';

		post(data).then(function (res) { renderResult(out, res); })
			.catch(function (err) { out.className = 'ss-result is-fail'; out.textContent = err.message; })
			.then(function () { btn.disabled = false; });
	});

	/* ---------- Ambil daftar model (GET /models), input tetap bisa diketik manual ---------- */
	document.addEventListener('click', function (e) {
		var btn = e.target.closest('[data-ss-models]');
		if (!btn || !form) { return; }
		var wrap = btn.closest('.ss-model');
		var list = $('datalist', wrap);
		var note = $('.ss-help', wrap);

		var data = new FormData();
		new FormData(form).forEach(function (v, k) { if (k.indexOf('s[') === 0) { data.append(k, v); } });
		data.append('action', 'shortsmith_list_models');

		btn.disabled = true;
		note.textContent = 'Mengambil daftar model...';
		post(data).then(function (res) {
			if (!res || !res.success) { throw new Error((res && res.data && res.data.message) || 'Permintaan ditolak.'); }
			list.textContent = '';
			res.data.models.forEach(function (m) {
				var o = document.createElement('option');
				o.value = m;
				list.appendChild(o);
			});
			note.textContent = res.data.models.length + ' model ditemukan. Klik kolom model untuk memilih, atau ketik manual.';
		}).catch(function (err) { note.textContent = 'Gagal: ' + err.message; })
			.then(function () { btn.disabled = false; });
	});

	/* ---------- Job: proses sekarang + progres ---------- */
	var job = $('#ss-job');
	if (!job) { return; }

	var el = {
		state: $('[data-ss=state]', job), msg: $('[data-ss=msg]', job), logs: $('[data-ss=logs]', job),
		next: $('[data-ss=next]', job), last: $('[data-ss=last]', job),
		bar: $('.ss-progress__bar', job), wrap: $('.ss-progress', job), sync: $('[data-ss-sync]', job)
	};
	var timer = null;
	var lastReq = { dry: '0', video_id: '', mode: '', langs: '' };

	function localTime(s) {
		var d = new Date(String(s).replace(' ', 'T') + 'Z');
		return isNaN(d) ? '' : d.toLocaleTimeString();
	}

	function statsText(stats) {
		var k = Object.keys(stats || {});
		return k.length ? ' (' + k.map(function (x) { return x + ': ' + stats[x]; }).join(', ') + ')' : '';
	}

	function render(d) {
		var active = d.running || d.queued > 0;
		el.state.className = 'ss-badge ss-badge--' + (d.running ? 'info' : (d.queued ? 'warn' : 'success'));
		el.state.textContent = d.running ? (d.dry ? 'Dry-run berjalan' : 'Berjalan') : (d.queued ? 'Menunggu cron' : 'Idle');

		var pct = d.total > 0 ? Math.round(d.processed / d.total * 100) : (d.running ? 5 : 0);
		el.wrap.hidden = !d.running;
		el.bar.style.width = pct + '%';
		el.wrap.setAttribute('aria-valuenow', pct);
		job.classList.toggle('is-running', !!d.running);

		var msg = d.message || '';
		if (d.running && d.total > 0) { msg += ' [' + d.processed + '/' + d.total + ']'; }
		if (!active && d.finished) { msg = (d.ok ? 'Run terakhir selesai' : 'Run terakhir selesai dengan error') + statsText(d.stats) + '.'; }
		if (d.queued > 20 && !d.running) {
			msg = 'Job belum diambil WP-Cron setelah ' + d.queued + ' detik. Cron mungkin tidak aktif atau loopback diblokir. Gunakan tombol "Jalankan langsung".';
			el.sync.hidden = false;
		} else if (!d.queued) {
			el.sync.hidden = true;
		}
		el.msg.textContent = msg;

		el.next.textContent = d.next_run;
		el.last.textContent = d.last_run;

		el.logs.textContent = '';
		(d.logs || []).forEach(function (l) {
			var li = document.createElement('li');
			var t = document.createElement('time');
			t.textContent = localTime(l.created_at);
			var tones = { info: 'neutral', warning: 'warn', error: 'danger' };
			var names = { info: 'Info', warning: 'Peringatan', error: 'Error' };
			var b = document.createElement('span');
			b.className = 'ss-badge ss-badge--' + (tones[l.level] || 'neutral');
			b.textContent = names[l.level] || l.level;
			var m = document.createElement('span');
			m.textContent = l.message + (l.video_id ? ' [' + l.video_id + ']' : '');
			li.appendChild(t); li.appendChild(b); li.appendChild(m);
			el.logs.appendChild(li);
		});

		return active;
	}

	function poll() {
		return post({ action: 'shortsmith_progress' }).then(function (res) {
			if (!res || !res.success) { throw new Error('Status job tidak bisa dibaca. Muat ulang halaman.'); }
			return render(res.data);
		}).catch(function (err) {
			el.state.className = 'ss-badge ss-badge--danger';
			el.state.textContent = 'Status tidak tersedia';
			el.msg.textContent = err.message;
			return false;
		});
	}

	function loop() {
		clearTimeout(timer);
		poll().then(function (active) { if (active) { timer = setTimeout(loop, 3000); } });
	}

	function start(req, btnsToLock) {
		lastReq = req;
		var buttons = btnsToLock || [];
		buttons.forEach(function (x) { x.disabled = true; });
		el.msg.textContent = 'Mengirim permintaan...';
		job.scrollIntoView({ behavior: 'smooth', block: 'start' });

		var data = { action: 'shortsmith_run_start', dry: req.dry, video_id: req.video_id, mode: req.mode, langs: req.langs || '' };
		post(data).then(function (res) {
			if (!res.success) { el.msg.textContent = 'Permintaan ditolak.'; return; }
			if (res.data.started === false) { el.msg.textContent = res.data.message; return; }
			loop();
		}).catch(function (err) { el.msg.textContent = err.message; })
			.then(function () { buttons.forEach(function (x) { x.disabled = false; }); });
	}

	$$('[data-ss-run]', job).forEach(function (b) {
		b.addEventListener('click', function () {
			start({ dry: b.dataset.ssRun, video_id: '', mode: '', langs: '' }, $$('button', job));
		});
	});

	// Lengkapi bahasa yang belum ada untuk semua video yang sudah terbit.
	var completeAll = $('[data-ss-complete-all]', job);
	if (completeAll) {
		completeAll.addEventListener('click', function () {
			start({ dry: '0', video_id: '', mode: 'complete', langs: '' }, $$('button', job));
		});
	}

	// Proses satu video langsung dari daftar (dengan AI / tanpa AI / dry-run).
	document.addEventListener('click', function (e) {
		var b = e.target.closest('[data-ss-process]');
		if (!b) { return; }
		start({ dry: b.dataset.dry || '0', video_id: b.dataset.video, mode: b.dataset.mode, langs: b.dataset.langs || '' }, [b]);
	});

	// Ambil transkrip Supadata untuk satu video.
	document.addEventListener('click', function (e) {
		var b = e.target.closest('[data-ss-transcript]');
		if (!b) { return; }
		var old = b.textContent;
		b.disabled = true;
		b.textContent = 'Mengambil...';
		post({ action: 'shortsmith_fetch_transcript', video_id: b.dataset.video }).then(function (res) {
			if (res && res.success && res.data.ok) { location.reload(); return; }
			alert((res && res.data && res.data.lines ? res.data.lines.join('\n') : 'Gagal mengambil transkrip.'));
			b.disabled = false; b.textContent = old;
		}).catch(function (err) { alert(err.message); b.disabled = false; b.textContent = old; });
	});

	// Perbaiki bahasa dan hubungan terjemahan Polylang untuk satu video.
	document.addEventListener('click', function (e) {
		var b = e.target.closest('[data-ss-repair]');
		if (!b) { return; }
		var old = b.textContent;
		b.disabled = true;
		b.textContent = 'Memperbaiki...';
		post({ action: 'shortsmith_repair_polylang', video_id: b.dataset.video }).then(function (res) {
			var d = res && res.data;
			alert(d && d.lines ? d.title + '\n\n' + d.lines.join('\n') : 'Permintaan gagal.');
			if (res && res.success && d.ok) { location.reload(); return; }
			b.disabled = false; b.textContent = old;
		}).catch(function (err) { alert(err.message); b.disabled = false; b.textContent = old; });
	});

	el.sync.addEventListener('click', function () {
		el.sync.disabled = true;
		el.msg.textContent = 'Menjalankan langsung... jangan tutup halaman ini.';
		loop();
		post({ action: 'shortsmith_run_sync', dry: lastReq.dry, video_id: lastReq.video_id, mode: lastReq.mode, langs: lastReq.langs || '' }).then(function () { loop(); })
			.catch(function (err) { el.msg.textContent = err.message + ' (run mungkin tetap berjalan di server; cek Log)'; })
			.then(function () { el.sync.disabled = false; });
	});

	loop();
})();
