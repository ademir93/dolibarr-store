/* Copyright (C) 2026		MyStore
 *
 * Popup of the product list: stock of each variant in each warehouse.
 */
jQuery(function ($) {
	'use strict';

	$(document).on('click', 'a.fastproduct-stock-button', function (event) {
		// Keep "open in a new tab" working: the link goes to the stock page of the product
		if (event.ctrlKey || event.metaKey || event.shiftKey) {
			return;
		}
		event.preventDefault();

		var button = $(this);
		if (button.data('loading')) {
			return;
		}
		button.data('loading', true);

		$.ajax({ url: button.data('popup-url'), dataType: 'html', cache: false }).done(function (html) {
			var content = $('<div>').append($.parseHTML(html)).children('.fastproduct-stock');
			if (!content.length) {
				// Not the popup content, for example the login page after the session expired
				window.location.reload();
				return;
			}
			content.dialog({
				title: content.data('title'),
				modal: true,
				width: Math.min(800, $(window).width() - 20),
				maxHeight: $(window).height() - 40,
				close: function () {
					$(this).dialog('destroy').remove();
				}
			});
		}).fail(function () {
			$.jnotify(button.data('error'), 'error', true);
		}).always(function () {
			button.data('loading', false);
		});
	});

	// Sort by the clicked column. The first click on a quantity shows the highest first.
	$(document).on('click', '.fastproduct-stock a.fastproduct-sort', function (event) {
		event.preventDefault();

		var th = $(this).closest('th');
		var column = th.index();
		var direction = th.data('direction') ? -th.data('direction') : (column === 0 ? 1 : -1);
		th.siblings().removeData('direction');
		th.data('direction', direction);

		var tbody = th.closest('table').children('tbody');
		var value = function (row) {
			return parseFloat($(row).children().eq(column).attr('data-value')) || 0;
		};
		tbody.append(tbody.children('tr').get().sort(function (a, b) {
			return direction * (value(a) - value(b));
		}));
	});
});
