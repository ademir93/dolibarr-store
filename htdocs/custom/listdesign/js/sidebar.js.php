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
 * \file		htdocs/custom/listdesign/js/sidebar.js.php
 * \ingroup		listdesign
 * \brief		New look of the top header and of the left sidebar. PHP is only used for the translated labels.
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

$langs->loadLangs(array('main', 'listdesign@listdesign'));

top_httphead('text/javascript; charset=UTF-8');
// Same cache as the javascript files of core. No cache on a development installation.
header('Cache-Control: '.(empty($dolibarr_main_prod) ? 'no-cache' : 'max-age=10800, public, must-revalidate'));

$texts = array(
	'more' => $langs->transnoentitiesnoconv('NavMore'),
	'hide' => $langs->transnoentitiesnoconv('NavHide'),
	'show' => $langs->transnoentitiesnoconv('NavShow'),
	'search' => $langs->transnoentitiesnoconv('Search'),
	'main' => $langs->transnoentitiesnoconv('NavMain'),
);
?>
/*
 * Visual only. Menu entries are moved, never cloned or recreated, so they keep their links and handlers.
 * All rules of sidebar.css need the "ld-nav" class set here on <html>, so a page keeps the core look
 * when this script does not run, and gets it back when a step fails.
 */
(function () {
	'use strict';

	var texts = <?php echo json_encode($texts, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
	var root = document.documentElement;
	var desktop = window.matchMedia('(min-width: 760px)');

	// Print view, popup and iframe keep the core look
	if (/[?&](optioncss=print|dol_openinpopup=[^&])/.test(window.location.search) || window.self !== window.top) {
		return;
	}

	// Last choice of the user on a wide screen. Open when nothing is saved or localStorage is not available.
	var STORAGE_KEY = 'listdesign.sidebar';
	var saved = null;
	try {
		saved = window.localStorage.getItem(STORAGE_KEY);
	} catch (error) {
		// Blocked by the browser
	}

	// Set before the first paint
	root.classList.add('ld-nav');
	root.classList.toggle('ld-nav-mini', saved === 'hidden');

	// Steps to run, last one first, to get the original page back
	var undo = [];

	function restore(error) {
		while (undo.length) {
			undo.pop()();
		}
		root.classList.remove('ld-nav', 'ld-nav-ready', 'ld-nav-mini', 'ld-nav-animate', 'ld-drawer-open', 'ld-drawer-animate');
		if (error) {
			console.warn('listdesign: original menus restored', error);
		}
	}

	// The version is shown in the tooltip of the help icon. Without help icon it stays visible.
	function moveVersion(header) {
		var version = header.querySelector('.aversion');
		var help = header.querySelector('.login_block_other a.help');
		var versionBox = version && version.closest('.classfortooltip');
		var helpBox = help && help.closest('.classfortooltip');
		if (!versionBox || !helpBox) {
			return;
		}
		var title = helpBox.title;
		helpBox.title = title + '<br>' + versionBox.title;
		versionBox.classList.add('ld-nav-version');
		undo.push(function () {
			helpBox.title = title;
			versionBox.classList.remove('ld-nav-version');
		});
	}

	// Entries that do not fit go into a "More" menu, in the same order
	function buildMore(header) {
		var menu = header.querySelector('ul.tmenu');
		var entries = Array.prototype.filter.call(menu.children, function (entry) {
			return !entry.matches('.menuhider, .tmenuend');
		});

		var more = document.createElement('li');
		more.className = 'ld-more';
		var button = document.createElement('button');
		button.type = 'button';
		button.className = 'ld-more-button';
		button.setAttribute('aria-expanded', 'false');
		button.setAttribute('aria-controls', 'ld-more-list');
		button.textContent = texts.more;
		var arrow = document.createElement('span');
		arrow.className = 'fas fa-chevron-down';
		arrow.style.fontSize = '10px';
		arrow.setAttribute('aria-hidden', 'true');
		button.appendChild(arrow);
		var list = document.createElement('ul');
		list.className = 'ld-more-list';
		list.id = 'ld-more-list';
		more.appendChild(button);
		more.appendChild(list);
		menu.insertBefore(more, entries.length ? entries[entries.length - 1].nextSibling : null);

		function toggle(open) {
			button.setAttribute('aria-expanded', open ? 'true' : 'false');
		}

		function reset() {
			entries.forEach(function (entry) {
				if (entry.parentNode !== menu) {
					menu.insertBefore(entry, more);
				}
			});
			more.classList.remove('ld-more-used');
		}

		function layout() {
			var focused = document.activeElement;
			reset();
			if (desktop.matches) {
				var room = menu.parentNode.getBoundingClientRect().width;
				var right = function (element) {
					return element.getBoundingClientRect().right - menu.getBoundingClientRect().left;
				};
				if (entries.length && right(entries[entries.length - 1]) > room) {
					more.classList.add('ld-more-used');
					for (var i = entries.length - 1; i > 0 && right(more) > room; i--) {
						list.insertBefore(entries[i], list.firstChild);
					}
				}
			}
			if (!list.children.length) {
				toggle(false);
			}
			// Moving an element drops its focus
			if (focused && focused !== document.activeElement && menu.contains(focused)) {
				focused.focus();
			}
		}

		function onDocumentClick(event) {
			if (!more.contains(event.target)) {
				toggle(false);
			}
		}

		button.addEventListener('click', function () {
			toggle(button.getAttribute('aria-expanded') !== 'true');
		});
		more.addEventListener('keydown', function (event) {
			if (event.key === 'Escape' && button.getAttribute('aria-expanded') === 'true') {
				toggle(false);
				button.focus();
			}
		});
		more.addEventListener('focusout', function (event) {
			if (event.relatedTarget && !more.contains(event.relatedTarget)) {
				toggle(false);
			}
		});
		document.addEventListener('click', onDocumentClick);
		refreshMore = layout;
		window.addEventListener('resize', layout);
		window.addEventListener('load', layout);
		window.addEventListener('beforeprint', reset);
		window.addEventListener('afterprint', layout);
		undo.push(function () {
			document.removeEventListener('click', onDocumentClick);
			window.removeEventListener('resize', layout);
			window.removeEventListener('load', layout);
			window.removeEventListener('beforeprint', reset);
			window.removeEventListener('afterprint', layout);
			reset();
			more.remove();
		});
		layout();
	}

	function make(tag, className, parent, before) {
		var node = document.createElement(tag);
		node.className = className;
		if (tag === 'button') {
			node.type = 'button';
		}
		parent.insertBefore(node, before || null);
		undo.push(function () {
			node.remove();
		});
		return node;
	}

	function isMini() {
		return desktop.matches && root.classList.contains('ld-nav-mini');
	}

	// Set by buildToggle, buildMore and buildSidebar
	var refreshToggle = function () {};
	var refreshMore = function () {};
	var refreshSidebar = function () {};

	function setMini(mini) {
		root.classList.add('ld-nav-animate');
		root.classList.toggle('ld-nav-mini', mini);
		refreshToggle();
		refreshSidebar();
	}

	// Phone: the sidebar is a drawer over the page. Closed on every page, nothing is saved.
	function setDrawer(open, animate) {
		var content = document.getElementById('id-right');
		root.classList.toggle('ld-drawer-animate', animate);
		root.classList.toggle('ld-drawer-open', open);
		if (content) {
			// The page behind the drawer cannot take the focus
			content.inert = open;
		}
		refreshToggle();
	}

	function buildToggle(header) {
		var button = make('button', 'ld-nav-toggle', header, header.firstChild);
		var section = header.querySelector('li.tmenusel .mainmenuaspan');
		make('div', 'ld-phone-title', header, button.nextSibling).textContent = section ? section.textContent.trim() : '';
		button.setAttribute('aria-controls', 'id-left');
		button.innerHTML = '<svg width="20" height="20" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">'
			+ '<rect x="1.5" y="3" width="17" height="14" rx="1"/><path d="M7 3v14"/><path class="ld-chevron" d="M14 7.5 11.5 10l2.5 2.5"/></svg>';
		refreshToggle = function () {
			var mini = desktop.matches ? root.classList.contains('ld-nav-mini') : !root.classList.contains('ld-drawer-open');
			button.setAttribute('aria-expanded', mini ? 'false' : 'true');
			button.setAttribute('aria-label', mini ? texts.show : texts.hide);
			button.title = mini ? texts.show : texts.hide;
		};
		refreshToggle();
		button.addEventListener('click', function () {
			if (!desktop.matches) {
				setDrawer(!root.classList.contains('ld-drawer-open'), true);
				return;
			}
			var mini = !root.classList.contains('ld-nav-mini');
			setMini(mini);
			try {
				window.localStorage.setItem(STORAGE_KEY, mini ? 'hidden' : 'open');
			} catch (error) {
				// Not remembered, but the button still works on this page
			}
		});
	}

	// Core does not mark the current page. A link is marked only when its page and parameters match the address.
	function markCurrent(side) {
		var normalize = function (path) {
			return path.replace(/\/$/, '/index.php');
		};
		var here = new URLSearchParams(window.location.search);
		var best = null;
		var bestScore = -Infinity;
		side.querySelectorAll('.blockvmenu a.vmenu, .blockvmenu a.vsmenu').forEach(function (link) {
			if (link.origin !== window.location.origin || normalize(link.pathname) !== normalize(window.location.pathname)) {
				return;
			}
			var score = 0;
			var conflict = false;
			new URLSearchParams(link.search).forEach(function (value, name) {
				if (/^(mainmenu|leftmenu|idmenu|token)$/.test(name) || value === '') {
					return;
				}
				if (here.get(name) === value) {
					score += 10;
				} else if (here.has(name) || name === 'action') {
					conflict = true;
				} else {
					score -= 1;
				}
			});
			// Same address on a title and on its submenu link: the submenu link is more precise
			if (link.classList.contains('vsmenu')) {
				score += 0.5;
			}
			if (!conflict && score > bestScore) {
				best = link;
				bestScore = score;
			}
		});
		if (best) {
			best.classList.add('ld-current');
			best.setAttribute('aria-current', 'page');
			undo.push(function () {
				best.classList.remove('ld-current');
				best.removeAttribute('aria-current');
			});
		}
	}

	// One panel for each first level link. It holds the submenu links in both states of the sidebar.
	function buildPanel(block) {
		var link = block.querySelector('.menu_titre > a.vmenu, .menu_titre > span');
		if (!link) {
			return null;
		}
		var icon = Array.prototype.find.call(link.children, function (child) {
			return child.matches('img, .fa, .fas, .far, .fab');
		});
		if (icon) {
			icon.classList.add('ld-icon');
			undo.push(function () {
				icon.classList.remove('ld-icon');
			});
		} else {
			make('span', 'far fa-circle ld-icon ld-fallback', link, link.firstChild).setAttribute('aria-hidden', 'true');
		}

		var subs = Array.prototype.slice.call(block.querySelectorAll('.menu_contenu'));
		var fly = make('div', 'ld-fly' + (subs.length ? ' ld-fly-sub' : ''), block);
		var panel = document.createElement('div');
		panel.className = 'ld-fly-panel';
		fly.appendChild(panel);
		// Already read by screen readers as the text of the link
		var label = document.createElement('div');
		label.className = 'ld-fly-label';
		label.setAttribute('aria-hidden', 'true');
		label.textContent = link.textContent.trim();
		panel.appendChild(label);
		var end = subs.length ? subs[subs.length - 1].nextSibling : null;
		subs.forEach(function (sub) {
			// Core indents each level with 3 non-breaking spaces
			var first = sub.firstChild;
			var spaces = first && first.nodeType === 3 ? first.nodeValue.replace(/[^\u00a0]/g, '').length : 0;
			sub.style.setProperty('--ld-depth', Math.floor(spaces / 3));
			panel.appendChild(sub);
		});
		undo.push(function () {
			subs.forEach(function (sub) {
				sub.style.removeProperty('--ld-depth');
				block.insertBefore(sub, end);
			});
		});
		return { block: block, link: link, fly: fly, hasSub: subs.length > 0, title: link.getAttribute('title') };
	}

	function buildSidebar(side) {
		var menu = side.querySelector('#id-left > .vmenu');
		var search = menu.querySelector('#blockvmenusearch');
		var firstBlock = menu.querySelector('.blockvmenu');
		var section = document.querySelector('#id-top li.tmenusel .mainmenuaspan');
		var items = Array.prototype.map.call(menu.querySelectorAll('.blockvmenu'), buildPanel).filter(Boolean);
		var opened = null;
		var timer = 0;

		markCurrent(side);
		if (section) {
			make('div', 'ld-nav-title', menu, firstBlock || (search && search.nextSibling)).textContent = section.textContent.trim();
		}

		function close() {
			clearTimeout(timer);
			if (opened) {
				opened.fly.classList.remove('ld-fly-open');
				opened = null;
			}
		}
		function open(item) {
			clearTimeout(timer);
			if (!isMini() || opened === item) {
				return;
			}
			close();
			opened = item;
			item.fly.classList.add('ld-fly-open');
			var top = item.block.getBoundingClientRect().top;
			var limit = window.innerHeight - item.fly.offsetHeight - 8;
			item.fly.style.top = Math.max(8, Math.min(top, limit)) + 'px';
		}

		var touchStart = null;
		items.forEach(function (item) {
			// Not for touch: the browser sends these events around each tap
			item.block.addEventListener('pointerenter', function (event) {
				if (event.pointerType !== 'touch') {
					open(item);
				}
			});
			item.block.addEventListener('pointerleave', function (event) {
				if (event.pointerType !== 'touch') {
					clearTimeout(timer);
					timer = setTimeout(close, 150);
				}
			});
			item.block.addEventListener('focusin', function () {
				open(item);
			});
			item.block.addEventListener('focusout', function (event) {
				if (opened === item && !item.block.contains(event.relatedTarget) && !item.block.matches(':hover')) {
					close();
				}
			});
			// Touch: the first tap opens the panel, the second one follows the link
			item.link.addEventListener('pointerdown', function (event) {
				touchStart = event.pointerType === 'touch' ? { wasOpen: opened === item } : null;
			});
			item.link.addEventListener('click', function (event) {
				if (isMini() && item.hasSub && touchStart && !touchStart.wasOpen) {
					event.preventDefault();
					open(item);
				}
				touchStart = null;
			});
		});

		function onKeydown(event) {
			if (event.key === 'Escape' && opened) {
				var item = opened;
				if (item.fly.contains(document.activeElement)) {
					item.link.focus();
				}
				close();
			}
		}
		function onPointerdown(event) {
			if (opened && !opened.block.contains(event.target)) {
				close();
			}
		}
		var scroller = side.querySelector('#id-left');
		document.addEventListener('keydown', onKeydown);
		document.addEventListener('pointerdown', onPointerdown);
		scroller.addEventListener('scroll', close);

		if (search) {
			var button = make('button', 'ld-search-open', menu, search);
			button.setAttribute('aria-label', texts.search);
			button.title = texts.search;
			var glass = document.createElement('span');
			glass.className = 'fas fa-search';
			glass.setAttribute('aria-hidden', 'true');
			button.appendChild(glass);
			// Opens the sidebar for this page only: the saved choice belongs to the hide/show button
			button.addEventListener('click', function () {
				setMini(false);
				if (typeof window.openGlobalSearchDropDown === 'function' && search.querySelector('.select2-container')) {
					window.openGlobalSearchDropDown();
				} else {
					var field = search.querySelector('input:not([type="hidden"]), a');
					if (field) {
						field.focus();
					}
				}
			});
			// Keyboard shortcut of core (Alt+S) while the sidebar is hidden
			if (window.jQuery) {
				var onOpening = function () {
					if (isMini()) {
						setMini(false);
					} else if (!desktop.matches && !root.classList.contains('ld-drawer-open')) {
						// Without animation, so the list opens under the field
						setDrawer(true, false);
					}
				};
				jQuery(search).on('select2:opening.ldnav', onOpening);
				undo.push(function () {
					jQuery(search).off('select2:opening.ldnav');
				});
			}
		}

		// The panel shows the name, so the browser tooltip would show it twice
		refreshSidebar = function () {
			close();
			items.forEach(function (item) {
				if (item.title === null) {
					return;
				}
				if (isMini()) {
					item.link.removeAttribute('title');
				} else {
					item.link.setAttribute('title', item.title);
				}
			});
		};
		var onResize = function () {
			refreshSidebar();
		};
		desktop.addEventListener('change', onResize);
		undo.push(function () {
			document.removeEventListener('keydown', onKeydown);
			document.removeEventListener('pointerdown', onPointerdown);
			scroller.removeEventListener('scroll', close);
			desktop.removeEventListener('change', onResize);
			root.classList.remove('ld-nav-mini');
			refreshSidebar();
		});
		refreshSidebar();
	}

	// Phone: the main menu and the tools of the header move into the drawer, and back on a wide screen
	function buildDrawer(header, side) {
		var place = make('div', 'ld-main', side.querySelector('#id-left'));
		make('div', 'ld-main-title', place).textContent = texts.main;
		var overlay = make('div', 'ld-overlay', side.parentNode, side);
		var parts = [header.querySelector('.tmenudiv'), header.querySelector('.login_block_other')].filter(Boolean).map(function (node) {
			return { node: node, parent: node.parentNode, next: node.nextSibling };
		});

		function movePart(part, phone) {
			var parent = phone ? place : part.parent;
			if (part.node.parentNode !== parent) {
				parent.insertBefore(part.node, phone ? null : part.next);
			}
		}
		function toHeader() {
			parts.forEach(function (part) {
				movePart(part, false);
			});
		}
		function update() {
			parts.forEach(function (part) {
				movePart(part, !desktop.matches);
			});
			setDrawer(false, false);
			refreshMore();
		}
		function onKeydown(event) {
			// The first Esc closes the list of the search field
			if (event.key === 'Escape' && root.classList.contains('ld-drawer-open') && !document.querySelector('.select2-container--open')) {
				setDrawer(false, true);
				header.querySelector('.ld-nav-toggle').focus();
			}
		}
		function onPageshow(event) {
			// Back button of the browser: the page can come back with its old state
			if (event.persisted) {
				setDrawer(false, false);
			}
		}

		overlay.addEventListener('click', function () {
			setDrawer(false, true);
		});
		desktop.addEventListener('change', update);
		document.addEventListener('keydown', onKeydown, true);
		window.addEventListener('pageshow', onPageshow);
		window.addEventListener('beforeprint', toHeader);
		window.addEventListener('afterprint', update);
		undo.push(function () {
			desktop.removeEventListener('change', update);
			document.removeEventListener('keydown', onKeydown, true);
			window.removeEventListener('pageshow', onPageshow);
			window.removeEventListener('beforeprint', toHeader);
			window.removeEventListener('afterprint', update);
			setDrawer(false, false);
			toHeader();
		});
		update();
	}

	// Run each part as soon as it is complete, so nothing moves after the first paint
	var parsed = false;
	var headerDone = false;
	var sidebarDone = false;

	function find(selector) {
		var node = document.querySelector(selector);
		return node && (node.nextElementSibling || parsed) ? node : null;
	}

	function run() {
		try {
			var header = !headerDone && find('#id-top');
			if (header) {
				headerDone = true;
				moveVersion(header);
				buildToggle(header);
				buildMore(header);
			}
			var side = headerDone && !sidebarDone && find('#id-container > .side-nav');
			if (side) {
				sidebarDone = true;
				buildSidebar(side);
				buildDrawer(document.getElementById('id-top'), side);
				root.classList.add('ld-nav-ready');
			}
		} catch (error) {
			headerDone = sidebarDone = true;
			restore(error);
		}
	}

	var observer = new MutationObserver(function () {
		run();
		if (sidebarDone) {
			observer.disconnect();
		}
	});
	observer.observe(root, { childList: true, subtree: true });
	document.addEventListener('DOMContentLoaded', function () {
		observer.disconnect();
		parsed = true;
		run();
		if (!headerDone) {
			// Login, TakePOS and public pages have no header
			restore();
		} else if (!sidebarDone) {
			// Header without sidebar: nothing to hide
			document.querySelector('.ld-nav-toggle').remove();
			root.classList.add('ld-nav-ready');
			window.dispatchEvent(new Event('resize'));
		}
	});
})();
