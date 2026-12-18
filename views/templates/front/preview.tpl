{**
 * Preview of a PrettyBlocks zone made by pb_preview (controllers/front/preview.php).
 * The zone HTML is rendered by PrettyBlocks' own templates, which escape their values.
 *}
{extends file='page.tpl'}

{block name='page_content_container'}
  <section id="content" class="page-content">
    {if $mintymcp_preview.status == 'ok'}
      <div class="alert alert-info" role="status">
        {l s='Preview of the zone %zone%: this change is not published, only people who have this link see it. The link expires on %date%.' sprintf=['%zone%' => $mintymcp_preview.zone, '%date%' => $mintymcp_preview.expires_at] d='Modules.Mintymcpserver.Shop'}
      </div>
      {$mintymcp_preview.html nofilter}
    {elseif $mintymcp_preview.status == 'unsupported'}
      <div class="alert alert-warning" role="alert">
        {l s='This preview cannot be shown: the installed PrettyBlocks version is not supported by the preview.' d='Modules.Mintymcpserver.Shop'}
      </div>
    {else}
      <div class="alert alert-warning" role="alert">
        {l s='This preview link does not exist or has expired. Ask the AI assistant for a new preview.' d='Modules.Mintymcpserver.Shop'}
      </div>
    {/if}
  </section>
{/block}
