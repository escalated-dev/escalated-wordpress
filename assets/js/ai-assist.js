/**
 * AI assist on the ticket screen (docs/ai-assist.md): Suggest reply and
 * Rewrite fill the reply box, Summarize fills the sidebar card. Nothing is
 * sent to the customer: the agent reviews the text and sends it as usual.
 * Loaded only while AI assist is on with an active connection.
 */
(function () {
	'use strict';

	var config = window.escalatedAi;
	if (!config) {
		return;
	}

	var EDITOR = 'reply_body';
	var previous = null;

	function editor() {
		var mce = window.tinymce && window.tinymce.get ? window.tinymce.get(EDITOR) : null;
		return mce && !mce.isHidden() ? mce : null;
	}

	function textarea() {
		return document.getElementById(EDITOR);
	}

	function readComposer() {
		var mce = editor();
		if (mce) {
			return mce.getContent();
		}
		var area = textarea();
		return area ? area.value : '';
	}

	function escapeHtml(text) {
		var div = document.createElement('div');
		div.textContent = text;
		return div.innerHTML;
	}

	/** Plain text with blank-line paragraphs as HTML paragraphs; HTML stays as it is. */
	function toHtml(text) {
		if (/<\/?(p|br|div|ul|ol|li|strong|em|a)\b/i.test(text)) {
			return text;
		}
		return text.split(/\n{2,}/).map(function (paragraph) {
			return '<p>' + escapeHtml(paragraph).replace(/\n/g, '<br>') + '</p>';
		}).join('');
	}

	function writeComposer(text) {
		previous = readComposer();
		var mce = editor();
		if (mce) {
			mce.setContent(toHtml(text));
			mce.fire('change');
		} else if (textarea()) {
			textarea().value = text;
		}
		var undo = document.querySelector('.escalated-ai-undo');
		if (undo) {
			undo.hidden = false;
		}
	}

	function status(text, failed) {
		var out = document.querySelector('.escalated-ai-status');
		if (out) {
			out.textContent = text || '';
			out.style.color = failed ? '#b32d2e' : '';
		}
	}

	function post(path, body) {
		return fetch(config.restUrl + path, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce },
			body: JSON.stringify(body || {})
		}).then(function (response) {
			return response.json().catch(function () {
				return {};
			}).then(function (json) {
				if (!response.ok) {
					throw new Error(json.message || config.i18n.failed);
				}
				return json;
			});
		});
	}

	function busy(button, on) {
		if (button) {
			button.disabled = on;
		}
	}

	var suggest = document.querySelector('.escalated-ai-suggest');
	if (suggest) {
		suggest.addEventListener('click', function () {
			var current = readComposer().replace(/<[^>]*>/g, '').trim();
			if (current !== '' && !window.confirm(config.i18n.replaceDraft)) {
				return;
			}
			busy(suggest, true);
			status(config.i18n.working);
			post('tickets/' + config.ticketId + '/ai/suggest-reply').then(function (json) {
				writeComposer(json.draft || '');
				status('');
			}).catch(function (error) {
				status(error.message, true);
			}).then(function () {
				busy(suggest, false);
			});
		});
	}

	var rewrite = document.querySelector('.escalated-ai-rewrite');
	if (rewrite) {
		rewrite.addEventListener('change', function () {
			var action = rewrite.value;
			rewrite.value = '';
			if (!action) {
				return;
			}
			var text = readComposer();
			if (text.replace(/<[^>]*>/g, '').trim() === '') {
				status(config.i18n.emptyDraft, true);
				return;
			}
			var body = { text: text, action: action };
			if (action === 'translate') {
				var language = window.prompt(config.i18n.languagePrompt, '');
				if (!language || !language.trim()) {
					return;
				}
				body.language = language.trim();
			}
			busy(rewrite, true);
			status(config.i18n.working);
			post('ai/rewrite', body).then(function (json) {
				writeComposer(json.text || '');
				status('');
			}).catch(function (error) {
				status(error.message, true);
			}).then(function () {
				busy(rewrite, false);
			});
		});
	}

	var undo = document.querySelector('.escalated-ai-undo');
	if (undo) {
		undo.addEventListener('click', function () {
			if (previous === null) {
				return;
			}
			var text = previous;
			var mce = editor();
			if (mce) {
				mce.setContent(text);
			} else if (textarea()) {
				textarea().value = text;
			}
			previous = null;
			undo.hidden = true;
		});
	}

	var summarize = document.querySelector('.escalated-ai-summarize');
	if (summarize) {
		summarize.addEventListener('click', function () {
			var out = document.querySelector('.escalated-ai-summary-text');
			busy(summarize, true);
			out.style.color = '';
			out.textContent = config.i18n.working;
			post('tickets/' + config.ticketId + '/ai/summarize').then(function (json) {
				out.textContent = json.summary || '';
			}).catch(function (error) {
				out.textContent = error.message;
				out.style.color = '#b32d2e';
			}).then(function () {
				busy(summarize, false);
			});
		});
	}
})();
