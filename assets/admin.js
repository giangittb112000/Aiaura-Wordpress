(function () {
	'use strict';

	var button = document.getElementById('aiaura-test-connection');
	if (!button || !window.aiauraAdmin) {
		return;
	}

	var result = document.getElementById('aiaura-connection-result');
	var urlInput = document.getElementById('aiaura-api-base-url');
	var keyInput = document.getElementById('aiaura-api-key');
	var clearKey = document.getElementById('aiaura-clear-api-key');

	button.addEventListener('click', function () {
		button.disabled = true;
		if (result) {
			result.textContent = aiauraAdmin.working || '';
			result.className = 'aiaura-result';
		}

		var body = {};
		if (urlInput) {
			body.api_base_url = urlInput.value;
		}
		if (keyInput && keyInput.value) {
			body.api_key = keyInput.value;
		}
		if (clearKey && clearKey.checked) {
			body.clear_api_key = true;
		}

		window
			.fetch(aiauraAdmin.restUrl + 'connection', {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'X-WP-Nonce': aiauraAdmin.nonce,
					'Content-Type': 'application/json',
				},
				body: JSON.stringify(body),
			})
			.then(function (response) {
				return response.json().then(function (data) {
					return {
						ok: response.ok && data && data.ok,
						message: data && data.message ? data.message : aiauraAdmin.failed,
					};
				});
			})
			.then(function (payload) {
				if (!result) {
					return;
				}
				result.textContent = payload.message || '';
				result.className = payload.ok ? 'aiaura-result is-ok' : 'aiaura-result is-error';
			})
			.catch(function () {
				if (!result) {
					return;
				}
				result.textContent = aiauraAdmin.failed || '';
				result.className = 'aiaura-result is-error';
			})
			.finally(function () {
				button.disabled = false;
			});
	});
})();
