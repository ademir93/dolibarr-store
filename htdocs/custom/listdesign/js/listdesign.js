/* Copyright (C) 2026 Demir Agovic
 *
 * List Design: new look of the list tables.
 *
 * Visual only. Existing elements are moved inside their form, never cloned or recreated.
 * All rules of listdesign.css need the "listdesign" class set here on <html>, so a page keeps
 * the original look when this script does not run, and gets it back when a step fails.
 */
(function () {
	'use strict';

	// Pages with the new look
	var PAGES = [
		'/product/list.php',
		'/product/reassort.php',
		'/product/stock/list.php',
		'/product/stock/movement_list.php',
		'/societe/list.php',
		'/compta/facture/list.php',
		'/commande/list.php',
		'/custom/nopcommerce/transfer_list.php',
		'/custom/nopcommerce/order_completed_list.php',
		'/custom/nopcommerce/shop_orders.php',
		'/custom/nopcommerce/shop_products.php'
	];

	var TEXTS = {
		en: { search: 'Search', clear: 'Clear', filter: 'Filter ', columns: 'Choose columns', rows: 'Rows', page: 'Page', of: 'of', selected: 'selected' },
		sr: { search: 'Traži', clear: 'Očisti', filter: 'Filter: ', columns: 'Izaberi kolone', rows: 'Redova', page: 'Strana', of: 'od', selected: 'izabrano' }
	};

	var root = document.documentElement;
	var src = (document.currentScript && document.currentScript.src) || '';
	// Root path of Dolibarr, so /commande/list.php does not match /fourn/commande/list.php
	var base = src ? new URL(src).pathname.replace(/\/custom\/listdesign\/.*$/, '') : '';
	var enabled = PAGES.some(function (page) {
		return window.location.pathname === base + page;
	});
	if (!enabled || !window.jQuery || /[?&]optioncss=print/.test(window.location.search)) {
		return;
	}

	// Core adds ?lang=xx_XX to the URL of the script
	var lang = /[?&]lang=([a-z]{2})/.exec(src);
	var texts = TEXTS[lang ? lang[1] : 'en'] || TEXTS.en;

	// Set before the first paint
	root.classList.add('listdesign');

	// Steps to run, last one first, to get the original page back
	var undo = [];

	// Native insertBefore: the jQuery methods would run the inline scripts of the moved element again
	function move(node, parent, before) {
		var oldparent = node.parentNode;
		var oldnext = node.nextSibling;
		undo.push(function () {
			oldparent.insertBefore(node, oldnext);
		});
		parent.insertBefore(node, before || null);
	}

	function add(tag, className, text, parent, before) {
		var node = document.createElement(tag);
		node.className = className;
		node.textContent = text;
		undo.push(function () {
			node.remove();
		});
		parent.insertBefore(node, before || null);
		return node;
	}

	function addClass(node, className) {
		undo.push(function () {
			node.classList.remove(className);
		});
		node.classList.add(className);
	}

	function setText(node, text) {
		var old = node.nodeValue;
		undo.push(function () {
			node.nodeValue = old;
		});
		node.nodeValue = text;
	}

	function isEmptyCell(cell) {
		return !cell.children.length && !cell.textContent.trim();
	}

	function addPlaceholders(filterRow, titleRow) {
		Array.prototype.forEach.call(filterRow.cells, function (cell, i) {
			var title = titleRow.cells[i] && titleRow.cells[i].title;
			if (!title || filterRow.cells.length !== titleRow.cells.length) {
				return;
			}
			// "Zip Code" gives "zip code", but "ID" stays "ID"
			title = title.replace(/(^|\s)([^\s])(?=[a-z])/g, function (match) {
				return match.toLowerCase();
			});
			cell.querySelectorAll('input[type="text"]:not([placeholder])').forEach(function (input) {
				input.placeholder = texts.filter + title;
				undo.push(function () {
					input.removeAttribute('placeholder');
				});
			});
		});
	}

	function markActiveFilters(form) {
		form.querySelectorAll('.liste_titre_filter input[type="text"], .liste_titre_filter select, .liste_titre_bydiv select').forEach(function (field) {
			var active = field.multiple ? field.selectedOptions.length > 0 : (field.value !== '' && field.value !== '-1' && field.selectedIndex !== 0);
			if (active) {
				addClass(field, 'listdesign-active');
			}
		});
	}

	function moveFilterButtons(filterRow) {
		var search = filterRow.querySelector('button.button_search');
		var clear = filterRow.querySelector('button.button_removefilter');
		if (!search || !clear) {
			return;
		}
		add('span', 'listdesign-label', texts.search, search);
		add('span', 'listdesign-label', texts.clear, clear);

		var cells = filterRow.cells;
		var last = cells[cells.length - 1];
		if (last.contains(search)) {
			addClass(last, 'listdesign-buttons');
			return [search, clear];
		}
		// Search stays before Clear in the form: the first submit button is the one used by Enter
		var previous = cells[cells.length - 2];
		var target = previous && isEmptyCell(previous) && isEmptyCell(last) ? previous : last;
		addClass(last, 'listdesign-buttons');
		addClass(target, 'listdesign-buttons');
		move(search, target);
		move(clear, last);
		return [search, clear];
	}

	// Wide table: the buttons at its right end would need a scroll, so they go to the strip
	function keepButtonsVisible(buttons, strip, scroller) {
		if (buttons && scroller.scrollWidth > scroller.clientWidth + 1) {
			strip = strip || addStrip(scroller);
			var before = strip.querySelector('dl.listdesign-columns');
			buttons.forEach(function (button) {
				move(button, strip, before);
			});
		}
		return strip;
	}

	function addStrip(scroller) {
		return add('div', 'liste_titre liste_titre_bydiv centpercent', '', scroller.parentNode, scroller);
	}

	function moveColumnChooser(form, titleRow, scroller) {
		var strip = form.querySelector('.liste_titre_bydiv');
		var chooser = titleRow.querySelector('dl.dropdown');
		if (!strip && chooser) {
			strip = addStrip(scroller);
		}
		if (chooser) {
			add('span', 'listdesign-label', texts.columns, chooser.querySelector('dt a'));
			addClass(chooser, 'listdesign-columns');
			move(chooser, strip);
		}
		return strip;
	}

	function buildSelectionBar(form, before) {
		var select = form.querySelector('select.massaction');
		if (!select || !form.querySelector('.checkforselect')) {
			return;
		}
		var bar = add('div', 'listdesign-bar', '', before.parentNode, before);
		var count = document.createElement('span');
		count.className = 'listdesign-count';
		bar.appendChild(count);
		move(select.parentNode, bar);

		var update = function () {
			var checked = form.querySelectorAll('.checkforselect:checked').length;
			count.textContent = checked + ' ' + texts.selected;
			if (checked && !form.classList.contains('listdesign-selecting') && before.classList.contains('liste_titre_bydiv')) {
				// Same height as the strip it hides, so the rows do not move under the mouse
				bar.style.minHeight = before.getBoundingClientRect().height + 'px';
			}
			form.classList.toggle('listdesign-selecting', checked > 0);
		};
		// jQuery listener: "select all" of core only triggers jQuery events
		jQuery(form).on('change.listdesign', '.checkforselect', update);
		window.addEventListener('pageshow', update);
		undo.push(function () {
			jQuery(form).off('change.listdesign');
			window.removeEventListener('pageshow', update);
			form.classList.remove('listdesign-selecting');
		});
		update();
	}

	function markValues(table, titleRow) {
		// Physical stock is found by its sort link, so a translated title does not matter
		var stock = Array.prototype.findIndex.call(titleRow.cells, function (cell) {
			return cell.querySelector('a[href*="sortfield=p.stock&"], a[href*="sortfield=stock_physique&"]');
		});
		table.querySelectorAll('tr:not(.liste_titre):not(.liste_titre_filter):not(.liste_total)').forEach(function (row) {
			if (stock >= 0 && row.cells[stock] && row.cells[stock].textContent.trim() === '0') {
				addClass(row.cells[stock], 'listdesign-zero');
			}
		});

		// "1,990.00 Excl. tax": smaller tax mention
		table.querySelectorAll('tr.oddeven td.right > span.amount').forEach(function (amount) {
			var node = amount.firstChild;
			var parts = amount.childNodes.length === 1 && node.nodeType === 3 && /^(.*\d)(\s+)(\D+)$/.exec(node.nodeValue);
			if (parts) {
				setText(node, parts[1] + parts[2]);
				add('span', 'listdesign-tax', parts[3], amount);
			}
		});
	}

	function labelHeader(form) {
		var total = form.querySelector('.totalnboflines');
		if (total && total.firstChild && total.firstChild.nodeType === 3) {
			setText(total.firstChild, total.firstChild.nodeValue.replace(/[()]/g, ''));
		}

		var limit = form.querySelector('li.paginationcombolimit');
		if (limit) {
			add('span', 'listdesign-pagelabel', texts.rows, limit, limit.firstChild);
		}
		var page = form.querySelector('li.pageplusone');
		if (page) {
			add('span', 'listdesign-pagelabel', texts.page, page, page.firstChild);
			var slash = page.nextSibling;
			if (slash && slash.nodeType === 3 && slash.nodeValue.trim() === '/') {
				setText(slash, ' ' + texts.of + ' ');
			}
		}
	}

	function apply() {
		var filterRow = document.querySelector('form table.liste tr.liste_titre_filter');
		var table = filterRow && filterRow.closest('table');
		var form = table && table.closest('form');
		var titleRow = table && table.querySelector('tr.liste_titre');
		if (!titleRow) {
			throw new Error('list table not found');
		}
		var scroller = table.closest('.div-table-responsive') || table;

		addPlaceholders(filterRow, titleRow);
		markActiveFilters(form);
		markValues(table, titleRow);
		labelHeader(form);
		move(filterRow, titleRow.parentNode, titleRow.nextSibling);
		var buttons = moveFilterButtons(filterRow);
		var strip = moveColumnChooser(form, titleRow, scroller);
		strip = keepButtonsVisible(buttons, strip, scroller);
		buildSelectionBar(form, strip || scroller);
	}

	jQuery(function () {
		try {
			apply();
		} catch (error) {
			while (undo.length) {
				undo.pop()();
			}
			root.classList.remove('listdesign');
			console.warn('listdesign: original layout restored', error);
		}
	});
})();
