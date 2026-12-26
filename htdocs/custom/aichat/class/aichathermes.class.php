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
 * \file    htdocs/custom/aichat/class/aichathermes.class.php
 * \ingroup aichat
 * \brief   Client of the Hermes Agent API server
 */

/**
 * Calls the run API of Hermes (https://hermesagent.com/docs/user-guide/features/api-server).
 *
 * A run is started, then polled. Nothing stays open between two calls, so a long answer does not
 * hold an Apache worker.
 */
class AiChatHermes
{
	/**
	 * @var string Error of the last failed call
	 */
	public $error = '';

	/**
	 * @var int HTTP code of the last call, 0 when Hermes did not answer
	 */
	public $httpcode = 0;

	/**
	 * Start a run.
	 *
	 * @param	string								$input			Message of the user
	 * @param	array<int,array{role:string,content:string}>	$history	Earlier messages, oldest first
	 * @param	string								$instructions	System instructions
	 * @param	string								$model			One of listModels(), empty for the default of Hermes
	 * @return	string|false										Run id, false on error
	 */
	public function startRun($input, array $history, $instructions, $model = '')
	{
		$body = array('input' => $input, 'instructions' => $instructions);
		if (!empty($history)) {
			$body['conversation_history'] = $history;
		}
		if ($model !== '') {
			list($body['provider'], $body['model']) = explode('/', $model, 2);
		}

		$answer = $this->call('POST', '/v1/runs', $body);
		if ($answer === false) {
			return false;
		}
		if (empty($answer['run_id'])) {
			$this->error = 'Hermes returned no run id';
			return false;
		}

		return (string) $answer['run_id'];
	}

	/**
	 * Models the user can choose: those of the providers that have a key in Hermes.
	 *
	 * @return	array{default:string,providers:array<int,array{name:string,models:array<int,array{id:string,name:string}>}>}|false
	 */
	public function listModels()
	{
		$answer = $this->call('GET', '/api/model/options?include_unconfigured=false');
		if ($answer === false) {
			return false;
		}

		$list = array('default' => isset($answer['model']) ? (string) $answer['model'] : '', 'providers' => array());
		foreach (isset($answer['providers']) && is_array($answer['providers']) ? $answer['providers'] : array() as $provider) {
			$models = array();
			foreach (isset($provider['models']) && is_array($provider['models']) ? $provider['models'] : array() as $model) {
				$id = $provider['slug'].'/'.$model;
				if (self::isModelId($id)) {
					$models[] = array('id' => $id, 'name' => (string) $model);
				}
			}
			if ($models) {
				$list['providers'][] = array('name' => ucfirst((string) $provider['name']), 'models' => $models);
			}
		}

		return $list;
	}

	/**
	 * @param	string	$id		Provider and model, for example anthropic/claude-sonnet-5-6 or anthropic/claude-opus-5-6[1m]
	 * @return	bool			True when it is written like one. Hermes checks that it exists
	 */
	public static function isModelId($id)
	{
		return (bool) preg_match('/^[a-z0-9_:.-]{1,60}\/[a-z0-9][a-z0-9_:.\/@+~\[\]-]{0,119}$/iD', $id);
	}

	/**
	 * Read the state of a run.
	 *
	 * @param	string	$runid		Run id
	 * @return	array<string,mixed>|false	Hermes answer: status, output, error... False on error
	 */
	public function getRun($runid)
	{
		return $this->call('GET', '/v1/runs/'.rawurlencode($runid));
	}

	/**
	 * Ask Hermes to stop a run.
	 *
	 * @param	string	$runid		Run id
	 * @return	bool
	 */
	public function stopRun($runid)
	{
		return $this->call('POST', '/v1/runs/'.rawurlencode($runid).'/stop', array()) !== false;
	}

	/**
	 * Check that Hermes answers and accepts the key.
	 *
	 * @return	bool
	 */
	public function test()
	{
		return $this->call('GET', '/v1/capabilities') !== false;
	}

	/**
	 * Send one HTTP request to Hermes. curl is used directly and not getURLContent(), because that
	 * function refuses or restricts private addresses, and Hermes is only on the private network.
	 *
	 * @param	string					$method		GET or POST
	 * @param	string					$path		Path starting with /
	 * @param	array<string,mixed>|null	$body	JSON body
	 * @return	array<string,mixed>|false
	 */
	protected function call($method, $path, $body = null)
	{
		$this->error = '';
		$this->httpcode = 0;

		$url = rtrim(aichatSetting('AICHAT_HERMES_URL', 'http://hermes:8642'), '/');
		$key = aichatSetting('AICHAT_HERMES_KEY');
		if (!preg_match('/^https?:\/\//i', $url) || $key === '') {
			$this->error = 'The Hermes address or key is not set';
			return false;
		}

		$ch = curl_init($url.$path);
		$options = array(
			CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_PROXY => '',
			CURLOPT_CONNECTTIMEOUT => 5,
			CURLOPT_TIMEOUT => 30,
			CURLOPT_HTTPHEADER => array('Authorization: Bearer '.$key, 'Content-Type: application/json', 'Accept: application/json'),
		);
		if ($body !== null) {
			$options[CURLOPT_POSTFIELDS] = json_encode(empty($body) ? new stdClass() : $body, JSON_INVALID_UTF8_SUBSTITUTE);
		}
		curl_setopt_array($ch, $options);
		$raw = curl_exec($ch);
		$this->httpcode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlerror = curl_error($ch);
		curl_close($ch);

		if ($raw === false) {
			$this->error = $curlerror;
			dol_syslog(get_class($this).'::call '.$method.' '.$path.' '.$curlerror, LOG_ERR);
			return false;
		}

		$answer = json_decode((string) $raw, true);
		if ($this->httpcode < 200 || $this->httpcode >= 300 || !is_array($answer)) {
			$message = is_array($answer) && isset($answer['error']) ? $answer['error'] : '';
			if (is_array($message)) {
				$message = isset($message['message']) ? $message['message'] : '';
			}
			$this->error = 'HTTP '.$this->httpcode.($message ? ': '.$message : '');
			dol_syslog(get_class($this).'::call '.$method.' '.$path.' '.$this->error, LOG_ERR);
			return false;
		}

		return $answer;
	}
}
