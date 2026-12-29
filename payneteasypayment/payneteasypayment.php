<?php
/**
 *  @author    Payneteasy
 *  @copyright 2007-2026 Payneteasy
 *  @license   Property of Payneteasy
 */

if (!defined('_PS_VERSION_'))
	exit;

use PrestaShop\PrestaShop\Core\Payment\PaymentOption;

# The library needs PHP 7.4. This file and the front controllers are kept parseable on PHP 7.1 (the oldest PHP
# of PrestaShop 1.7.8 and newer), so that an older PHP gets a refused installation instead of a parse error.
if (PHP_VERSION_ID >= 70400)
	include_once('Payneteasy.lib.php');

use Payneteasy\PneApi;
use Payneteasy\PneConfig;
use Payneteasy\PneException;
use Payneteasy\PneUnknownResultException;

class Payneteasypayment extends PaymentModule {
	private const REPO = 'payneteasy/php-plugin-prestashop-1';
	private const CFG_NAME = 'PAYNETEASY_CFG';

	private static $_Api, $_Cfg;

	public function __construct() {
		$this->name = 'payneteasypayment';
		$this->tab = 'payments_gateways';
		$this->version = '1.5.9';
		$this->author = 'Payneteasy';
		$this->module_key = '';
		$this->ps_versions_compliancy = [ 'min' => '1.7.0.0', 'max' => '9.0.2' ];
		$this->bootstrap = true;

		parent::__construct();

		$this->displayName = $this->l('Payneteasy Payment');
		$this->description = $this->l('Accept card for online payment with Payneteasy');
		$this->confirmUninstall = $this->l('Are you sure you want to uninstall plugin?');

		# The check for a new version runs once a day in the admin section; no error of it stops the page
		try {
			if (!self::isSupported())
				$this->warning = $this->l('This module requires PHP 7.4 or newer.');
			elseif (@Context::getContext()->controller->controller_type == 'admin'
					&& PneApi::got_upgrade(self::REPO, $this->version, (string)self::Cfg()->VER_CHECK, function($v) { self::Cfg()->VER_CHECK = (string)$v; self::Cfg()->save(); }))
				$this->warning = 'New version is available for download.';
		}
		catch (\Throwable $E) {
			if (!($E instanceof PneException))
				error_log('Payneteasy: the check for a new version failed ('.get_class($E).' at '.basename($E->getFile()).':'.$E->getLine().')');

			$this->warning = 'The check for a new version failed, check server error log.';
		}
	}

	# The library is loaded only on PHP 7.4 and newer
	public static function isSupported(): bool
		{ return PHP_VERSION_ID >= 70400 && class_exists('Payneteasy\PneApi', false); }

	public static function Cfg() {
		if (!isset(self::$_Cfg)) {
			self::$_Cfg = PneConfig::handler(
				function() { return Configuration::get(self::CFG_NAME); },
				function($v) { return Configuration::updateValue(self::CFG_NAME, $v); },
				function($k) { return Tools::getValue($k); },
				function() { return Configuration::deleteByName(self::CFG_NAME); },
				[ 'CANCEL_STATE' ], [ 'STATE_WAITING_ID', 'VER_CHECK' ]);
		}

		return self::$_Cfg;
	}

	public static function Api() {
		if (!isset(self::$_Api))
			self::$_Api = new PneApi(self::Cfg());

		return self::$_Api;
	}

	# ---- payment attempts: one row per sale of an order; a row with the gateway id 0 is the mark of a card sale
	# whose result is not known (written BEFORE the sale request, see the redirect controller)

	public static function attemptsTable(): string
		{ return _DB_PREFIX_.'payneteasy_payments'; }

	# Creates the attempts table or brings the table of an older version up to date. The DDL runs only when
	# something is missing: a normal request only reads the structure. False when the table is not usable.
	public static function ensureSchema(): bool {
		static $ready = null;

		if (null !== $ready)
			return $ready;

		$Db = Db::getInstance();
		$t = self::attemptsTable();

		try {
			$fields = [];

			foreach ($Db->executeS("SHOW COLUMNS FROM `$t`", true, false) ?: [] as $row)
				$fields[$row['Field']] = strtolower((string)$row['Type']);
		}
		catch (\Throwable $e)
			{ $fields = []; }

		if (!$fields) {
			$Db->execute("CREATE TABLE IF NOT EXISTS `$t` (
				`id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
				`serial_number` VARCHAR(255) NOT NULL DEFAULT '',
				`paynet_order_id` BIGINT UNSIGNED NOT NULL,
				`merchant_order_id` INT UNSIGNED NULL,
				`amount` VARCHAR(32) NULL,
				`currency` CHAR(3) NULL,
				`created` INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY (`id`), INDEX (`paynet_order_id`), INDEX (`merchant_order_id`)
			) ENGINE="._MYSQL_ENGINE_.' DEFAULT CHARSET=utf8');
		}
		elseif (!isset($fields['id'])) {
			# versions before 1.5.1: the gateway id was the primary key (32 bit), a mark row needs an own key;
			# a row without a gateway id of the old code (an answer of an error) is not a mark
			$Db->execute("DELETE FROM `$t` WHERE `paynet_order_id`=0");
			$Db->execute("ALTER TABLE `$t` DROP PRIMARY KEY, ADD `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY FIRST,
				MODIFY `paynet_order_id` BIGINT UNSIGNED NOT NULL, ADD INDEX (`paynet_order_id`)");
		}
		elseif (strpos($fields['paynet_order_id'] ?? '', 'bigint') !== 0)
			$Db->execute("ALTER TABLE `$t` MODIFY `paynet_order_id` BIGINT UNSIGNED NOT NULL");

		foreach ([ 'amount' => 'VARCHAR(32) NULL', 'currency' => 'CHAR(3) NULL', 'created' => 'INT UNSIGNED NOT NULL DEFAULT 0' ] as $column => $type)
			if ($fields && !isset($fields[$column]))
				$Db->execute("ALTER TABLE `$t` ADD `$column` $type");

		# the result is what the table looks like now
		$now = [];

		foreach ($Db->executeS("SHOW COLUMNS FROM `$t`", true, false) ?: [] as $row)
			$now[$row['Field']] = strtolower((string)$row['Type']);

		return $ready = isset($now['id'], $now['amount'], $now['currency'], $now['created']) && strpos($now['paynet_order_id'] ?? '', 'bigint') === 0;
	}

	# Writes the mark of a card sale; the sale is not sent if the mark can not be stored
	public static function addMarker(int $order_id): int {
		if (!self::ensureSchema())
			throw new \Exception('The attempts table is not ready');

		$Db = Db::getInstance();

		if (!$Db->execute('INSERT INTO `'.self::attemptsTable().'` (`serial_number`, `paynet_order_id`, `merchant_order_id`, `created`) VALUES (\'\', 0, '.(int)$order_id.', '.time().')')
				|| ($id = (int)$Db->Insert_ID()) <= 0)
			throw new \Exception('The mark of the sale was not stored');

		return $id;
	}

	public static function removeMarker(int $id): void
		{ Db::getInstance()->execute('DELETE FROM `'.self::attemptsTable().'` WHERE `id`='.(int)$id.' AND `paynet_order_id`=0'); }

	public static function hasMarker(int $order_id): bool {
		self::ensureSchema();

		return (bool)Db::getInstance()->getValue('SELECT COUNT(*) FROM `'.self::attemptsTable().'` WHERE `merchant_order_id`='.(int)$order_id.' AND `paynet_order_id`=0', false);
	}

	# Gateway ids of the attempts of the order, newest first (marks are not included)
	public static function attemptIds(int $order_id): array {
		self::ensureSchema();

		return array_map(function($r) { return (string)$r['paynet_order_id']; },
			Db::getInstance()->executeS('SELECT `paynet_order_id` FROM `'.self::attemptsTable().'` WHERE `merchant_order_id`='.(int)$order_id.' AND `paynet_order_id`>0 ORDER BY `id` DESC LIMIT 5', true, false) ?: []);
	}

	# Stores an attempt. $marker: the mark written before this sale; $adopt: the id comes from a signed gateway
	# notification and takes the newest mark of the order, if there is one.
	public static function saveAttempt(int $order_id, string $paynet_id, string $serial, string $amount, string $currency, int $marker = 0, bool $adopt = false): bool {
		if (!preg_match('/^[1-9]\d{0,19}$/', $paynet_id) || !self::ensureSchema())
			return false;

		$Db = Db::getInstance();
		$t = self::attemptsTable();

		if ($Db->getValue("SELECT COUNT(*) FROM `$t` WHERE `merchant_order_id`=".(int)$order_id." AND `paynet_order_id`=$paynet_id", false))
			return true;

		if (!$marker && $adopt)
			$marker = (int)$Db->getValue("SELECT `id` FROM `$t` WHERE `merchant_order_id`=".(int)$order_id.' AND `paynet_order_id`=0 ORDER BY `id` DESC', false);

		$values = "`serial_number`='".pSQL($serial)."', `paynet_order_id`=$paynet_id, `amount`='".pSQL($amount)."', `currency`='".pSQL(strtoupper(substr($currency, 0, 3)))."'";

		if ($marker && $Db->execute("UPDATE `$t` SET $values WHERE `id`=".(int)$marker.' AND `paynet_order_id`=0') && $Db->Affected_Rows() > 0)
			return true;

		return (bool)$Db->execute("INSERT INTO `$t` SET $values, `merchant_order_id`=".(int)$order_id.', `created`='.time());
	}

	# The order as it is in the database now: PrestaShop keeps loaded objects for the rest of the request, so an
	# order read before a lock would come back as it was then
	public static function freshOrder(int $id): Order {
		Cache::clean('objectmodel_Order_'.$id.'_*');

		return new Order($id);
	}

	# One request of the order at a time (the lock belongs to the database connection)
	public static function lock(string $name, int $wait): bool
		{ return (string)Db::getInstance()->getValue("SELECT GET_LOCK('".pSQL(substr($name.'_'.md5(_DB_PREFIX_.(defined('_DB_NAME_') ? _DB_NAME_ : '')), 0, 60))."', ".(int)$wait.')', false) === '1'; }

	public static function unlock(string $name): void
		{ Db::getInstance()->getValue("SELECT RELEASE_LOCK('".pSQL(substr($name.'_'.md5(_DB_PREFIX_.(defined('_DB_NAME_') ? _DB_NAME_ : '')), 0, 60))."')", false); }

	# ---- the window of the status requests: the customer of an order asks the gateway about it at most once in
	# WINDOW_MS, and the same signed notification is processed at most once in it

	private const WINDOW_MS = 3000;

	public static function windowTable(): string
		{ return _DB_PREFIX_.'payneteasy_status_window'; }

	# Creates the window table when it is missing (installations of earlier versions); false when it is not usable
	public static function ensureWindowTable(): bool {
		static $ready = null;

		if (null !== $ready)
			return $ready;

		$Db = Db::getInstance();
		$t = self::windowTable();
		$like = "SHOW TABLES LIKE '".pSQL(addcslashes($t, '%_'))."'";

		try {
			if (!$Db->executeS($like, true, false))
				$Db->execute("CREATE TABLE IF NOT EXISTS `$t` (`wkey` CHAR(40) NOT NULL, `asked` BIGINT UNSIGNED NOT NULL, PRIMARY KEY (`wkey`)) ENGINE="._MYSQL_ENGINE_.' DEFAULT CHARSET=utf8');

			return $ready = (bool)$Db->executeS($like, true, false);
		}
		catch (\Throwable $e)
			{ return $ready = false; }
	}

	# Takes the window of a key: false when the key was taken less than WINDOW_MS ago, or when another request is
	# taking it at this moment. When the window can not be stored the request is not limited.
	# Never called while another lock is held: MySQL before 5.7 keeps one GET_LOCK per connection, a second
	# GET_LOCK would release the first one.
	public static function claimWindow(string $key): bool {
		# false once the window could not be stored in this request
		static $usable = true;

		if (!$usable || !self::ensureWindowTable())
			return true;

		$hash = sha1($key);
		$lock = 'payneteasy_w_'.substr($hash, 0, 24);

		try {
			if (!self::lock($lock, 2))
				return false;
		}
		catch (\Throwable $e)
			{ return true; }

		try {
			$Db = Db::getInstance();
			$t = self::windowTable();
			$now = (int)floor(microtime(true) * 1000);
			$last = (int)$Db->getValue("SELECT `asked` FROM `$t` WHERE `wkey`='$hash'", false);

			if ($last > 0 && $now >= $last && $now - $last < self::WINDOW_MS)
				return false;

			if (!$Db->execute("REPLACE INTO `$t` (`wkey`, `asked`) VALUES ('$hash', $now)"))
				throw new \Exception('The window was not stored');

			# old windows are removed now and then
			if (1 === mt_rand(1, 100))
				$Db->execute("DELETE FROM `$t` WHERE `asked`<".($now - 3600000));
		}
		catch (\Throwable $e) {
			$usable = false;
			error_log('Payneteasy: the status window is not available, the request is not limited ('.get_class($e).')');
		}
		finally
			{ self::unlock($lock); }

		return true;
	}

	# The texts of the customer are fixed: nothing comes from the address, the gateway or an exception
	public function customerText(string $code): string {
		$texts = [
			'not_accepted' => $this->l('The payment could not be started. Please try again or choose another payment method.'),
			'declined' => $this->l('The payment was declined. Please try again or choose another payment method.'),
			'unknown' => $this->l('The result of the payment is not known yet. Please do not pay again: check the order in your account or contact us.'),
			'check' => $this->l('The payment has to be checked by the shop. Please contact us.'),
			'processing' => $this->l('The payment is being processed. This page will update itself; please do not pay for the order again.'),
			'card' => $this->l('The card details are not valid. Please check them and try again.'),
			'error' => $this->l('The payment was not completed. Please try again later or contact us.') ];

		return $texts[$code] ?? $texts['error'];
	}

	# The title of the page of a customer text: an error only when the payment did not happen
	public function customerTitle(string $code): string {
		$titles = [
			'not_accepted' => $this->l('Payment not started'),
			'declined' => $this->l('Payment declined'),
			'unknown' => $this->l('Payment result not known yet'),
			'check' => $this->l('Payment is being checked'),
			'processing' => $this->l('Payment in progress'),
			'card' => $this->l('Check the card details'),
			'error' => $this->l('Payment not completed') ];

		return $titles[$code] ?? $titles['error'];
	}

	# The private note of a result that needs the merchant: a payment whose money was returned, or one approved for
	# another amount. Each note is written once per order.
	public function noteSettled(Order $Order, string $state, $status): void {
		$id = preg_replace('/\D/', '', is_array($status) || $status instanceof ArrayAccess ? (string)($status['paynet-order-id'] ?? '') : '');

		if ('reversed' === $state)
			$this->noteCart($Order, 'PaynetEasy: all or part of the money of the payment '.$id
				.' was returned at the gateway (refund or chargeback). Check the payment in the PaynetEasy account and the status of the order'
				.($this->otherOrderIds($Order) ? 's of the cart (orders '.implode(', ', $this->cartOrderIds($Order)).').' : '.'));
		elseif ('mismatch' === $state)
			$this->privateNote($Order, 'PaynetEasy: the payment '.$id
				.' was approved for '.preg_replace('/[^0-9.]/', '', (string)($status['amount'] ?? '')).' '.preg_replace('/[^A-Za-z]/', '', (string)($status['currency'] ?? ''))
				.', which is not the total of the order. The order was not marked as paid, check the payment.');
	}

	# A private note of the order, seen by the merchant only: the note column is changed by SQL, the (possibly
	# out of date) order object is not saved; the same text is written once
	public function privateNote(Order $Order, string $text): void {
		try {
			if (property_exists($Order, 'note')) {
				$t = _DB_PREFIX_.'orders';
				$q = pSQL($text);

				Db::getInstance()->execute("UPDATE `$t` SET `note`=CONCAT(IFNULL(`note`, ''), IF(IFNULL(`note`, '')='', '', '\n'), '$q')
					WHERE `id_order`=".(int)$Order->id." AND LOCATE('$q', IFNULL(`note`, ''))=0");

				return;
			}

			# the same note is not written twice
			if (Db::getInstance()->getValue('SELECT 1 FROM `'._DB_PREFIX_.'message` WHERE `id_order`='.(int)$Order->id." AND `private`=1 AND `message`='".pSQL($text)."'", false))
				return;

			$Message = new Message();
			[ $Message->message, $Message->id_order, $Message->id_cart, $Message->id_customer, $Message->private ] = [ $text, (int)$Order->id, (int)$Order->id_cart, (int)$Order->id_customer, 1 ];
			$Message->add();
		}
		catch (\Throwable $e)
			{ error_log('Payneteasy: private note was not stored: '.get_class($e)); }
	}

	public static function orderIdByCart(int $cart_id): int
		{ return (int)(method_exists('Order', 'getIdByCartId') ? Order::getIdByCartId($cart_id) : Order::getOrderByCartId($cart_id)); }

	# Amount and currency of the order are what the gateway has to confirm
	public static function isPaidInFull(Order $Order, array $status): bool {
		$amount = trim((string)($status['amount'] ?? ''));

		return preg_match('/^\d+(\.\d{1,2})?$/', $amount)
			&& strtoupper(trim((string)($status['currency'] ?? ''))) === strtoupper((new Currency((int)$Order->id_currency))->iso_code)
			&& (int)round((float)$amount * 100) === (int)round((float)$Order->getOrdersTotalPaid() * 100);
	}

	# The order may be changed by the payment result only while it waits for payment (or was failed by an attempt)
	public static function isWaiting(Order $Order): bool
		{ return in_array((int)$Order->getCurrentState(), [ (int)self::Cfg()->STATE_WAITING_ID, (int)Configuration::get('PS_OS_ERROR') ], true); }

	# A cart that PrestaShop split into several orders (one per carrier) is paid by one sale under the number of the
	# first order, for the total of all of them (getOrdersTotalPaid). The ids of the other orders of the cart: the same
	# cart, reference and module.
	public function otherOrderIds(Order $Order): array {
		if ('' === (string)$Order->reference)
			return [];

		return array_map('intval', array_column(Db::getInstance()->executeS('SELECT `id_order` FROM `'._DB_PREFIX_.'orders` WHERE `id_cart`='.(int)$Order->id_cart
			." AND `reference`='".pSQL((string)$Order->reference)."' AND `module`='".pSQL($this->name)."' AND `id_order`<>".(int)$Order->id.' ORDER BY `id_order`', true, false) ?: [], 'id_order'));
	}

	# All orders of the cart of the order, its own included, in the order of their ids
	public function cartOrderIds(Order $Order): array {
		$ids = array_merge([ (int)$Order->id ], $this->otherOrderIds($Order));
		sort($ids);

		return $ids;
	}

	# The same private note on every order of the cart of the order
	public function noteCart(Order $Order, string $text): void {
		$this->privateNote($Order, $text);

		foreach ($this->otherOrderIds($Order) as $id) {
			$Other = new Order($id);

			if (Validate::isLoadedObject($Other))
				$this->privateNote($Other, $text);
		}
	}

	# The covering approval of the sale moves an order that waits for it to a paid state: PS_OS_PAYMENT, or
	# PS_OS_OUTOFSTOCK_PAID for an order of goods out of stock. True when the order is paid now (or was already),
	# false when it has another state, which is not changed.
	public static function markPaid(Order $Order): bool {
		$current = (int)$Order->getCurrentState();
		[ $paid, $stock_paid, $stock_unpaid ] = [ (int)Configuration::get('PS_OS_PAYMENT'), (int)Configuration::get('PS_OS_OUTOFSTOCK_PAID'), (int)Configuration::get('PS_OS_OUTOFSTOCK_UNPAID') ];

		if ($current === $paid || ($stock_paid > 0 && $current === $stock_paid))
			return true;

		if (self::isWaiting($Order)) {
			$Order->setCurrentState($paid);
			return true;
		}

		if ($stock_unpaid > 0 && $stock_paid > 0 && $current === $stock_unpaid) {
			$Order->setCurrentState($stock_paid);
			return true;
		}

		return false;
	}

	# The result of the sale applies to the other orders of the cart too. The caller has released the lock of the
	# sale's own order first: two locks are never held together (an older MySQL releases the first lock on a second
	# GET_LOCK). Each other order is changed under its own lock. paid: an order that waits gets a paid state (its own
	# amount is recorded as its payment by the shop), one the shop changed meanwhile gets a note; declined: an order that
	# waits for payment gets PS_OS_ERROR; waiting: an order failed by an attempt waits again for the new sale.
	# False when an order was not updated (busy or an error): the gateway notification is then answered with an error
	# and repeated.
	public function applyToOtherOrders(Order $Order, string $result, string $paynet_id = ''): bool {
		$done = true;

		foreach ($this->otherOrderIds($Order) as $id) {
			$lock = 'payneteasy_order_'.$id;

			if (!self::lock($lock, 10)) {
				error_log('Payneteasy: order '.$id.' of the cart of order '.(int)$Order->id.' is busy, its status was not changed');
				$done = false;
				continue;
			}

			try {
				$Other = self::freshOrder($id);

				if (!Validate::isLoadedObject($Other))
					continue;

				$current = (int)$Other->getCurrentState();

				if ('paid' === $result) {
					if (!self::markPaid($Other))
						$this->privateNote($Other, 'PaynetEasy: the payment '.preg_replace('/\D/', '', $paynet_id).' of order '.(int)$Order->id
							.' covering this order was approved, but this order has another status now and was not changed. Check the order.');
				}
				elseif ('declined' === $result && $current === (int)self::Cfg()->STATE_WAITING_ID)
					$Other->setCurrentState((int)Configuration::get('PS_OS_ERROR'));
				elseif ('waiting' === $result && $current === (int)Configuration::get('PS_OS_ERROR'))
					$Other->setCurrentState((int)self::Cfg()->STATE_WAITING_ID);
			}
			catch (\Throwable $e) {
				error_log('Payneteasy: the status of order '.$id.' of the cart of order '.(int)$Order->id.' was not changed ('.get_class($e).')');
				$done = false;
			}
			finally
				{ self::unlock($lock); }
		}

		return $done;
	}

	# The gateway id of an approved sale is written into the payments of the orders that have none yet
	public function storeTransactionId(Order $Order, string $paynet_id): void {
		if (!preg_match('/^[1-9]\d{0,19}$/', $paynet_id))
			return;

		try {
			foreach ($Order->getOrderPaymentCollection() as $Payment)
				if ('' === (string)$Payment->transaction_id && (string)$Payment->payment_method === (string)$this->displayName) {
					$Payment->transaction_id = $paynet_id;
					$Payment->update();
				}
		}
		catch (\Throwable $e)
			{ error_log('Payneteasy: the payment id of order '.(int)$Order->id.' was not stored ('.get_class($e).')'); }
	}

	# What the gateway says about the attempts of the order, newest first.
	# Returns [ state, $status (the answer deciding), $html (the 3-D Secure page of the gateway), $failed ]
	# state: paid | mismatch | reversed | declined | processing | unknown | none
	public function settle(Order $Order, ?string $notifiedId): array {
		# a card sale without an answer: the gateway is asked for it by the order number first; a signed notification
		# names its sale itself and is checked by its id below
		if ($notifiedId === null && self::hasMarker((int)$Order->id))
			$this->resolveMarker($Order);

		$ids = self::attemptIds((int)$Order->id);
		$adoptable = $notifiedId !== null && preg_match('/^[1-9]\d{0,19}$/', $notifiedId) && !in_array($notifiedId, $ids, true);

		[ $approved, $mismatch, $declined, $processing, $html, $failed, $unusable, $reversed ] = [ null, null, null, false, null, false, false, null ];

		foreach (array_merge($ids, $adoptable ? [ $notifiedId ] : []) as $i => $id) {
			try
				{ $status = self::Api()->status([ 'client_orderid' => (string)$Order->id, 'orderid' => $id ]); }
			catch (\Throwable $e) {
				$failed = true;
				continue;
			}

			# The gateway answers for any id: only an answer about this attempt of this order counts
			$ours = ($status['merchant-order-id'] ?? '') === (string)$Order->id && ($status['paynet-order-id'] ?? '') === $id;

			if ($adoptable && $id === $notifiedId) {
				# an id given by a gateway notification counts only if the gateway knows it for this order and an own mark waits for it
				if (!$ours || !isset($status['transaction-type']) || !self::hasMarker((int)$Order->id))
					continue;

				self::saveAttempt((int)$Order->id, $id, (string)($status['serial-number'] ?? ''), (string)($status['amount'] ?? ''), (string)($status['currency'] ?? ''), 0, true);
			}
			elseif (!$ours) {
				$unusable = true;
				continue;
			}

			$state = trim((string)($status['status'] ?? ''));

			if ($state === 'approved' && strtolower((string)($status['transaction-type'] ?? 'sale')) === 'sale') {
				if (self::isPaidInFull($Order, $status))
					return [ 'paid', $status, null, $failed ];

				$mismatch = $mismatch ?? $status;
			}
			# The money of this sale was returned at the gateway (a refund or a chargeback): it is not a payment, and it
			# is not a decline either: no new sale is made until the shop has checked it
			elseif ($state === 'approved' && in_array(strtolower(trim((string)($status['transaction-type'] ?? ''))), [ 'reversal', 'chargeback' ], true))
				$reversed = $reversed ?? $status;
			elseif (in_array($state, [ 'declined', 'filtered', 'error' ], true))
				$declined = $declined ?? $status;
			elseif ($state !== 'approved') {
				$processing = true;

				if (0 === $i && isset($status['html']) && is_string($status['html']))
					$html = $status['html'];
			}
		}

		if ($mismatch)
			return [ 'mismatch', $mismatch, null, $failed ];

		# the result of a card sale is not known: the order is not declined by an older attempt
		if (self::hasMarker((int)$Order->id))
			return [ 'unknown', null, null, $failed ];

		if ($processing || $failed || $unusable)
			return [ 'processing', null, $html, $failed ];

		if ($reversed)
			return [ 'reversed', $reversed, null, false ];

		return $declined ? [ 'declined', $declined, null, false ] : [ 'none', null, null, false ];
	}

	# A card sale of the order without an answer (a mark without a gateway id): the gateway is asked for the sale by the
	# order number. A sale of this order and its amount that the order does not know yet gets the mark. When the gateway
	# has no other sale of the order and the mark is at least 30 minutes old, the marks are removed and the order may be
	# paid again. Any other answer (several sales with this number, no answer) leaves the mark.
	private function resolveMarker(Order $Order): void {
		$Db = Db::getInstance();
		$t = self::attemptsTable();
		$mark = $Db->getRow("SELECT `id`, `created` FROM `$t` WHERE `merchant_order_id`=".(int)$Order->id.' AND `paynet_order_id`=0 ORDER BY `id` DESC', false);

		if (!$mark)
			return;

		# A mark of an earlier version has no time (0). At its first lookup it gets the time of that lookup, stored minus
		# 10^9 seconds so that it stays known as an old mark: the time of its lost request is not known, so no sale is
		# attached to it, and the 30 minutes run from the first lookup. A real time is always above 10^9 (2001).
		$since = (int)$mark['created'];
		$legacy = $since < 1000000000;

		if ($since <= 0) {
			$since = time();
			$Db->execute("UPDATE `$t` SET `created`=".($since - 1000000000).' WHERE `id`='.(int)$mark['id']);
		}
		elseif ($legacy)
			$since += 1000000000;

		try
			{ $status = self::Api()->statusByOrder((string)$Order->id); }
		catch (\Throwable $e) {
			error_log('Payneteasy: the sale of order '.(int)$Order->id.' was not looked up ('.get_class($e).')');
			return;
		}

		if (($status['merchant-order-id'] ?? '') !== (string)$Order->id)
			return;

		$id = (string)($status['paynet-order-id'] ?? '');
		$known = in_array($id, self::attemptIds((int)$Order->id), true);

		if (preg_match('/^[1-9]\d{0,19}$/', $id) && !$known) {
			# only the sale itself, of a mark with its own time
			if ($legacy || strtolower(trim((string)($status['transaction-type'] ?? ''))) !== 'sale') {
				error_log('Payneteasy: the sale '.$id.' found by the number of order '.(int)$Order->id.' is not attached: '.($legacy ? 'the mark has no time' : 'not a sale'));
				return;
			}

			# The same order number may belong to another shop on the endpoint or to an old database: only a sale of the
			# amount and currency of this order, created around the time of its mark, is taken
			$created = strtotime((string)($status['transaction-date'] ?? ''));

			if (!self::isPaidInFull($Order, $status) || !$created || $created < $since - 600 || $created > $since + 3600) {
				$this->privateNote($Order, 'PaynetEasy: the payment '.$id.' with the number of this order was found in the gateway, but its amount, currency or time does not match the request of this order. It was not attached: check the payments in the PaynetEasy account.');
				return;
			}

			if (self::saveAttempt((int)$Order->id, $id, (string)($status['serial-number'] ?? ''), (string)($status['amount'] ?? ''), (string)($status['currency'] ?? ''), (int)$mark['id']))
				$this->privateNote($Order, 'PaynetEasy: the card payment '.$id.' of this order, whose request got no answer, was found in the gateway and attached to the order.');

			return;
		}

		# the only sale of this number is an attempt the order knows: the request without an answer made no sale
		$error = trim((string)($status['error-message'] ?? ''));
		# (several sales with this number are answered without an id)
		$none = $known || (($status['status'] ?? '') === 'error' && $error === 'ORDER_NOT_FOUND');

		if (!$none) {
			error_log('Payneteasy: the sale of order '.(int)$Order->id.' was not found by its number: '.preg_replace('/[^A-Za-z0-9_ .:-]/', '', substr(($status['status'] ?? '').' '.($status['error-message'] ?? ''), 0, 120)));
			return;
		}

		if (time() - $since < 1800)
			return;

		$Db->execute("DELETE FROM `$t` WHERE `merchant_order_id`=".(int)$Order->id.' AND `paynet_order_id`=0');
		$this->privateNote($Order, 'PaynetEasy: the card payment request of this order got no answer, and 30 minutes later the gateway has no payment of it. The order can be paid again.');
	}

	public function install() {
		if (PHP_VERSION_ID < 70400) {
			$this->_errors[] = $this->l('This module requires PHP 7.4 or newer.');
			return false;
		}

		if (!extension_loaded('curl')) {
			$this->_errors[] = $this->l('You have to enable the cURL extension on your server to install this module');
			return false;
		}

		$OrderState = new OrderState(self::Cfg()->STATE_WAITING_ID);
		$OrderState->name = [];

		foreach (Language::getLanguages() as $language)
			$OrderState->name[$language['id_lang']] = 'Awaiting for payment';

		$OrderState->send_email = false;
		$OrderState->color = '#4169E1';
		$OrderState->hidden = false;
		$OrderState->module_name = $this->name;
		$OrderState->delivery = false;
		$OrderState->logable = false;
		$OrderState->invoice = false;
		$OrderState->unremovable = false;
		$OrderState->save();

		self::Cfg()->STATE_WAITING_ID = $OrderState->id;

		if (PneApi::is_debug_mode())
			[ self::Cfg()->LIVE_URL, self::Cfg()->SANDBOX_URL ] = [ 'https://gate.payneteasy.com/', 'https://sandbox.payneteasy.com/' ];
		
		self::Cfg()->save();

		copy(_PS_MODULE_DIR_.'payneteasypayment/views/img/status-pending.gif', _PS_IMG_DIR_."os/{$OrderState->id}.gif");

		self::ensureSchema();
		self::ensureWindowTable();

		return parent::install()
			&& $this->registerHook('paymentOptions')
			&& $this->registerHook('actionOrderStatusPostUpdate')
			&& $this->registerHook('displayOrderConfirmation')
			&& $this->registerHook('displayPaymentReturn');
	}

	public function uninstall() {
		$OrderState = new OrderState(self::Cfg()->STATE_WAITING_ID);
		unlink(_PS_IMG_DIR_."os/{$OrderState->id}.gif");
		$OrderState->delete();

		self::Cfg()->uninstall();

		return $this->unregisterHook('paymentOptions')
			&& $this->unregisterHook('actionOrderStatusPostUpdate')
			&& $this->unregisterHook('displayOrderConfirmation')
			&& $this->unregisterHook('displayPaymentReturn')
			&& parent::uninstall();
	}

	public function getContent() {
		$output = $this->context->smarty->fetch($this->local_path . 'views/templates/admin/configure.tpl');

		if (Tools::isSubmit('submitPayneteasypaymentModule')) {
			if (count($errors = self::Cfg()->save_input($has_changes)))
				$output .= $this->displayError(join("<br>", $errors));
			elseif ($has_changes)
				$output .= $this->displayConfirmation($this->l('Settings updated'));
			else
				$output .= $this->displayWarning($this->l('No changes'));
		}
		else
			$output .= '<br />';

		$this->context->controller->addJS($this->_path . 'views/js/admin_settings.js');
		Media::addJsDef([ 'pneAdminSettings' => [ 'row_selector' => '.form-group' ] ]);

		$this->context->smarty->assign('module_dir', $this->_path);

		return $output.$this->renderForm();
	}

	public function renderForm() {
		$Helper = new HelperForm();

		$Helper->show_toolbar = false;
		$Helper->table = $this->table;
		$Helper->module = $this;
		$Helper->default_form_language = $this->context->language->id;
		$Helper->allow_employee_form_lang = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG', 0);

		$Helper->identifier = $this->identifier;
		$Helper->submit_action = 'submitPayneteasypaymentModule';
		$Helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false)."&configure={$this->name}&tab_module={$this->tab}&module_name={$this->name}";
		$Helper->token = Tools::getAdminTokenLite('AdminModules');

		$Helper->tpl_vars = [
			'fields_value' => self::Cfg()->form_values(),
			'languages' => $this->context->controller->getLanguages(),
			'id_language' => $this->context->language->id ];

		return $Helper->generateForm([ $this->getConfigForm() ]);
	}

	public function getConfigForm(): array {
		$orderStates = (new OrderState())->getOrderStates($this->context->language->id);
		$default_order_state = [[ 'id_order_state' => '0', 'name' => $this->l('Select')]];
		$orderStates = array_merge($default_order_state, $orderStates);

		$hidden[self::Cfg()->IS_LIVE ? 'SANDBOX' : 'LIVE'] = $hidden[self::Cfg()->IS_MULTICURR ? 'SINGLE' : 'MULTI'] = ' style="display:none"';
		$endpointid_label = self::Cfg()->IS_MULTICURR ? 'Endpoint Group ID' : 'Endpoint ID';

		$arr = [
			'form' => [
				'legend' => [ 'title' => $this->l('Settings'), 'icon' => 'icon-cogs' ],
				'input' => [
					[ 'type' => 'checkbox',
						'name' => 'IS',
						'label' => $this->l('Live mode'),
						'desc' => sprintf('<span id="pne_is_live_desc_off">%s</span><span id="pne_is_live_desc_on">%s</span>',
							$this->l('Sandbox mode is on'),
							$this->l('Live mode is on')),
						'values' => [ 'id' => 'id', 'name' => 'label',
							'query' => [ [ 'id' => 'LIVE', 'label' => $this->l('Enable live mode') ] ] ] ],
					[ 'type' => 'checkbox',
						'name' => 'IS',
						'label' => $this->l('Multiple currencies'),
						'desc' => sprintf('<span class="pne_is_multi_off">%s</span><span class="pne_is_multi_on">%s</span>',
							$this->l('Single currency mode'),
							$this->l('Multicurrency mode')),
						'values' => [ 'id' => 'id', 'name' => 'label',
							'query' => [ [ 'id' => 'MULTICURR', 'label' => $this->l('Support multiple currencies') ] ] ] ],
					[ 'type' => 'text',
						'name' => 'SANDBOX_URL',
						'label' => $this->l('Gateway URL (SANDBOX)'),
						'desc' => $this->l('Sandbox\'s API URL, e.g. https://sandbox.payneteasy.com/'),
						'placeholder' => $this->l('Enter sandbox url'),
						'required' => true ],
					[ 'type' => 'text',
						'name' => 'SANDBOX_END_POINT',
						'label' => sprintf('<span class="pne_is_multi pne_endpointid_label">%s</span>', $this->l($endpointid_label)),
						'desc' => sprintf('<span class="pne_endpointid_label">%s</span>', $this->l("Sandbox's $endpointid_label is required to call the API")),
						'placeholder' => $this->l('Enter sandbox Endpoint ID or Endpoint Group ID'),
						'required' => true ],
					[ 'type' => 'text',
						'name' => 'SANDBOX_LOGIN',
						'label' => $this->l('Login'),
						'desc' => $this->l('Sandbox\'s Login is required to call the API'),
						'placeholder' => $this->l('Enter sandbox Login'),
						'required' => true ],
					[ 'type' => 'text',
						'name' => 'SANDBOX_CONTROL_KEY',
						'label' => $this->l('Control key'),
						'desc' => $this->l('Sandbox\'s Control key is required to call the API'),
						'placeholder' => $this->l('Enter sandbox Control key'),
						'required' => true ],
					[ 'type' => 'text',
						'name' => 'LIVE_URL',
						'label' => $this->l('Gateway URL (LIVE)'),
						'desc' => $this->l('Merchant\'s API URL, e.g. https://gate.payneteasy.com/'),
						'placeholder' => $this->l('Enter live url'),
						'required' => true ],
					[ 'type' => 'text',
						'name' => 'LIVE_END_POINT',
						'label' => sprintf('<span class="pne_is_multi pne_endpointid_label">%s</span>', $this->l($endpointid_label)),
						'desc' => sprintf('<span class="pne_endpointid_label">%s</span>', $this->l("Merchant's $endpointid_label is required to call the API")),
						'placeholder' => $this->l('Enter live Endpoint ID or Endpoint Group ID'),
						'required' => true ],
					[ 'type' => 'text',
						'name' => 'LIVE_LOGIN',
						'label' => $this->l('Login'),
						'desc' => $this->l('Merchant\'s Login is required to call the API'),
						'placeholder' => $this->l('Enter live Login'),
						'required' => true ],
					[ 'type' => 'text',
						'name' => 'LIVE_CONTROL_KEY',
						'label' => $this->l('Control key'),
						'desc' => $this->l('Merchant\'s Control key is required to call the API'),
						'placeholder' => $this->l('Enter live Control key'),
						'required' => true ],
					[ 'type' => 'checkbox',
						'name' => 'IS',
						'label' => $this->l('Integration method'),
						'desc' => $this->l('Direct or Form'),
						'values' => [ 'id' => 'id', 'name' => 'label',
							'query' => [ [ 'id' => 'FORM', 'label' => $this->l('Form') ] ] ] ],
					[ 'type' => 'select',
						'name' => 'CANCEL_STATE',
						'id' => 'CANCEL_STATE',
						'label' => $this->l('Cancel order state for refund'),
						'desc' => $this->l('Select the order status for automatic refund'),
						'options' => [
							'name' => 'name',
							'id' => 'id_order_state',
							'query' => $orderStates ] ] ],
				'submit' => [ 'title' => $this->l('Save') ]  ] ];

			if (PneApi::is_debug_mode()) {
				array_push($arr['form']['input'],
					[ 'type' => 'switch',
						'name' => 'DEBUG_TRACE',
						'label' => $this->l('DEBUG: Trace requests'),
						'desc' => $this->l('Debug flag: write requests and responses trace to server errorlog'),
						'values' => [
								[ 'id' => 'trace_on', 'value' => PneApi::DEBUG_TRACE_REQUESTS, 'label' => $this->l('On') ],
								[ 'id' => 'trace_off', 'value' => 0, 'label' => $this->l('Off') ] ] ],
					[ 'type' => 'switch',
						'name' => 'DEBUG_FAKE',
						'label' => $this->l('DEBUG: Fake requests'),
						'desc' => $this->l('Debug flag: imitate server requests and responses (countermands responses trace)'),
						'values' => [
								[ 'id' => 'fake_on', 'value' => PneApi::DEBUG_FAKE_REQUESTS, 'label' => $this->l('On') ],
								[ 'id' => 'fake_off', 'value' => 0, 'label' => $this->l('Off') ] ] ]);
			}

			return $arr;
	}

	public function hookPaymentOptions($params) {
		$cart = $params['cart'];

		if (!self::isSupported() || !Validate::isLoadedObject($cart) || !$this->checkCurrency($cart))
			return [];

		if (self::Cfg()->IS_FORM) {
			$Option = new \PrestaShop\PrestaShop\Core\Payment\PaymentOption();
			# The start token of the session (checked by the redirect controller) is in the address of the form and in
			# its input: a theme whose checkout does not print the inputs of the option still sends it
			$token = $this->startToken();
			$Option->setModuleName($this->name)
				->setCallToActionText($this->l('Bank card payment (Payneteasy)'))
				->setAction($this->context->link->getModuleLink($this->name, 'redirect', [ 'token' => $token ], true))
				->setInputs([ [ 'type' => 'hidden', 'name' => 'token', 'value' => $token ] ]);
			return [$Option];
		}
		else {
			$paymentOptions = [];
			$paymentOptions[] = $this->getEmbeddedPaymentOption();
			return $paymentOptions;
		}
	}

	private function generateEmbeddedForm() {
		[ $cc, $cvv, $year, $mon, $name ] = self::Cfg()->IS_LIVE
			? [ '', '', '', '', '' ]
			: [ 4444555566661111, 123, date('Y')+2, 12, 'Test Name' ];

		$this->context->smarty->assign([
			'card_number_value'     => $cc,
			'cvv2_value'            => $cvv,
			'expiry_year_value'     => $year,
			'expiry_month_value'    => $mon,
			'printed_name_value'    => $name,
			'cvv_image'             => Media::getMediaPath(_PS_MODULE_DIR_."{$this->name}/views/img/cvv-image.png")]);

		# the start token of the session (checked by the redirect controller) is in the address of the form and in its field
		$token = $this->startToken();
		$this->context->smarty->assign([ 'action' => $this->context->link->getModuleLink($this->name, 'redirect', [ 'option' => 'embedded', 'token' => $token ], true), 'pne_token' => $token ]);

		$html = (string)$this->context->smarty->fetch('module:payneteasypayment/views/templates/front/paymentOptionEmbeddedForm.tpl');

		# A theme may override the template with a copy of an earlier version, which has no token field: the field is
		# added to its form; an override without a form is replaced by the template of the module
		if (false === strpos($html, 'name="token"')) {
			$html = (string)preg_replace('/<form\b[^>]*>/i', '$0<input type="hidden" name="token" value="'.htmlspecialchars($token, ENT_QUOTES, 'UTF-8').'">', $html, 1, $added);

			if (!$added)
				$html = (string)$this->context->smarty->fetch($this->local_path.'views/templates/front/paymentOptionEmbeddedForm.tpl');
		}

		return $html;
	}

	# The token of the payment start: random, kept in the cookie of the shop while it exists, created when the payment
	# options are drawn. A visitor gets it before a customer record exists (checkout modules that draw the payment
	# options before the guest is created). Never logged.
	public function startToken(): string {
		$Cookie = $this->context->cookie;
		$token = isset($Cookie->pne_start_token) ? (string)$Cookie->pne_start_token : '';

		if (!preg_match('/^[0-9a-f]{64}$/', $token)) {
			$token = bin2hex(random_bytes(32));
			$Cookie->pne_start_token = $token;
			# the cookie is sent with this answer (the page is not output yet)
			$Cookie->write();
		}

		return $token;
	}

	# The start token given by a request matches the one of the cookie
	public function isStartToken(string $given): bool {
		$Cookie = $this->context->cookie;
		$token = isset($Cookie->pne_start_token) ? (string)$Cookie->pne_start_token : '';

		return preg_match('/^[0-9a-f]{64}$/', $token) && hash_equals($token, $given);
	}

	private function getEmbeddedPaymentOption(): PaymentOption {
		$Option = new PaymentOption();
		$Option->setModuleName($this->name);
		$Option->setCallToActionText($this->l('Bank card payment (Payneteasy)'));
		$Option->setForm($this->generateEmbeddedForm());
		$Option->setAdditionalInformation($this->context->smarty->fetch('module:payneteasypayment/views/templates/front/paymentOptionEmbedded.tpl'));

		return $Option;
	}

	# The module is offered for the cart: its currency is enabled for the module, and the country of the invoice
	# address and the customer group are allowed by the module restrictions (the payment step of the shop checks the same)
	public function isAvailableFor(Cart $Cart): bool {
		if (!$this->checkCurrency($Cart))
			return false;

		foreach (Module::getPaymentModules() ?: [] as $row)
			if ((string)($row['name'] ?? '') === $this->name)
				return true;

		return false;
	}

	public function checkCurrency(Cart $Cart): bool {
		$Currency = new Currency($Cart->id_currency);
		$currencies_module = $this->getCurrency($Cart->id_currency);

		if (empty($currencies_module))
			return false;

		foreach ($currencies_module as $currency_module)
			if ($Currency->id == $currency_module['id_currency'])
				return true;

		return false;
	}

	public function hookDisplayPaymentReturn(array $params): string {
		if (empty($params['order']))
			return '';

		$Order = $params['order'];

		if (!Validate::isLoadedObject($Order) || $Order->module != $this->name)
			return '';

		$transaction = '';

		if ($Order->getOrderPaymentCollection()->count()) {
			$OrderPayment = $Order->getOrderPaymentCollection()->getFirst();
			$transaction = $OrderPayment->transaction_id; }

		$this->context->smarty->assign([
			'moduleName' => $this->name,
			'transaction' => $transaction ]);

		return $this->display(__FILE__, 'views/templates/hook/displayPaymentReturn.tpl');
	}

	# What the status of the payment shows after its refund request: done (the last operation is the refund, approved,
	# and the refunded total of the payment grew by its amount), refused (the refund was declined) or unknown (no
	# status, the refund is not visible yet or still in progress). The status is asked a few times with a pause.
	private function refundOutcome(Order $Order, string $id, array $before): string {
		$cents = function($v) { return is_scalar($v) && preg_match('/^\d+(\.\d{1,2})?$/', trim((string)$v)) ? (int)round((float)trim((string)$v) * 100) : null; };
		[ $amount, $refunded ] = [ $cents($before['amount'] ?? ''), $cents($before['total-reversal-amount'] ?? '0') ?? 0 ];

		for ($i = 0; $i < 3; $i++) {
			if ($i)
				sleep(2);

			try
				{ $status = self::Api()->status([ 'client_orderid' => (string)$Order->id, 'orderid' => $id ]); }
			catch (PneUnknownResultException $e)
				{ break; } # the gateway does not answer now: no more waiting in the admin page
			catch (\Throwable $e)
				{ continue; }

			if (($status['merchant-order-id'] ?? '') !== (string)$Order->id || ($status['paynet-order-id'] ?? '') !== $id
					|| strtolower(trim((string)($status['transaction-type'] ?? ''))) !== 'reversal')
				continue;

			$state = trim((string)($status['status'] ?? ''));

			if (in_array($state, [ 'declined', 'filtered', 'error' ], true))
				return 'refused';

			if ('approved' === $state) {
				$total = $cents($status['total-reversal-amount'] ?? '');

				return null !== $amount && null !== $total && $total - $refunded === $amount ? 'done' : 'unknown';
			}
		}

		return 'unknown';
	}

	public function hookActionOrderStatusPostUpdate($params) {
		$lock = null;

		if (!self::isSupported())
			return;

		try {
			$cancel = (int)self::Cfg()->CANCEL_STATE;
			$OrderState = $params['newOrderStatus'] ?? null;
			$Order = new Order((int)($params['id_order'] ?? 0));

			if ($cancel <= 0 || !is_object($OrderState) || (int)$OrderState->id !== $cancel || !Validate::isLoadedObject($Order) || $Order->module !== $this->name)
				return;

			# A cart split into several orders is paid by one sale for all of them: no automatic refund (it would return
			# the money of the other orders too), the merchant refunds it and updates the orders; every order gets the note
			if ($this->otherOrderIds($Order)) {
				$ids = [];

				foreach ($this->cartOrderIds($Order) as $cart_order_id)
					$ids = array_merge($ids, self::attemptIds($cart_order_id));

				$this->noteCart($Order, 'PaynetEasy: this order is part of a cart split into several orders (orders '.implode(', ', $this->cartOrderIds($Order))
					.'), paid by '.($ids ? 'the PaynetEasy payment '.implode(', ', array_unique($ids)) : 'one PaynetEasy payment').' for the whole cart. The automatic refund'
					.' was not requested: if the cart was paid, refund it manually in the PaynetEasy account and update the other orders of the cart.');
				return;
			}

			# one refund of the order at a time
			if (!self::lock($lock = 'payneteasy_order_'.(int)$Order->id, 30)) {
				$lock = null;
				$this->privateNote($Order, 'PaynetEasy: the automatic refund was not requested, the order is being processed. Refund the payment in the PaynetEasy account if it was paid.');
				return;
			}

			# the money of the approved sale goes back once: the gateway tells a sale from its refund
			$refunded = $failed = false;

			foreach (self::attemptIds((int)$Order->id) as $id) {
				try
					{ $status = self::Api()->status([ 'client_orderid' => (string)$Order->id, 'orderid' => $id ]); }
				catch (\Throwable $e) {
					$failed = true;
					continue;
				}

				if (($status['merchant-order-id'] ?? '') !== (string)$Order->id || ($status['paynet-order-id'] ?? '') !== $id
						|| ($status['status'] ?? '') !== 'approved' || strtolower((string)($status['transaction-type'] ?? 'sale')) !== 'sale')
					continue;

				$pid = preg_replace('/\D/', '', $id);

				try
					{ $response = self::Api()->return([ 'client_orderid' => (string)$Order->id, 'orderid' => $id, 'amount' => (string)$status['amount'],
						'currency' => (string)$status['currency'], 'comment' => $this->l('Order cancel') ]); }
				catch (\Throwable $e) {
					# The request did not leave or the gateway refused it (an error answer): the refund was not made
					if ($e instanceof PneException && !($e instanceof PneUnknownResultException)) {
						$this->privateNote($Order, 'PaynetEasy: the refund request of the payment '.$pid.' was not accepted (not sent or refused by the gateway). The refund was not made: refund the payment in the PaynetEasy account.');
						return;
					}

					# No answer to a request that may have reached the gateway: the status of the payment tells whether the refund was made
					$response = null;
				}

				if (null !== $response && ($response['type'] ?? '') === 'error') {
					$this->privateNote($Order, 'PaynetEasy: the gateway refused the refund of the payment '.$pid.'. The refund was not made: refund the payment in the PaynetEasy account.');
					return;
				}

				$outcome = $this->refundOutcome($Order, $id, $status);

				if ('done' === $outcome)
					$this->privateNote($Order, 'PaynetEasy: the refund of the payment '.$pid.' was made ('.preg_replace('/[^0-9.]/', '', (string)$status['amount']).' '.preg_replace('/[^A-Za-z]/', '', (string)$status['currency']).').');
				elseif ('refused' === $outcome)
					$this->privateNote($Order, 'PaynetEasy: the gateway declined the refund of the payment '.$pid.'. The refund was not made: refund the payment in the PaynetEasy account.');
				elseif (null === $response)
					$this->privateNote($Order, 'PaynetEasy: no answer to the refund request of the payment '.$pid.', and its status does not show the refund yet. The refund may have been made: check it in the PaynetEasy account before refunding again.');
				else
					$this->privateNote($Order, 'PaynetEasy: the refund of the payment '.$pid.' was accepted by the gateway, its result is not shown yet. Check it in the PaynetEasy account before refunding again.');

				$refunded = true;
				break;
			}

			if (!$refunded && ($failed || self::hasMarker((int)$Order->id)))
				$this->privateNote($Order, 'PaynetEasy: the payment of the order could not be checked or its result is not known, the automatic refund was not requested. Check the payment in the PaynetEasy account.');
		}
		catch (\Throwable $e) {
			error_log('Payneteasy: automatic refund failed: '.get_class($e));

			if (isset($Order) && Validate::isLoadedObject($Order))
				$this->privateNote($Order, 'PaynetEasy: the automatic refund failed, refund the payment in the PaynetEasy account.');
		}
		finally {
			if (null !== $lock)
				self::unlock($lock);
		}
	}

	public function hookDisplayOrderConfirmation(array $params) {
		if (!$this->active)
			return false;

		$Order = $params['order'];

		if (strcasecmp($Order->module, 'payneteasypayment'))
			return false;

		# "confirmed" only for a paid order (PS_OS_PAYMENT and the states the shop moves it to later); an order that
		# waits for the result of its payment is not shown as declined either
		$current = (int)$Order->getCurrentState();
		$paid = array_map(function($k) { return (int)Configuration::get($k); }, [ 'PS_OS_PAYMENT', 'PS_OS_OUTOFSTOCK_PAID', 'PS_OS_PREPARATION', 'PS_OS_SHIPPING', 'PS_OS_DELIVERED' ]);
		$waiting = [ (int)self::Cfg()->STATE_WAITING_ID, (int)Configuration::get('PS_OS_OUTOFSTOCK_UNPAID') ];
		# a custom state the shop marks as paid counts too, but never a refunded or cancelled order
		$State = $Order->getCurrentOrderState();
		$notPaid = array_map(function($k) { return (int)Configuration::get($k); }, [ 'PS_OS_REFUND', 'PS_OS_CANCELED', 'PS_OS_ERROR' ]);
		$customPaid = $State && !empty($State->paid) && !in_array($current, array_merge($notPaid, $waiting), true);

		if (in_array($current, $paid, true) || $customPaid)
			$this->context->smarty->assign('status', 'ok');
		elseif ($current === (int)Configuration::get('PS_OS_ERROR'))
			$this->context->smarty->assign('status', 'failed');
		else
			$this->context->smarty->assign([ 'status' => 'other', 'pne_text' => $this->customerText(in_array($current, $waiting, true) ? 'unknown' : 'check') ]);

		$this->context->smarty->assign(
			[ 'id_order' => $Order->id,
				'params' => $params,
				'total' => $this->displayPrice($Order->getOrdersTotalPaid(), new Currency($Order->id_currency), false) ]
		);

		return $this->context->smarty->fetch('module:payneteasypayment/views/templates/hook/displayOrderConfirmation.tpl');
	}

	private function displayPrice($price, Currency $Currency) {
		if (method_exists('Tools','displayPrice'))
			return Tools::displayPrice($price, $Currency);

		return $this->context->getCurrentLocale()->formatPrice($price, $Currency->iso_code);
	}
}

?>
