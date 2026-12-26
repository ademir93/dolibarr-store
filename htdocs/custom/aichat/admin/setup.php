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
 * \file    htdocs/custom/aichat/admin/setup.php
 * \ingroup aichat
 * \brief   AiChat setup page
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

require_once DOL_DOCUMENT_ROOT."/core/lib/admin.lib.php";
require_once '../lib/aichat.lib.php';
require_once '../class/aichathermes.class.php';

$langs->loadLangs(array("admin", "aichat@aichat"));

if (!$user->admin) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');
$keys = array('AICHAT_HERMES_KEY', 'AICHAT_MCP_KEY');


/*
 * Actions
 */

if ($action == 'update') {
	$error = 0;

	$values = array('AICHAT_INSTRUCTIONS' => trim((string) GETPOST('AICHAT_INSTRUCTIONS', 'nohtml')));
	if (getenv('AICHAT_HERMES_URL') === false) {
		$url = trim((string) GETPOST('AICHAT_HERMES_URL', 'alphanohtml'));
		if ($url !== '' && !preg_match('/^https?:\/\/[^\s]+$/i', $url)) {
			setEventMessages($langs->trans('ErrorBadUrl', $url), null, 'errors');
			$error++;
		}
		$values['AICHAT_HERMES_URL'] = $url;
	}
	foreach ($keys as $key) {
		$value = trim((string) GETPOST($key, 'password'));
		if ($value === '') {
			continue;	// An empty field keeps the saved key
		}
		if (strlen($value) < 32) {
			setEventMessages($langs->trans('AiChatKeyTooShort'), null, 'errors');
			$error++;
		}
		$values[$key] = $value;
	}

	if (!$error) {
		$db->begin();
		foreach ($values as $key => $value) {
			if (dolibarr_set_const($db, $key, $value, 'chaine', 0, '', $conf->entity) < 0) {
				$error++;
			}
		}
		if ($error) {
			$db->rollback();
			setEventMessages($langs->trans('Error'), null, 'errors');
		} else {
			$db->commit();
			setEventMessages($langs->trans('SetupSaved'), null, 'mesgs');
		}
	}
	header("Location: ".$_SERVER["PHP_SELF"]);
	exit;
}

if ($action == 'deletenote') {
	$db->query("DELETE FROM ".$db->prefix()."aichat_note WHERE rowid = ".GETPOSTINT('noteid')." AND entity = ".((int) $conf->entity));
	header("Location: ".$_SERVER["PHP_SELF"]);
	exit;
}

if ($action == 'test') {
	$hermes = new AiChatHermes();
	if ($hermes->test()) {
		setEventMessages($langs->trans('AiChatTestOk'), null, 'mesgs');
	} else {
		setEventMessages($langs->trans('AiChatHermesError', $hermes->error), null, 'errors');
	}
	header("Location: ".$_SERVER["PHP_SELF"]);
	exit;
}


/*
 * View
 */

llxHeader('', $langs->trans('AiChatSetup'), '', '', 0, 0, '', '', '', 'mod-aichat page-admin_setup');

$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans("BackToModuleList").'</a>';
print load_fiche_titre($langs->trans('AiChatSetup'), $linkback, 'title_setup');

print dol_get_fiche_head(aichatAdminPrepareHead(), 'settings', $langs->trans('AiChatSetup'), -1, 'fa-comments');

print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="update">';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td colspan="2">'.$langs->trans('AiChatKnowledge').'</td></tr>';
print '<tr class="oddeven"><td class="titlefield tdtop">'.$langs->trans('AiChatInstructions').'<br><span class="opacitymedium small">'.$langs->trans('AiChatInstructionsHelp').'</span></td>';
print '<td><textarea name="AICHAT_INSTRUCTIONS" rows="12" class="quatrevingtpercent">'.dol_escape_htmltag(getDolGlobalString('AICHAT_INSTRUCTIONS'), 0, 1).'</textarea></td></tr>';

print '<tr class="liste_titre"><td colspan="2">'.$langs->trans('AiChatConnection').'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('AiChatHermesUrl').'</td><td>';
if (getenv('AICHAT_HERMES_URL') !== false) {
	print dol_escape_htmltag(aichatSetting('AICHAT_HERMES_URL')).' <span class="opacitymedium">('.$langs->trans('AiChatSetByServer').')</span>';
} else {
	print '<input type="text" class="minwidth400" name="AICHAT_HERMES_URL" placeholder="http://hermes:8642" value="'.dol_escape_htmltag(getDolGlobalString('AICHAT_HERMES_URL')).'">';
}
print '</td></tr>';
foreach ($keys as $key) {
	print '<tr class="oddeven"><td>'.$langs->trans($key).'<br><span class="opacitymedium small">'.$langs->trans($key.'Help').'</span></td><td>';
	if (getenv($key) !== false && getenv($key) !== '') {
		print '<span class="opacitymedium">'.$langs->trans('AiChatSetByServer').'</span>';
	} else {
		print '<input type="password" class="minwidth400" name="'.$key.'" autocomplete="new-password" placeholder="'.dol_escape_htmltag($langs->trans(getDolGlobalString($key) !== '' ? 'AiChatKeySaved' : 'AiChatKeyMissing')).'">';
	}
	print '</td></tr>';
}
print '</table>';
print '<div class="center"><input type="submit" class="button button-save" value="'.dol_escape_htmltag($langs->trans('Save')).'"></div>';
print '</form>';

print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'" class="center">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="test">';
print '<input type="submit" class="button" value="'.dol_escape_htmltag($langs->trans('AiChatTest')).'">';
print '</form>';

print '<br>'.load_fiche_titre($langs->trans('AiChatNotes'), '', '');
print '<div class="opacitymedium">'.$langs->trans('AiChatNotesHelp').'</div><br>';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans('Date').'</td><td>'.$langs->trans('User').'</td><td>'.$langs->trans('Note').'</td><td></td></tr>';
$sql = "SELECT n.rowid, n.note, n.date_creation, u.login FROM ".$db->prefix()."aichat_note as n LEFT JOIN ".$db->prefix()."user as u ON u.rowid = n.fk_user";
$sql .= " WHERE n.entity = ".((int) $conf->entity)." ORDER BY n.rowid";
$resql = $db->query($sql);
$found = false;
while ($resql && ($obj = $db->fetch_object($resql))) {
	$found = true;
	print '<tr class="oddeven"><td class="nowraponall">'.dol_print_date($db->jdate($obj->date_creation), 'dayhour', 'tzuserrel').'</td>';
	print '<td>'.dol_escape_htmltag((string) $obj->login).'</td><td class="wordbreak">'.dol_escape_htmltag($obj->note).'</td>';
	print '<td class="right"><a href="'.$_SERVER["PHP_SELF"].'?action=deletenote&noteid='.((int) $obj->rowid).'&token='.newToken().'">'.img_delete().'</a></td></tr>';
}
if (!$found) {
	print '<tr class="oddeven"><td colspan="4"><span class="opacitymedium">'.$langs->trans('NoRecordFound').'</span></td></tr>';
}
print '</table>';

print dol_get_fiche_end();

llxFooter();
$db->close();
