<?php
/**
 *  @author    Payneteasy
 *  @copyright 2007-2026 Payneteasy
 *  @license   Property of Payneteasy
 */

if (!defined('_PS_VERSION_'))
	exit;

class PayneteasypaymentErrorModuleFrontController extends ModuleFrontController {
	public function initContent() {
		parent::initContent();

		# The text is chosen here by a code: nothing from the address or the gateway is shown
		$code = is_scalar($c = Tools::getValue('code', '')) ? (string)$c : '';
		$this->context->smarty->assign([
			'pne_title' => $this->module->customerTitle($code),
			'pne_text' => $this->module->customerText($code),
			# the customer may pay again (with another card or method) only when nothing was paid
			'pne_retry' => in_array($code, [ 'not_accepted', 'declined', 'card' ], true) ]);

		$this->setTemplate('module:payneteasypayment/views/templates/front/error-page.tpl');
	}
}
