{**
 * Order confirmation page block. Customers never see a payment company's name here.
 * @license AFL-3.0
 *}
<section id="cryptopayments-return">
  {if $cp_waiting}
    <p>{l s='Your order %s is waiting for its crypto payment. If you have not paid yet, or the payment page was closed:' sprintf=[$cp_reference] mod='cryptopayments'}</p>
    <p><a class="btn btn-primary" href="{$cp_pay_url|escape:'htmlall':'UTF-8'}">{l s='Pay now' mod='cryptopayments'}</a></p>
    <p>{l s='Already paid? Your order is updated as soon as the network confirms the payment.' mod='cryptopayments'}</p>
  {elseif $cp_paid}
    <p>{l s='Thank you: the payment for order %s is received.' sprintf=[$cp_reference] mod='cryptopayments'}</p>
  {/if}
</section>
