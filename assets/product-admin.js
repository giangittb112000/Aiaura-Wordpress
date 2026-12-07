(function () {
	'use strict';

	var cfg = window.aiauraProduct;
	if (!cfg || !cfg.productId) {
		return;
	}

	var POLL_INTERVAL = 3000;
	var BACKGROUND_POLL_INTERVAL = 15000;
	var MAX_RETRY_DELAY = 30000;

	var state = {
		mode: 'input',
		skill: null,
		runId: cfg.activeRun ? cfg.activeRun.runId : '',
		runStatus: cfg.activeRun ? cfg.activeRun.status : '',
		final: null,
		pollTimer: null,
		pollInFlight: false,
		urlFieldCount: 1,
		view: 0,
		pollFailures: 0,
		request: null,
		starting: false,
	};

	var els = {};
	var requestStorageKey = 'aiaura:request:' + cfg.productId + ':' + cfg.skillSlug;

	function rememberRequest(request) {
		state.request = request;
		try {
			if (request) { window.sessionStorage.setItem(requestStorageKey, JSON.stringify(request)); }
			else { window.sessionStorage.removeItem(requestStorageKey); }
		} catch (error) { /* The in-memory request still supports retry when storage is unavailable. */ }
	}

	try {
		var savedRequest = JSON.parse(window.sessionStorage.getItem(requestStorageKey));
		if (savedRequest && typeof savedRequest.key === 'string' && savedRequest.data && savedRequest.data.input && typeof savedRequest.fingerprint === 'string') {
			state.request = savedRequest;
		}
	} catch (error) { /* Storage may be disabled. */ }

	function $(id) {
		return document.getElementById(id);
	}

	function api(path, options) {
		options = options || {};
		var headers = Object.assign(
			{ 'X-WP-Nonce': cfg.nonce },
			options.headers || {}
		);
		return window.wp.apiFetch({
			path: '/aiaura/v1/' + path.replace(/^\//, ''),
			method: options.method || 'GET',
			data: options.data,
			headers: headers,
		});
	}

	function unwrap(payload) {
		if (!payload || typeof payload !== 'object') {
			return null;
		}
		if (payload.data && typeof payload.data === 'object' && payload.ok !== undefined) {
			return payload.data;
		}
		return payload;
	}

	function runPayload(body) {
		var data = unwrap(body);
		if (data && data.data && typeof data.data === 'object') {
			return data.data;
		}
		return data;
	}

	function setModalVisible(on) {
		var root = $('aiaura-content-ai-root');
		if (!root) {
			return;
		}
		if (on) {
			root.removeAttribute('hidden');
			root.setAttribute('aria-hidden', 'false');
		} else {
			root.setAttribute('hidden', 'hidden');
			root.setAttribute('aria-hidden', 'true');
			stopPoll();
			state.view++;
		}
	}

	function stopPoll() {
		if (state.pollTimer) {
			window.clearTimeout(state.pollTimer);
			state.pollTimer = null;
		}
	}

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	function apiError(res) {
		var error = new Error(res.message || cfg.strings.errorGeneric);
		error.status = res.status;
		return error;
	}

	function transientError(error) {
		var status = Number(error.status || (error.data && error.data.status) || 0);
		return !status || status === 408 || status === 429 || status >= 500;
	}

	// Copy only allowed HTML nodes into the live document; never attach the provider's markup.
	function previewHtml(target, html, short) {
		var parsed = document.createElement('template');
		parsed.innerHTML = String(html || '');
		var allowed = short
			? ['p', 'ul', 'ol', 'li', 'strong', 'em']
			: ['p', 'h2', 'h3', 'ul', 'ol', 'li', 'strong', 'em'];
		var discard = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'template'];
		function copy(from, to) {
			Array.from(from.childNodes).forEach(function (node) {
				if (node.nodeType === 3) {
					to.appendChild(document.createTextNode(node.textContent));
				} else if (node.nodeType === 1) {
					var tag = node.localName.toLowerCase();
					if (discard.indexOf(tag) !== -1) { return; }
					if (allowed.indexOf(tag) !== -1 && node.namespaceURI === 'http://www.w3.org/1999/xhtml') {
						var clean = document.createElement(tag);
						copy(node, clean);
						to.appendChild(clean);
					} else {
						copy(node, to);
					}
				}
			});
		}
		target.replaceChildren();
		copy(parsed.content, target);
	}

	function productTitle() {
		var t = $('title');
		return t && t.value ? t.value.trim() : '';
	}

	function destMapHtml() {
		return (
			'<p class="aiaura-hint" style="margin-top:0">' +
			esc(cfg.strings.destIntro) +
			'</p>' +
			'<div class="aiaura-dest-map">' +
			'<div class="aiaura-dest-map__item"><strong>Mô tả dài</strong><span>tab Mô tả</span><code>content_html</code></div>' +
			'<div class="aiaura-dest-map__item"><strong>Mô tả ngắn</strong><span>WooCommerce</span><code>short_description_html</code></div>' +
			'<div class="aiaura-dest-map__item"><strong>Tiêu đề SEO</strong><span>plugin SEO</span><code>seo_title</code></div>' +
			'<div class="aiaura-dest-map__item"><strong>Meta SEO</strong><span>snippet</span><code>meta_description</code></div>' +
			'</div>'
		);
	}

	function fieldList() {
		var skill = state.skill;
		if (!skill) {
			return [];
		}
		if (Array.isArray(skill.input_fields)) {
			return skill.input_fields;
		}
		if (Array.isArray(skill.fields)) {
			return skill.fields;
		}
		if (skill.input && Array.isArray(skill.input.fields)) {
			return skill.input.fields;
		}
		return [];
	}

	function buildInputForm() {
		var fields = fieldList();
		var html = destMapHtml();
		var advanced = [];

		fields.forEach(function (field) {
			var key = field.name || field.key;
			if (!key) {
				return;
			}
			var label = field.label || key;
			var required = field.required ? ' *' : '';
			var type = field.kind || 'short_text';
			var attrs = (field.required ? ' required' : '') +
				(field.max_length ? ' maxlength="' + esc(field.max_length) + '"' : '');
			var value = '';
			if (key === 'product_name' || key === 'product') {
				value = productTitle();
			}

			var block =
				'<div class="aiaura-field" data-field="' +
				esc(key) +
				'"><label>' +
				esc(label) +
				required +
				'</label>';

			if (type === 'select') {
				var opts = field.options || [];
				block += '<select name="' + esc(key) + '"' + attrs + '>';
				block += '<option value="">' + esc(cfg.strings.choose) + '</option>';
				opts.forEach(function (opt) {
					var v = typeof opt === 'object' ? opt.value : opt;
					var t = typeof opt === 'object' ? opt.label || opt.value : opt;
					block +=
						'<option value="' +
						esc(v) +
						'">' +
						esc(t) +
						'</option>';
				});
				block += '</select>';
			} else if (type === 'url') {
				block +=
					'<input type="url" name="' +
					esc(key) +
					'" value="' +
					esc(value) +
					'"' + attrs + ' />';
			} else if (type === 'long_text' || type === 'domains') {
				block +=
					'<textarea name="' +
					esc(key) +
					'"' + attrs + '>' +
					esc(value) +
					'</textarea>';
			} else {
				block +=
					'<input type="' + (type === 'number' ? 'number' : 'text') + '"' +
					(type === 'number' ? ' step="any"' : '') + ' name="' +
					esc(key) +
					'" value="' +
					esc(value) +
					'"' + attrs + ' />';
			}

			if (key === 'product_name' || key === 'product') {
				block +=
					'<p class="aiaura-hint">Điền sẵn từ tiêu đề sản phẩm.</p>';
			}
			if (field.help) {
				block += '<p class="aiaura-hint">' + esc(field.help) + '</p>';
			}

			block += '</div>';

			if (field.advanced) {
				advanced.push(block);
			} else {
				html += block;
			}
		});

		if (!fields.length) {
			html +=
				'<div class="aiaura-field" data-field="product_name"><label>Tên sản phẩm *</label>' +
				'<input type="text" name="product_name" value="' +
				esc(productTitle()) +
				'" /></div>';
		}

		if (advanced.length || state.skill.allow_extra === true) {
			html +=
				'<details class="aiaura-advanced"><summary>' +
				esc(cfg.strings.advanced) +
				'</summary>';
			html += advanced.join('');
			if (state.skill.allow_extra === true) {
				html +=
					'<div class="aiaura-field"><label>' +
					esc(cfg.strings.extraLabel) +
					'</label><textarea name="__extra" maxlength="500" placeholder="' +
					esc(cfg.strings.extraPlaceholder) +
					'"></textarea></div>';
			}
			html += '</details>';
		}

		html +=
			'<p class="aiaura-hint">Chỉ đọc link bạn nhập. Title và meta không được chèn vào HTML mô tả dài.</p>';
		html += '<p class="aiaura-error" id="aiaura-form-error" hidden></p>';

		els.body.innerHTML = html;
		els.foot.innerHTML =
			'<button type="button" class="button" id="aiaura-cancel">' +
			esc(cfg.strings.cancel) +
			'</button>' +
			'<button type="button" class="button button-primary" id="aiaura-start">' +
			esc(cfg.strings.start) +
			'</button>';

		$('aiaura-cancel').addEventListener('click', function () {
			setModalVisible(false);
		});
		$('aiaura-start').addEventListener('click', onStart);
		if (state.request) {
			Object.keys(state.request.data.input).forEach(function (name) {
				Array.from(els.body.querySelectorAll('[data-field] input, [data-field] select, [data-field] textarea')).forEach(function (node) {
					if (node.name === name) { node.value = state.request.data.input[name]; }
				});
			});
			var extra = els.body.querySelector('[name="__extra"]');
			if (extra) { extra.value = state.request.data.extra || ''; }
		}
	}

	function collectInput() {
		var input = {};
		els.body.querySelectorAll('[data-field] input, [data-field] select, [data-field] textarea').forEach(function (node) {
			if (!node.name) {
				return;
			}
			input[node.name] = node.value;
		});
		var extraNode = els.body.querySelector('textarea[name="__extra"]');
		var extra = state.skill.allow_extra === true && extraNode ? extraNode.value : '';
		return { input: input, extra: extra };
	}

	function showError(msg) {
		var err = $('aiaura-form-error');
		if (err) {
			err.textContent = msg;
			err.hidden = !msg;
		}
	}

	function onStart() {
		if (!cfg.configured || state.starting) {
			return;
		}
		if (!state.request && cfg.activeRun && cfg.activeRun.runId) {
			if (!window.confirm(cfg.strings.confirmOverwrite)) {
				return;
			}
		}
		showError('');
		var invalid = Array.from(els.body.querySelectorAll('input,select,textarea')).find(function (node) {
			return !node.checkValidity();
		});
		if (invalid) { invalid.reportValidity(); return; }
		var collected = collectInput();
		var data = { product_id: cfg.productId, input: collected.input };
		if (state.skill.allow_extra === true) { data.extra = collected.extra; }
		var fingerprint = JSON.stringify([cfg.skillSlug, data]);
		if (!state.request || state.request.fingerprint !== fingerprint) {
			rememberRequest({ fingerprint: fingerprint, data: data, key:
				'product-' + cfg.productId + '-' +
				(window.crypto && window.crypto.randomUUID
					? window.crypto.randomUUID()
					: String(Date.now()) + '-' + Math.random().toString(36).slice(2)) });
		}
		var request = state.request;
		state.starting = true;

		$('aiaura-start').disabled = true;

		api('skills/' + encodeURIComponent(cfg.skillSlug) + '/runs', {
			method: 'POST',
			data: request.data,
			headers: { 'Idempotency-Key': request.key },
		})
			.then(function (res) {
				if (!res.ok) {
					throw apiError(res);
				}
				var run = runPayload(res);
				var id = run && (run.id != null ? String(run.id) : run.run_id);
				if (!id) {
					throw new Error(cfg.strings.errorGeneric);
				}
				state.runId = id;
				rememberRequest(null);
				state.final = null;
				state.pollFailures = 0;
				state.runStatus = run.status || 'queued';
				cfg.activeRun = { runId: id, status: state.runStatus };
				if (!$('aiaura-content-ai-root').hidden) {
					showRunning();
					schedulePoll(true);
				}
			})
			.catch(function (e) {
				showError(e.message || cfg.strings.errorGeneric);
			})
			.finally(function () {
				state.starting = false;
				if ($('aiaura-start')) { $('aiaura-start').disabled = false; }
			});
	}

	function showRunning() {
		stopPoll();
		state.view++;
		state.mode = 'running';
		var modal = document.querySelector('.aiaura-modal');
		if (modal) {
			modal.classList.remove('aiaura-modal--preview');
			modal.classList.add('aiaura-modal--wide');
		}
		$('aiaura-modal-title').textContent = cfg.strings.modalTitle;
		els.body.innerHTML =
			'<div class="aiaura-thinking">' +
			'<div class="aiaura-thinking__heading">' +
			'<span class="aiaura-thinking__icon" aria-hidden="true">' +
			'<svg viewBox="0 0 32 32" focusable="false" aria-hidden="true"><path d="M16 3C17.8 11.2 20.8 14.2 29 16C20.8 17.8 17.8 20.8 16 29C14.2 20.8 11.2 17.8 3 16C11.2 14.2 14.2 11.2 16 3Z" fill="currentColor"/></svg>' +
			'</span><div><p class="aiaura-running-title" id="aiaura-thinking-title"></p>' +
			'<p class="aiaura-hint">' + esc(cfg.strings.thinkingHint) + '</p></div>' +
			'<span class="aiaura-thinking__dots" aria-hidden="true"><span></span><span></span><span></span></span></div>' +
			'<div class="aiaura-progress" aria-hidden="true"><div class="aiaura-progress__bar"></div></div>' +
			'<p class="aiaura-thinking__step" id="aiaura-progress-text" role="status" aria-live="polite" aria-atomic="true"></p></div>' +
			'<p class="aiaura-hint">' + esc(cfg.strings.backgroundHint) + '</p>';
		els.foot.innerHTML =
			'<button type="button" class="button" id="aiaura-hide">' +
			esc(cfg.strings.hideBackground) +
			'</button>';
		$('aiaura-hide').addEventListener('click', function () {
			setModalVisible(false);
		});
		updateProgressUi(null);
	}

	function updateProgressUi(run) {
		var title = $('aiaura-thinking-title');
		var text = $('aiaura-progress-text');
		if (!title || !text) { return; }
		var queued = (run ? run.status : state.runStatus) === 'queued';
		title.textContent = queued ? cfg.strings.preparing : cfg.strings.thinking;
		var line = queued ? cfg.strings.queued : cfg.strings.running;
		if (!queued && run && run.progress) {
			var step = Number(run.progress.step || run.progress.current);
			var total = Number(run.progress.total || run.progress.steps);
			if (step > 0 && total > 0) {
				line = cfg.strings.stepProgress.replace('%1$d', step).replace('%2$d', total);
			}
		}
		if (text.textContent !== line) { text.textContent = line; }
	}

	function schedulePoll(immediate) {
		stopPoll();
		if (state.mode !== 'running' || $('aiaura-content-ai-root').hidden) { return; }
		var delay = state.pollFailures
			? Math.min(MAX_RETRY_DELAY, POLL_INTERVAL * Math.pow(2, state.pollFailures))
			: POLL_INTERVAL;
		if (document.hidden) { delay = Math.max(BACKGROUND_POLL_INTERVAL, delay); }
		state.pollTimer = window.setTimeout(pollOnce, immediate ? 0 : delay);
	}

	function pollOnce() {
		state.pollTimer = null;
		if (state.pollInFlight || !state.runId || state.mode !== 'running' || $('aiaura-content-ai-root').hidden) {
			return;
		}
		state.pollInFlight = true;
		var view = state.view;
		var runId = state.runId;
		function current() { return view === state.view && runId === state.runId; }
		api(
			'runs/' +
				encodeURIComponent(state.runId) +
				'?product_id=' +
				cfg.productId
		)
			.then(function (res) {
				if (!current()) { return; }
				if (!res.ok) {
					throw apiError(res);
				}
				var run = runPayload(res);
				if (!run || ['queued', 'running', 'succeeded', 'failed', 'cancelled'].indexOf(run.status) === -1) {
					throw new Error(cfg.strings.errorGeneric);
				}
				state.pollFailures = 0;
				state.runStatus = run.status || state.runStatus;
				if (cfg.activeRun) {
					cfg.activeRun.status = state.runStatus;
				}
				updateProgressUi(run);
				if (
					run.status === 'succeeded' ||
					run.status === 'failed' ||
					run.status === 'cancelled'
				) {
					stopPoll();
					if (run.status === 'succeeded') {
						parseFinal(run);
						showPreview();
					} else {
						showIssue(run.message || cfg.strings.runFailed);
					}
					return;
				}
			})
			.catch(function (error) {
				if (!current()) { return; }
				state.pollFailures++;
				if (!transientError(error) || state.pollFailures >= 5) {
					showIssue(error.message || cfg.strings.errorGeneric, transientError(error) ? resumePolling : null);
					return;
				}
				var text = $('aiaura-progress-text');
				if (text) { text.textContent = cfg.strings.retrying; }
			})
			.finally(function () {
				state.pollInFlight = false;
				// A reopened modal waits for the existing request, then fetches its own state.
				schedulePoll(!current());
			});
	}

	function resumePolling() {
		state.pollFailures = 0;
		showRunning();
		schedulePoll(true);
	}

	function showIssue(message, retry) {
		stopPoll();
		state.view++;
		state.mode = 'error';
		els.body.innerHTML = '<p class="aiaura-error">' + esc(message) + '</p>';
		els.foot.innerHTML = '<button type="button" class="button" id="aiaura-error-close">' + esc(cfg.strings.cancel) + '</button>' +
			(retry ? '<button type="button" class="button" id="aiaura-error-retry">' + esc(cfg.strings.retry) + '</button>' : '') +
			(state.runId ? '<button type="button" class="button" id="aiaura-error-discard">' + esc(cfg.strings.bannerDismiss) + '</button>' +
			'<button type="button" class="button button-primary" id="aiaura-error-new">' + esc(cfg.strings.regenerate) + '</button>' : '');
		$('aiaura-error-close').addEventListener('click', function () { setModalVisible(false); });
		if (retry) { $('aiaura-error-retry').addEventListener('click', retry); }
		if ($('aiaura-error-new')) {
			$('aiaura-error-new').addEventListener('click', function () { rememberRequest(null); openInput(); });
			$('aiaura-error-discard').addEventListener('click', function () {
				deleteActiveRun().then(openInput).catch(function (error) { showIssue(error.message || cfg.strings.errorGeneric); });
			});
		}
	}

	function deleteActiveRun(id) {
		id = typeof id === 'string' ? id : state.runId;
		return api('products/' + cfg.productId + '/content-run', {
			method: 'DELETE', data: { run_id: id },
		}).then(function (res) {
			if (!res.ok) { throw apiError(res); }
			if (state.runId !== id) { return; }
			stopPoll();
			state.view++;
			cfg.activeRun = null;
			state.runId = '';
			state.runStatus = '';
			state.final = null;
			rememberRequest(null);
			var banner = $('aiaura-resume-banner');
			if (banner) { banner.remove(); }
		});
	}

	function parseFinal(run) {
		var final = null;
		if (run.result && run.result.final) {
			final = run.result.final;
		} else if (run.result && typeof run.result === 'object') {
			final = run.result;
		}
		if (final && final.value && typeof final.value === 'object') {
			final = final.value;
		}
		state.final = final || {};
	}

	function hasYoast() {
		return !!$('yoast_wpseo_title');
	}

	function hasRankMath() {
		return !!$('rank_math_title');
	}

	function hasSeoPlugin() {
		return hasYoast() || hasRankMath();
	}

	function charCount(s) {
		return (s || '').length;
	}

	function showPreview() {
		stopPoll();
		state.view++;
		state.mode = 'preview';
		var f = state.final || {};
		var modal = document.querySelector('.aiaura-modal');
		if (modal) {
			modal.classList.add('aiaura-modal--preview');
		}
		$('aiaura-modal-title').textContent = cfg.strings.modalPreviewTitle;

		var seoFillLabel = hasSeoPlugin()
			? cfg.strings.fillSeo
			: cfg.strings.fill;

		var warnings = Array.isArray(f.warnings)
			? f.warnings
			: f.warnings
				? [String(f.warnings)]
				: [];
		var sources = Array.isArray(f.source_urls)
			? f.source_urls
			: f.source_urls
				? [String(f.source_urls)]
				: [];

		els.body.innerHTML =
			'<p class="aiaura-hint" style="margin-top:0">' +
			esc(cfg.strings.previewHint) +
			'</p>' +
			'<div class="aiaura-modal-tabs" role="tablist">' +
			'<button type="button" class="is-on" data-pane="pane-long">' +
			esc(cfg.strings.tabLong) +
			'</button>' +
			'<button type="button" data-pane="pane-short">' +
			esc(cfg.strings.tabShort) +
			'</button>' +
			'<button type="button" data-pane="pane-seo">' +
			esc(cfg.strings.tabSeo) +
			'</button>' +
			'<button type="button" data-pane="pane-meta">' +
			esc(cfg.strings.tabMeta) +
			'</button>' +
			'</div>' +
			'<div id="pane-long" class="aiaura-modal-pane is-on">' +
			'<div class="aiaura-panel-label"><span class="aiaura-target">→ Mô tả sản phẩm</span>' +
			'<label class="aiaura-check-row"><input type="checkbox" id="aiaura-fill-long" checked /> ' +
			esc(cfg.strings.fill) +
			'</label></div>' +
			'<div class="aiaura-preview-box" id="aiaura-preview-long"></div></div>' +
			'<div id="pane-short" class="aiaura-modal-pane">' +
			'<div class="aiaura-panel-label"><span class="aiaura-target">→ Mô tả ngắn</span>' +
			'<label class="aiaura-check-row"><input type="checkbox" id="aiaura-fill-short" checked /> ' +
			esc(cfg.strings.fill) +
			'</label></div>' +
			'<div class="aiaura-preview-box" id="aiaura-preview-short"></div></div>' +
			'<div id="pane-seo" class="aiaura-modal-pane">' +
			'<div class="aiaura-panel-label"><span class="aiaura-target">→ Tiêu đề SEO</span>' +
			'<label class="aiaura-check-row"><input type="checkbox" id="aiaura-fill-seo-title" ' +
			(hasSeoPlugin() ? 'checked' : 'disabled') +
			' /> ' +
			esc(seoFillLabel) +
			'</label></div>' +
			'<p style="font-size:13px;margin:0 0 0.75rem" id="aiaura-preview-seo-title"></p>' +
			'<div class="aiaura-panel-label"><span class="aiaura-target">→ Mô tả meta</span>' +
			'<label class="aiaura-check-row"><input type="checkbox" id="aiaura-fill-seo-desc" ' +
			(hasSeoPlugin() ? 'checked' : 'disabled') +
			' /> ' +
			esc(cfg.strings.fill) +
			'</label></div>' +
			'<p style="font-size:13px;margin:0" id="aiaura-preview-seo-desc"></p>' +
			'<div class="aiaura-serp-mock"><p class="aiaura-serp-mock__title" id="aiaura-serp-title"></p>' +
			'<p class="aiaura-serp-mock__url">example.com › sản-phẩm</p>' +
			'<p class="aiaura-serp-mock__desc" id="aiaura-serp-desc"></p></div>' +
			(!hasSeoPlugin()
				? '<p class="aiaura-hint">' + esc(cfg.strings.noSeoPlugin) + '</p>'
				: '') +
			'</div>' +
			'<div id="pane-meta" class="aiaura-modal-pane">' +
			'<p style="font-weight:600;font-size:13px;margin:0 0 0.35rem">' +
			esc(cfg.strings.sources) +
			'</p>' +
			'<div class="aiaura-hint" id="aiaura-preview-sources"></div>' +
			'<p style="font-weight:600;font-size:13px;margin:0.75rem 0 0.35rem">' +
			esc(cfg.strings.warnings) +
			'</p>' +
			'<ul class="aiaura-warn-list" id="aiaura-preview-warnings"></ul></div>' +
			'<p class="aiaura-toast" id="aiaura-apply-toast" hidden></p>';

		previewHtml($('aiaura-preview-long'), f.content_html, false);
		previewHtml($('aiaura-preview-short'), f.short_description_html, true);
		var seoT = f.seo_title || '';
		var seoD = f.meta_description || '';
		$('aiaura-preview-seo-title').textContent =
			seoT + ' (' + charCount(seoT) + ' ký tự)';
		$('aiaura-preview-seo-desc').textContent =
			seoD + ' (' + charCount(seoD) + ' ký tự)';
		$('aiaura-serp-title').textContent = seoT;
		$('aiaura-serp-desc').textContent = seoD;
		$('aiaura-preview-sources').textContent = sources.length
			? sources.join('\n')
			: '—';
		var wUl = $('aiaura-preview-warnings');
		wUl.innerHTML = warnings.length
			? warnings.map(function (w) {
					return '<li>' + esc(w) + '</li>';
				}).join('')
			: '<li>—</li>';

		els.body.querySelectorAll('.aiaura-modal-tabs button').forEach(function (btn) {
			btn.addEventListener('click', function () {
				els.body.querySelectorAll('.aiaura-modal-tabs button').forEach(function (b) {
					b.classList.remove('is-on');
				});
				btn.classList.add('is-on');
				var pane = btn.getAttribute('data-pane');
				els.body.querySelectorAll('.aiaura-modal-pane').forEach(function (p) {
					p.classList.toggle('is-on', p.id === pane);
				});
			});
		});

		els.foot.innerHTML =
			'<button type="button" class="button" id="aiaura-back-input">' +
			esc(cfg.strings.regenerate) +
			'</button>' +
			'<button type="button" class="button button-primary" id="aiaura-apply">' +
			esc(cfg.strings.applySelected) +
			'</button>';
		$('aiaura-back-input').addEventListener('click', function () {
			rememberRequest(null);
			openInput();
		});
		$('aiaura-apply').disabled = f.status === 'needs_input' || !(f.content_html || f.short_description_html);
		$('aiaura-apply').addEventListener('click', onApply);
	}

	function sanitizeHtml(html, context) {
		return api('product/sanitize-html', {
			method: 'POST',
			data: { html: html, context: context },
		}).then(function (res) {
			if (!res.ok || !res.data) {
				throw new Error(res.message || cfg.strings.errorGeneric);
			}
			return res.data.html;
		});
	}

	function setEditorContent(id, html) {
		if (window.tinymce && tinymce.get(id)) {
			tinymce.get(id).setContent(html);
		}
		var ta = $(id);
		if (ta) {
			ta.value = html;
		}
	}

	function onApply() {
		var f = state.final || {};
		var view = state.view;
		var id = state.runId;
		var tasks = [];
		var values = {};
		var button = $('aiaura-apply');
		if (button.disabled) { return; }
		button.disabled = true;

		if ($('aiaura-fill-long').checked && f.content_html) {
			tasks.push(sanitizeHtml(f.content_html, 'long').then(function (clean) { values.content = clean; }));
		}
		if ($('aiaura-fill-short').checked && f.short_description_html) {
			tasks.push(sanitizeHtml(f.short_description_html, 'short').then(function (clean) { values.excerpt = clean; }));
		}
		var title = $('aiaura-fill-seo-title').checked && f.seo_title;
		var description = $('aiaura-fill-seo-desc').checked && f.meta_description;

		Promise.all(tasks)
			.then(function () {
				if (view !== state.view || id !== state.runId) { return; }
				Object.keys(values).forEach(function (editor) { setEditorContent(editor, values[editor]); });
				if (title) {
					if ($('yoast_wpseo_title')) { $('yoast_wpseo_title').value = title; }
					if ($('rank_math_title')) { $('rank_math_title').value = title; }
				}
				if (description) {
					if ($('yoast_wpseo_metadesc')) { $('yoast_wpseo_metadesc').value = description; }
					if ($('rank_math_description')) { $('rank_math_description').value = description; }
				}
				return deleteActiveRun(id).then(function () {
					var toast = $('aiaura-apply-toast');
					if (toast && !state.runId) {
						toast.textContent = cfg.strings.appliedReminder;
						toast.hidden = false;
					}
				});
			})
			.catch(function (e) {
				window.alert(e.message || cfg.strings.errorGeneric);
			})
			.finally(function () { button.disabled = !state.runId || state.runId !== id; });
	}

	function loadSkill() {
		if (state.skill) {
			return Promise.resolve(state.skill);
		}
		return api('skills/' + encodeURIComponent(cfg.skillSlug)).then(function (res) {
			if (!res.ok) {
				throw new Error(res.message || cfg.strings.errorGeneric);
			}
			state.skill = runPayload(res);
			return state.skill;
		});
	}

	function openInput() {
		stopPoll();
		state.view++;
		var view = state.view;
		state.mode = 'input';
		var modal = document.querySelector('.aiaura-modal');
		if (modal) {
			modal.classList.remove('aiaura-modal--preview');
			modal.classList.add('aiaura-modal--wide');
		}
		$('aiaura-modal-title').textContent = cfg.strings.modalTitle;
		els.body.innerHTML = '<p class="aiaura-hint">Đang tải form…</p>';
		els.foot.innerHTML = '';
		loadSkill()
			.then(function () {
				if (view !== state.view) { return; }
				buildInputForm();
			})
			.catch(function (e) {
				if (view === state.view) { showIssue(e.message || cfg.strings.errorGeneric, openInput); }
			});
	}

	function openModalResume() {
		setModalVisible(true);
		if (state.request) { openInput(); return; }
		if (!state.runId && cfg.activeRun) {
			state.runId = cfg.activeRun.runId;
			state.runStatus = cfg.activeRun.status;
		}
		if (!state.runId) {
			openInput();
			return;
		}
		if (state.runStatus === 'succeeded' && state.final) {
			showPreview();
			return;
		}
		if (state.runStatus === 'failed' || state.runStatus === 'cancelled') {
			showIssue(cfg.strings.runFailed);
			return;
		}
		resumePolling();
	}

	function init() {
		els.body = $('aiaura-modal-body');
		els.foot = $('aiaura-modal-foot');
		if (!els.body) {
			return;
		}

		document.addEventListener('visibilitychange', function () {
			schedulePoll(!document.hidden);
		});

		var openBtn = $('aiaura-open-content-ai');
		if (openBtn) {
			openBtn.addEventListener('click', function () {
				if (!cfg.configured) {
					return;
				}
				openModalResume();
			});
		}

		var closeBtn = $('aiaura-modal-close');
		if (closeBtn) {
			closeBtn.addEventListener('click', function () {
				setModalVisible(false);
			});
		}

		$('aiaura-modal-overlay').addEventListener('click', function (e) {
			if (e.target.id === 'aiaura-modal-overlay') {
				setModalVisible(false);
			}
		});

		var previewBtn = $('aiaura-banner-preview');
		if (previewBtn) {
			previewBtn.addEventListener('click', function () {
				openModalResume();
			});
		}

		var dismissBtn = $('aiaura-banner-dismiss');
		if (dismissBtn) {
			dismissBtn.addEventListener('click', function () {
				deleteActiveRun().catch(function (error) { window.alert(error.message || cfg.strings.errorGeneric); });
			});
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
