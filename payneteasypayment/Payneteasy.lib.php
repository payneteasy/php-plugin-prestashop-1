<?php
/**
 *  @author    Payneteasy
 *  @copyright 2007-2026 Payneteasy
 *  @license   Property of Payneteasy
 */

declare(strict_types=1);

namespace Payneteasy {
	function trace($arg, string $prefix=''): void {
		if (is_object($arg))
			$arg = get_object_vars($arg);

		# Log only technical fields: no card data, no customer data, no signature
		static $logged = [ 'REQUEST', 'RESULT', 'amount', 'client_orderid', 'currency', 'error-code', 'error-message', 'merchant-order-id',
			'orderid', 'paynet-order-id', 'serial-number', 'status', 'type' ];

		ksort($arg);
		foreach ($arg as $key => $value) {
			if (!in_array($key, $logged, true) || !is_scalar($value))
				continue;

			error_log("$prefix'$key' => '$value'");
		}
	}

	class PneException extends \Exception {
		public function __construct(string $message, $a1=null, $a2=null) {
			parent::__construct($message, 0, null);

			error_log($this->message.' in '.$this->file.':'.$this->line);

			if (isset($a1)) {
				trace($a1, isset($a2) ? ' --> ' : ' -- ');

				if (isset($a2)) {
					trace($a2, ' <-- ');
				}
			}
		}
	}

	# No usable answer to a request that may have reached the gateway (timeout, broken connection, server error): its result is not known
	class PneUnknownResultException extends PneException {}

	class PneConfigException extends \Exception {
		public function __construct(string $message, bool $verbose) {
			parent::__construct($message, 0, null);

			if ($verbose)
				error_log($this->message.' in '.$this->file.':'.$this->line);
		}
	}

	class PneConfig {
		private const HIDDEN = true;

		private bool $changed = false;
		private $on_save, $on_input_key, $on_uninstall, $cfg = [
			# [ value, regexp, shown name, is_hidden  ]
			'SANDBOX_URL' => [ '', '|^https://(?:\\w+(?:-\\w+)*\\.)+\\w+/$|', 'Sandbox URL' ],
			'SANDBOX_END_POINT' => [ '', '/^\d+$/', 'Sandbox End point Id' ],
			'SANDBOX_LOGIN' => [ '', '/^[a-z][\\w-]*\\w$/i', 'Sandbox Login' ],
			'SANDBOX_CONTROL_KEY' => [ '', '/^[\da-f]{8}(?:-[\da-f]{4}){3}-[\da-f]{12}$/i', 'Sandbox Control key' ],
			'LIVE_URL' => [ '', '|^https://(?:\\w+(?:-\\w+)*\\.)+\\w+/$|', 'Live URL' ],
			'LIVE_END_POINT' => [ '', '/^\d+$/', 'Live End point Id' ],
			'LIVE_LOGIN' => [ '', '/^[a-z][\\w-]*\\w$/i', 'Live Login' ],
			'LIVE_CONTROL_KEY' => [ '', '/^[\da-f]{8}(?:-[\da-f]{4}){3}-[\da-f]{12}$/i', 'Live Control key' ],
			'IS_MULTICURR' => [ '0' ],
			'IS_LIVE' => [ '0' ],
			'IS_FORM' => [ '0' ],
			'IS_SSN_REQUIRED' => [ '0' ],
			'DEBUG_TRACE' => [ '0' ],
			'DEBUG_FAKE' => [ '0' ] ];

		private function __construct() {}

		# config storage mostly handled by environment, so need only key fetches for mapping
		public static function fetchkey_only(callable $on_fetch_key): PneConfig {
			$new = new self();

			foreach (array_keys($new->cfg) as $k)
				$new->cfg[$k][0] = (string)$on_fetch_key($k);

			return $new;
		}

		# config storage weakly handled by environment
		public static function handler(callable $on_load, callable $on_save, callable $on_input_key, callable $on_uninstall, array $extra=[], array $hidden=[]): PneConfig {
			$new = new self();

			[ $new->on_save, $new->on_input_key, $new->on_uninstall ]  = [ $on_save, $on_input_key, $on_uninstall ];

			foreach ($extra as $k)
				$new->cfg[ $new->allowed_key($k, true) ] = [ '' ];

			foreach ($hidden as $k)
				$new->cfg[ $new->allowed_key($k, true) ] = [ '', null, null, self::HIDDEN ];

			# settings are plain values: no object is created from the stored text
			$loaded = @unserialize((string)($on_load() ?: ''), [ 'allowed_classes' => false ]);
			if (is_array($loaded))
				foreach ($loaded as $k => $v)
					$new->cfg[$k][0] = $v;

			return $new;
		}

		public function __get(string $k)
			{ return $this->cfg[ $this->allowed_key($k) ][0] ?? ''; }

		public function __set(string $k, string $v) {
			if (null != ($re = ($this->cfg[ $this->allowed_key($k) ][1] ?? null)))
				if (!preg_match($re, $v))
					throw new PneConfigException($this->cfg[$k][2].' has invalid format', false);

			if ($this->cfg[$k][0] != (string)$v)
				[ $this->cfg[$k][0], $this->changed ] = [ (string)$v, true ];
		}

		# checks for existence or dups
		private function allowed_key(string $k, bool $check_dup=false): string {
			if ($check_dup == isset($this->cfg[$k]))
				throw new PneConfigException(($check_dup ? 'duplicate' : 'inallowed')." config key '$k'", true);

			return $k;
		}

		public function save(): bool {
			if (!$this->changed)
				return false;

			foreach ($this->cfg as $k => $v)
				$saving[$k] = $v[0];

			($this->on_save)(serialize($saving));

			$this->changed = false;

			return true;
		}

		public function uninstall(): void
			{ ($this->on_uninstall)(); }

		public function form_keys(): array
			{ return array_keys($this->cfg); }

		public function form_values(): array
			{ return array_reduce(array_map(fn($k) => [ $k => $this->cfg[$k][0] ], array_keys($this->cfg)), 'array_merge', []); }

		public function save_input(&$has_changes): array {
			$errors = [];

			foreach ($this->cfg as $k => $v)
				if (!($v[3] ?? false)) # skip HIDDENs
					try
						{ $this->$k = (string)($this->on_input_key)($k); }
					catch (PneConfigException $E)
						{ $errors[] = $E->getMessage(); }

			$has_changes = $this->save();

			return $errors;
		}

		public function value_error($k, $v): string {
			if (isset($this->cfg[$k]) && null != ($re = ($this->cfg[$k][1] ?? null)))
				if (!preg_match($re, $v))
					return $this->cfg[$k][2].' has invalid format';

			return '';
		}
	}

	class PneApi {
		private const URL = 'paynet/api/v2/';
		private const USERAGENT = 'Payneteasy-Client/2.0';

		private const DEBUG_MODE = false; # this is used to show admin controls (or do SetEnv DEBUG_MODE 1) in devel environment

		# these are debug mode flags in admin section
		public const DEBUG_TRACE_REQUESTS = 0b01;
		public const DEBUG_FAKE_REQUESTS = 0b10;

		private string $gate, $login, $control_key, $end_point;
		private bool $is_form, $is_multicurr;
		private int $debug_flags;

		public function __construct(PneConfig $Cfg) {
			[ $this->gate, $this->login, $this->control_key, $this->end_point ]
				= array_map(fn($k) => $Cfg->{($Cfg->IS_LIVE ? 'LIVE_' : 'SANDBOX_').$k}, ['URL','LOGIN','CONTROL_KEY','END_POINT']);
			[ $this->is_form, $this->is_multicurr, $this->debug_flags ]
				= [ (bool)$Cfg->IS_FORM, (bool)$Cfg->IS_MULTICURR, self::is_debug_mode() ? ((int)$Cfg->DEBUG_TRACE + (int)$Cfg->DEBUG_FAKE) : 0 ];
		}

		public static function is_debug_mode(): bool
			{ return self::DEBUG_MODE || ($_SERVER['DEBUG_MODE'] ?? false); }

		# The daily check of the latest release on GitHub. $stored_ver_date is "<version> <date>" of the last check:
		# the newest version found (without the "v" prefix) or the installed one. True while a newer version is known.
		public static function got_upgrade(string $repo, string $curr_ver, string $stored_ver_date, callable $on_upd): bool {
			$today = date('Y-m-d');
			$parts = explode(' ', trim($stored_ver_date));
			$stored_ver = ltrim((string)($parts[0] ?? ''), 'v');
			$stored_date = (string)($parts[1] ?? '');

			# a newer version found by an earlier check is reported until the module is updated to it
			if (preg_match('/^(?:\d+\.){1,2}\d+$/', $stored_ver) && version_compare($stored_ver, $curr_ver, '>'))
				return true;

			if ($stored_date === $today) # check is daily
				return false;

			# the check of today is stored before the request: a failed request (no access to GitHub) is not repeated
			# on every page of the admin section
			$on_upd("$curr_ver $today");

			$Curl = curl_init($url = sprintf('https://api.github.com/repos/%s/releases/latest', $repo));
			curl_setopt_array($Curl, [ CURLOPT_USERAGENT => self::USERAGENT, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5,
				CURLOPT_PROTOCOLS => CURLPROTO_HTTPS ]);

			$response = curl_exec($Curl);

			if ($err = curl_error($Curl))
				$errmsg = "Version request error, CURL message: $err";
			elseif (($err = curl_getinfo($Curl, CURLINFO_HTTP_CODE)) != 200)
				$errmsg = "Version request error, HTTP code: '{$err}'";

			if (PHP_VERSION_ID < 80000)
				curl_close($Curl);

			if (!empty($errmsg))
				throw new PneException($errmsg);
			elseif (!is_string($response) || '' === $response)
				throw new PneException('Version response is empty');

			# the release name ends with the version ("... v1.5.7"); the tag is the fallback
			$json = json_decode($response, true);
			$name = '';

			foreach ([ 'tag_name', 'name' ] as $key) {
				if (is_array($json) && is_string($json[$key] ?? null) && '' !== trim($json[$key]))
					$name = trim($json[$key]);
			}

			$words = preg_split('/\s+/', $name) ?: [ '' ];
			$tag = (string)end($words);

			if (!preg_match('/\bv?((?:\d+\.){1,2}\d+)$/', $tag, $match))
				throw new PneException('Version tag is malformed: \''.substr(preg_replace('/[^\w .-]/', '', $tag), 0, 40).'\'');

			if (!version_compare($match[1], $curr_ver, '>'))
				return false;

			$on_upd($match[1].' '.$today);

			return true;
		}

		public function is_auth_valid(): bool {
			$test = $this->status([ 'client_orderid' => 1, 'orderid' => 1 ]);
			return $test['status'] == 'approved';
		}

		public function is_form(): bool
			{ return (bool)$this->is_form; }

		public function sale(array $data): array
			{ return $this->execute($this->is_form ? 'sale-form' : 'sale', $this->signed($data)); }

		# The refund is signed with login, order ids, amount in minor units and currency
		public function return(array $data): array
			{ return $this->execute('return', $this->signed($data, "{$this->login}{$data['client_orderid']}{$data['orderid']}".self::cents($data['amount'])."{$data['currency']}{$this->control_key}")); }

		# The amount in minor units as an integer: a float product like 19.99 * 100 may print as 1998.9999999999998
		private static function cents($amount): int
			{ return (int)round((float)$amount * 100); }

		public function status(array $data): array
			{ return $this->execute('status', $this->signed($data, "{$this->login}{$data['client_orderid']}{$data['orderid']}{$this->control_key}")); }

		# The status of the sale of an order by the order number alone (a sale whose answer was lost has no gateway id):
		# the gateway names the sale, answers ORDER_NOT_FOUND when it has none and AMBIGUOUS_CLIENT_ORDER_ID for several
		public function statusByOrder(string $client_orderid): array
			{ return $this->execute('status', $this->signed([ 'client_orderid' => $client_orderid ], "{$this->login}{$client_orderid}{$this->control_key}")); }

		private function signed(array $data, ?string $str=null, bool $add_login=false): array {
			if (isset($str) || $add_login)
				$data['login'] = $this->login;

			$data['control'] = sha1($str ?? "{$this->end_point}{$data['client_orderid']}".self::cents($data['amount'])."{$data['email']}{$this->control_key}");
			return $data;
		}

		private function execute(string $action, array $data): array {
			if ($this->debug_flags & self::DEBUG_TRACE_REQUESTS) {
				trace([ 'REQUEST' => $action ], ' -- ');
				trace($data, ' -> ');
			}

			if ($this->debug_flags & self::DEBUG_FAKE_REQUESTS) {
				trigger_error('DEBUG_MODE, gate requests/responses are fake', E_USER_WARNING);

				$fake = [
					'sale' => [ 'type' => 'async-response' ],
					'sale-form' => [ 'type' => 'async-response' ],
					'status' => [ 'status' => 'approved' ],
					'return' => [ 'status' => 'approved' ] ];

				return array_merge($fake[$action], [ 'merchant-order-id' => $data['client_orderid'], 'paynet-order-id' => time(), 'serial-number' => '00000000-0000-0000-0000-000000000000' ]);
			}

			$Curl = curl_init($this->gate.self::URL.$action.($this->is_multicurr ? '/group/' : '/').$this->end_point);
			curl_setopt_array($Curl, [
				CURLOPT_HEADER					=> false,
				CURLOPT_USERAGENT				=> self::USERAGENT,
				CURLOPT_SSL_VERIFYHOST	=> 2,
				CURLOPT_SSL_VERIFYPEER	=> true,
				CURLOPT_PROTOCOLS				=> CURLPROTO_HTTPS,
				CURLOPT_CONNECTTIMEOUT	=> 10,
				CURLOPT_TIMEOUT					=> 60,
				CURLOPT_POST						=> true,
				CURLOPT_RETURNTRANSFER	=> true,
				CURLOPT_POSTFIELDS			=> http_build_query($data) ]);

			$response = curl_exec($Curl);
			$http = (int)curl_getinfo($Curl, CURLINFO_HTTP_CODE);

			# Only https is allowed: nothing leaves before the TLS handshake is finished, so the request
			# may have reached the gateway only after it. The gateway's own refusals and permanent redirects
			# mean that the request was not accepted.
			$sent = curl_getinfo($Curl, CURLINFO_APPCONNECT_TIME) > 0;

			if ($err = curl_error($Curl))
				$errmsg = "Card processing error, CURL error: '$err'";
			elseif ($http != 200) {
				$errmsg = "Card processing error, HTTP code: '$http'";

				if (in_array($http, [ 301, 307, 308, 401, 403, 404, 405, 411, 413, 414, 429 ], true))
					$sent = false;
			}

			# curl_close() does nothing since PHP 8.0 and is deprecated since 8.5
			if (PHP_VERSION_ID < 80000)
				curl_close($Curl);

			# timeout, empty reply, broken connection or an error answer of a request that may have been
			# processed: the result is not known
			if ((!empty($errmsg) || empty($response)) && $sent)
				throw new PneUnknownResultException($errmsg ?? 'Card processing response is empty', $data);
			elseif (!empty($errmsg))
				throw new PneException($errmsg, $data);
			elseif (empty($response))
				throw new PneException('Card processing response is empty', $data);

			parse_str($response, $result);
			array_walk($result, fn(&$v) => $v = is_string($v) ? rtrim($v) : $v);

			if ($this->debug_flags & self::DEBUG_TRACE_REQUESTS) {
				trace([ 'RESULT' => $action ], ' -- ');
				trace($result, ' <- ');
			}

			if (($result['type'] ?? '') === 'validation-error')
				throw new PneException('Card processing returned error: '.(is_string($result['error-message'] ?? null) ? $result['error-message'] : ''), $data, $result);

			return $result;
		}
	}
}
