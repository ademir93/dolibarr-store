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
 * \file    htdocs/custom/aichat/mcp.php
 * \ingroup aichat
 * \brief   MCP server (streamable HTTP, JSON answers) through which Hermes uses Dolibarr
 *
 * Two secrets are checked. The key in the Authorization header proves that the caller is our Hermes.
 * The chat_token argument, valid only while an answer is being written, tells which user is asking,
 * and every tool runs with the rights of that user.
 */

if (!defined('NOLOGIN')) {
	define('NOLOGIN', '1');
}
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
if (!defined('NOBROWSERNOTIF')) {
	define('NOBROWSERNOTIF', '1');
}
if (!defined('NOSESSION')) {
	define('NOSESSION', '1');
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

dol_include_once('/aichat/class/aichatmcp.class.php');

if (!isModEnabled('aichat')) {
	http_response_code(404);
	exit;
}

$key = aichatSetting('AICHAT_MCP_KEY');
$header = isset($_SERVER['HTTP_AUTHORIZATION']) ? $_SERVER['HTTP_AUTHORIZATION'] : '';
if ($header === '' && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
	$header = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
}
if ($header === '' && function_exists('getallheaders')) {
	$headers = array_change_key_case(getallheaders(), CASE_LOWER);
	$header = isset($headers['authorization']) ? $headers['authorization'] : '';
}
if (strlen($key) < 32 || !hash_equals('Bearer '.$key, $header)) {
	dol_syslog('aichat/mcp.php refused a call from '.getUserRemoteIP(), LOG_WARNING);
	http_response_code(401);
	header('WWW-Authenticate: Bearer');
	exit;
}

// There is no stream of server messages to open, and no session to delete.
if ($_SERVER['REQUEST_METHOD'] != 'POST') {
	http_response_code(405);
	header('Allow: POST');
	exit;
}

$mcp = new AiChatMcp($db);
$answer = $mcp->handle((string) file_get_contents('php://input', false, null, 0, 1000000));

if ($answer === null) {
	http_response_code(202);
} else {
	top_httphead('application/json');
	print json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}

$db->close();
