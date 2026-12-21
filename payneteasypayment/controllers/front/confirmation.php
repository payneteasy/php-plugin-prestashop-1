<?php
/**
 *  @author    Payneteasy
 *  @copyright 2007-2026 Payneteasy
 *  @license   Property of Payneteasy
 */

if (!defined('_PS_VERSION_'))
	exit;

include_once(_PS_MODULE_DIR_.'payneteasypayment'.DIRECTORY_SEPARATOR.'payneteasypayment.php');

# The return of the customer and the server notification of the gateway. Nothing of the result is taken
# from the request: the status always comes from the answer of the gateway to a signed status request.
class PayneteasypaymentConfirmationModuleFrontController extends ModuleFrontController {
	public function initContent() {
		# Any error of the shop (the database, a module on the change of the order status): the gateway is answered
		# with an error and repeats the notification, the customer is told that the result is not known yet
		try
			{ $this->respond(); }
		catch (\Throwable $e) {
			error_log('Payneteasy: the response to the gateway or the customer failed ('.get_class($e).' at '.basename($e->getFile()).':'.$e->getLine().')');

			if ((string)$this->scalar('callback') === '1')
				$this->answer('error', 503);

			Tools::redirect($this->context->link->getModuleLink('payneteasypayment', 'error', [ 'code' => 'unknown' ], true));
		}
	}

	private function respond(): void {
		parent::initContent();

		$isCallback = (string)$this->scalar('callback') === '1';
		$Order = new Order((int)$this->scalar('order_id'));

		# An unknown order, another module's order or a wrong key: the same answer as for any other request
		$Cart = Validate::isLoadedObject($Order) && $Order->module === $this->module->name ? new Cart((int)$Order->id_cart) : null;

		if (!$Cart || !Validate::isLoadedObject($Cart) || !hash_equals((string)$Cart->secure_key, (string)$this->scalar('secure_key')) || '' === (string)$Cart->secure_key)
			$isCallback ? $this->answer('OK') : Tools::redirect('index.php?controller=order&step=1');

		Payneteasypayment::ensureSchema();

		# One response per order at a time; the gateway's notification waits longer than a card sale can run (60 seconds)
		$lock = 'payneteasy_order_'.(int)$Order->id;

		if (!Payneteasypayment::lock($lock, $isCallback ? 75 : 30)) {
			if ($isCallback)
				$this->answer('error', 503);

			$this->wait();
			return;
		}

		try {
			# the order is read again: a parallel response may have changed it while this one waited for the lock
			$Order = new Order((int)$Order->id);
			$notified = $isCallback && $this->isSignedCallback((int)$Order->id) ? (string)$this->scalar('orderid') : null;
			[ $state, $status, $html, $failed ] = $this->module->settle($Order, $notified);

			if ('paid' === $state && !Payneteasypayment::isWaiting($Order) && (int)$Order->getCurrentState() !== (int)Configuration::get('PS_OS_PAYMENT'))
				$this->module->privateNote($Order, 'PaynetEasy: the payment '.preg_replace('/\D/', '', (string)($status['paynet-order-id'] ?? '')).' was approved, but the order has another status now and was not changed. Check the order.');
			elseif ('paid' === $state && Payneteasypayment::isWaiting($Order))
				$Order->setCurrentState((int)Configuration::get('PS_OS_PAYMENT'));
			elseif ('declined' === $state && (int)$Order->getCurrentState() === (int)Payneteasypayment::Cfg()->STATE_WAITING_ID)
				$Order->setCurrentState((int)Configuration::get('PS_OS_ERROR'));
			elseif ('reversed' === $state)
				$this->module->privateNote($Order, 'PaynetEasy: all or part of the money of the payment '.preg_replace('/\D/', '', (string)($status['paynet-order-id'] ?? ''))
					.' was returned at the gateway (refund or chargeback). Check the payment in the PaynetEasy account and the status of the order.');
			elseif ('mismatch' === $state)
				$this->module->privateNote($Order, 'PaynetEasy: the payment '.preg_replace('/\D/', '', (string)($status['paynet-order-id'] ?? ''))
					.' was approved for '.preg_replace('/[^0-9.]/', '', (string)($status['amount'] ?? '')).' '.preg_replace('/[^A-Za-z]/', '', (string)($status['currency'] ?? ''))
					.', which is not the total of the order. The order was not marked as paid, check the payment.');
		}
		finally
			{ Payneteasypayment::unlock($lock); }

		if ($isCallback) {
			# The gateway repeats the notification when it is answered with an error: a failed status request, or a final
			# result the gateway announces that its status does not show yet
			$final = in_array($this->scalar('status'), [ 'approved', 'declined', 'filtered', 'error' ], true) && $this->isSignedCallback((int)$Order->id);
			$retry = !in_array($state, [ 'paid', 'declined', 'mismatch', 'reversed' ], true) && ($failed || ($final && in_array($state, [ 'processing', 'unknown' ], true)));

			$this->answer($retry ? 'error' : 'OK', $retry ? 503 : 200);
		}

		switch ($state) {
			case 'paid':
				Tools::redirect("index.php?controller=order-confirmation&id_cart={$Cart->id}&id_module={$this->module->id}&id_order={$Order->id}&key={$Cart->secure_key}");
				break;

			case 'declined':
				Tools::redirect($this->context->link->getModuleLink('payneteasypayment', 'error', [ 'code' => 'declined' ], true));
				break;

			case 'mismatch':
				Tools::redirect($this->context->link->getModuleLink('payneteasypayment', 'error', [ 'code' => 'check' ], true));
				break;

			case 'reversed':
			case 'unknown':
				Tools::redirect($this->context->link->getModuleLink('payneteasypayment', 'error', [ 'code' => 'unknown' ], true));
				break;

			case 'processing':
				# the 3-D Secure page comes from the answer of the gateway to our own request
				if (is_string($html) && '' !== $html) {
					$this->context->smarty->assign([ 'PROCESSINGHTML' => $html ]);
					$this->setTemplate('module:payneteasypayment/views/templates/front/processing.tpl');
				}
				else
					$this->wait();
				break;

			default:
				# no attempt of the order is known
				Tools::redirect($this->context->link->getModuleLink('payneteasypayment', 'error', [ 'code' => 'error' ], true));
		}
	}

	# A notification of the gateway: sha1(status + orderid + client_orderid + control key)
	private function isSignedCallback(int $order_id): bool {
		$key = (string)Payneteasypayment::Cfg()->{Payneteasypayment::Cfg()->IS_LIVE ? 'LIVE_CONTROL_KEY' : 'SANDBOX_CONTROL_KEY'};
		[ $status, $orderid, $client ] = [ $this->scalar('status'), $this->scalar('orderid'), $this->scalar('client_orderid') ];

		return '' !== $key && '' !== $status && preg_match('/^[1-9]\d{0,19}$/', $orderid) && $client === (string)$order_id
			&& hash_equals(sha1($status.$orderid.$client.$key), strtolower($this->scalar('control')));
	}

	# A request value as a string: arrays and objects are ignored
	private function scalar(string $name): string
		{ return is_scalar($v = Tools::getValue($name, '')) ? trim((string)$v) : ''; }

	# The customer waits for the result: the page asks again
	private function wait(): void {
		# after many attempts the page stops and tells the customer that the result is not known yet (a JSON string for the script)
		$this->context->smarty->assign('pne_wait_over', json_encode(htmlspecialchars($this->module->customerText('unknown'), ENT_QUOTES, 'UTF-8'), JSON_HEX_TAG | JSON_HEX_AMP));
		$this->setTemplate('module:payneteasypayment/views/templates/front/3ds.tpl');
	}

	/** @return never */
	private function answer(string $text, int $code = 200): void {
		header('Content-Type: text/plain; charset=UTF-8');
		http_response_code($code);
		echo $text;
		exit;
	}
}
