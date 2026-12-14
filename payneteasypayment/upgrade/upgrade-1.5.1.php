<?php
/**
 *  @author    Payneteasy
 *  @copyright 2007-2026 Payneteasy
 *  @license   Property of Payneteasy
 */

if (!defined('_PS_VERSION_'))
	exit;

# The attempts table gets its own key (the gateway id may be 0 for a sale with an unknown result) and a 64 bit gateway id
function upgrade_module_1_5_1($module) {
	return Payneteasypayment::ensureSchema();
}
