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
		fd.set('nonce', cfg.nonce);
		return fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: fd }).then(function (r) {
			return r.json().catch(function () { throw new Error('The server response is not JSON (HTTP ' + r.status + '). This is probably a timeout or a PHP error.'); });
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
			// Left/right arrows, Home, End: standard tablist pattern.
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

		function reveal() { input.type = 'text'; eye.textContent = 'Hide'; eye.disabled = false; }

		if (input.type === 'text') {
			input.type = 'password';
			eye.textContent = 'Show';
			return;
		}
		// Stored values are never printed in the HTML; fetch from the server on demand.
		if (input.value === '' && eye.dataset.stored === '1') {
			eye.disabled = true;
			eye.textContent = 'Loading...';
			post({ action: 'shortsmith_reveal_secret', key: eye.dataset.key }).then(function (res) {
				if (res && res.success) { input.value = res.data.value; }
				reveal();
			}).catch(function () { eye.disabled = false; eye.textContent = 'Show'; alert('Could not load the saved value.'); });
			return;
		}
		reveal();
	});

	/* ---------- Test buttons ---------- */
	function renderResult(out, res) {
		out.hidden = false;
		out.textContent = '';
		if (!res || !res.success) {
			out.className = 'ss-result is-fail';
			out.textContent = (res && res.data && res.data.message) || 'Request refused.';
			return;
		}
		var d = res.data;
		out.className = 'ss-result ' + (d.ok ? 'is-ok' : 'is-fail');
		var t = document.createElement('strong');
		t.textContent = (d.ok ? 'OK: ' : 'Failed: ') + d.title;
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

	/**
	 * Replace old thumbnails, one article per request. Resolves with a normal test result.
	 * When PHP dies, the same request is sent again: the server then skips that article.
	 */
	function replaceThumbnails(data, out) {
		var done = 0, failed = [], retries = 0;
		function result() {
			var title = done === 1 ? '1 thumbnail replaced' : done + ' thumbnails replaced';
			if (!done && !failed.length) { title = 'There are no old thumbnails to replace.'; }
			return { success: true, data: { ok: done > 0 || !failed.length, title: title, lines: failed } };
		}
		function step(after) {
			data.set('after', after);
			return post(data).then(function (res) {
				if (!res || !res.success) { throw new Error((res && res.data && res.data.message) || 'Request refused.'); }
				retries = 0;
				if (res.data.next === undefined) { return res; } // The server cannot create cards.
				done += res.data.replaced;
				failed = failed.concat(res.data.failed);
				if (!res.data.next) { return result(); }
				out.textContent = 'Replacing... ' + done + ' done';
				return step(res.data.next);
			}, function (err) {
				if (++retries > 5) { throw err; }
				return new Promise(function (go) { setTimeout(go, 1000); }).then(function () { return step(after); });
			});
		}
		out.textContent = 'Replacing... 0 done';
		return step(0).catch(function (err) {
			return { success: true, data: { ok: false, title: 'Stopped, ' + done + ' replaced so far', lines: [err.message].concat(failed) } };
		});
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
		out.textContent = 'Testing... (a video test can take 30-90 seconds)';

		(btn.dataset.ssTest === 'replace_thumbnails' ? replaceThumbnails(data, out) : post(data)).then(function (res) { renderResult(out, res); })
			.catch(function (err) { out.className = 'ss-result is-fail'; out.textContent = err.message; })
			.then(function () { btn.disabled = false; });
	});

	/* ---------- Fetch model list (GET /models); the input can still be typed manually ---------- */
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
		note.textContent = 'Fetching the model list...';
		post(data).then(function (res) {
			if (!res || !res.success) { throw new Error((res && res.data && res.data.message) || 'Request refused.'); }
			list.textContent = '';
			res.data.models.forEach(function (m) {
				var o = document.createElement('option');
				o.value = m;
				list.appendChild(o);
			});
			note.textContent = res.data.models.length + ' models found. Click the model field to choose one, or type a name.';
		}).catch(function (err) { note.textContent = 'Failed: ' + err.message; })
			.then(function () { btn.disabled = false; });
	});

	/* ---------- Job: process now + progress ---------- */
	var job = $('#ss-job');
	if (!job) { return; }

	var el = {
		state: $('[data-ss=state]', job), msg: $('[data-ss=msg]', job), logs: $('[data-ss=logs]', job),
		queue: $('[data-ss=queue]', job), count: $('[data-ss=queue-count]', job), jobs: $('[data-ss=jobs]', job),
		next: $('[data-ss=next]', job), last: $('[data-ss=last]', job),
		bar: $('.ss-progress__bar', job), wrap: $('.ss-progress', job), sync: $('[data-ss-sync]', job)
	};
	var timer = null;
	var loopId = 0;
	var wasRunning = false;
	var note = ''; // Result of the last click. Stays visible while idle, instead of the generic "last run" text.

	function say(text) {
		note = text;
		if (el.msg.textContent !== text) { el.msg.textContent = text; }
	}

	function localTime(s) {
		var d = new Date(String(s).replace(' ', 'T') + 'Z');
		return isNaN(d) ? '' : d.toLocaleTimeString();
	}

	function statsText(stats) {
		var k = Object.keys(stats || {});
		return k.length ? ' (' + k.map(function (x) { return x + ': ' + stats[x]; }).join(', ') + ')' : '';
	}

	/** Waiting jobs. Rebuilt only when the list changes, so keyboard focus stays on a button. */
	function renderQueue(jobs) {
		var key = JSON.stringify(jobs);
		if (el.jobs.dataset.key === key) { return; }
		el.jobs.dataset.key = key;
		el.queue.hidden = !jobs.length;
		el.count.textContent = jobs.length;
		el.jobs.textContent = '';
		jobs.forEach(function (j) {
			var li = document.createElement('li');
			var s = document.createElement('span');
			s.textContent = j.label;
			var b = document.createElement('button');
			b.type = 'button';
			b.className = 'button button-small';
			b.textContent = 'Cancel';
			b.setAttribute('aria-label', 'Cancel: ' + j.label);
			b.addEventListener('click', function () {
				b.disabled = true;
				post({ action: 'shortsmith_cancel_job', job: j.id }).then(function (res) {
					toast(res && res.data && res.data.message || 'Request refused.');
					loop();
				}).catch(function (err) { toast(err.message); b.disabled = false; });
			});
			li.appendChild(s); li.appendChild(b);
			el.jobs.appendChild(li);
		});
	}

	function render(d) {
		renderQueue(d.jobs || []);
		var active = d.running || d.queued > 0;
		el.state.className = 'ss-badge ss-badge--' + (d.running ? 'info' : (d.queued ? 'warn' : 'success'));
		el.state.textContent = d.running ? (d.dry ? 'Dry-run in progress' : 'Running') : (d.queued ? 'Waiting for cron' : 'Idle');

		var pct = d.total > 0 ? Math.round(d.processed / d.total * 100) : (d.running ? 5 : 0);
		el.wrap.hidden = !d.running;
		el.bar.style.width = pct + '%';
		el.wrap.setAttribute('aria-valuenow', pct);
		job.classList.toggle('is-running', !!d.running);

		var msg = d.message || '';
		if (d.running && d.total > 0) { msg += ' [' + d.processed + '/' + d.total + ']'; }
		if (!active && d.finished) { msg = (d.ok ? 'Last run finished' : 'Last run finished with errors') + statsText(d.stats) + '.'; }
		if (d.queued && !d.running) { msg = 'Waiting for cron to pick up the job...'; }
		if (d.queued > 20 && !d.running) {
			msg = 'WP-Cron has not picked up the job after ' + d.queued + ' seconds. Cron may be disabled or loopback requests may be blocked. Use the "Run directly on this page" button.';
			el.sync.hidden = false;
		} else if (!d.queued) {
			el.sync.hidden = true;
		}
		if (!active && note) { msg = note; }
		if (el.msg.textContent !== msg) { el.msg.textContent = msg; }

		el.next.textContent = d.next_run;
		el.last.textContent = d.last_run;

		el.logs.textContent = '';
		(d.logs || []).forEach(function (l) {
			var li = document.createElement('li');
			var t = document.createElement('time');
			t.textContent = localTime(l.created_at);
			var tones = { info: 'neutral', warning: 'warn', error: 'danger' };
			var names = { info: 'Info', warning: 'Warning', error: 'Error' };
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
			if (!res || !res.success) { throw new Error('The job status could not be read. Reload the page.'); }
			var finished = wasRunning && !res.data.running;
			wasRunning = res.data.running;
			if (list && (finished || res.data.rev !== list.dataset.rev)) { refreshList(finished); }
			return render(res.data);
		}).catch(function (err) {
			el.state.className = 'ss-badge ss-badge--danger';
			el.state.textContent = 'Status not available';
			el.msg.textContent = err.message;
			return false;
		});
	}

	// Polls fast during a job. The video list keeps polling slowly while idle, so cron runs show up too.
	function loop() {
		clearTimeout(timer);
		var id = ++loopId; // A newer loop() call replaces this one, even while its request is still open.
		poll().then(function (active) {
			if (id !== loopId) { return; }
			if (active) { timer = setTimeout(loop, 3000); } else if (list && !document.hidden) { timer = setTimeout(loop, 15000); }
		});
	}

	/* ---------- Live video list: fetch the same page, then swap only what changed ---------- */
	var list = $('#ss-videos');
	var live = $('[data-ss=live]');
	var listReq = 0;
	var userBusy = false; // A click by the user always wins over an automatic refresh.

	// The referer field differs per URL and is set on submit, so it does not count as a change.
	function rowSource(row) { return row.outerHTML.replace(/(name="_wp_http_referer" value=")[^"]*/g, '$1'); }

	function isDirty(root) {
		return $$('textarea', root).some(function (t) { return t.value !== t.defaultValue; });
	}

	/** Runs swap() and puts keyboard focus back on the same control (same position) when it was replaced. */
	function keepFocus(oldBox, swap) {
		var sel = 'a,button,summary,textarea';
		var i = $$(sel, oldBox).indexOf(document.activeElement);
		var newBox = swap();
		if (i < 0) { return; }
		var target = newBox && $$(sel, newBox)[i];
		(target || list).focus({ preventScroll: true });
	}

	function swapRow(oldRow, newRow) {
		var was = $$('details', oldRow), now = $$('details', newRow);
		if (was.length === now.length) { now.forEach(function (d, i) { d.open = was[i].open; }); }
		keepFocus(oldRow, function () { oldRow.replaceWith(newRow); return newRow; });
	}

	function applyRows(newBody) {
		var body = $('tbody', list);
		var old = {};
		$$('tr[data-key]', body).forEach(function (r) { old[r.dataset.key] = r; });
		var rows = $$('tr[data-key]', newBody).map(function (r) {
			var row = document.importNode(r, true);
			row.ssSource = rowSource(r);
			var prev = old[r.dataset.key];
			delete old[r.dataset.key];
			if (!prev) { return row; }
			// Unchanged, or the user is typing a transcript here: keep the row as it is.
			if (prev.ssSource === row.ssSource || isDirty(prev)) { return prev; }
			swapRow(prev, row);
			return row;
		});
		Object.keys(old).forEach(function (k) { keepFocus(old[k], function () { old[k].remove(); return null; }); });
		rows.forEach(function (row, i) {
			if (body.children[i] !== row) { body.insertBefore(row, body.children[i] || null); }
		});
	}

	/** Returns false when the HTML is not the video page (login page, error page). */
	function applyPage(html) {
		var doc = new DOMParser().parseFromString(html, 'text/html');
		var fresh = $('#ss-videos', doc);
		if (!fresh) { return false; }
		applyRows($('tbody', fresh));
		['.ss-filters', '.ss-pager'].forEach(function (sel) {
			var a = $(sel, list), b = $(sel, fresh);
			if (a.innerHTML !== b.innerHTML) { keepFocus(a, function () { a.innerHTML = b.innerHTML; return a; }); }
		});
		list.dataset.rev = fresh.dataset.rev;
		['tokens', 'outdated'].forEach(function (k) {
			var a = $('[data-ss=' + k + ']', job), b = $('[data-ss=' + k + ']', doc);
			if (a && b) { a.textContent = b.textContent; a.hidden = b.hidden; }
		});
		live.textContent = 'Live, updated ' + new Date().toLocaleTimeString();
		var n = $('.ss-notice', doc);
		return { notice: n ? n.textContent.trim() : '' };
	}

	function requestPage(url, opts) {
		var id = ++listReq;
		return fetch(url, Object.assign({ credentials: 'same-origin', cache: 'no-store' }, opts || {})).then(function (r) {
			return r.text();
		}).then(function (html) {
			if (id !== listReq) { return null; } // A newer request replaced this one.
			var page = applyPage(html);
			if (!page) { throw new Error('The video list could not be read. Reload the page.'); }
			return page;
		});
	}

	var refreshing = false;
	var refreshAgain = false;

	/**
	 * One automatic refresh at a time: on a slow server, a new request per poll would cancel the previous one forever.
	 * must = something just finished, so a page requested before that moment is not enough.
	 */
	function refreshList(must) {
		if (!list || userBusy) { return; }
		if (refreshing) { refreshAgain = refreshAgain || !!must; return; }
		refreshing = true;
		requestPage(location.href).catch(function () {
			live.textContent = 'Could not refresh the list, retrying automatically.';
		}).then(function () {
			var again = refreshAgain;
			refreshing = refreshAgain = false;
			if (again) { refreshList(); }
		});
	}

	/** Request started by the user: shows the loading state and blocks automatic refreshes until it is done. */
	function userRequest(url, opts) {
		userBusy = true;
		list.setAttribute('aria-busy', 'true');
		return requestPage(url, opts).then(function (page) {
			userBusy = false;
			list.removeAttribute('aria-busy');
			return page;
		}, function (err) {
			userBusy = false;
			list.removeAttribute('aria-busy');
			throw err;
		});
	}

	var toastTimer = null;
	function toast(text) {
		var t = $('.ss-toast');
		if (!t) {
			t = document.createElement('div');
			t.className = 'ss-toast';
			t.setAttribute('role', 'status');
			$('.ss-wrap').appendChild(t);
		}
		t.textContent = text;
		t.hidden = false;
		clearTimeout(toastTimer);
		toastTimer = setTimeout(function () { t.hidden = true; }, 6000);
	}

	if (list) {
		$$('tr[data-key]', list).forEach(function (r) { r.ssSource = rowSource(r); });
		live.textContent = 'Live';

		// Filters and page numbers.
		list.addEventListener('click', function (e) {
			var a = e.target.closest('.ss-filters a, .ss-pager a');
			if (!a || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) { return; }
			e.preventDefault();
			if (userBusy || (isDirty(list) && !confirm('Unsaved transcript changes will be lost. Continue?'))) { return; }
			var url = a.href;
			var pager = !!a.closest('.ss-pager');
			userRequest(url).then(function () {
				history.pushState(null, '', url);
				if (pager) { list.scrollIntoView({ block: 'start' }); }
			}).catch(function () { location.href = url; });
		});
		window.addEventListener('popstate', function () {
			userRequest(location.href).catch(function () { location.reload(); });
		});

		// Row actions (draft, Shorts marking, transcript): the server answers with the updated page and a notice.
		list.addEventListener('submit', function (e) {
			e.preventDefault();
			if (userBusy) { return; }
			var f = e.target;
			var btn = $('button', f);
			if (btn.dataset.confirm && !confirm(btn.dataset.confirm)) { return; }
			var fd = new FormData(f);
			fd.set('_wp_http_referer', location.pathname + location.search);
			btn.disabled = true;
			$$('textarea', f).forEach(function (t) { t.defaultValue = t.value; }); // Being saved, so no longer "unsaved".
			userRequest(f.getAttribute('action'), { method: 'POST', body: fd }).then(function (page) {
				if (page && page.notice) { toast(page.notice); }
			}).catch(function (err) {
				$$('textarea', f).forEach(function (t) { t.defaultValue = ''; });
				toast('Action failed: ' + err.message);
			}).then(function () { btn.disabled = false; });
		});

		document.addEventListener('visibilitychange', function () { if (!document.hidden) { loop(); } });
	}

	function start(req, btnsToLock) {
		var buttons = btnsToLock || [];
		buttons.forEach(function (x) { x.disabled = true; });
		say('Sending the request...');
		job.scrollIntoView({ behavior: 'smooth', block: 'start' });

		var data = { action: 'shortsmith_run_start', dry: req.dry, video_id: req.video_id, mode: req.mode, langs: req.langs || '' };
		post(data).then(function (res) {
			if (!res.success) { throw new Error((res.data && res.data.message) || 'Request refused.'); }
			toast(res.data.message); // The status line shows the running job, so the answer needs its own place.
			if (res.data.started === false) { say(res.data.message); return; }
			note = '';
			loop();
		}).catch(function (err) { say(err.message); toast(err.message); })
			.then(function () { buttons.forEach(function (x) { x.disabled = false; }); });
	}

	$$('[data-ss-run]', job).forEach(function (b) {
		b.addEventListener('click', function () {
			start({ dry: b.dataset.ssRun, video_id: '', mode: '', langs: '' }, $$('button', job));
		});
	});

	// Refresh the video list from every channel. Runs in short requests, repeated until the server says "done".
	var fetchBtn = $('[data-ss-fetch]', job);
	fetchBtn.addEventListener('click', function () {
		var buttons = $$('button', job);
		var total = {};
		buttons.forEach(function (x) { x.disabled = true; });
		say('Fetching YouTube data...');

		function step(since) {
			loop();
			return post({ action: 'shortsmith_fetch_videos', since: since }).then(function (res) {
				if (!res || !res.success) { throw new Error((res && res.data && res.data.message) || 'Request refused.'); }
				var d = res.data;
				if (!d.stats) { return d; } // Another job is running, so this one waits in the queue.
				Object.keys(d.stats).forEach(function (k) {
					total[k] = k === 'failed_channels' ? d.stats[k] : (total[k] || 0) + d.stats[k];
				});
				return d.done ? d : step(d.since);
			});
		}

		step('').then(function (d) {
			if (!d.stats) { toast(d.message); return ''; }
			var text = (total.new_shorts || 0) + ' new Shorts, ' + (total.not_shorts || 0) + ' not Shorts, ' + (total.corrected || 0) + ' older videos corrected.';
			if (total.failed_channels) { text += ' ' + total.failed_channels + ' channels failed, see the log.'; }
			if (!d.ok) { text = 'Could not fetch YouTube data, see the log below. ' + text; }
			return text;
		}).catch(function (err) { toast(err.message); return err.message; }).then(function (text) {
			buttons.forEach(function (x) { x.disabled = false; });
			say(text);
			loop();
		});
	});

	// Fill in missing languages for every published video.
	var completeAll = $('[data-ss-complete-all]', job);
	if (completeAll) {
		completeAll.addEventListener('click', function () {
			start({ dry: '0', video_id: '', mode: 'complete', langs: '' }, $$('button', job));
		});
	}

	// Process one video straight from the list (with AI / without AI / dry-run).
	document.addEventListener('click', function (e) {
		var b = e.target.closest('[data-ss-process]');
		if (!b || (b.dataset.confirm && !confirm(b.dataset.confirm))) { return; }
		start({ dry: b.dataset.dry || '0', video_id: b.dataset.video, mode: b.dataset.mode, langs: b.dataset.langs || '' }, [b]);
	});

	// Fetch the Supadata transcript for one video.
	document.addEventListener('click', function (e) {
		var b = e.target.closest('[data-ss-transcript]');
		if (!b || (b.dataset.confirm && !confirm(b.dataset.confirm))) { return; }
		var old = b.textContent;
		b.disabled = true;
		b.textContent = 'Fetching...';
		post({ action: 'shortsmith_fetch_transcript', video_id: b.dataset.video }).then(function (res) {
			if (res && res.success && res.data.ok) { toast('Transcript saved.'); refreshList(true); } else { alert((res && res.data && res.data.lines ? res.data.lines.join('\n') : 'Could not fetch the transcript.')); }
			b.disabled = false; b.textContent = old;
		}).catch(function (err) { alert(err.message); b.disabled = false; b.textContent = old; });
	});

	// Repair the language and Polylang translation links for one video.
	document.addEventListener('click', function (e) {
		var b = e.target.closest('[data-ss-repair]');
		if (!b) { return; }
		var old = b.textContent;
		b.disabled = true;
		b.textContent = 'Fixing...';
		post({ action: 'shortsmith_repair_polylang', video_id: b.dataset.video }).then(function (res) {
			var d = res && res.data;
			alert(d && d.lines ? d.title + '\n\n' + d.lines.join('\n') : 'Request failed.');
			refreshList(true);
			b.disabled = false; b.textContent = old;
		}).catch(function (err) { alert(err.message); b.disabled = false; b.textContent = old; });
	});

	el.sync.addEventListener('click', function () {
		el.sync.disabled = true;
		note = '';
		el.msg.textContent = 'Running directly... do not close this page.';
		loop();
		(function next() {
			return post({ action: 'shortsmith_run_sync' }).then(function (res) {
				loop();
				if (!res || !res.data || !res.data.more) { return; }
				return new Promise(function (done) { setTimeout(done, 3000); }).then(next);
			});
		})()
			.catch(function (err) { say(err.message + ' (the run may still be going on the server; check the Log)'); })
			.then(function () { el.sync.disabled = false; });
	});

	loop();
})();
