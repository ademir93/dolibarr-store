/* Copyright (C) 2026 Demir Agovic
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    htdocs/custom/aichat/js/aichat.js
 * \ingroup aichat
 * \brief   Chat page
 */

document.addEventListener('DOMContentLoaded', function () {
	'use strict';

	const root = document.getElementById('aichat');
	if (!root) {
		return;
	}

	const texts = JSON.parse(root.dataset.texts);
	const list = root.querySelector('.aichat-list');
	const box = root.querySelector('.aichat-messages');
	const welcome = root.querySelector('.aichat-welcome');
	const form = root.querySelector('.aichat-form');
	const input = form.querySelector('textarea');
	const modelLabel = form.querySelector('.aichat-model');
	const modelSelect = modelLabel.querySelector('select');
	const sendButton = form.querySelector('.aichat-send');
	const stopButton = form.querySelector('.aichat-stop');

	const POLL_MS = 1500;
	let current = 0;	// Conversation shown, 0 for a new one
	let view = 0;		// Changes with the conversation shown, so that a late answer of the old one is ignored
	let shown = '';		// State drawn last, to redraw only when it changes
	let timer = null;
	let model = '';		// Model of the conversation shown, empty for the default

	/* ---- Server ---- */

	async function call(action, data) {
		const response = await fetch(root.dataset.url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify(Object.assign({ action: action, token: root.dataset.token }, data)),
		});
		let answer = null;
		try {
			answer = await response.json();
		} catch (e) {
			throw new Error(texts.NetworkError);
		}
		if (!response.ok) {
			throw new Error(answer.error || texts.NetworkError);
		}
		return answer;
	}

	/* ---- Markdown. Everything is built with text nodes: nothing the AI writes becomes HTML. ---- */

	function element(tag, className, text) {
		const node = document.createElement(tag);
		if (className) {
			node.className = className;
		}
		if (text !== undefined) {
			node.textContent = text;
		}
		return node;
	}

	function inline(parent, text) {
		const pattern = /(\*\*[^*]+\*\*|`[^`]+`)/g;
		text.split(pattern).forEach(function (part) {
			if (/^\*\*[^*]+\*\*$/.test(part)) {
				parent.appendChild(element('strong', '', part.slice(2, -2)));
			} else if (/^`[^`]+`$/.test(part)) {
				parent.appendChild(element('code', '', part.slice(1, -1)));
			} else if (part) {
				parent.appendChild(document.createTextNode(part));
			}
		});
	}

	function cells(line) {
		return line.trim().replace(/^\|/, '').replace(/\|$/, '').split(/(?<!\\)\|/).map(function (cell) {
			return cell.replace(/\\\|/g, '|').trim();
		});
	}

	function isSeparator(line) {
		return line !== undefined && line.indexOf('-') >= 0 && line.indexOf('|') >= 0 && /^[\s|:-]+$/.test(line);
	}

	function isNumber(text) {
		return /^[+-]?[\d\s.,\u00a0]*\d(\s?(%|[A-Z]{3}))?$/.test(text);
	}

	function downloadCsv(rows) {
		const csv = rows.map(function (row) {
			return row.map(function (cell) {
				let value = cell.replace(/\*\*|`/g, '');
				// A spreadsheet would run a cell that starts like a formula
				if (/^[=+\-@\t\r]/.test(value) && !isNumber(value)) {
					value = "'" + value;
				}
				return '"' + value.replace(/"/g, '""') + '"';
			}).join(';');
		}).join('\r\n');
		const link = document.createElement('a');
		link.href = URL.createObjectURL(new Blob(['\ufeff' + csv], { type: 'text/csv;charset=utf-8' }));
		link.download = 'dolibarr-ai-' + new Date().toISOString().slice(0, 10) + '.csv';
		link.click();
		setTimeout(function () { URL.revokeObjectURL(link.href); }, 1000);
	}

	function table(rows) {
		const wrapper = element('div', 'aichat-table');
		const scroll = element('div', 'aichat-scroll');
		const node = element('table', 'noborder');
		rows.forEach(function (row, index) {
			const line = element('tr', index ? 'oddeven' : 'liste_titre');
			row.forEach(function (cell) {
				const td = element(index ? 'td' : 'th', index && isNumber(cell) ? 'right nowraponall' : '');
				inline(td, cell);
				line.appendChild(td);
			});
			node.appendChild(line);
		});
		scroll.appendChild(node);
		wrapper.appendChild(scroll);
		const button = element('button', 'aichat-link', texts.DownloadCsv);
		button.type = 'button';
		button.addEventListener('click', function () { downloadCsv(rows); });
		wrapper.appendChild(button);
		return wrapper;
	}

	function markdown(parent, text) {
		const lines = text.replace(/\r/g, '').split('\n');
		let i = 0;
		while (i < lines.length) {
			const line = lines[i];
			let match;
			if (/^\s*```/.test(line)) {
				const code = [];
				i++;
				while (i < lines.length && !/^\s*```/.test(lines[i])) {
					code.push(lines[i++]);
				}
				i++;
				parent.appendChild(element('pre', '', code.join('\n')));
			} else if (line.indexOf('|') >= 0 && isSeparator(lines[i + 1])) {
				const rows = [cells(line)];
				i += 2;
				while (i < lines.length && lines[i].indexOf('|') >= 0) {
					rows.push(cells(lines[i++]));
				}
				parent.appendChild(table(rows));
			} else if ((match = /^#{1,6}\s+(.*)$/.exec(line))) {
				const title = element('h3');
				inline(title, match[1]);
				parent.appendChild(title);
				i++;
			} else if (/^\s*([-*]|\d+[.)])\s+/.test(line)) {
				const ordered = /^\s*\d/.test(line);
				const pattern = ordered ? /^\s*\d+[.)]\s+/ : /^\s*[-*]\s+/;
				const node = element(ordered ? 'ol' : 'ul');
				if (ordered) {
					node.start = parseInt(line, 10);
				}
				while (i < lines.length && pattern.test(lines[i])) {
					const item = element('li');
					inline(item, lines[i++].replace(pattern, ''));
					node.appendChild(item);
				}
				parent.appendChild(node);
			} else if (line.trim() === '') {
				i++;
			} else {
				const paragraph = element('p');
				let first = true;
				do {
					if (!first) {
						paragraph.appendChild(element('br'));
					}
					inline(paragraph, lines[i++]);
					first = false;
				} while (i < lines.length && lines[i].trim() !== '' && !/^(\s*```|#{1,6}\s|\s*([-*]|\d+[.)])\s)/.test(lines[i]) && !(lines[i].indexOf('|') >= 0 && isSeparator(lines[i + 1])));
				parent.appendChild(paragraph);
			}
		}
	}

	/* ---- Drawing ---- */

	function drawAction(action) {
		const card = element('div', 'aichat-action aichat-action-' + action.status);
		card.appendChild(element('div', 'aichat-action-title', action.summary.title));
		const details = element('dl');
		action.summary.lines.forEach(function (line) {
			details.appendChild(element('dt', '', line.label));
			const value = element('dd');
			if (line.old !== '') {
				value.appendChild(element('del', '', line.old));
				value.appendChild(document.createTextNode(' → '));
			}
			value.appendChild(element('strong', '', line.new));
			details.appendChild(value);
		});
		card.appendChild(details);

		if (action.status === 'proposed') {
			const buttons = element('div', 'aichat-action-buttons');
			[['confirm', texts.Confirm, 'button'], ['reject', texts.Reject, 'button button-cancel']].forEach(function (choice) {
				const button = element('button', choice[2], choice[1]);
				button.type = 'button';
				button.addEventListener('click', function () { decide(choice[0], action.id, buttons); });
				buttons.appendChild(button);
			});
			card.appendChild(buttons);
		} else {
			const names = { done: texts.Done, failed: texts.Failed, rejected: texts.Rejected, expired: texts.Expired, running: texts.Waiting };
			card.appendChild(element('div', 'aichat-action-state', names[action.status] + (action.result ? ': ' + action.result : '')));
		}
		return card;
	}

	function draw(state) {
		const key = JSON.stringify(state);
		if (key === shown) {
			return;
		}
		const atBottom = box.scrollHeight - box.scrollTop - box.clientHeight < 80 || shown === '';
		shown = key;

		box.textContent = '';
		// A proposal belongs to the last question asked before it, and is shown under its answer.
		const turns = [];
		state.messages.forEach(function (message) {
			if (message.role === 'user' || !turns.length) {
				turns.push({ date: message.date, messages: [], actions: [] });
			}
			turns[turns.length - 1].messages.push(message);
		});
		state.actions.forEach(function (action) {
			const turn = turns.filter(function (candidate) { return candidate.date <= action.date; }).pop();
			if (turn) {
				turn.actions.push(action);
			}
		});
		turns.forEach(function (turn, index) {
			turn.messages.forEach(function (message) {
				if (message.role === 'event') {
					return;		// The card of the proposal shows its result
				}
				const node = element('div', 'aichat-message aichat-' + message.role);
				if (message.role === 'assistant') {
					markdown(node, message.content);
				} else {
					node.textContent = message.content;
				}
				box.appendChild(node);
			});
			if (!state.running || index < turns.length - 1) {
				turn.actions.forEach(function (action) { box.appendChild(drawAction(action)); });
			}
		});

		if (state.running) {
			const node = element('div', 'aichat-message aichat-progress');
			const last = state.tools[state.tools.length - 1];
			node.appendChild(element('span', 'aichat-dots'));
			node.appendChild(element('span', '', last ? texts.Reading + ': ' + last.replace(/_/g, ' ') : texts.Thinking));
			box.appendChild(node);
		}

		sendButton.hidden = state.running;
		stopButton.hidden = !state.running;
		if (atBottom) {
			box.scrollTop = box.scrollHeight;
		}
	}

	function showError(error) {
		box.querySelectorAll('.aichat-local').forEach(function (node) { node.remove(); });
		box.appendChild(element('div', 'aichat-message aichat-error aichat-local', error.message));
		box.scrollTop = box.scrollHeight;
	}

	function apply(state, forView) {
		if (forView !== view) {
			return;
		}
		if (current !== state.id || shown === '') {
			showModel(state.model);
		}
		current = state.id;
		draw(state);
		clearTimeout(timer);
		if (state.running) {
			timer = setTimeout(function () { load(state.id, forView); }, POLL_MS);
		}
	}

	async function load(id, forView) {
		try {
			apply(await call('load', { id: id }), forView);
		} catch (error) {
			if (forView === view) {
				showError(error);
				// The answer goes on without this page, so keep asking, more slowly
				clearTimeout(timer);
				timer = setTimeout(function () { load(id, forView); }, POLL_MS * 6);
			}
		}
	}

	/* The list takes Hermes a few seconds, so the page works without it until it arrives. */
	async function drawModels() {
		const answer = await call('models', {});
		modelSelect.textContent = '';
		modelSelect.appendChild(new Option(texts.DefaultModel + (answer.default ? ' (' + answer.default + ')' : ''), ''));
		answer.providers.forEach(function (provider) {
			const group = element('optgroup');
			group.label = provider.name;
			provider.models.forEach(function (item) { group.appendChild(new Option(item.name, item.id)); });
			modelSelect.appendChild(group);
		});
		modelLabel.hidden = false;
		showModel(model);
	}

	function showModel(id) {
		model = id;
		modelSelect.value = id;
		if (modelSelect.selectedIndex < 0 && modelSelect.options.length) {
			// The key of its provider was removed
			model = '';
			modelSelect.value = '';
		}
	}

	async function drawList() {
		const answer = await call('list', {});
		list.textContent = '';
		answer.conversations.forEach(function (conversation) {
			const item = element('li', conversation.id === current ? 'aichat-current' : '');
			const open = element('button', 'aichat-open', conversation.title || '-');
			open.type = 'button';
			open.addEventListener('click', function () { show(conversation.id); });
			const remove = element('button', 'aichat-remove', '×');
			remove.type = 'button';
			remove.title = texts.Delete;
			remove.setAttribute('aria-label', texts.Delete + ': ' + conversation.title);
			remove.addEventListener('click', function () { removeConversation(conversation.id); });
			item.appendChild(open);
			item.appendChild(remove);
			list.appendChild(item);
		});
	}

	/* ---- Actions of the user ---- */

	function show(id) {
		view++;
		clearTimeout(timer);
		current = id;
		shown = '';
		box.textContent = '';
		sendButton.hidden = false;
		stopButton.hidden = true;
		if (id) {
			load(id, view);
		} else {
			box.appendChild(welcome);
			input.focus();
		}
		drawList().catch(showError);
	}

	async function send() {
		const message = input.value.trim();
		if (!message || sendButton.disabled || sendButton.hidden) {
			return;
		}
		const forView = view;
		sendButton.disabled = true;
		try {
			const state = await call('send', { id: current, message: message, model: model });
			if (forView === view) {
				input.value = '';
				shown = '';		// Scroll to the new message
				apply(state, forView);
			}
			await drawList();
		} catch (error) {
			showError(error);
		} finally {
			sendButton.disabled = false;
			input.focus();
		}
	}

	async function decide(action, id, buttons) {
		const forView = view;
		buttons.querySelectorAll('button').forEach(function (button) { button.disabled = true; });
		try {
			apply(await call(action, { id: id }), forView);
		} catch (error) {
			if (forView === view) {
				showError(error);
				shown = '';
				load(current, forView);
			}
		}
	}

	async function removeConversation(id) {
		if (!window.confirm(texts.DeleteQuestion)) {
			return;
		}
		try {
			await call('delete', { id: id });
			show(id === current ? 0 : current);
		} catch (error) {
			showError(error);
		}
	}

	form.addEventListener('submit', function (event) {
		event.preventDefault();
		send();
	});
	input.addEventListener('keydown', function (event) {
		if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
			event.preventDefault();
			send();
		}
	});
	stopButton.addEventListener('click', async function () {
		const forView = view;
		try {
			apply(await call('stop', { id: current }), forView);
		} catch (error) {
			showError(error);
		}
	});
	modelSelect.addEventListener('change', function () { model = modelSelect.value; });
	root.querySelector('.aichat-new').addEventListener('click', function () { show(0); });
	welcome.querySelectorAll('.aichat-example').forEach(function (button) {
		button.addEventListener('click', function () {
			input.value = button.textContent;
			input.focus();
		});
	});

	show(0);
	drawModels().catch(function () { modelLabel.hidden = true; });	// The default model still answers
});
