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
			'pne_text' => $this->module->customerText($code),
			'pne_cancelled' => in_array($code, [ 'not_accepted', 'declined' ], true) ]);

		$this->setTemplate('module:payneteasypayment/views/templates/front/error-page.tpl');
	}
}
