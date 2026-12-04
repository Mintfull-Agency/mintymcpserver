{**
 * OAuth authorization page of Minty MCP Server: back-office login, then consent.
 * Standalone page (no theme layout): it must work whatever the theme, and stay out of the storefront.
 * Override it in themes/<theme>/modules/mintymcpserver/views/templates/front/authorize.tpl if needed.
 *}
<!doctype html>
<html lang="{$langIso}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>{if isset($title)}{$title}{else}{$shopName}{/if}</title>
  <link rel="stylesheet" href="{$cssUrl}">
</head>
<body>
  <main class="mmcp-card">
    <header class="mmcp-brand">
      {if $shopLogo}<img src="{$shopLogo}" alt="{$shopName}" class="mmcp-logo" width="160" height="48">{else}<strong>{$shopName}</strong>{/if}
    </header>

    {if $step == 'error'}
      <h1>{l s='This connection cannot continue' d='Modules.Mintymcpserver.Shop'}</h1>
      <p class="mmcp-alert mmcp-alert-error">{$message}</p>
      <p class="mmcp-muted">{l s='You can close this page.' d='Modules.Mintymcpserver.Shop'}</p>
    {else}
      <h1>{$title}</h1>
      <p class="mmcp-lead">{$lead}</p>

      {if $error}<p class="mmcp-alert mmcp-alert-error" role="alert">{$error}</p>{/if}

      {if $step == 'login'}
        {if !$clientIsClaude && !$clientIsChatGpt && !$clientIsLocal}
          <p class="mmcp-alert mmcp-alert-warning">{l s='Only continue if you have just started this connection yourself.' d='Modules.Mintymcpserver.Shop'}</p>
        {/if}
        <form method="post" action="{$formAction}" class="mmcp-form">
          <input type="hidden" name="csrf" value="{$csrf}">
          <label for="mmcp-email">{l s='Back-office email' d='Modules.Mintymcpserver.Shop'}</label>
          <input id="mmcp-email" type="email" name="email" value="{$email}" autocomplete="username" required autofocus>
          <label for="mmcp-password">{l s='Password' d='Modules.Mintymcpserver.Shop'}</label>
          <input id="mmcp-password" type="password" name="password" autocomplete="current-password" required>
          <div class="mmcp-actions">
            <button type="submit" name="action" value="login" class="mmcp-btn mmcp-btn-primary">{l s='Log in' d='Modules.Mintymcpserver.Shop'}</button>
          </div>
        </form>
        <form method="post" action="{$formAction}" class="mmcp-inline">
          <input type="hidden" name="csrf" value="{$csrf}">
          <button type="submit" name="action" value="deny" class="mmcp-link">{l s='Cancel' d='Modules.Mintymcpserver.Shop'}</button>
        </form>
        <p class="mmcp-muted">{l s='Your password stays on your shop: Claude never sees it.' d='Modules.Mintymcpserver.Shop'}</p>
      {elseif $step == 'code'}
        <h2>{l s='Check your e-mail' d='Modules.Mintymcpserver.Shop'}</h2>
        {if $notice}<p class="mmcp-alert mmcp-alert-info" role="status">{$notice}</p>{/if}
        <p id="mmcp-code-help">{$codeIntro}</p>
        <form method="post" action="{$formAction}" class="mmcp-form">
          <input type="hidden" name="csrf" value="{$csrf}">
          <label for="mmcp-code">{l s='Verification code' d='Modules.Mintymcpserver.Shop'}</label>
          <input id="mmcp-code" class="mmcp-code-input" type="text" name="code" inputmode="numeric" pattern="[0-9]{literal}{6}{/literal}" minlength="6" maxlength="6" autocomplete="one-time-code" aria-describedby="mmcp-code-help" required autofocus>
          <div class="mmcp-actions">
            <button type="submit" name="action" value="verify" class="mmcp-btn mmcp-btn-primary">{l s='Continue' d='Modules.Mintymcpserver.Shop'}</button>
          </div>
        </form>
        <form method="post" action="{$formAction}" class="mmcp-links">
          <input type="hidden" name="csrf" value="{$csrf}">
          <button type="submit" name="action" value="resend" class="mmcp-link">{l s='Send a new code' d='Modules.Mintymcpserver.Shop'}</button>
          <button type="submit" name="action" value="logout" class="mmcp-link">{l s='Start again' d='Modules.Mintymcpserver.Shop'}</button>
          <button type="submit" name="action" value="deny" class="mmcp-link">{l s='Cancel' d='Modules.Mintymcpserver.Shop'}</button>
        </form>
        <p class="mmcp-muted">{l s='Did not try to connect an application? Someone knows your password: change it now in the back office.' d='Modules.Mintymcpserver.Shop'}</p>
      {elseif $step == 'consent'}
        <p class="mmcp-who">
          {l s='Logged in as' d='Modules.Mintymcpserver.Shop'} <strong>{$employeeName}</strong> ({$employeeEmail}).
        </p>
        <form method="post" action="{$formAction}" class="mmcp-inline">
          <input type="hidden" name="csrf" value="{$csrf}">
          <button type="submit" name="action" value="logout" class="mmcp-link">{l s='Not you?' d='Modules.Mintymcpserver.Shop'}</button>
        </form>

        <form method="post" action="{$formAction}" class="mmcp-form">
          <input type="hidden" name="csrf" value="{$csrf}">
          <h2>{l s='What may Claude do?' d='Modules.Mintymcpserver.Shop'}</h2>
          <div class="mmcp-presets">
            {foreach $presets as $preset}
              <label class="mmcp-preset">
                <input type="radio" name="preset" value="{$preset.value}" {if $selectedPreset == $preset.value}checked{/if}>
                <span><strong>{$preset.label}</strong><small>{$preset.help}</small></span>
              </label>
            {/foreach}
            <details class="mmcp-details" {if $selectedPreset == 'custom'}open{/if}>
              <summary>
                <label class="mmcp-preset mmcp-preset-inline">
                  <input type="radio" name="preset" value="custom" {if $selectedPreset == 'custom'}checked{/if}>
                  <span><strong>{l s='Choose precisely' d='Modules.Mintymcpserver.Shop'}</strong></span>
                </label>
              </summary>
              {foreach $rightGroups as $group}
                <fieldset class="mmcp-group">
                  {foreach $group as $right}
                    <label class="mmcp-check">
                      <input type="checkbox" name="scopes[]" value="{$right.value}" {if $right.checked}checked{/if}>
                      {$right.label}{if $right.sensitive} <span class="mmcp-badge">{l s='sensitive' d='Modules.Mintymcpserver.Shop'}</span>{/if}
                    </label>
                  {/foreach}
                </fieldset>
              {/foreach}
            </details>
          </div>
          <p class="mmcp-muted">{l s='Claude can never do more than your PrestaShop account allows.' d='Modules.Mintymcpserver.Shop'} {$expiry}</p>
          <div class="mmcp-actions">
            <button type="submit" name="action" value="approve" class="mmcp-btn mmcp-btn-primary">{l s='Allow' d='Modules.Mintymcpserver.Shop'}</button>
            <button type="submit" name="action" value="deny" class="mmcp-btn">{l s='Refuse' d='Modules.Mintymcpserver.Shop'}</button>
          </div>
        </form>
      {/if}
    {/if}
  </main>
</body>
</html>
