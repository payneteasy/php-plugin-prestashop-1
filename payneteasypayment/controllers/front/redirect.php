<?php
/**
 *  @author    Payneteasy
 *  @copyright 2007-2026 Payneteasy
 *  @license   Property of Payneteasy
 */

if (!defined('_PS_VERSION_'))
	exit;

include_once(_PS_MODULE_DIR_.'payneteasypayment'.DIRECTORY_SEPARATOR.'payneteasypayment.php');

use Payneteasy\PneException;
use Payneteasy\PneUnknownResultException;

class PayneteasypaymentRedirectModuleFrontController extends ModuleFrontController {
	# TRUE while an attempt of the order may be paid: until it is known that no earlier attempt is paid, and
	# from the card sale request until it is known that it was not made. A payment form the customer has not
	# got yet is not a payment.
	/** @var bool */
	private $maybeSold = true;

	# The change for the other orders of a cart split into several orders (waiting | declined), made after the lock of
	# the order is released: two locks are never held together
	/** @var Order|null */
	private $othersOf = null;
	/** @var string */
	private $othersResult = '';

	public function postProcess(): void {
		# Any error of the shop (the database, a module on the change of the order status): the customer gets a text,
		# the result is not known when the sale may have left
		try
			{ $this->start(); }
		catch (\Throwable $e) {
			error_log('Payneteasy: the start of the payment failed ('.get_class($e).' at '.basename($e->getFile()).':'.$e->getLine().')');
			$this->go($this->errorLink($this->maybeSold ? 'unknown' : 'error'));
		}
	}

	# the payment is started by the form of the checkout (POST), never by an address
	private function start(): void {
		$Cart = $this->context->cart;

		if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !$this->module->active || !Validate::isLoadedObject($Cart) || !$Cart->id_customer
				|| !$Cart->id_address_delivery || !Validate::isLoadedObject(new Customer((int)$Cart->id_customer)))
			$this->go('index.php?controller=order&step=1');

		# The payment form of the checkout sends the start token of the session (in its field and in its address): a page
		# of another site can not start a payment (no order is created from the cart, no sale is made without it). The
		# cart is the cart of the customer of the session (a guest has an own customer record when the form is sent).
		$token = $_POST['token'] ?? ($_GET['token'] ?? '');

		if (!is_string($token) || '' === $token || !$this->module->isStartToken($token)) {
			# a theme whose checkout does not print the inputs of the payment option sends no token
			error_log('Payneteasy: the payment start was refused, the form token is '.(is_string($token) && '' !== $token ? 'wrong' : 'missing')
				.' (in form mode the checkout template of the theme has to print the inputs of the payment option)');
			$this->go($this->errorLink('not_accepted'));
		}

		if ((int)$this->context->customer->id !== (int)$Cart->id_customer) {
			error_log('Payneteasy: the payment start was refused, the cart does not belong to the customer of the session');
			$this->go($this->errorLink('not_accepted'));
		}

		# the module pays only a cart it is offered for: a currency enabled for the module, a country and a customer
		# group allowed by its restrictions (the payment step of the shop shows it under the same conditions)
		if (!Payneteasypayment::isSupported() || !$this->module->isAvailableFor($Cart))
			$this->go($this->errorLink('not_accepted'));

		$direct = !Payneteasypayment::Cfg()->IS_FORM;
		$card = $direct ? $this->cardFromPost() : null;

		# an invalid card is not sent anywhere: the customer is told to correct it
		if ($direct && null === $card)
			$this->go($this->errorLink('card'));

		# The order of the cart is created (or found) under the lock of the cart; the payment itself runs under the
		# lock of the order, the same lock the notification of the gateway and the return of the customer take.
		# The two locks are never held together.
		$lock = 'payneteasy_cart_'.(int)$Cart->id;

		if (!Payneteasypayment::lock($lock, 90))
			$this->go($this->errorLink('unknown'));

		try
			{ $order_id = $this->orderOfCart($Cart); }
		finally
			{ Payneteasypayment::unlock($lock); }

		if ($order_id <= 0)
			$this->go($this->errorLink('error'));

		$lock = 'payneteasy_order_'.$order_id;

		if (!Payneteasypayment::lock($lock, 90))
			$this->go($this->errorLink('unknown'));

		try {
			$target = $this->pay($order_id, $Cart, $card);
		}
		finally {
			unset($card);
			Payneteasypayment::unlock($lock);
		}

		# the customer's page does not depend on it: an order not updated now is updated by the next result
		if (null !== $this->othersOf)
			$this->module->applyToOtherOrders($this->othersOf, $this->othersResult);

		$this->go($target);
	}

	# The order of the cart: the existing one or a new one waiting for payment; 0 when it can not be created
	private function orderOfCart(Cart $Cart): int {
		$order_id = Payneteasypayment::orderIdByCart((int)$Cart->id);

		if (!$order_id) {
			try
				{ $this->module->validateOrder((int)$Cart->id, Payneteasypayment::Cfg()->STATE_WAITING_ID, (float)$Cart->getOrderTotal(), $this->module->displayName, null, [], (int)$Cart->id_currency, false, $Cart->secure_key); }
			catch (\Throwable $e) {
				error_log('Payneteasy: the order of the cart '.(int)$Cart->id.' was not created ('.get_class($e).')');
				return 0;
			}

			$order_id = Payneteasypayment::orderIdByCart((int)$Cart->id);
		}

		return $order_id;
	}

	# Starts the payment under the lock of the order and returns the address the customer goes to
	private function pay(int $order_id, Cart $Cart, ?array $card): string {
		$Module = $this->module;
		$direct = null !== $card;

		$Order = Payneteasypayment::freshOrder($order_id);

		if (!Validate::isLoadedObject($Order) || (int)$Order->id_customer !== (int)$Cart->id_customer || $Order->module !== $Module->name)
			return $this->errorLink('error');

		# Only an order that waits for payment (also an order of goods out of stock, or one failed by an attempt) is
		# paid, never with a new sale otherwise: an order in a paid state now (also by the shop) gets the confirmation
		# page of the shop, any other (cancelled, refunded) the text that the shop checks it
		if (!Payneteasypayment::isWaiting($Order) && (int)$Order->getCurrentState() !== (int)Configuration::get('PS_OS_OUTOFSTOCK_UNPAID')) {
			$State = $Order->getCurrentOrderState();

			return Validate::isLoadedObject($State) && $State->paid
				? $this->context->link->getPageLink('order-confirmation', true, null, [ 'id_cart' => (int)$Cart->id, 'id_module' => (int)$Module->id, 'id_order' => (int)$Order->id, 'key' => (string)$Cart->secure_key ])
				: $this->errorLink('check');
		}

		# An earlier attempt of the order is paid, still in progress or has an unknown result: no second sale,
		# the customer gets the page of the result of the order
		if (Payneteasypayment::attemptIds($order_id) || Payneteasypayment::hasMarker($order_id)) {
			[ $state, $status ] = $Module->settle($Order, null);

			# a returned payment or another amount is noted for the merchant at once: the customer may not open the next page
			$Module->noteSettled($Order, $state, $status);

			if ($state !== 'declined' && $state !== 'none')
				return $this->resultLink($Order);
		}

		# no earlier attempt is paid: nothing is sold until the new sale request
		$this->maybeSold = false;

		# a declined order is paid again: it waits for the result of the new sale
		if (in_array((int)$Order->getCurrentState(), [ (int)Configuration::get('PS_OS_ERROR') ], true)) {
			$Order->setCurrentState((int)Payneteasypayment::Cfg()->STATE_WAITING_ID);
			# the other orders of the cart are paid by the same sale
			[ $this->othersOf, $this->othersResult ] = [ $Order, 'waiting' ];
		}

		[ $marker, $requested, $data ] = [ 0, false, [] ];

		try {
			# The mark of a card sale is written before the request: if no answer comes back, the card may have been charged
			if ($direct)
				$marker = Payneteasypayment::addMarker($order_id);

			$data = $this->saleData($Order, $Cart, $card ?? []);
			$Api = Payneteasypayment::Api();
			$requested = true;
			$this->maybeSold = $direct;
			$sale = $Api->sale($data);
		}
		catch (\Throwable $e) {
			# A card sale whose request may have left and has no usable answer: the mark stays, the order waits
			if ($marker && $requested && ($e instanceof PneUnknownResultException || !($e instanceof PneException))) {
				error_log('Payneteasy: no usable answer to the card sale of order '.$order_id.' ('.get_class($e).' at '.basename($e->getFile()).':'.$e->getLine().($e instanceof \Error ? ': '.preg_replace('/[^A-Za-z0-9 $#(),:.\'_-]/', '', substr($e->getMessage(), 0, 200)) : '').')');
				$Module->privateNote($Order, 'PaynetEasy: no answer from the gateway to the card sale. Check the payment in the PaynetEasy account before taking another one.');
				return $this->errorLink('unknown');
			}

			# The request did not leave or was refused: nothing was sold
			$this->maybeSold = false;

			if ($marker)
				Payneteasypayment::removeMarker($marker);

			return $this->fail($Order, 'not_accepted');
		}

		$paynet_id = (string)($sale['paynet-order-id'] ?? '');

		if (!preg_match('/^[1-9]\d{0,19}$/', $paynet_id)) {
			# an answer without a gateway id: a clear refusal frees the order, any other answer of a card sale does not
			if ($marker && !in_array($sale['type'] ?? '', [ 'error', 'validation-error' ], true)) {
				error_log('Payneteasy: the answer to the card sale of order '.$order_id.' is not clear');
				$Module->privateNote($Order, 'PaynetEasy: the answer to the card sale is not clear. Check the payment in the PaynetEasy account before taking another one.');
				return $this->errorLink('unknown');
			}

			$this->maybeSold = false;

			if ($marker)
				Payneteasypayment::removeMarker($marker);

			return $this->fail($Order, 'not_accepted');
		}

		try {
			$stored = Payneteasypayment::saveAttempt($order_id, $paynet_id, (string)($sale['serial-number'] ?? ''), (string)$data['amount'], (string)$data['currency'], $marker);
		}
		catch (\Throwable $e)
			{ $stored = false; }

		unset($card);

		if (!$stored) {
			error_log('Payneteasy: the attempt of order '.$order_id.' was not stored');
			$Module->privateNote($Order, 'PaynetEasy: the payment '.preg_replace('/\D/', '', $paynet_id).' was created, but it could not be stored in the shop. Check the payment in the PaynetEasy account.');

			# A card sale keeps its mark: the gateway's notification brings the id to the order. A payment form
			# that can not be tracked is not shown.
			if (!$marker)
				return $this->fail($Order, 'not_accepted');

			return $this->errorLink('unknown');
		}

		$url = (string)($sale['redirect-url'] ?? '');

		return strpos($url, 'https://') === 0 ? $url : $this->resultLink($Order);
	}

	# The order is failed and the customer is told so; the sale did not start
	private function fail(Order $Order, string $code): string {
		if (Payneteasypayment::isWaiting($Order)) {
			$Order->setCurrentState((int)Configuration::get('PS_OS_ERROR'));
			[ $this->othersOf, $this->othersResult ] = [ $Order, 'declined' ];
		}

		return $this->errorLink($code);
	}

	private function errorLink(string $code): string
		{ return $this->context->link->getModuleLink('payneteasypayment', 'error', [ 'code' => $code ], true); }

	private function resultLink(Order $Order): string
		{ return $this->context->link->getModuleLink('payneteasypayment', 'confirmation', [ 'order_id' => (int)$Order->id, 'secure_key' => (string)$Order->secure_key ], true); }

	# The card from the posted form: only scalar values of the right shape, otherwise null
	private function cardFromPost(): ?array {
		$field = function(string $k): string { return is_scalar($v = $_POST[$k] ?? '') ? trim((string)$v) : ''; };

		$card = [
			'credit_card_number' => preg_replace('/\D+/', '', $field('credit_card_number')),
			'card_printed_name' => $field('card_printed_name'),
			'expire_month' => $field('expire_month'),
			'expire_year' => $field('expire_year'),
			'cvv2' => $field('cvv2') ];

		if (!preg_match('/^\d{12,19}$/', $card['credit_card_number']) || !preg_match('/^(0?[1-9]|1[0-2])$/', $card['expire_month'])
				|| !preg_match('/^(\d{2}|\d{4})$/', $card['expire_year']) || !preg_match('/^\d{3,4}$/', $card['cvv2'])
				|| '' === $card['card_printed_name'] || strlen($card['card_printed_name']) > 64)
			return null;

		$card['expire_month'] = sprintf('%02d', (int)$card['expire_month']);

		return $card;
	}

	private function saleData(Order $Order, Cart $Cart, array $card): array {
		$Address = new Address($Cart->id_address_delivery);
		$Customer = new Customer((int)$Cart->id_customer);

		$_fn_Url = function($type='confirmation', array $extra=[]) use ($Order, $Cart) { return $this->context->link->getModuleLink('payneteasypayment', $type, array_merge([ 'order_id' => (int)$Order->id, 'secure_key' => (string)$Cart->secure_key ], $extra), true); };

		$data = [
			'client_orderid' => (string)$Order->id,
			'order_desc' => $this->module->l('Order on ').Configuration::get('PS_SHOP_NAME'),
			'amount' => number_format((float)$Order->getOrdersTotalPaid(), 2, '.', ''),
			'currency' => (new Currency((int)$Order->id_currency))->iso_code,
			'address1' => $Address->address1,
			'city' => $Address->city,
			'zip_code' => $Address->postcode ? $Address->postcode : '00000',
			'country' => Country::getIsoById($Address->id_country),
			'state' => $this->getStateIsoById((int)$Address->id_state),
			'phone' => $Address->phone_mobile ? $Address->phone_mobile : $Address->phone,
			'email' => $Customer->email,
			'ipaddress' => Tools::getRemoteAddr(),
			'first_name' => $Customer->firstname,
			'last_name' => $Customer->lastname,
			'redirect_success_url' => $_fn_Url(),
			'redirect_fail_url' => $_fn_Url(),
			'redirect_url' => $_fn_Url(),
			'server_callback_url' => $_fn_Url('confirmation', [ 'callback' => 1 ]) ];

		return $card ? array_merge($data, array_intersect_key($card, array_flip([ 'cvv2', 'credit_card_number', 'card_printed_name', 'expire_month', 'expire_year' ]))) : $data;
	}

	/** @return never */
	private function go(string $where): void {
		Tools::redirect($where);
		exit;
	}

	private function getStateIsoById(int $idState): string
		{ return (string)Db::getInstance()->getValue('SELECT `iso_code` FROM `'._DB_PREFIX_.'state` WHERE `id_state`='.$idState); }
}
