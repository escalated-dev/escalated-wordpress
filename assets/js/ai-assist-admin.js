/**
 * Escalated > AI assist: provider presets, Test connection and Fetch models
 * (docs/ai-assist.md). Loaded on that screen only.
 */
(function () {
	'use strict';

	var config = window.escalatedAiAdmin;
	if (!config) {
		return;
	}

	function fields(form) {
		var data = {};
		['driver', 'base_url', 'api_key', 'model'].forEach(function (name) {
			var input = form.querySelector('[name="' + name + '"]');
			if (input && input.value.trim() !== '') {
				data[name] = input.value.trim();
			}
		});
		var id = form.getAttribute('data-connection-id');
		if (id) {
			data.connection_id = parseInt(id, 10);
		}
		return data;
	}

	function post(path, body) {
		return fetch(config.restUrl + path, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce },
			body: JSON.stringify(body)
		}).then(function (response) {
			return response.json().catch(function () {
				return {};
			}).then(function (json) {
				return { ok: response.ok, json: json };
			});
		});
	}

	function show(form, text, failed) {
		var out = form.querySelector('.escalated-ai-result');
		if (out) {
			out.textContent = text;
			out.style.color = failed ? '#b32d2e' : '';
		}
	}

	document.querySelectorAll('.escalated-ai-preset').forEach(function (select) {
		select.addEventListener('change', function () {
			var preset = config.presets[select.value];
			var form = select.closest('form');
			if (!preset || !form || !preset.driver) {
				return;
			}
			form.querySelector('[name="driver"]').value = preset.driver;
			form.querySelector('[name="base_url"]').value = preset.base_url;
		});
	});

	document.querySelectorAll('.escalated-ai-connection-form').forEach(function (form) {
		var test = form.querySelector('.escalated-ai-test');
		var fetchModels = form.querySelector('.escalated-ai-fetch-models');

		if (test) {
			test.addEventListener('click', function () {
				show(form, config.i18n.testing, false);
				post('test', fields(form)).then(function (result) {
					var json = result.json || {};
					show(form, json.message || config.i18n.failed, !(result.ok && json.ok));
				}).catch(function () {
					show(form, config.i18n.failed, true);
				});
			});
		}

		if (fetchModels) {
			fetchModels.addEventListener('click', function () {
				show(form, config.i18n.fetching, false);
				post('models', fields(form)).then(function (result) {
					var json = result.json || {};
					if (!result.ok) {
						show(form, json.message || config.i18n.failed, true);
						return;
					}
					var models = json.models || [];
					var list = form.querySelector('datalist');
					list.innerHTML = '';
					models.forEach(function (id) {
						var option = document.createElement('option');
						option.value = id;
						list.appendChild(option);
					});
					show(form, models.length ? config.i18n.chooseModel + ' (' + models.length + ')' : config.i18n.noModels, !models.length);
				}).catch(function () {
					show(form, config.i18n.failed, true);
				});
			});
		}
	});
})();
