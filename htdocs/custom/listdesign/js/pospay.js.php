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
 * \file		htdocs/custom/listdesign/js/pospay.js.php
 * \ingroup		listdesign
 * \brief		New look of the TakePOS payment window. PHP is only used for the labels and the number format.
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

$langs->loadLangs(array('main', 'bills', 'cashdesk', 'listdesign@listdesign'));

top_httphead('text/javascript; charset=UTF-8');
// Same cache as the javascript files of core. No cache on a development installation.
header('Cache-Control: '.(empty($dolibarr_main_prod) ? 'no-cache' : 'max-age=10800, public, must-revalidate'));

$texts = array();
foreach (array('Payment', 'TotalTTC', 'AlreadyPaid', 'Received', 'PosBackToSale', 'PosExactAmount', 'PosRemaining', 'PosChange', 'PosRefund', 'PosCompleteSale', 'PosAddPartPayment', 'PosClear') as $key) {
	$texts[$key] = $langs->transnoentitiesnoconv($key);
}

// Same number format as price()
$decimalsep = $langs->transnoentitiesnoconv('SeparatorDecimal');
$thousandsep = $langs->transnoentitiesnoconv('SeparatorThousand');
$format = array(
	'dec' => $decimalsep == 'SeparatorDecimal' ? ',' : $decimalsep,
	'thousand' => $thousandsep == 'None' ? '' : (in_array($thousandsep, array('Space', 'SeparatorThousand')) ? ' ' : $thousandsep),
	'decimals' => getDolGlobalInt('MAIN_MAX_DECIMALS_TOT', 2),
);
?>
/*
 * Works on takepos/pay.php only.
 * Core saves the payment as soon as a method is tapped. Here a tap only selects the method, and the main button
 * calls the same core function Validate(). The amount still goes through addreceived(), which fills #change1 and #change2.
 */
(function () {
	'use strict';

	if (!/\/takepos\/pay\.php$/.test(window.location.pathname) || !window.jQuery) {
		return;
	}

	var $ = window.jQuery;
	var T = <?php echo json_encode($texts, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE); ?>;
	var FORMAT = <?php echo json_encode($format, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE); ?>;
	var CASH = 'LIQ';
	var QUICK = [500, 1000, 2000, 5000];

	var data;				// Amounts of the sale, printed by the hook of the module
	var currency = { before: '', after: '' };
	var typed = '';			// Received amount, as typed
	var replace = false;	// The amount was filled in: the next digit starts a new one
	var code = '';			// Selected method
	var saving = false;
	var ui = {};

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

	function round(amount) {
		var factor = Math.pow(10, FORMAT.decimals);
		return Math.round((amount + Number.EPSILON) * factor) / factor;
	}

	function number(amount, decimals) {
		var parts = Math.abs(amount).toFixed(decimals).split('.');
		return (amount < 0 ? '-' : '') + parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, FORMAT.thousand) + (parts[1] ? FORMAT.dec + parts[1] : '');
	}

	function money(amount) {
		return currency.before + number(amount, FORMAT.decimals) + currency.after;
	}

	// Position and symbol of the currency, as core printed them in the total
	function readCurrency(text) {
		var match = /^([^\d\-]*)-?\s*\d(?:[\d.,\s'\u00a0\u202f]*\d)?(.*)$/.exec($.trim(text));
		if (match) {
			currency.before = match[1];
			currency.after = match[2];
		}
	}

	function received() {
		return round(parseFloat(typed) || 0);
	}

	// All amounts go through the functions of core. reset() first, because addreceived() adds to what is there.
	function setAmount(value) {
		typed = value;
		window.reset();
		if (received() > 0) {
			window.addreceived(received());
		}
		update();
	}

	function isRefund() {
		return data.total < 0;
	}

	// Core closes the sale as fully paid when the amount is zero. This is only right when nothing can be typed:
	// a credit note (core pays back all of it) and a sale with a total of zero.
	function zeroAllowed() {
		return (isRefund() && data.remain < 0) || (data.total === 0 && data.draft && data.lines > 0);
	}

	function update() {
		var amount = received();
		var rest = round(data.remain - amount);
		var isChange = !isRefund() && rest <= 0;

		ui.received.textContent = money(amount);
		ui.result.classList.toggle('posm-ischange', isChange);
		ui.resultLabel.textContent = isRefund() ? T.PosRefund : (isChange ? T.PosChange : T.PosRemaining);
		ui.resultAmount.textContent = money(isRefund() ? Math.abs(data.remain) : Math.abs(rest));

		ui.main.textContent = isRefund() || isChange ? T.PosCompleteSale : T.PosAddPartPayment;
		ui.main.disabled = saving || !code || !(zeroAllowed() || (amount > 0 && data.remain > 0));
	}

	function select(button) {
		code = button.getAttribute('data-posm-code');
		$(ui.methods).find('button').each(function () {
			this.classList.toggle('posm-active', this === button);
			this.setAttribute('aria-pressed', this === button ? 'true' : 'false');
		});
		if (code !== CASH && data.remain > 0) {
			setAmount(String(data.remain));
			replace = true;
		} else {
			update();
		}
	}

	function type(key) {
		if (saving || ui.locked) {
			return;
		}
		var value = replace ? '' : typed;
		if (key === '.') {
			if (value.indexOf('.') >= 0) {
				return;
			}
			value = (value || '0') + '.';
		} else {
			value += key;
			var decimals = value.split('.')[1];
			if ((decimals && decimals.length > FORMAT.decimals) || value.split('.')[0].length > 9) {
				return;
			}
			value = value.replace(/^0+(?=\d)/, '');
		}
		replace = false;
		setAmount(value);
	}

	function fill(amount) {
		if (saving || ui.locked) {
			return;
		}
		setAmount(String(round(amount)));
		replace = true;
	}

	function complete() {
		if (saving || ui.main.disabled) {
			return;
		}
		saving = true;	// Stays true: core closes or reloads the window when the payment is saved
		update();
		window.Validate(code);
	}

	function row(className, label, amount) {
		var element = make('div', 'posm-row ' + className);
		element.appendChild(make('span', '', label));
		var value = make('span', 'posm-amount');
		if (typeof amount === 'string') {
			value.textContent = amount;
		} else {
			value.appendChild(amount);
		}
		element.appendChild(value);
		ui.left.appendChild(element);
		return value;
	}

	function buildLeft(totals, buttons) {
		ui.left = make('div', 'posm-left');
		var head = make('div', 'posm-head');
		head.appendChild(make('h1', '', T.Payment));
		var back = make('button', 'posm-button posm-back', T.PosBackToSale);
		back.addEventListener('click', function () {
			if (!saving) {
				window.parent.$.colorbox.close();
			}
		});
		head.appendChild(back);
		ui.left.appendChild(head);

		ui.methods = make('div', 'posm-methods');
		var extras = make('div', 'posm-extras');
		$.makeArray(buttons.children).forEach(function (element) {
			var action = element.getAttribute('onclick') || '';
			var method = /^Validate\('([^']+)'\)/.exec(action);
			if (method) {
				element.setAttribute('data-posm-code', method[1]);
				ui.methods.appendChild(element);
			} else if (!/^(addreceived\(|reset\(\)|parent\.\$\.colorbox\.close\(\))/.test(action) && !/^(SCRIPT|STYLE)$/.test(element.tagName)) {
				// Stripe terminal, SumUp, buttons and content of other modules: they keep their own action
				extras.appendChild(element);
			}
		});
		// Runs before the "onclick" of core, and stops it
		ui.methods.addEventListener('click', function (event) {
			var button = event.target.closest('button');
			event.preventDefault();
			event.stopPropagation();
			if (button && !saving) {
				select(button);
			}
		}, true);
		ui.left.appendChild(ui.methods);
		ui.left.appendChild(extras);

		var account = make('div', 'posm-account');
		$(totals).find('#selectaccountid').closest('.paymentbordline').appendTo(account);
		ui.left.appendChild(account);

		row('posm-total', T.TotalTTC, document.getElementById('totaldisplay'));
		var paid = round(data.total - data.remain);
		if (paid !== 0) {
			row('posm-paid', T.AlreadyPaid, money(paid));
		}
		ui.received = row('posm-received', T.Received, '');

		ui.result = make('div', 'posm-result');
		ui.result.setAttribute('aria-live', 'polite');
		ui.resultLabel = make('div', 'posm-resultlabel');
		ui.resultAmount = make('div', 'posm-resultamount');
		ui.result.appendChild(ui.resultLabel);
		ui.result.appendChild(ui.resultAmount);
		ui.left.appendChild(ui.result);

		ui.main = make('button', 'posm-main');
		ui.main.addEventListener('click', complete);
		ui.left.appendChild(ui.main);
	}

	function buildRight() {
		var right = make('div', 'posm-right');
		var add = function (parent, className, label, action) {
			var button = make('button', className, label);
			button.disabled = ui.locked;
			button.addEventListener('click', action);
			parent.appendChild(button);
		};

		add(right, 'posm-button posm-exact', T.PosExactAmount, function () {
			fill(data.remain);
		});
		var quick = make('div', 'posm-quick');
		QUICK.forEach(function (amount) {
			add(quick, 'posm-button', '+ ' + number(amount, 0), function () {
				fill(received() + amount);
			});
		});
		right.appendChild(quick);
		var keys = make('div', 'posm-keys');
		['7', '8', '9', '4', '5', '6', '1', '2', '3', '0', '00', '.'].forEach(function (key) {
			add(keys, '', key, function () {
				type(key);
			});
		});
		right.appendChild(keys);
		add(right, 'posm-button posm-clearamount', T.PosClear, function () {
			if (!saving) {
				replace = false;
				setAmount('');
			}
		});
		return right;
	}

	$(function () {
		var source = document.getElementById('posm-pay-data');
		var total = document.getElementById('totaldisplay');
		var buttons = $('button[onclick^="addreceived("]').first().parent()[0];
		if (!source || !total || !buttons || typeof window.Validate !== 'function') {
			return;	// Keep the look of core
		}
		data = JSON.parse(source.textContent);
		var totals = $(total).closest('.paymentbordline').parent()[0];
		readCurrency(total.firstChild ? total.firstChild.textContent : '');
		ui.locked = data.remain <= 0;	// Nothing to type

		var layout = make('div', 'posm-window');
		buildLeft(totals, buttons);
		layout.appendChild(ui.left);
		layout.appendChild(buildRight());
		totals.classList.add('posm-core');
		buttons.classList.add('posm-core');
		document.body.insertBefore(layout, document.body.firstChild);
		document.body.classList.add('posm-pay');

		update();
		var methods = $.makeArray($(ui.methods).find('button'));
		var first = methods.filter(function (button) {
			return button.getAttribute('data-posm-code') === CASH;
		})[0] || methods[0];
		if (first) {
			select(first);
		}

		document.addEventListener('keydown', function (event) {
			if (event.ctrlKey || event.altKey || event.metaKey || /^(INPUT|SELECT|TEXTAREA)$/.test(event.target.tagName)) {
				return;
			}
			if (/^\d$/.test(event.key)) {
				type(event.key);
			} else if (event.key === '.' || event.key === ',') {
				type('.');
			} else if (event.key === 'Backspace' && !saving && !ui.locked) {
				replace = false;
				setAmount(typed.slice(0, -1));
			}
		});
	});
})();
