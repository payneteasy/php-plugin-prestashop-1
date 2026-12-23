{**
 * @author    Payneteasy
 * @copyright 2007-2026 Payneteasy
 * @license   Property of Payneteasy
 *}
{extends file=$layout}
{block name='content'}
    <section id="main">

        {block name='page_header_container'}
            {block name='page_title' hide}
                <header class="page-header">
                    <h1>{$smarty.block.child}</h1>
                </header>
            {/block}
        {/block}

        {block name='page_content_container'}
            <section id="content" class="page-content card card-block">
                {block name='page_content_top'}{/block}
                {block name='page_content'}
                    <div class="payment_error_payneteasypayment">
                        <h1 class="text-xs-center">{$pne_title|escape:'html':'UTF-8'}</h1>
                        <h2 class="text-xs-center">{$pne_text|escape:'html':'UTF-8'}</h2>
                        {if $pne_retry}<p class="text-xs-center"><a href="{$link->getPageLink('order', true)|escape:'html':'UTF-8'}" class="btn btn-primary">{l s='Back to payment' mod='payneteasypayment'}</a></p>{/if}
                        {literal}<script>
                            // a result is shown: the counter of the waiting page starts again next time
                            try { Object.keys(sessionStorage).forEach(function (k) { if (k.indexOf('pne_wait') === 0) sessionStorage.removeItem(k) }) } catch (e) {}
                        </script>{/literal}
                    </div>
                {/block}
            </section>
        {/block}

        {block name='page_footer_container'}
            <footer class="page-footer">
                {block name='page_footer'}
                    <!-- Footer content -->
                {/block}
            </footer>
        {/block}

    </section>
{/block}
