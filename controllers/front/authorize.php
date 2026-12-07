<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Controller\Front\OAuthFrontController;
use Mintfull\MintyMcpServer\Dto\AuthorizationRequest;
use Mintfull\MintyMcpServer\Exception\OAuthException;
use Mintfull\MintyMcpServer\Http\HttpResponse;
use Mintfull\MintyMcpServer\OAuth\AuthorizationService;
use Mintfull\MintyMcpServer\OAuth\EmailCodeVerifier;
use Mintfull\MintyMcpServer\OAuth\LoginFailedException;
use Mintfull\MintyMcpServer\OAuth\LoginSession;
use Mintfull\MintyMcpServer\OAuth\OAuthFactory;
use Mintfull\MintyMcpServer\OAuth\OAuthUrls;
use Mintfull\MintyMcpServer\OAuth\RedirectUriPolicy;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\ExtensionRight;
use Mintfull\MintyMcpServer\Security\RightCatalog;
use Mintfull\MintyMcpServer\Security\RightInterface;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Authorization endpoint: {shop}/module/mintymcpserver/authorize.
 *
 * The page the MCP client opens in the browser: the employee logs in with their back-office account,
 * chooses what it may do (never more than their profile allows), and is sent back to the MCP client.
 * The back-office session itself is not used: its cookie is scoped to the secret admin folder,
 * which this public page must not reveal.
 *
 * The page is closed unless a super administrator opened it in the settings (LoginPageState): it
 * then answers with the shop's own "page not found". When the e-mail code is on, the right
 * password leads to a code step (EmailCodeVerifier) before the choice of rights.
 */
class MintyMcpServerAuthorizeModuleFrontController extends OAuthFrontController
{
    private const DOMAIN = 'Modules.Mintymcpserver.Shop';
    private const OAUTH_PARAMS = ['response_type', 'client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'scope', 'resource'];

    private ?LoginSession $session = null;

    /**
     * Closed login page: the shop's "page not found", the same page as for an unknown controller of a
     * module, so a link sent by someone else leads nowhere. A login already under way stops too.
     * (The OAuth discovery documents stay public: they are what MCP clients read before connecting.)
     */
    public function run(): void
    {
        if (!(new ModuleSettings())->loginPage((int) $this->context->shop->id)->isOpen(time())) {
            Controller::getController('PageNotFoundController')->run();

            return;
        }

        parent::run();
    }

    protected function handle(OAuthFactory $factory, int $idShop): HttpResponse
    {
        if (!in_array($this->method(), ['GET', 'POST'], true)) {
            return $this->methodNotAllowed('GET, POST');
        }

        $urls = $this->urls($idShop);
        $service = $factory->authorizationService();
        $cookie = $_COOKIE[LoginSession::COOKIE_NAME] ?? null;
        $this->session = new LoginSession(LoginSession::secretFromShop(), is_string($cookie) ? $cookie : null, time());

        $query = array_intersect_key($_GET, array_flip(self::OAUTH_PARAMS));
        try {
            $request = $service->parse($query, $idShop, $urls);
        } catch (OAuthException $e) {
            if (null !== $e->redirectUrl) {
                return $this->redirectTo($e->redirectUrl);
            }

            return $this->page('error', ['message' => $this->translateError($e)], 400);
        }

        $selfUrl = $urls->authorizationEndpoint() . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $error = null;
        $notice = null;
        $email = '';

        if ('POST' === $this->method()) {
            $action = (string) Tools::getValue('action');
            if (!$this->session->isValidCsrfToken((string) Tools::getValue('csrf'))) {
                $error = $this->trans('Your session has expired. Please try again.', [], self::DOMAIN);
            } elseif ('login' === $action) {
                $email = trim((string) Tools::getValue('email'));
                // Read raw: Tools::getValue() strips NUL bytes and "\0" sequences, which would alter some passwords.
                $password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';
                $codeRequired = $factory->settings()->oauthRequiresEmailCode($idShop);
                try {
                    $employee = $service->login($email, $password, $this->clientIp(), $idShop, $codeRequired);
                    if ($codeRequired) {
                        $challenge = $factory->emailCodeVerifier()->start($employee, $idShop, $this->clientIp(), $this->languageId(), $this->codeSubject());
                        $this->session->startVerification((int) $employee->id, $request->fingerprint(), $challenge);
                    } else {
                        $this->session->logIn((int) $employee->id, $request->fingerprint());
                    }

                    return $this->redirectTo($selfUrl);
                } catch (LoginFailedException $e) {
                    $error = $this->trans($e->getMessage(), $e->parameters, self::DOMAIN);
                }
            } elseif ('verify' === $action) {
                $pending = $this->session->pendingVerification($request->fingerprint());
                if (null === $pending) {
                    $error = $this->trans('Your session has expired. Please log in again.', [], self::DOMAIN);
                } else {
                    try {
                        $code = Tools::getValue('code');
                        $factory->emailCodeVerifier()->verify($pending['challenge'], $pending['id_employee'], is_string($code) ? $code : '', $idShop, $this->clientIp());
                        $this->session->logIn($pending['id_employee'], $request->fingerprint());

                        return $this->redirectTo($selfUrl);
                    } catch (LoginFailedException $e) {
                        $error = $this->codeFailure($e);
                    }
                }
            } elseif ('resend' === $action) {
                $pending = $this->session->pendingVerification($request->fingerprint());
                $pendingEmployee = null === $pending ? null : $this->activeEmployee($pending['id_employee']);
                if (null === $pending || null === $pendingEmployee) {
                    $error = $this->trans('Your session has expired. Please log in again.', [], self::DOMAIN);
                } else {
                    try {
                        $factory->emailCodeVerifier()->resend($pending['challenge'], $pendingEmployee, $idShop, $this->clientIp(), $this->languageId(), $this->codeSubject());
                        // The new code works for its full lifetime: the code step of the login lasts as long.
                        $this->session->startVerification($pending['id_employee'], $request->fingerprint(), $pending['challenge']);
                        $notice = $this->trans('A new code has been sent. The previous one no longer works.', [], self::DOMAIN);
                    } catch (LoginFailedException $e) {
                        $error = $this->codeFailure($e);
                    }
                }
            } elseif ('logout' === $action) {
                $this->session->logOut();

                return $this->redirectTo($selfUrl);
            } elseif ('deny' === $action) {
                $idEmployee = $this->session->employeeFor($request->fingerprint())
                    ?? $this->session->pendingVerification($request->fingerprint())['id_employee'] ?? null;
                $this->session->logOut();

                return $this->redirectTo($service->deny($request, $idEmployee, $idShop, $urls, $this->clientIp()));
            } elseif ('approve' === $action) {
                $employee = $this->loggedInEmployee($request);
                if (null === $employee) {
                    $error = $this->trans('Your session has expired. Please log in again.', [], self::DOMAIN);
                } else {
                    try {
                        $url = $service->approve($request, $employee, $idShop, $this->chosenScopes($service->grantable($employee, $idShop)), $urls, $this->clientIp());
                        $this->session->logOut();

                        return $this->redirectTo($url);
                    } catch (OAuthException $e) {
                        $error = $this->trans('Choose at least one thing %client% may do.', ['%client%' => $request->client->name], self::DOMAIN);
                    }
                }
            }
        }

        $employee = $this->loggedInEmployee($request);
        if (null === $employee) {
            $pending = $this->session->pendingVerification($request->fingerprint());
            $pendingEmployee = null === $pending ? null : $this->activeEmployee($pending['id_employee']);
            if (null !== $pendingEmployee) {
                return $this->page('code', [
                    'formAction' => $selfUrl,
                    'error' => $error,
                    'notice' => $notice,
                    'codeIntro' => $this->trans('A 6-digit code has just been sent to %email%. It works for %minutes% minutes, once.', [
                        '%email%' => EmailCodeVerifier::maskEmail((string) $pendingEmployee->email),
                        '%minutes%' => (int) (EmailCodeVerifier::CODE_TTL_SECONDS / 60),
                    ], self::DOMAIN),
                ] + $this->clientVars($request), null === $error ? 200 : 400, $request);
            }

            return $this->page('login', [
                'formAction' => $selfUrl,
                'error' => $error,
                'email' => $email,
            ] + $this->clientVars($request), null === $error ? 200 : 400, $request);
        }

        return $this->page('consent', [
            'formAction' => $selfUrl,
            'error' => $error,
            'employeeName' => trim($employee->firstname . ' ' . $employee->lastname),
            'employeeEmail' => (string) $employee->email,
            'expiry' => $this->expiryText($factory->settings()->maxTokenLifetimeDays($idShop)),
        ] + $this->clientVars($request) + $this->rightsVars($request, $service->grantable($employee, $idShop)), 200, $request);
    }

    private function loggedInEmployee(AuthorizationRequest $request): ?Employee
    {
        $idEmployee = $this->session?->employeeFor($request->fingerprint());

        return null === $idEmployee ? null : $this->activeEmployee($idEmployee);
    }

    private function activeEmployee(int $idEmployee): ?Employee
    {
        $employee = new Employee($idEmployee);

        return Validate::isLoadedObject($employee) && $employee->active ? $employee : null;
    }

    /**
     * Message of a refused code. When the login cannot go on, the employee starts again from the password.
     */
    private function codeFailure(LoginFailedException $e): string
    {
        if ($e->restart) {
            $this->session?->logOut();
        }

        return $this->trans($e->getMessage(), $e->parameters, self::DOMAIN);
    }

    /**
     * The e-mail goes out in the language of the page the employee is looking at. The subject never
     * holds the code: PrestaShop may keep subjects in its e-mail log.
     */
    private function codeSubject(): string
    {
        return $this->trans('Your code to connect an application to the shop', [], self::DOMAIN);
    }

    private function languageId(): int
    {
        return (int) ($this->context->language->id ?? Configuration::get('PS_LANG_DEFAULT'));
    }

    /**
     * @param list<RightInterface> $grantable
     *
     * @return list<RightInterface>
     */
    private function chosenScopes(array $grantable): array
    {
        $presets = RightCatalog::shared()->presets();
        $preset = (string) Tools::getValue('preset');
        if (isset($presets[$preset])) {
            return RightCatalog::intersect($presets[$preset], $grantable);
        }

        $values = Tools::getValue('scopes');

        return RightCatalog::intersect(RightCatalog::resolve(is_array($values) ? $values : []), $grantable);
    }

    /**
     * @return array<string, mixed>
     */
    private function clientVars(AuthorizationRequest $request): array
    {
        $host = RedirectUriPolicy::displayHost($request->redirectUri);

        $shopName = (string) Configuration::get('PS_SHOP_NAME', null, null, (int) $this->context->shop->id);

        return [
            'title' => $this->trans('Connect %client% to %shop%', ['%client%' => $request->client->name, '%shop%' => $shopName], self::DOMAIN),
            'lead' => $this->trans('%client% (%host%) asks to access your shop on your behalf.', ['%client%' => $request->client->name, '%host%' => $host], self::DOMAIN),
            'clientName' => $request->client->name,
            'clientHost' => $host,
            // The application that connects (Claude, ChatGPT, Codex...), not always Claude.
            'passwordNote' => $this->trans('Your password stays on your shop: %client% never sees it.', ['%client%' => $request->client->name], self::DOMAIN),
            'rightsTitle' => $this->trans('What may %client% do?', ['%client%' => $request->client->name], self::DOMAIN),
            'limitNote' => $this->trans('%client% can never do more than your PrestaShop account allows.', ['%client%' => $request->client->name], self::DOMAIN),
            'clientIsClaude' => in_array($host, RedirectUriPolicy::CLAUDE_HOSTS, true),
            'clientIsChatGpt' => in_array($host, RedirectUriPolicy::CHATGPT_HOSTS, true),
            'clientIsLocal' => 'localhost' === $host,
        ];
    }

    /**
     * Ready-made choices first (the same as in the back office), rights one by one in a folded section.
     *
     * @param list<RightInterface> $grantable
     *
     * @return array<string, mixed>
     */
    private function rightsVars(AuthorizationRequest $request, array $grantable): array
    {
        $labels = [
            'read' => [$this->trans('Look only', [], self::DOMAIN), $this->trans('Products, customers (without personal data), orders, vouchers, sales figures and site content. %client% cannot change anything.', ['%client%' => $request->client->name], self::DOMAIN)],
            'catalog' => [$this->trans('Manage the catalog, content and promotions', [], self::DOMAIN), $this->trans('Look, plus create and change products, photos, categories, CMS pages, PrettyBlocks content and vouchers.', [], self::DOMAIN)],
            'full' => [$this->trans('Everything I am allowed to do', [], self::DOMAIN), $this->trans('Catalog, content, customers and addresses, orders, vouchers and statistics, within the limits of your PrestaShop account.', [], self::DOMAIN)],
        ];

        $presets = [];
        $previous = null;
        foreach (RightCatalog::shared()->presets() as $key => $capabilities) {
            $effective = RightCatalog::ids(RightCatalog::intersect($capabilities, $grantable));
            sort($effective);
            // A preset that gives nothing more than the previous one (limited profile) is not worth showing.
            if ([] === $effective || $effective === $previous) {
                continue;
            }
            $previous = $effective;
            $presets[] = ['value' => $key, 'label' => $labels[$key][0], 'help' => $labels[$key][1]];
        }

        $selected = [] === $presets ? 'custom' : $presets[0]['value'];
        $requested = null === $request->requestedScopes ? null : RightCatalog::ids($request->requestedScopes);
        $groups = [];
        foreach ($grantable as $capability) {
            $groups[$capability->group()][] = [
                'value' => $capability->id(),
                // Module rights carry their own wording.
                'label' => $capability instanceof ExtensionRight ? $capability->label() : $this->trans($capability->label(), [], 'Modules.Mintymcpserver.Admin'),
                'checked' => null === $requested ? in_array($capability, Capability::defaults(), true) : in_array($capability->id(), $requested, true),
                'sensitive' => $capability->isSensitive(),
            ];
        }

        return ['presets' => $presets, 'selectedPreset' => $selected, 'rightGroups' => array_values($groups)];
    }

    private function expiryText(int $maxDays): string
    {
        return $maxDays > 0
            ? $this->trans('The connection lasts %days% days at most. You can cut it at any time in Advanced Parameters > MCP server.', ['%days%' => $maxDays], self::DOMAIN)
            : $this->trans('You can cut the connection at any time in Advanced Parameters > MCP server.', [], self::DOMAIN);
    }

    private function translateError(OAuthException $e): string
    {
        return match ($e->error) {
            'invalid_client' => $this->trans('This application is unknown on this shop. In your AI assistant, remove the connector and add it again.', [], self::DOMAIN),
            'invalid_request' => $this->trans('The connection request is incomplete. In your AI assistant, remove the connector and add it again.', [], self::DOMAIN),
            AuthorizationService::ERROR_SWITCHED_OFF => $this->trans('Connecting an AI assistant is switched off on this shop. A super administrator can switch it on in Advanced Parameters > MCP server > Settings.', [], self::DOMAIN),
            default => $this->trans('This application is not allowed to connect to this shop. A super administrator can allow it in Advanced Parameters > MCP server > Settings.', [], self::DOMAIN),
        };
    }

    /**
     * @param array<string, mixed> $vars
     */
    private function page(string $step, array $vars, int $status, ?AuthorizationRequest $request = null): HttpResponse
    {
        $idShop = (int) $this->context->shop->id;
        $logo = (string) Configuration::get('PS_LOGO', null, null, $idShop);
        $this->context->smarty->assign($vars + [
            'step' => $step,
            'langIso' => (string) ($this->context->language->iso_code ?? 'en'),
            'shopName' => (string) Configuration::get('PS_SHOP_NAME', null, null, $idShop),
            'shopLogo' => '' !== $logo ? $this->context->link->getMediaLink(_PS_IMG_ . $logo) : null,
            'cssUrl' => $this->module->getPathUri() . 'views/css/oauth.css?v=' . $this->module->version,
            'csrf' => $this->session?->csrfToken() ?? '',
            'error' => $vars['error'] ?? null,
            'notice' => $vars['notice'] ?? null,
        ]);
        $html = $this->context->smarty->fetch('module:mintymcpserver/views/templates/front/authorize.tpl');

        $formAction = "'self'";
        if (null !== $request) {
            $parts = parse_url($request->redirectUri);
            if (is_array($parts) && isset($parts['scheme'], $parts['host'])) {
                // Browsers apply form-action to the redirection that follows the form: allow the application's origin.
                $formAction .= ' ' . $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
            }
        }

        $this->sendSessionCookie();

        return new HttpResponse($status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "default-src 'none'; style-src 'self'; img-src 'self' https: data:; form-action " . $formAction . "; frame-ancestors 'none'; base-uri 'none'",
        ], $html);
    }

    private function redirectTo(string $url): HttpResponse
    {
        $this->sendSessionCookie();

        return new HttpResponse(302, ['Location' => $url, 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    private function sendSessionCookie(): void
    {
        if (null === $this->session || headers_sent()) {
            return;
        }

        $path = parse_url(OAuthUrls::forShop((int) $this->context->shop->id)->authorizationEndpoint(), PHP_URL_PATH);
        setcookie(LoginSession::COOKIE_NAME, $this->session->cookieValue(), [
            'expires' => 0,
            'path' => is_string($path) ? $path : '/',
            'secure' => Tools::usingSecureMode(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}
