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
 * \file    htdocs/custom/aichat/ajax/chat.php
 * \ingroup aichat
 * \brief   Calls of the chat page. Every call is a JSON POST with a CSRF token, and answers JSON
 */

// The Dolibarr token changes each time the user opens another page, which would break a chat left
// open in a tab. This page checks its own token instead, see below.
if (!defined('NOCSRFCHECK')) {
	define('NOCSRFCHECK', '1');
}
if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', '1');
}
if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', '1');
}
if (!defined('NOREQUIREAJAX')) {
	define('NOREQUIREAJAX', '1');
}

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

dol_include_once('/aichat/class/aichatconversation.class.php');
dol_include_once('/aichat/class/aichatactions.class.php');

$langs->loadLangs(array('errors', 'aichat@aichat'));

/**
 * Answer JSON and stop.
 *
 * @param	array<string,mixed>	$data	Answer
 * @param	int					$code	HTTP code
 * @return	never
 */
function aichatAnswer(array $data, $code = 200)
{
	global $db;

	http_response_code($code);
	top_httphead('application/json');
	print json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
	$db->close();
	exit;
}

/**
 * State of a conversation, as the page shows it.
 *
 * @param	AiChatConversation	$conversation	Conversation
 * @param	AiChatActions		$actions		Its proposals
 * @return	array<string,mixed>
 */
function aichatState($conversation, $actions)
{
	global $db;

	$tools = array();
	if ($conversation->run_status != AiChatConversation::RUN_IDLE) {
		$sql = "SELECT tool FROM ".$db->prefix()."aichat_toollog WHERE fk_conversation = ".((int) $conversation->id);
		$sql .= " AND date_creation >= '".$db->idate($conversation->date_run)."' ORDER BY rowid";
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$tools[] = $obj->tool;
		}
	}

	return array(
		'id' => $conversation->id,
		'title' => $conversation->title,
		'model' => $conversation->model,
		'running' => $conversation->run_status != AiChatConversation::RUN_IDLE,
		'tools' => $tools,
		'messages' => $conversation->getMessages(),
		'actions' => $actions->listOfConversation($conversation->id),
	);
}

// The body is JSON because main.inc.php refuses form values that look like code, and a user may well
// write some in a message.
$input = $_SERVER['REQUEST_METHOD'] == 'POST' ? json_decode((string) file_get_contents('php://input'), true) : null;
$input = is_array($input) ? $input : array();
$action = isset($input['action']) && is_string($input['action']) ? $input['action'] : '';
$id = isset($input['id']) && is_int($input['id']) ? $input['id'] : 0;
$token = isset($input['token']) && is_string($input['token']) ? $input['token'] : '';

if (empty($_SESSION['aichat_token']) || !hash_equals($_SESSION['aichat_token'], $token)) {
	aichatAnswer(array('error' => $langs->transnoentitiesnoconv('AiChatSessionExpired')), 403);
}
if (!isModEnabled('aichat') || !aichatCanUse($user)) {
	aichatAnswer(array('error' => $langs->transnoentitiesnoconv('NotEnoughPermissions')), 403);
}

// The rest does not write to the session. Close it now, so that other pages of the user can load while
// this one waits for Hermes.
session_write_close();

$conversation = new AiChatConversation($db);
$actions = new AiChatActions($db, $user);

if ($action == 'list') {
	aichatAnswer(array('conversations' => $conversation->listOfUser($user)));
}

if ($action == 'models') {
	$hermes = new AiChatHermes();
	$models = $hermes->listModels();
	if ($models === false) {
		aichatAnswer(array('error' => $langs->transnoentitiesnoconv('AiChatHermesError', $hermes->error)), 502);
	}
	aichatAnswer($models);
}

if ($action == 'send') {
	$text = isset($input['message']) && is_string($input['message']) ? trim($input['message']) : '';
	if ($text === '' || dol_strlen($text) > AiChatConversation::MESSAGE_MAX_LENGTH) {
		aichatAnswer(array('error' => $langs->transnoentitiesnoconv('AiChatBadMessage', (string) AiChatConversation::MESSAGE_MAX_LENGTH)), 400);
	}
	$model = isset($input['model']) && is_string($input['model']) ? $input['model'] : '';
	if ($model !== '' && !AiChatHermes::isModelId($model)) {
		aichatAnswer(array('error' => $langs->transnoentitiesnoconv('AiChatBadModel')), 400);
	}
	$found = $id > 0 ? $conversation->fetch($id, $user) : $conversation->create($user, $text);
	if (!$found) {
		aichatAnswer(array('error' => $langs->transnoentitiesnoconv('AiChatNotFound')), 404);
	}
	if (!$conversation->send($user, $text, $model)) {
		aichatAnswer(array('error' => $conversation->error), 409);
	}
	aichatAnswer(aichatState($conversation, $actions));
}

if ($action == 'confirm' || $action == 'reject') {
	$message = '';
	$ok = true;
	if ($action == 'confirm') {
		$result = $actions->confirm($id);
		$conversationid = $result['conversation'];
		$ok = $result['ok'];
		$message = $result['message'];
	} else {
		$conversationid = $actions->reject($id);
	}
	if (!$conversationid || !$conversation->fetch($conversationid, $user)) {
		aichatAnswer(array('error' => $langs->transnoentitiesnoconv('AiChatAlreadyDecided')), 409);
	}
	if ($action == 'confirm') {
		$conversation->addMessage('event', ($ok ? $langs->transnoentitiesnoconv('AiChatDone') : $langs->transnoentitiesnoconv('AiChatFailed')).': '.$message);
	} else {
		$conversation->addMessage('event', $langs->transnoentitiesnoconv('AiChatRejected'));
	}
	aichatAnswer(aichatState($conversation, $actions));
}

if (!$conversation->fetch($id, $user)) {
	aichatAnswer(array('error' => $langs->transnoentitiesnoconv('AiChatNotFound')), 404);
}

if ($action == 'load') {
	$conversation->refresh();
	aichatAnswer(aichatState($conversation, $actions));
}

if ($action == 'stop') {
	$conversation->stop();
	aichatAnswer(aichatState($conversation, $actions));
}

if ($action == 'delete') {
	$conversation->stop();
	if (!$conversation->delete()) {
		aichatAnswer(array('error' => $conversation->error), 500);
	}
	aichatAnswer(array('deleted' => $id));
}

aichatAnswer(array('error' => 'Unknown action'), 400);
