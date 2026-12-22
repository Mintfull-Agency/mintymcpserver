{**
 * Unsubscribe page of the thank-you and goodwill e-mails (customer_message_send), in the shop theme.
 * Override it in themes/<theme>/modules/mintymcpserver/views/templates/front/unsubscribe.tpl if needed.
 *}
{extends file='page.tpl'}

{block name='page_title'}
  {l s='Stop these e-mails' d='Modules.Mintymcpserver.Shop'}
{/block}

{block name='page_content'}
  {if $mmcpState == 'confirm'}
    <p>{l s='You will no longer get thank-you and goodwill e-mails from %shop%. E-mails about your orders and your account still reach you.' sprintf=['%shop%' => $mmcpShopName] d='Modules.Mintymcpserver.Shop'}</p>
    <form method="post" action="{$mmcpAction|escape:'html':'UTF-8'}">
      <input type="hidden" name="t" value="{$mmcpToken|escape:'html':'UTF-8'}">
      <button type="submit" name="confirm" value="1" class="btn btn-primary">{l s='Stop these e-mails' d='Modules.Mintymcpserver.Shop'}</button>
    </form>
  {elseif $mmcpState == 'done'}
    <p>{l s='Done: you will no longer get these e-mails. E-mails about your orders and your account still reach you.' d='Modules.Mintymcpserver.Shop'}</p>
  {elseif $mmcpState == 'test'}
    <p>{l s='This is the link of a test e-mail: it unsubscribes nobody. In the e-mails sent to customers, this link lets each of them stop these e-mails.' d='Modules.Mintymcpserver.Shop'}</p>
  {elseif $mmcpState == 'error'}
    <p>{l s='Your choice could not be saved. Please try again in a moment, or contact us.' d='Modules.Mintymcpserver.Shop'}</p>
  {else}
    <p>{l s='This link is not valid. Copy the whole link from the e-mail, or contact us.' d='Modules.Mintymcpserver.Shop'}</p>
  {/if}
{/block}
