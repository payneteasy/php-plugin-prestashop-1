{**
 * @author    Payneteasy
 * @copyright 2007-2026 Payneteasy
 * @license   Property of Payneteasy
 *}
<section id="{$moduleName}-displayPaymentReturn">
    {if !empty($transaction)}
        <p>{l s='Your transaction reference is %transaction%.' mod='payneteasypayment' sprintf=['%transaction%' => $transaction]}</p>
    {/if}
</section>
