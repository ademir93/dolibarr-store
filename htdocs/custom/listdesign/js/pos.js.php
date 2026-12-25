<?php
/* Copyright (C) 2026 Demir Agovic
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file		htdocs/custom/listdesign/js/pos.js.php
 * \ingroup		listdesign
 * \brief		New look of the TakePOS sale screen. PHP is only used for the translated labels.
 */

if (!defined('NOREQUIRESOC')) {
	define('NOREQUIRESOC', '1');
}
if (!defined('NOCSRFCHECK')) {
	define('NOCSRFCHECK', 1);
}
if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', 1);
}
if (!defined('NOLOGIN')) {
	define('NOLOGIN', 1);
}
if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', 1);
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', 1);
}
if (!defined('NOREQUIREAJAX')) {
	define('NOREQUIREAJAX', '1');
}

session_cache_limiter('public');

require_once '../../../main.inc.php';
/**
 * @var Translate $langs
 *
 * @var string $dolibarr_main_prod
 */

$langs->loadLangs(array('main', 'cashdesk', 'listdesign@listdesign'));

top_httphead('text/javascript; charset=UTF-8');
// Same cache as the javascript files of core. No cache on a development installation.
header('Cache-Control: '.(empty($dolibarr_main_prod) ? 'no-cache' : 'max-age=10800, public, must-revalidate'));

$texts = array();
foreach (array('PosAllProducts', 'PosSearch', 'PosClear', 'PosNbProducts', 'PosQuantity', 'PosSaleNumber', 'PosDiscount', 'PosEmptySale', 'PosTypeNumber', 'PosSelectLine', 'PosItems', 'PosLess', 'PosMore', 'More', 'Previous', 'Next', 'Home', 'DeleteLine', 'Stock', 'StartAParallelSale') as $key) {
	$texts[$key] = $langs->transnoentitiesnoconv($key, '%s');
}
?>
/*
 * Works on takepos/index.php only.
 * Core elements are moved, never cloned or recreated, so they keep their id and handlers. Core functions still do
 * all the work: they are wrapped, never replaced. All rules of pos.css need the class "posm" set here on <html>.
 */
(function () {
	'use strict';

	if (!/\/takepos\/(index\.php)?$/.test(window.location.pathname)) {
		return;
	}

	var T = <?php echo json_encode($texts, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE); ?>;
	var ALL = 'posmall';	// Category code of "All products"
	var CURRENT = 'posmcurrent';	// Slot used to load the open category again
	var BLANK = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';
	var SIZE = /^(XXS|XS|S|M|L|X{1,4}L|[2-9]XL|2[4-9]|[3-5]\d|60)$/i;

	var root = document.documentElement;
	var ajaxUrl = new URL('../ajax/pos.php', document.currentScript.src).href;
	var $ = window.jQuery;
	if (!$) {
		return;
	}
	root.classList.add('posm');
	// Tells the MyStore module that the open category is loaded again here after a sale
	window.listDesignPos = true;

	function text(key, value) {
		return T[key].replace('%s', value === undefined ? '' : value);
	}

	function make(tag, className, content) {
		var element = document.createElement(tag);
		if (className) {
			element.className = className;
		}
		if (content !== undefined) {
			element.textContent = content;
		}
		if (tag === 'button') {
			element.type = 'button';
		}
		return element;
	}

	function icon(path) {
		var span = make('span', 'posm-icon');
		span.setAttribute('aria-hidden', 'true');
		span.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' + path + '</svg>';
		return span;
	}

	var ICONS = {
		home: '<path d="M4 11v9h5v-6h6v6h5v-9"/><path d="M2.5 12 12 3.5 21.5 12"/>',
		history: '<path d="M3 4v5h5"/><path d="M3.5 9a9 9 0 1 1-.5 5"/><path d="M12 7.5V12l3 2"/>',
		expand: '<path d="M4 9V4h5M15 4h5v5M20 15v5h-5M9 20H4v-5"/>',
		search: '<circle cx="11" cy="11" r="7"/><path d="m16.5 16.5 4.5 4.5"/>',
		left: '<path d="m15 5-7 7 7 7"/>',
		right: '<path d="m9 5 7 7-7 7"/>',
		plus: '<path d="M12 5v14M5 12h14"/>',
		minus: '<path d="M5 12h14"/>',
		user: '<circle cx="12" cy="8" r="4"/><path d="M5 20.5v-1a4.5 4.5 0 0 1 4.5-4.5h5a4.5 4.5 0 0 1 4.5 4.5v1"/>',
		trash: '<path d="M4 6.5h16M9 6.5V4h6v2.5M6.5 6.5 7 20h10l.5-13.5M10 10.5v6M14 10.5v6"/>',
		folder: '<path d="M3 6.5h6l2 2.5h10v10.5H3z"/>',
		more: '<circle cx="5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/>'
	};


	/* ---------- State ---------- */

	var search;				// #search
	var searchMode = false;	// The grid shows search results
	var searchTerm = '';	// Term of the results on screen
	var searchStart = 0;
	var searchRequest = null;
	var productRequest = null;
	var inSearchAnswer = false;	// Core is treating the answer of a search
	var inClickProduct = false;
	var inLoad = false;		// Core is starting to load a category
	var info = {};			// Product id: {size, photo, stock}
	var categInfo = {};		// Category id: {photo}
	var totals = {};		// Category: number of products
	var shown = 0;			// Tiles filled on this page
	var pageSize = 0;
	var quantities = {};	// Product id: quantity in the sale
	var lastLine = '';		// Id of the selected line, selected again after a refill
	var busy = false;		// A change of line is being saved
	var chosenAction = '';	// Keypad button tapped before the number
	var ui = {};


	/* ---------- Names and sizes ---------- */

	function splitName(name, size) {
		name = $.trim(name).replace(/\s+/g, ' ');
		var words = name.split(' ');
		var last = words[words.length - 1];
		if (!size && words.length > 1 && SIZE.test(last)) {
			size = last.toUpperCase();
		}
		if (size && words.length > 1 && last.toUpperCase() === size.toUpperCase()) {
			name = words.slice(0, -1).join(' ').replace(/[\s,\-\/]+$/, '') || name;
		}
		return { name: name, size: size || '', initials: initials(name) };
	}

	function initials(name) {
		var words = name.split(/[^0-9A-Za-z\u00C0-\u024F\u0400-\u04FF]+/).filter(Boolean);
		if (!words.length) {
			return '';
		}
		return (words.length > 1 ? words[0].charAt(0) + words[1].charAt(0) : words[0].slice(0, 2)).toUpperCase();
	}


	/* ---------- Product grid ---------- */

	function isArrow(tile) {
		return tile.classList.contains('arrow') || /MoreProducts/.test(tile.getAttribute('onclick') || '');
	}

	function tiles() {
		return ui.tiles;
	}

	function prepareTile(tile) {
		var position = tile.id.replace('prodiv', '');
		var top = make('div', 'posm-top');
		var image = document.getElementById('proimg' + position);
		top.appendChild(make('span', 'posm-size'));
		if (image) {
			image.setAttribute('alt', '');
			top.appendChild(image);
		}
		tile.insertBefore(top, tile.firstChild);
		tile.insertBefore(make('div', 'posm-name'), top.nextSibling);
		tile.insertBefore(make('div', 'posm-quantity'), top.nextSibling);
		tile.appendChild(make('span', 'posm-badge'));
		tile.setAttribute('role', 'button');
	}

	// Core fills the tiles. This reads them and completes the new elements, as often as needed.
	function decorateTiles() {
		shown = 0;
		tiles().forEach(function (tile) {
			var position = tile.id.replace('prodiv', '');
			var id = $(tile).data('rowid');
			var full = $('#prodesc' + position).text() || $('#probutton' + position).text();
			var empty = !id || !full;
			tile.classList.toggle('posm-off', empty);
			if (empty) {
				tile.removeAttribute('tabindex');
				return;
			}
			shown++;
			tile.tabIndex = 0;

			var isCategory = $(tile).data('iscat') == 1;
			var details = (isCategory ? categInfo[id] : info[id]) || {};
			var parts = isCategory ? { name: $.trim(full), size: '', initials: '' } : splitName(full, details.size);
			var size = tile.querySelector('.posm-size');
			var name = tile.querySelector('.posm-name');
			var price = document.getElementById('proprice' + position);
			var key = isCategory ? 'c' + id : 'p' + id;

			if (isCategory) {
				if (!size.querySelector('svg')) {
					size.textContent = '';
					size.appendChild(icon(ICONS.folder));
				}
			} else {
				size.textContent = parts.size || parts.initials;
			}
			name.textContent = parts.name;
			name.title = $.trim(full);
			// Null: no stock management. Undefined: not known yet, the space keeps the height of the tile
			var quantity = tile.querySelector('.posm-quantity');
			quantity.hidden = isCategory || details.stock === null;
			quantity.textContent = details.stock === undefined || details.stock === null ? '\u00a0' : text('PosQuantity', details.stock);
			tile.classList.toggle('posm-iscat', isCategory);
			tile.classList.toggle('posm-initials', !isCategory && !parts.size);
			if (price) {
				var amount = $(price).text();
				price.classList.toggle('posm-zero', /0/.test(amount) && !/[1-9]/.test(amount));
			}

			var image = document.getElementById('proimg' + position);
			if (image) {
				var wanted = details.photo ? image.getAttribute('data-posm-src') : '';
				if (image.getAttribute('data-posm-key') !== key + wanted) {
					image.setAttribute('data-posm-key', key + wanted);
					image.setAttribute('src', wanted || BLANK);
				}
				tile.classList.toggle('posm-hasphoto', !!wanted);
			}
		});
		decorateBadges();
		updateToolbar();
	}

	function decorateBadges() {
		tiles().forEach(function (tile) {
			var id = $(tile).data('rowid');
			var quantity = $(tile).data('iscat') == 1 ? 0 : (quantities[id] || 0);
			tile.classList.toggle('posm-insale', quantity > 0);
			tile.querySelector('.posm-badge').textContent = quantity > 0 ? quantity : '';
		});
	}

	// Asked for all products on each load of the grid, because the stock changes with every sale
	function loadInfo() {
		var ids = [];
		var categids = [];
		tiles().forEach(function (tile) {
			var id = $(tile).data('rowid');
			if (!id) {
				return;
			}
			if ($(tile).data('iscat') == 1) {
				if (!categInfo[id]) {
					categids.push(id);
				}
			} else {
				ids.push(id);
			}
		});
		var category = searchMode ? '' : String(window.currentcat === undefined ? '' : window.currentcat);
		if (!ids.length && !categids.length && (!category || totals[category] !== undefined)) {
			return;
		}
		$.getJSON(ajaxUrl, { action: 'info', ids: ids.join(','), categids: categids.join(','), category: category }, function (data) {
			$.extend(info, data.products);
			$.extend(categInfo, data.categories);
			if (category && data.total !== null) {
				totals[category] = data.total;
			}
			decorateTiles();
		});
	}

	// Photos: core sets the address of all images, also when the product has no photo. The address is kept
	// aside, and used only when the product has a photo.
	function interceptImages() {
		var previous = $.attrHooks.src;
		$.attrHooks.src = $.extend({}, previous, {
			set: function (element, value) {
				if (/^(proimg|catimg)\d+$/.test(element.id)) {
					var none = /empty\.png|nophoto\.png/.test(value) || element.id.indexOf('catimg') === 0;
					element.setAttribute('data-posm-src', none ? '' : value);
					element.removeAttribute('data-posm-key');
					element.setAttribute('src', BLANK);
					return value;
				}
				return previous && previous.set ? previous.set.apply(this, arguments) : undefined;
			}
		});
	}

	function resetSearch() {
		if (window.search2_timer) {
			clearTimeout(window.search2_timer);
			window.search2_timer = null;
		}
		if (searchRequest) {
			var request = searchRequest;
			searchRequest = null;
			request.abort();
		}
		searchMode = false;
		searchTerm = '';
		searchStart = 0;
		$('#search_pagination').val('');
		$('#search_start_less, #search_start_more').val(0);
	}

	// Load the open category again, at its first page
	function reloadCategory() {
		resetSearch();
		if (window.currentcat === undefined) {
			return;
		}
		$('#catdiv' + CURRENT).data('rowid', window.currentcat);
		window.LoadProducts(CURRENT);
	}

	function changePage(direction) {
		if (searchMode) {
			// An empty key code: this is a tap, not a key of the barcode reader
			$('#search_pagination').val(searchTerm);
			window.Search2('', direction);
		} else if (direction === 'less' && window.pageproducts === 1) {
			// First page: core forgets the subcategories when it goes back with MoreProducts
			reloadCategory();
		} else {
			window.MoreProducts(direction);
		}
	}

	function updateToolbar() {
		var category = String(window.currentcat);
		var total = searchMode ? undefined : totals[category];
		var first;
		var last;
		if (searchMode) {
			first = searchStart === 0;
			last = shown < pageSize;
		} else {
			first = !window.pageproducts;
			var subcategories = $('.div5 div.wrapper2[data-iscat=1]').length;
			last = total !== undefined ? (window.pageproducts + 1) * pageSize - subcategories >= total : shown < pageSize;
		}
		ui.count.textContent = text('PosNbProducts', total !== undefined ? total : shown);
		ui.previous.disabled = first;
		ui.next.disabled = last;
		ui.clear.hidden = search.value === '';

		var categoryButtons = [document.getElementById('catdiv' + ALL)].concat($.makeArray($('.div4 .wrapper')));
		categoryButtons.forEach(function (button) {
			var active = !searchMode && String($(button).data('rowid')) === category;
			button.classList.toggle('posm-active', active);
			button.setAttribute('aria-pressed', active ? 'true' : 'false');
		});
	}

	function decorateCategories() {
		$('.div4 .wrapper').each(function () {
			var position = this.id.replace('catdiv', '');
			var label = document.getElementById('catdesc' + position);
			var arrow = !label;
			this.classList.toggle('posm-off', arrow ? window.categories.length <= $('.div4 .description_content').length : !$(label).text());
			this.setAttribute('role', 'button');
			this.tabIndex = 0;
			if (arrow) {
				this.setAttribute('aria-label', /less/.test(this.getAttribute('onclick')) ? T.Previous : T.Next);
			}
		});
		updateToolbar();
	}


	/* ---------- Core functions of the grid ---------- */

	function wrap(name, wrapper) {
		var original = window[name];
		if (typeof original === 'function') {
			window[name] = function () {
				return wrapper.call(this, original, arguments);
			};
		}
	}

	function wrapGrid() {
		wrap('LoadProducts', function (original, args) {
			resetSearch();
			inLoad = true;
			try {
				return original.apply(this, args);
			} finally {
				inLoad = false;
				updateToolbar();
			}
		});

		wrap('MoreProducts', function (original, args) {
			inLoad = true;
			try {
				return original.apply(this, args);
			} finally {
				inLoad = false;
			}
		});

		wrap('ClickProduct', function (original, args) {
			inClickProduct = true;
			try {
				return original.apply(this, args);
			} finally {
				inClickProduct = false;
			}
		});

		wrap('ClearSearch', function (original, args) {
			var result = original.apply(this, args);
			chosenAction = '';
			ui.clear.hidden = search.value === '';
			// With a reader that sends a key, core clears the field after each search: the results must stay
			if (!inLoad && search.value === '' && (searchMode || window.search2_timer) && (!inSearchAnswer || inClickProduct)) {
				reloadCategory();
			}
			return result;
		});

		wrap('Search2', function (original, args) {
			ui.clear.hidden = search.value === '';
			if (!args[1] && search.value === '') {
				// Core empties the whole grid here
				if (searchMode) {
					reloadCategory();
				} else {
					resetSearch();
				}
				return undefined;
			}
			return original.apply(this, args);
		});

		wrap('PrintCategories', function (original, args) {
			var result = original.apply(this, args);
			decorateCategories();
			return result;
		});
		wrap('MoreCategories', function (original, args) {
			inLoad = true;
			var result = original.apply(this, args);
			inLoad = false;
			decorateCategories();
			return result;
		});
	}

	function watchRequests() {
		$.ajaxPrefilter(function (options, original, request) {
			var url = options.url || '';
			if (url.indexOf('/takepos/ajax/ajax.php?action=getProducts') >= 0) {
				if (url.indexOf('&category=' + ALL + '&') >= 0) {
					options.url = ajaxUrl + url.slice(url.indexOf('?'));
				}
				// Only the last answer may fill the grid
				if (productRequest) {
					productRequest.abort();
				}
				productRequest = request;
				request.posmGrid = true;
			} else if (url.indexOf('/takepos/ajax/ajax.php?action=search') >= 0) {
				if (searchRequest) {
					searchRequest.abort();
				}
				if (productRequest) {
					productRequest.abort();
				}
				searchRequest = request;
				request.posmSearch = url;
				// Registered before the callbacks of core
				request.done(function () {
					inSearchAnswer = true;
					searchMode = true;
					searchStart = parseInt((/search_start=(\d+)/.exec(url) || [0, 0])[1], 10) || 0;
					searchTerm = (/[?&]search_term=(.*)&thirdpartyid=/.exec(url) || ['', ''])[1];
				});
			}
		});

		$(document).ajaxComplete(function (event, request, options) {
			if (request.posmGrid) {
				if (productRequest === request) {
					productRequest = null;
					decorateTiles();
					loadInfo();
				}
			} else if (request.posmSearch) {
				inSearchAnswer = false;
				if (searchRequest === request) {
					searchRequest = null;
					window.search2_timer = null;
					if (searchMode) {
						$('#search_pagination').val(searchTerm);
						decorateTiles();
						loadInfo();
					}
				}
			} else if (/(^|\/)invoice\.php\?/.test(options.url)) {
				busy = false;
				ui.panel.classList.remove('posm-busy');
				if (/[?&]action=valid(&|$)/.test(options.url)) {
					// The stock has changed: products may be gone, core emptied the search field
					totals = {};
					reloadCategory();
				} else if (/[?&]action=history(&|$)/.test(options.url)) {
					// MyStore opens the credit note like this after a refund, which changes the stock too
					loadInfo();
				}
				// The scripts of the answer run just after this
				setTimeout(selectLineAgain, 0);
			}
		});
	}


	/* ---------- Sale lines ---------- */

	function decorateLines() {
		var lines = document.getElementById('poslines');
		var header = lines.querySelector('tr.liste_titre');
		var items = 0;
		var toPay = false;
		quantities = {};

		$(lines).find('tr.posinvoiceline').each(function () {
			var data = this.querySelector('template.posm-data');
			if (!data) {
				return;
			}
			data = data.dataset;
			var quantity = parseFloat(data.qty) || 0;
			if (data.child !== '1') {
				items += quantity;
			}
			if (data.product !== '0') {
				quantities[data.product] = (quantities[data.product] || 0) + quantity;
			}
			if (data.topay === '1') {
				toPay = true;
			}
			if (!this.querySelector('.posm-line')) {
				this.appendChild(makeLine(this, data, quantity));
				this.classList.toggle('posm-child', data.child === '1');
				this.tabIndex = 0;
			}
		});

		$(lines).find('tr.oddeven:not(.posinvoiceline)').each(function () {
			if (!this.classList.contains('posm-empty')) {
				this.classList.add('posm-empty');
				this.appendChild(make('td', 'posm-emptytext', T.PosEmptySale));
			}
		});
		if (header) {
			// Table and floor of a restaurant are written in the first cell of the header
			header.classList.toggle('posm-place', !!header.querySelector('td:first-child .opacitymedium'));
		}

		var total = $(header).find('td.linecolht').last().find('span[id]').first().text();
		items = Math.round(items * 1000) / 1000;
		ui.payCount.textContent = text('PosItems', items);
		ui.payTotal.textContent = total;
		if (ui.pay) {
			ui.pay.disabled = !toPay;
		}
		decorateBadges();
		updateHint();
	}

	function makeLine(row, data, quantity) {
		// The first cell holds the name, then details (note, dates, description) after a line break
		var cell = row.querySelector('td').cloneNode(true);
		$(cell).find('img, script, .fas, .far, .fa, .classfortooltip:empty').remove();
		var pieces = cell.innerHTML.split(/<br\s*\/?>/i).map(function (html) {
			return $.trim($('<div>').html(html).text());
		}).filter(Boolean);
		var parts = splitName(pieces[0] || '', data.size);

		var line = make('td', 'posm-line');
		line.appendChild(make('span', 'posm-linesize' + (parts.size ? '' : ' posm-initials'), parts.size || parts.initials));

		var label = make('span', 'posm-linelabel');
		var name = make('span', 'posm-linename', parts.name);
		name.title = pieces[0] || '';
		label.appendChild(name);
		var details = make('span', 'posm-linedetails', data.unit + (data.disc ? ', ' + text('PosDiscount', data.disc) : ''));
		label.appendChild(details);

		// Core colors the stock when it is too low for the quantity
		var stock = row.querySelector('.opacitylow[title] span[style*="amountremaintopaycolor"]');
		if (stock) {
			details.appendChild(document.createTextNode(' '));
			var warning = make('span', 'posm-stock', stock.closest('.opacitylow').getAttribute('title'));
			details.appendChild(warning);
		}
		pieces.slice(1).forEach(function (piece) {
			label.appendChild(make('span', 'posm-linedetails', piece));
		});
		line.appendChild(label);

		var steps = make('span', 'posm-steps');
		if (data.edit === '1' && quantity > 0) {
			var less = make('button', 'posm-step');
			less.setAttribute('data-step', '-1');
			less.setAttribute('aria-label', quantity > 1 ? T.PosLess : T.DeleteLine);
			less.appendChild(icon(ICONS.minus));
			steps.appendChild(less);
		}
		steps.appendChild(make('span', 'posm-qty', quantity));
		if (data.edit === '1' && quantity > 0) {
			var more = make('button', 'posm-step');
			more.setAttribute('data-step', '1');
			more.setAttribute('aria-label', T.PosMore);
			more.appendChild(icon(ICONS.plus));
			steps.appendChild(more);
		}
		line.appendChild(steps);

		var amount = make('span', 'posm-linetotal', data.total);
		// Amount in the currency of the customer
		var foreign = row.querySelector('td.classfortooltip:last-of-type span[style*="italic"]') || $(row).find('td.classfortooltip span[style*="italic"]').last()[0];
		if (foreign) {
			amount.appendChild(make('span', 'posm-linedetails', foreign.textContent));
		}
		line.appendChild(amount);
		return line;
	}

	// Core forgets the selected line after each change
	function selectLineAgain() {
		var selected = document.querySelector('#poslines tr.posinvoiceline.selected');
		if (selected) {
			lastLine = selected.id;
		} else if (lastLine) {
			var row = document.getElementById(lastLine);
			if (row && row.classList.contains('posinvoiceline')) {
				$(row).trigger('click');
			} else {
				lastLine = '';
			}
		}
		updateHint();
	}

	function step(row, value) {
		if (busy) {
			return;
		}
		var data = row.querySelector('template.posm-data').dataset;
		var quantity = (parseFloat(data.qty) || 0) + value;
		if (String(window.selectedline) !== row.id) {
			$(row).trigger('click');
		}
		setBusy();
		if (quantity <= 0) {
			window.deleteline();
			return;
		}
		// Save with the function of core, as if the quantity was typed on the keypad
		window.editaction = 'qty';
		window.editnumber = String(Math.round(quantity * 1000) / 1000);
		ui.coreEdit('qty');
		updateHint();
	}

	function setBusy() {
		busy = true;
		ui.panel.classList.add('posm-busy');
	}


	/* ---------- Keypad ---------- */

	function hasLine() {
		return !!window.selectedline && !!document.querySelector('#poslines tr.posinvoiceline.selected');
	}

	function updateHint(message) {
		if (!ui.hint) {
			return;
		}
		var label = { qty: ui.labels.qty, p: ui.labels.price, r: ui.labels.reduction }[chosenAction];
		ui.hint.textContent = message || label || T.PosTypeNumber;
		ui.number.textContent = window.editnumber;
		['qty', 'price', 'reduction'].forEach(function (id) {
			var button = document.getElementById(id);
			var chosen = { qty: 'qty', price: 'p', reduction: 'r' }[id] === chosenAction;
			var content = chosen ? 'OK' : ui.labels[id];
			if (button && button.textContent !== content) {
				button.textContent = content;
			}
			$(button).toggleClass('clicked', chosen);
		});
	}

	function wrapKeypad() {
		ui.labels = {};
		['qty', 'price', 'reduction'].forEach(function (id) {
			ui.labels[id] = $.trim($('#' + id).text());
		});
		ui.coreEdit = window.Edit;
		wrap('Edit', function (original, args) {
			var key = args[0];
			if (busy) {
				return;
			}
			if (key !== 'c' && !hasLine()) {
				window.editnumber = '';
				chosenAction = '';
				updateHint(T.PosSelectLine);
				return;
			}
			if (key === 'qty' || key === 'p' || key === 'r') {
				if (window.editnumber !== '') {
					// A number is typed: one tap saves it, whatever the button
					window.editaction = key;
					chosenAction = '';
					setBusy();
				} else {
					chosenAction = key;
				}
			} else if (key === 'c') {
				chosenAction = '';
				setBusy();
			} else if (key === '.' && String(window.editnumber).indexOf('.') >= 0) {
				return;
			}
			original.apply(this, args);
			updateHint();
		});
		wrap('deleteline', function (original, args) {
			if (!hasLine()) {
				updateHint(T.PosSelectLine);
				return;
			}
			window.editnumber = '';
			chosenAction = '';
			original.apply(this, args);
		});
	}


	/* ---------- Open sales ---------- */

	function decorateSales() {
		var cart = document.getElementById('shoppingcart');
		var links = $.makeArray($(cart).children('a'));
		if (!links.length) {
			return;
		}
		var number = 0;
		var known = false;
		var selected = false;
		links.forEach(function (link) {
			var span = link.querySelector('.basketselected, .basketnotselected');
			if (span) {
				number++;
				var saleplace = (/place='([^']*)'/.exec(link.getAttribute('onclick') || '') || [])[1];
				known = known || String(saleplace) === String(window.place);
				if (span.classList.contains('basketselected')) {
					selected = true;
					link.classList.add('posm-active');
					link.setAttribute('aria-current', 'true');
				}
				link.classList.add('posm-tab');
				if (span.textContent !== text('PosSaleNumber', number)) {
					span.textContent = text('PosSaleNumber', number);
				}
			} else if (!link.classList.contains('posm-new')) {
				link.classList.add('posm-tab', 'posm-new');
				link.title = T.StartAParallelSale;
				link.setAttribute('aria-label', T.StartAParallelSale);
				link.textContent = '';
				link.appendChild(icon(ICONS.plus));
			}
			link.setAttribute('role', 'button');
			link.tabIndex = 0;
		});

		// A new sale is saved with its first product. Until then, show where that product will go.
		var pending = cart.querySelector('.posm-pending');
		if (!selected && !known) {
			if (!pending) {
				pending = make('span', 'posm-tab posm-active posm-pending', text('PosSaleNumber', number + 1));
				cart.insertBefore(pending, cart.querySelector('.posm-new'));
			}
		} else if (pending) {
			pending.remove();
		}
	}


	/* ---------- Layout ---------- */

	function buildHeader() {
		var left = document.getElementById('topnav-left');
		if (!left) {
			return;
		}
		var home = document.querySelector('.topnav a[target="backoffice"]');
		if (home) {
			home.classList.add('posm-home');
			home.setAttribute('aria-label', T.Home);
			home.title = T.Home;
			home.insertBefore(icon(ICONS.home), home.firstChild);
			left.insertBefore(home, left.firstChild);
		}

		var terminal = document.querySelector('.topnav-terminalhour');
		if (terminal) {
			var box = terminal.parentNode;
			box.classList.add('posm-terminal');
			terminal.setAttribute('role', 'button');
			terminal.tabIndex = 0;
			var under = make('div', 'posm-under');
			var warehouse = document.getElementById('infowarehouse');
			var date = terminal.querySelectorAll('span.hideonsmartphone')[1];
			if (warehouse) {
				under.appendChild(warehouse);
			}
			if (date) {
				date.textContent = date.textContent.replace(/^\s*-\s*/, '');
				date.className = 'posm-date';
				under.appendChild(date);
			}
			box.insertBefore(under, terminal.nextSibling);
		}

		var tools = document.querySelector('.login_block_other.takepos');
		var history = document.querySelector('.div3 .actionbutton[onclick^="History("]');
		if (tools) {
			if (history) {
				history.classList.add('posm-history');
				history.insertBefore(icon(ICONS.history), history.firstChild);
				tools.insertBefore(history, tools.firstChild);
			}
			$(tools).find('a[onclick^="ClearSearch"]').addClass('posm-hidden');
			$(tools).find('a[onclick^="FullScreen"]').each(function () {
				this.setAttribute('role', 'button');
				this.tabIndex = 0;
				this.setAttribute('aria-label', this.title);
				this.appendChild(icon(ICONS.expand));
			});
		}

		var user = document.querySelector('#topmenu-login-dropdown .login-dropdown-a');
		if (user) {
			var login = $.trim($(user).find('.atoploginusername').text());
			if (login && !user.querySelector('img.userphoto')) {
				user.insertBefore(make('span', 'posm-avatar', login.charAt(0).toUpperCase()), user.firstChild);
				$(user).find('.userphoto').addClass('posm-hidden');
			}
		}
	}

	function buildProducts(container) {
		var part = make('div', 'posm-products');
		var toolbar = make('div', 'posm-toolbar');
		var categories = document.querySelector('.div4');
		var grid = document.querySelector('.div5');

		// Core loads a category from the "rowid" of an element #catdiv<position>. Same for "All products".
		var all = make('button', 'posm-all', T.PosAllProducts);
		all.id = 'catdiv' + ALL;
		$(all).data('rowid', ALL);
		all.addEventListener('click', function () {
			window.LoadProducts(ALL);
		});
		var current = make('span', 'posm-hidden');
		current.id = 'catdiv' + CURRENT;

		var field = make('div', 'posm-search');
		field.appendChild(icon(ICONS.search));
		search.placeholder = T.PosSearch;
		search.setAttribute('aria-label', T.PosSearch);
		search.setAttribute('autocomplete', 'off');
		field.appendChild(search);
		ui.clear = make('button', 'posm-clear', T.PosClear);
		ui.clear.hidden = true;
		ui.clear.addEventListener('click', function () {
			var open = searchMode;
			window.ClearSearch(false);
			if (!open) {
				resetSearch();
			}
			search.focus();
		});
		field.appendChild(ui.clear);

		ui.count = make('span', 'posm-count');
		ui.count.setAttribute('aria-live', 'polite');
		ui.previous = make('button', 'posm-page');
		ui.previous.setAttribute('aria-label', T.Previous);
		ui.previous.appendChild(icon(ICONS.left));
		ui.previous.addEventListener('click', function () {
			changePage('less');
		});
		ui.next = make('button', 'posm-page');
		ui.next.setAttribute('aria-label', T.Next);
		ui.next.appendChild(icon(ICONS.right));
		ui.next.addEventListener('click', function () {
			changePage('more');
		});

		var choices = make('div', 'posm-categories');
		choices.appendChild(all);
		choices.appendChild(categories);
		[choices, field, ui.count, ui.previous, ui.next, current].forEach(function (element) {
			toolbar.appendChild(element);
		});
		part.appendChild(toolbar);
		part.appendChild(grid);
		container.appendChild(part);

		ui.tiles = $.makeArray($(grid).children('.wrapper2')).filter(function (tile) {
			var arrow = isArrow(tile);
			tile.classList.toggle('posm-hidden', arrow);
			return !arrow;
		});
		pageSize = ui.tiles.length;
		ui.tiles.forEach(prepareTile);
	}

	function buildActions() {
		var box = make('div', 'posm-actions');
		var others = [];
		var place = { reduction: null, fresh: null };
		$('.div3 .actionbutton').each(function () {
			var action = this.getAttribute('onclick') || '';
			if (this.id === 'actionnext' || this.id === 'actionprevious') {
				return;
			}
			if (/^action(1[2-9]|[2-9]\d)$/.test(this.id) && this.style.display === 'none') {
				this.style.display = '';	// Second page of actions of core
			}
			if (window.getComputedStyle(this).display === 'none') {
				return;	// Hidden on purpose by a module or by the setup
			}
			if (/^CloseBill\(/.test(action)) {
				ui.pay = this;
			} else if (/^Reduction\(/.test(action) && !place.reduction) {
				place.reduction = this;
			} else if (/^(New|MyStoreNewInvoice)\(/.test(action) && !place.fresh) {
				place.fresh = this;
			} else {
				others.push(this);
			}
		});
		[place.reduction, place.fresh].forEach(function (button) {
			if (button) {
				box.appendChild(button);
			}
		});

		if (others.length) {
			var more = make('div', 'posm-more');
			var open = make('button', 'posm-moreopen');
			var menu = make('div', 'posm-menu');
			open.appendChild(icon(ICONS.more));
			open.setAttribute('aria-label', T.More);
			open.title = T.More;
			open.setAttribute('aria-expanded', 'false');
			menu.hidden = true;
			others.forEach(function (button) {
				menu.appendChild(button);
			});
			var toggle = function (show) {
				menu.hidden = !show;
				open.setAttribute('aria-expanded', show ? 'true' : 'false');
			};
			open.addEventListener('click', function (event) {
				event.stopPropagation();
				toggle(menu.hidden);
			});
			// Capture phase: the user menu of core stops the event
			document.addEventListener('click', function (event) {
				if (!open.contains(event.target)) {
					toggle(false);
				}
			}, true);
			document.addEventListener('keydown', function (event) {
				if (event.key === 'Escape') {
					toggle(false);
				}
			});
			more.appendChild(open);
			more.appendChild(menu);
			box.appendChild(more);
		}
		return box;
	}

	function buildSale(container) {
		var panel = make('div', 'posm-panel');
		ui.panel = panel;

		var top = make('div', 'posm-saletop');
		['shoppingcart', 'moreinfo', 'customerandsales'].forEach(function (id) {
			var element = document.getElementById(id);
			if (element) {
				top.appendChild(element);
			}
		});
		panel.appendChild(top);
		panel.appendChild(document.getElementById('poslines'));

		var bottom = make('div', 'posm-bottom');
		var display = make('div', 'posm-display');
		ui.hint = make('span', 'posm-hint', T.PosTypeNumber);
		ui.number = make('span', 'posm-number');
		ui.number.setAttribute('aria-live', 'polite');
		display.appendChild(ui.hint);
		display.appendChild(ui.number);
		bottom.appendChild(display);
		var remove = document.getElementById('delete');
		remove.setAttribute('aria-label', T.DeleteLine);
		remove.title = T.DeleteLine;
		remove.appendChild(icon(ICONS.trash));
		bottom.appendChild(document.querySelector('.div2'));

		bottom.appendChild(buildActions());
		ui.payCount = make('span', 'posm-paycount');
		ui.payTotal = make('span', 'posm-paytotal');
		if (ui.pay) {
			var label = make('span', 'posm-paylabel');
			label.appendChild(ui.pay.querySelector('.trunc') || make('span'));
			label.appendChild(ui.payCount);
			ui.pay.appendChild(label);
			ui.pay.appendChild(ui.payTotal);
			ui.pay.classList.add('posm-pay');
			ui.pay.disabled = true;
			bottom.appendChild(ui.pay);
		}
		panel.appendChild(bottom);
		container.appendChild(panel);
	}

	// The payment window has its own frame, see pos.css
	function wrapColorbox() {
		var original = $.colorbox;
		if (!original) {
			return;
		}
		$.colorbox = $.extend(function (options) {
			if (options && /^pay\.php\?/.test(options.href || '')) {
				options = $.extend({}, options, { className: 'posm-paybox', closeButton: false, title: false, opacity: 1 });
			}
			return original.apply(this, arguments.length ? [options].concat($.makeArray(arguments).slice(1)) : arguments);
		}, original);
		$(document).on('cbox_closed', function () {
			window.setFocusOnSearchField();
		});
	}

	function listen() {
		var lines = document.getElementById('poslines');
		// Before the handlers of core on the line
		lines.addEventListener('click', function (event) {
			var button = event.target.closest('.posm-step');
			var row = event.target.closest('tr.posinvoiceline');
			if (button) {
				event.preventDefault();
				event.stopPropagation();
				step(row, parseInt(button.getAttribute('data-step'), 10));
			} else if (row) {
				lastLine = row.id;
				setTimeout(updateHint, 0);
			}
		}, true);

		new MutationObserver(decorateLines).observe(lines, { childList: true });
		new MutationObserver(decorateSales).observe(document.getElementById('shoppingcart'), { childList: true });

		// Tiles, lines and tabs are not buttons in core
		document.addEventListener('keydown', function (event) {
			if ((event.key === 'Enter' || event.key === ' ') && event.target.matches
				&& event.target.matches('.div5 .wrapper2, .div4 .wrapper, tr.posinvoiceline, a[role="button"]')) {
				event.preventDefault();
				event.target.click();
			}
		});
	}

	// Runs before the "ready" functions of core, which load the first category and the sale
	$(function () {
		var container = document.querySelector('.bodytakepos > .container');
		search = document.getElementById('search');
		if (!container || !search || !document.getElementById('poslines') || !document.getElementById('shoppingcart') || !document.querySelector('.div5')) {
			root.classList.remove('posm');	// Unknown setup (for example without header): keep the look of core
			window.listDesignPos = false;
			return;
		}
		buildHeader();
		buildProducts(container);
		buildSale(container);
		interceptImages();
		watchRequests();
		wrapGrid();
		wrapKeypad();
		wrapColorbox();
		listen();
		decorateLines();
		container.classList.add('posm-ready');
	});
})();
