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
 * \file    htdocs/custom/aichat/index.php
 * \ingroup aichat
 * \brief   Chat page
 */

// Load Dolibarr environment
$res = 0;
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include str_replace("..", "", $_SERVER["CONTEXT_DOCUMENT_ROOT"])."/main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

dol_include_once('/aichat/lib/aichat.lib.php');

$langs->loadLangs(array('aichat@aichat'));

if (!isModEnabled('aichat') || !aichatCanUse($user)) {
	accessforbidden();
}

if (empty($_SESSION['aichat_token'])) {
	$_SESSION['aichat_token'] = bin2hex(random_bytes(20));
}


/*
 * View
 */

llxHeader('', $langs->trans('AiChat'), '', '', 0, 0, array('/aichat/js/aichat.js'), array('/aichat/css/aichat.css'), '', 'mod-aichat page-index');

$texts = array();
foreach (array('Confirm', 'Reject', 'Waiting', 'Done', 'Failed', 'Rejected', 'Expired', 'Thinking', 'Reading', 'DownloadCsv', 'NetworkError', 'DeleteQuestion', 'Delete', 'DefaultModel') as $key) {
	$texts[$key] = $langs->transnoentitiesnoconv('AiChat'.$key);
}

// The people who use the chat write Serbian, also when their Dolibarr is in another language.
$chatlangs = new Translate('', $conf);
$chatlangs->setDefaultLang(getDolGlobalString('AICHAT_LANG', 'sr_RS'));
$chatlangs->load('aichat@aichat');

print '<div id="aichat" data-url="'.dol_escape_htmltag(dol_buildpath('/aichat/ajax/chat.php', 1)).'" data-token="'.dol_escape_htmltag($_SESSION['aichat_token']).'" data-texts="'.dol_escape_htmltag(json_encode($texts)).'">';

print '<aside class="aichat-side">';
print '<button type="button" class="button aichat-new">'.dol_escape_htmltag($langs->trans('AiChatNew')).'</button>';
print '<ul class="aichat-list"></ul>';
print '</aside>';

print '<section class="aichat-main">';
print '<div class="aichat-messages" role="log" aria-live="polite">';
print '<div class="aichat-welcome">';
print '<h2>'.dol_escape_htmltag($chatlangs->trans('AiChatWelcome')).'</h2>';
print '<p class="opacitymedium">'.dol_escape_htmltag($chatlangs->trans('AiChatWelcomeHelp')).'</p>';
foreach (array('AiChatExample1', 'AiChatExample2', 'AiChatExample3', 'AiChatExample4', 'AiChatExample5') as $key) {
	print '<button type="button" class="aichat-example">'.dol_escape_htmltag($chatlangs->trans($key)).'</button>';
}
print '</div>';
print '</div>';
print '<form class="aichat-form">';
print '<label class="aichat-model" hidden>'.dol_escape_htmltag($langs->trans('AiChatModel')).' <select name="model" class="nosearch"></select></label>';
print '<textarea name="message" rows="2" maxlength="20000" aria-label="'.dol_escape_htmltag($chatlangs->trans('AiChatPlaceholder')).'" placeholder="'.dol_escape_htmltag($chatlangs->trans('AiChatPlaceholder')).'"></textarea>';
print '<button type="submit" class="button aichat-send">'.dol_escape_htmltag($langs->trans('AiChatSend')).'</button>';
print '<button type="button" class="button button-cancel aichat-stop" hidden>'.dol_escape_htmltag($langs->trans('AiChatStop')).'</button>';
print '</form>';
print '</section>';

print '</div>';

llxFooter();
$db->close();
