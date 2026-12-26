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
 * \file    htdocs/custom/aichat/log.php
 * \ingroup aichat
 * \brief   What the AI read, and the changes it proposed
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

$langs->loadLangs(array('aichat@aichat', 'users'));

if (!isModEnabled('aichat') || !aichatIsAdmin($user) || !$user->hasRight('aichat', 'log')) {
	accessforbidden();
}

$mode = GETPOST('mode', 'aZ09') == 'tools' ? 'tools' : 'changes';
$page = max(0, GETPOSTINT('page'));
$limit = $conf->liste_limit;

if ($mode == 'tools') {
	$sql = "SELECT l.date_creation, l.fk_conversation, u.login, l.tool as code, l.params as details, l.success, l.error as result FROM ".$db->prefix()."aichat_toollog as l";
} else {
	$sql = "SELECT l.date_creation, l.fk_conversation, u.login, l.code, l.summary as details, l.status, l.date_decision, l.result FROM ".$db->prefix()."aichat_action as l";
}
$sql .= " LEFT JOIN ".$db->prefix()."user as u ON u.rowid = l.fk_user";
$sql .= " WHERE l.entity = ".((int) $conf->entity)." ORDER BY l.rowid DESC".$db->plimit($limit + 1, $page * $limit);
$resql = $db->query($sql);
if (!$resql) {
	dol_print_error($db);
	exit;
}


/*
 * View
 */

llxHeader('', $langs->trans('AiChatLog'), '', '', 0, 0, '', '', '', 'mod-aichat page-log');

$head = array(
	array($_SERVER["PHP_SELF"].'?mode=changes', $langs->trans('AiChatLogChanges'), 'changes'),
	array($_SERVER["PHP_SELF"].'?mode=tools', $langs->trans('AiChatLogTools'), 'tools'),
);
print dol_get_fiche_head($head, $mode, $langs->trans('AiChatLog'), -1, 'list');

$num = $db->num_rows($resql);
print_barre_liste('', $page, $_SERVER["PHP_SELF"], '&mode='.$mode, '', '', '', $num, '', '', 0, '', '', $limit);

print '<div class="div-table-responsive">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
foreach (array('Date', 'User', 'AiChatConversation', 'Action', 'Details', 'Status', 'Result') as $key) {
	print '<td>'.$langs->trans($key).'</td>';
}
print '</tr>';

$i = 0;
while ($i < min($num, $limit) && ($obj = $db->fetch_object($resql))) {
	$i++;
	if ($mode == 'tools') {
		$details = $obj->details;
		$status = $langs->trans($obj->success ? 'AiChatDone' : 'AiChatFailed');
	} else {
		$parts = array();
		$summary = json_decode($obj->details, true);
		foreach ($summary['lines'] as $line) {
			$parts[] = $line['label'].': '.($line['old'] !== '' ? $line['old'].' → ' : '').$line['new'];
		}
		$details = implode("\n", $parts);
		$statuses = array('proposed' => 'AiChatWaiting', 'running' => 'AiChatRunning', 'done' => 'AiChatDone', 'failed' => 'AiChatFailed', 'rejected' => 'AiChatRejected');
		$status = $langs->trans($statuses[$obj->status]);
		if ($obj->date_decision) {
			$status .= '<br><span class="opacitymedium">'.dol_print_date($db->jdate($obj->date_decision), 'dayhour', 'tzuserrel').'</span>';
		}
	}
	print '<tr class="oddeven">';
	print '<td class="nowraponall">'.dol_print_date($db->jdate($obj->date_creation), 'dayhoursec', 'tzuserrel').'</td>';
	print '<td>'.dol_escape_htmltag((string) $obj->login).'</td>';
	print '<td>'.((int) $obj->fk_conversation).'</td>';
	print '<td>'.dol_escape_htmltag($obj->code).'</td>';
	print '<td class="wordbreak">'.nl2br(dol_escape_htmltag(dol_trunc((string) $details, 1000), 0, 1), false).'</td>';
	print '<td>'.$status.'</td>';
	print '<td class="wordbreak">'.dol_escape_htmltag((string) $obj->result).'</td>';
	print '</tr>';
}
if (!$num) {
	print '<tr class="oddeven"><td colspan="7"><span class="opacitymedium">'.$langs->trans('NoRecordFound').'</span></td></tr>';
}
print '</table></div>';

print dol_get_fiche_end();

llxFooter();
$db->close();
