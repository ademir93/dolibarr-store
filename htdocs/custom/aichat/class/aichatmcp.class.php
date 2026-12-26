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
 * \file    htdocs/custom/aichat/class/aichatmcp.class.php
 * \ingroup aichat
 * \brief   MCP messages
 */

require_once __DIR__.'/aichatconversation.class.php';
require_once __DIR__.'/aichattools.class.php';

/**
 * Answers the messages of the Model Context Protocol. The caller has already been authenticated.
 */
class AiChatMcp
{
	/** @var DoliDB Database handler */
	private $db;

	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Answer one HTTP body.
	 *
	 * @param	string	$body	JSON-RPC message
	 * @return	array<string,mixed>|null	Answer, null when the message expects none
	 */
	public function handle($body)
	{
		$message = json_decode($body, true);
		if (!is_array($message) || !isset($message['method']) || !is_string($message['method'])) {
			return $this->error(null, -32600, 'Invalid request');
		}
		if (!array_key_exists('id', $message)) {
			return null;	// Notification
		}

		$id = $message['id'];
		$params = isset($message['params']) && is_array($message['params']) ? $message['params'] : array();

		switch ($message['method']) {
			case 'initialize':
				$supported = array('2025-06-18', '2025-03-26');
				$asked = isset($params['protocolVersion']) ? $params['protocolVersion'] : '';
				return $this->result($id, array(
					'protocolVersion' => in_array($asked, $supported, true) ? $asked : $supported[0],
					'capabilities' => array('tools' => new stdClass()),
					'serverInfo' => array('name' => 'dolibarr-aichat', 'version' => '1.0'),
				));
			case 'ping':
				return $this->result($id, new stdClass());
			case 'tools/list':
				return $this->result($id, array('tools' => AiChatTools::definitions()));
			case 'tools/call':
				$name = isset($params['name']) && is_string($params['name']) ? $params['name'] : '';
				$args = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : array();
				return $this->result($id, $this->callTool($name, $args));
		}

		return $this->error($id, -32601, 'Method not found');
	}

	/**
	 * Run a tool as the user of the conversation, and log it.
	 *
	 * @param	string				$name	Tool
	 * @param	array<string,mixed>	$args	Arguments, with chat_token
	 * @return	array<string,mixed>			MCP tool result
	 */
	private function callTool($name, array $args)
	{
		global $conf, $langs, $user;

		$token = isset($args['chat_token']) && is_string($args['chat_token']) ? trim($args['chat_token']) : '';
		unset($args['chat_token']);

		$conversation = new AiChatConversation($this->db);
		if (!$conversation->fetchByToken($token)) {
			return $this->toolResult('chat_token is wrong or has expired. Use the value given in the instructions of the current message.', true);
		}

		// Dolibarr classes read the global user, so it has to be the one who chats.
		$user = new User($this->db);
		if ($user->fetch($conversation->fk_user) <= 0) {
			return $this->toolResult('The user does not exist any more.', true);
		}
		$user->loadRights();
		if (!aichatCanUse($user)) {
			return $this->toolResult('The user is not allowed to use the AI chat.', true);
		}
		$langs->setDefaultLang(getDolUserString('MAIN_LANG_DEFAULT', getDolGlobalString('MAIN_LANG_DEFAULT', 'en_US'), $user));
		$langs->loadLangs(array('main', 'errors', 'aichat@aichat'));

		$error = '';
		$data = array();
		try {
			$tools = new AiChatTools($this->db, $user, $conversation);
			$data = $tools->call($name, $args);
		} catch (AiChatException $e) {
			$error = $e->getMessage();
		} catch (Throwable $e) {
			dol_syslog('AiChatMcp '.$name.' '.$e->getMessage(), LOG_ERR);
			$error = 'Dolibarr failed to run this tool';
		}

		$sql = "INSERT INTO ".$this->db->prefix()."aichat_toollog (entity, fk_conversation, fk_user, tool, params, success, error, date_creation) VALUES (";
		$sql .= ((int) $conf->entity).", ".((int) $conversation->id).", ".((int) $user->id).", '".$this->db->escape(dol_trunc($name, 60))."'";
		$sql .= ", '".$this->db->escape((string) json_encode($args, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE))."', ".($error === '' ? 1 : 0).", '".$this->db->escape($error)."', '".$this->db->idate(dol_now())."')";
		if (!$this->db->query($sql)) {
			// Without a trace there is no answer.
			dol_syslog('AiChatMcp '.$this->db->lasterror(), LOG_ERR);
			return $this->toolResult('Dolibarr could not write its log.', true);
		}

		if ($error !== '') {
			return $this->toolResult($error, true);
		}

		return $this->toolResult((string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), false);
	}

	/**
	 * @param	string	$text		Text for the AI
	 * @param	bool	$iserror	Did the tool fail?
	 * @return	array<string,mixed>
	 */
	private function toolResult($text, $iserror)
	{
		return array('content' => array(array('type' => 'text', 'text' => $text)), 'isError' => $iserror);
	}

	/**
	 * @param	int|string|null					$id			Message id
	 * @param	array<string,mixed>|stdClass	$result		Result
	 * @return	array<string,mixed>
	 */
	private function result($id, $result)
	{
		return array('jsonrpc' => '2.0', 'id' => $id, 'result' => $result);
	}

	/**
	 * @param	int|string|null	$id			Message id
	 * @param	int				$code		JSON-RPC code
	 * @param	string			$message	Message
	 * @return	array<string,mixed>
	 */
	private function error($id, $code, $message)
	{
		return array('jsonrpc' => '2.0', 'id' => $id, 'error' => array('code' => $code, 'message' => $message));
	}
}
