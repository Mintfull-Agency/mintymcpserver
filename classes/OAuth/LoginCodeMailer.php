<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\OAuth;

use Mintfull\MintyMcpServer\Log\ModuleLogger;

/**
 * Sends the login code with the shop's own mail settings (Mail::send and the module templates in
 * mails/<iso>/mintymcpserver_login_code.html|txt). The code only goes to the template: it is never
 * logged, and the subject (which PrestaShop may log in the e-mail log) does not contain it.
 */
class LoginCodeMailer
{
    public const TEMPLATE = 'mintymcpserver_login_code';

    /** PS_MAIL_METHOD value of the PHP mail() function (no constant in the core). */
    public const METHOD_PHP_MAIL = 1;

    public function __construct(private readonly ModuleLogger $logger)
    {
    }

    /**
     * False when e-mails are switched off in Advanced Parameters > E-mail: Mail::send() would then
     * answer "sent" without sending anything.
     */
    public function canSend(int $idShop): bool
    {
        return \Mail::METHOD_DISABLE !== (int) \Configuration::get('PS_MAIL_METHOD', null, null, $idShop);
    }

    /**
     * True when the shop sends through PHP mail(): many servers have no mail transport behind it.
     */
    public function usesPhpMail(int $idShop): bool
    {
        return self::METHOD_PHP_MAIL === (int) \Configuration::get('PS_MAIL_METHOD', null, null, $idShop);
    }

    public function send(
        string $to,
        string $toName,
        #[\SensitiveParameter] string $code,
        int $minutes,
        int $idLang,
        int $idShop,
        string $subject,
        string $testNotice = '',
    ): bool {
        if (!$this->canSend($idShop)) {
            $this->logger->error('OAuth login code not sent: e-mails are switched off in Advanced Parameters > E-mail.', ['id_shop' => $idShop]);

            return false;
        }

        try {
            $sent = \Mail::send(
                $idLang,
                self::TEMPLATE,
                $subject,
                // {test_notice} stays empty in a real e-mail; the test from the settings page fills it.
                ['{code}' => $code, '{minutes}' => (string) $minutes, '{test_notice}' => $testNotice],
                $to,
                '' !== $toName ? $toName : null,
                null,
                null,
                null,
                null,
                _PS_MODULE_DIR_ . 'mintymcpserver/mails/',
                false,
                $idShop
            );
        } catch (\Throwable $e) {
            $this->logger->error('OAuth login code not sent: ' . $e->getMessage(), ['id_shop' => $idShop]);

            return false;
        }

        if (!$sent) {
            $this->logger->error('OAuth login code not sent: PrestaShop could not send the e-mail (see Advanced Parameters > E-mail and the logs).', ['id_shop' => $idShop]);

            return false;
        }

        return true;
    }
}
