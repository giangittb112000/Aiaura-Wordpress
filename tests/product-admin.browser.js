/* Open product-admin.html through a local HTTP server. No build tools or AI calls. */
(async function () {
	'use strict';
	var source = await (await fetch('../assets/product-admin.js')).text();
	var results = [];
	var serial = 100;
	var frames = [];
	var skill = { allow_extra: false, input_fields: [{ name: 'product_name', kind: 'short_text', required: true }] };
	function assert(condition, message) { if (!condition) { throw new Error(message); } }
	function ok(data) { return { ok: true, data: { data: data } }; }
	async function flush() { await new Promise(function (resolve) { setTimeout(resolve, 0); }); }
	async function fixture(options) {
		options = options || {};
		var frame = document.createElement('iframe');
		frame.hidden = true;
		frames.push(frame);
		var loaded = new Promise(function (resolve) { frame.onload = resolve; });
		frame.srcdoc = '<input id="title"><textarea id="content">original long</textarea><textarea id="excerpt">original short</textarea>' +
			'<button id="aiaura-open-content-ai">Open</button><div id="aiaura-content-ai-root" hidden><div id="aiaura-modal-overlay">' +
			'<div class="aiaura-modal"><h2 id="aiaura-modal-title"></h2><button id="aiaura-modal-close">Close</button>' +
			'<div id="aiaura-modal-body"></div><div id="aiaura-modal-foot"></div></div></div></div>';
		document.body.appendChild(frame);
		await loaded;
		var win = frame.contentWindow;
		var doc = win.document;
		var timers = new Map();
		var timerId = 0;
		var calls = [];
		var alerts = [];
		var hidden = false;
		Object.defineProperty(doc, 'hidden', { get: function () { return hidden; } });
		doc.getElementById('title').value = options.title || 'Watch';
		win.confirm = function () { return true; };
		win.alert = function (message) { alerts.push(message); };
		win.setTimeout = function (fn, delay) { timers.set(++timerId, { fn: fn, delay: delay }); return timerId; };
		win.clearTimeout = function (id) { timers.delete(id); };
		win.aiauraProduct = {
			productId: ++serial, skillSlug: 'test-skill', configured: true, nonce: 'test', activeRun: options.active || null,
			strings: new Proxy({ extraPlaceholder: options.placeholder || 'Extra' }, { get: function (obj, key) { return obj[key] || key; } }),
		};
		// Isolate fixtures across repeated suite runs; individual retry tests retain storage.
		win.sessionStorage.removeItem('aiaura:request:' + win.aiauraProduct.productId + ':test-skill');
		var f = {
			win: win, doc: doc, timers: timers, calls: calls, alerts: alerts,
			get: function (id) { return doc.getElementById(id); },
			nextDelay: function () { return timers.size ? timers.values().next().value.delay : null; },
			setHidden: async function (value) { hidden = value; doc.dispatchEvent(new win.Event('visibilitychange')); await flush(); },
			click: async function (id) { assert(f.get(id), 'Missing button ' + id); f.get(id).click(); await flush(); },
			tick: async function () {
				assert(timers.size, 'No pending poll'); var entry = timers.entries().next().value;
				timers.delete(entry[0]); entry[1].fn(); await flush();
			},
			handler: options.handler || function (request) {
				if (request.method === 'DELETE') { return { ok: true }; }
				if (request.method === 'POST') { return ok({ id: 'run-1', status: 'queued' }); }
				return ok(options.skill || skill);
			},
		};
		win.wp = { apiFetch: function (request) { calls.push(request); return Promise.resolve().then(function () { return f.handler(request); }); } };
		var script = doc.createElement('script'); script.textContent = source; doc.body.appendChild(script);
		await f.click('aiaura-open-content-ai');
		return f;
	}
	async function test(name, fn) {
		try { await fn(); results.push({ name: name, passed: true }); }
		catch (error) { results.push({ name: name, passed: false, error: error.message, stack: error.stack }); }
		frames.splice(0).forEach(function (frame) { frame.remove(); });
		document.getElementById('results').textContent = JSON.stringify(results, null, 2);
	}
	async function active(status, handler) {
		return fixture({ active: { runId: 'run-1', status: status }, handler: handler });
	}
	await test('Thinking UI stays active and visible polling stays at three seconds', async function () {
		var f = await active('running', function () { return ok({ status: 'running', progress: { step: 3, total: 5 } }); });
		assert(f.doc.querySelector('.aiaura-thinking__icon svg'), 'Missing AI sparkle');
		assert(f.get('aiaura-progress-text').getAttribute('role') === 'status', 'Missing accessible status');
		for (var i = 0; i < 30; i++) { await f.tick(); assert(f.nextDelay() === 3000, 'Successful polling became slower'); }
		f.handler = function () { return ok({ status: 'succeeded', result: { content_html: '<p>Done</p>' } }); };
		await f.tick(); assert(!f.timers.size && f.get('aiaura-preview-long'), 'Completion did not stop thinking UI');
	});
	await test('Background tab polls less often and returning checks immediately', async function () {
		var f = await active('running', function () { return ok({ status: 'running' }); });
		await f.tick(); await f.setHidden(true); assert(f.nextDelay() === 15000, 'Background polling too frequent');
		await f.tick(); assert(f.nextDelay() === 15000, 'Background interval changed');
		await f.setHidden(false); assert(f.nextDelay() === 0, 'Focus does not refresh immediately');
		await f.tick(); assert(f.nextDelay() === 3000, 'Foreground interval not restored');
	});
	await test('Only errors back off and a successful response resets the interval', async function () {
		var f = await active('running', function () { throw new Error('Offline'); });
		await f.tick(); assert(f.nextDelay() === 6000, 'First retry did not back off');
		await f.tick(); assert(f.nextDelay() === 12000, 'Second retry did not back off');
		f.handler = function () { return ok({ status: 'running' }); };
		await f.tick(); assert(f.nextDelay() === 3000, 'Recovery retained a slow retry interval');
	});
	await test('Focus and reopening never overlap polls with a slow request', async function () {
		var resolve;
		var f = await active('running', function () { return new Promise(function (r) { resolve = r; }); });
		await f.tick();
		await f.setHidden(true); await f.setHidden(false); await f.tick();
		await f.click('aiaura-modal-close'); await f.click('aiaura-open-content-ai'); await f.tick();
		assert(f.calls.length === 1, 'An existing request was duplicated');
		f.handler = function () { return ok({ status: 'running' }); };
		resolve(ok({ status: 'running' })); await flush();
		assert(f.nextDelay() === 0, 'Reopened modal did not fetch fresh state');
		await f.tick(); assert(f.calls.length === 2 && f.nextDelay() === 3000, 'Polling did not recover');
	});
	await test('Attribute escaping, field kinds, required select, and allow_extra=false', async function () {
		var attack = '" onmouseover="window.pwned=1';
		var fields = [
			{ name: 'product_name', kind: 'short_text', required: true },
			{ name: 'notes', kind: 'long_text' }, { name: 'count', kind: 'number' },
			{ name: 'reference', kind: 'url' }, { name: 'length', kind: 'select', required: true, options: ['500', attack] },
			{ name: attack, label: attack, kind: 'short_text' },
		];
		var f = await fixture({ title: attack, skill: { input_fields: fields, allow_extra: false } });
		assert(f.doc.querySelector('[name="product_name"]').value === attack, 'Title was corrupted');
		assert(!f.doc.querySelector('[onmouseover]'), 'Attribute injection');
		assert(f.doc.querySelector('[name="notes"]').tagName === 'TEXTAREA', 'long_text missing');
		assert(f.doc.querySelector('[name="count"]').type === 'number', 'number missing');
		assert(f.doc.querySelector('[name="reference"]').type === 'url', 'url missing');
		assert(!f.doc.querySelector('[name="__extra"]'), 'Forbidden extra visible');
		await f.click('aiaura-start');
		assert(!f.calls.some(function (r) { return r.method === 'POST'; }), 'Required select bypassed');
		f.doc.querySelector('select').value = '500'; await f.click('aiaura-start');
		var post = f.calls.find(function (r) { return r.method === 'POST'; });
		assert(post && !Object.hasOwn(post.data, 'extra'), 'Forbidden extra sent');
	});
	await test('Allowed extra is shown, quote-safe, and sent', async function () {
		var f = await fixture({ placeholder: '" autofocus onfocus="window.pwned=1', skill: { input_fields: skill.input_fields, allow_extra: true } });
		var extra = f.doc.querySelector('[name="__extra"]');
		assert(extra && !extra.hasAttribute('onfocus'), 'Unsafe extra placeholder');
		extra.value = 'Custom instructions'; await f.click('aiaura-start');
		assert(f.calls.find(function (r) { return r.method === 'POST'; }).data.extra === extra.value, 'Extra lost');
	});
	await test('Transport retry and close/reopen keep the same idempotency key', async function () {
		var f = await fixture(); var posts = [];
		f.handler = function (r) { if (r.method === 'POST') { posts.push(r); throw new Error('timeout'); } return ok(skill); };
		await f.click('aiaura-start'); await f.click('aiaura-modal-close'); await f.click('aiaura-open-content-ai'); await f.click('aiaura-start');
		assert(posts.length === 2 && posts[0].headers['Idempotency-Key'] === posts[1].headers['Idempotency-Key'], 'Duplicate run risk');
		f.doc.querySelector('[name="product_name"]').value = 'Changed request'; await f.click('aiaura-start');
		assert(posts[2].headers['Idempotency-Key'] !== posts[1].headers['Idempotency-Key'], 'Changed input reused key');
	});
	await test('Preview filters malicious HTML in both descriptions and preserves H2/H3', async function () {
		var html = '<h2 onclick="window.pwned=1">H2</h2><h3>H3</h3><p style="background:url(https://evil.test)">Text<strong>bold</strong>' +
			'<img src=x onerror="window.pwned=1"><svg onload="window.pwned=1"><script>window.pwned=1</script></svg>' +
			'<iframe srcdoc="evil"></iframe><a href="javascript:alert(1)">link</a></p>';
		var f = await active('succeeded', function () { return ok({ status: 'succeeded', result: { final: { content_html: html, short_description_html: html } } }); });
		await f.tick();
		['aiaura-preview-long', 'aiaura-preview-short'].forEach(function (id) {
			var preview = f.get(id); assert(preview, 'Preview absent');
			assert(!preview.querySelector('img,svg,script,iframe,a'), 'Dangerous element attached');
			assert(Array.from(preview.querySelectorAll('*')).every(function (el) { return !el.attributes.length; }), 'Unsafe attribute retained');
		});
		assert(f.get('aiaura-preview-long').querySelector('h2+h3'), 'Headings lost');
		assert(!f.get('aiaura-preview-short').querySelector('h2,h3'), 'Short allowlist ignored');
		assert(!f.win.pwned, 'XSS executed');
		assert(f.get('content').value === 'original long', 'Preview modified editor');
	});
	for (var status of [401, 403, 404]) {
		await test('Polling stops immediately on HTTP ' + status, async function () {
			var f = await active('running', function () { return Promise.reject({ message: 'Denied', data: { status: status } }); });
			await f.tick(); assert(!f.timers.size, 'Permanent error retried');
			assert(f.get('aiaura-error-new') && f.get('aiaura-error-discard'), 'Missing recovery actions');
		});
	}
	await test('Completed run reload has bounded retries and manual retry recovers', async function () {
		var f = await active('succeeded', function () { throw new Error('Offline'); });
		for (var i = 0; i < 5; i++) { await f.tick(); }
		assert(!f.timers.size && f.get('aiaura-error-retry'), 'Retry cap missing');
		assert(f.get('aiaura-modal-body').textContent.includes('Offline'), 'Empty error modal');
		f.handler = function () { return ok({ status: 'succeeded', result: { content_html: '<p>Recovered</p>' } }); };
		await f.click('aiaura-error-retry'); await f.tick();
		assert(f.get('aiaura-preview-long').textContent === 'Recovered', 'Manual retry failed');
	});
	await test('Closing modal ignores in-flight polling response and stops polling', async function () {
		var resolve;
		var f = await active('running', function () { return new Promise(function (r) { resolve = r; }); });
		await f.tick(); await f.click('aiaura-modal-close');
		resolve(ok({ status: 'succeeded', result: { content_html: '<p>Late</p>' } })); await flush();
		assert(!f.timers.size && !f.get('aiaura-preview-long'), 'Stale response changed closed modal');
	});
	for (var terminal of ['failed', 'cancelled']) {
		await test('New ' + terminal + ' run can be recreated or discarded immediately', async function () {
			var f = await fixture(); await f.click('aiaura-start');
			f.handler = function (r) { return r.method === 'DELETE' ? { ok: true } : ok({ status: terminal }); };
			await f.tick(); assert(f.get('aiaura-error-new') && f.get('aiaura-error-discard'), 'Terminal run trapped');
			await f.click('aiaura-error-discard');
			assert(f.get('aiaura-start'), 'Discard did not restore form');
			assert(f.calls.find(function (r) { return r.method === 'DELETE'; }).data.run_id === 'run-1', 'Discard lacks run guard');
		});
	}
	await test('Apply waits for both sanitized descriptions and deletes only the matching run', async function () {
		var f = await active('succeeded', function () { return ok({ status: 'succeeded', result: { content_html: '<p>Long</p>', short_description_html: '<p>Short</p>' } }); });
		await f.tick(); var resolveShort;
		assert(!f.win.tinymce, 'Fixture should exercise the native textarea fallback');
		assert(f.get('aiaura-fill-seo-title').disabled && f.get('aiaura-fill-seo-desc').disabled, 'Missing SEO plugin was not handled');
		f.handler = function (r) {
			if (r.method === 'DELETE') { return { ok: true }; }
			if (r.data.context === 'short') { return new Promise(function (resolve) { resolveShort = resolve; }); }
			return { ok: true, data: { html: '<p>Clean long</p>' } };
		};
		await f.click('aiaura-apply');
		assert(f.get('content').value === 'original long', 'Partial apply before sanitation completed');
		resolveShort({ ok: true, data: { html: '<p>Clean short</p>' } }); await flush();
		assert(f.get('content').value === '<p>Clean long</p>' && f.get('excerpt').value === '<p>Clean short</p>', 'Sanitized output not applied');
		assert(f.calls.find(function (r) { return r.method === 'DELETE'; }).data.run_id === 'run-1', 'Wrong run deleted');
		assert(f.get('aiaura-apply').disabled, 'Applied run can be submitted again');
		assert(!f.alerts.length, 'Native editor without SEO plugin threw an error');
	});
	window.testResults = results;
	window.testsDone = true;
	document.title = results.every(function (r) { return r.passed; }) ? 'PASS Content AI' : 'FAIL Content AI';
})();
