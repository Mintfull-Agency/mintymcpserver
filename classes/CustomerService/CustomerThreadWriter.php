<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CustomerService;

/**
 * What a reply does in the back office (Customers > Customer Service > a thread > Send), through
 * the same core objects: the message is saved as a CustomerMessage of the employee, the e-mail is
 * the core "reply_msg" template with the same subject and variables, sent from the thread's
 * contact, and the thread is closed once the e-mail is sent.
 *
 * Kept apart from CustomerThreadService so the decisions can be tested without PrestaShop.
 */
class CustomerThreadWriter
{
    public const MAIL_TEMPLATE = 'reply_msg';
    private const SUBJECT = 'An answer to your message is available #ct%thread_id% #tc%thread_token%';

    /**
     * Saves an employee message on the thread (CustomerMessage ObjectModel, actionObject* hooks).
     *
     * @return int id of the new message, 0 on failure
     */
    public function addEmployeeMessage(int $idThread, int $idEmployee, string $text, bool $private, string $clientIp): int
    {
        $message = new \CustomerMessage();
        $message->id_customer_thread = $idThread;
        $message->id_employee = $idEmployee;
        $message->message = $text;
        $message->private = $private;
        // Same storage as the back office: the IPv4 address as an integer, 0 for IPv6.
        $message->ip_address = (string) (int) ip2long($clientIp);

        return $message->add() ? (int) $message->id : 0;
    }

    /**
     * Sends the reply e-mail as the back office does.
     *
     * @param array<string, mixed> $thread row of CustomerThreadRepository::find()
     */
    public function sendReply(array $thread, string $text): bool
    {
        $idShop = (int) $thread['id_shop'];
        $idLang = (int) $thread['id_lang'];
        \ShopUrl::cacheMainDomainForShop($idShop);

        $contact = new \Contact((int) $thread['id_contact'], $idLang);
        $fromEmail = \Validate::isLoadedObject($contact) && '' !== (string) $contact->email ? (string) $contact->email : null;
        $fromName = null !== $fromEmail ? (is_array($contact->name) ? (string) reset($contact->name) : (string) $contact->name) : null;

        return (bool) \Mail::Send(
            $idLang,
            self::MAIL_TEMPLATE,
            $this->subject($thread),
            $this->templateVars($thread, $text),
            (string) $thread['email'],
            null,
            $fromEmail,
            $fromName,
            null,
            null,
            _PS_MAIL_DIR_,
            // false: a mail failure is reported to the caller instead of ending the request.
            false,
            $idShop
        );
    }

    /**
     * Subject of the reply e-mail, in the thread language. The #ct / #tc markers let the IMAP
     * synchronisation of the back office file the customer's answer in the same thread.
     *
     * @param array<string, mixed> $thread
     */
    public function subject(array $thread): string
    {
        $language = new \Language((int) $thread['id_lang']);

        return \Context::getContext()->getTranslator()->trans(
            self::SUBJECT,
            ['%thread_id%' => (int) $thread['id_customer_thread'], '%thread_token%' => (string) $thread['token']],
            'Emails.Subject',
            (string) $language->locale
        );
    }

    /**
     * Template variables of reply_msg: the reply escaped for HTML (as the legacy back office page
     * does), the link to the thread on the contact page, the customer's names.
     *
     * @param array<string, mixed> $thread
     *
     * @return array<string, string>
     */
    public function templateVars(array $thread, string $text): array
    {
        return [
            '{reply}' => \Tools::nl2br(\Tools::htmlentitiesUTF8($text)),
            '{link}' => $this->threadLink($thread),
            '{firstname}' => (string) ($thread['firstname'] ?? ''),
            '{lastname}' => (string) ($thread['lastname'] ?? ''),
        ];
    }

    /**
     * Customer service signature of the shop in the thread language (Customer Service > Options),
     * which the back office puts in the reply box.
     *
     * @param array<string, mixed> $thread
     */
    public function signature(array $thread): string
    {
        $signature = \Configuration::get('PS_CUSTOMER_SERVICE_SIGNATURE', (int) $thread['id_lang'], null, (int) $thread['id_shop']);

        // Stored with real or escaped line breaks depending on how it was saved.
        return is_string($signature) ? trim(str_replace(["\r\n", '\r\n'], "\n", $signature)) : '';
    }

    /**
     * Closes the thread after a sent reply through the ObjectModel, as the back office does
     * (date_upd becomes the date of the reply).
     */
    public function close(int $idThread): bool
    {
        $thread = new \CustomerThread($idThread);
        if (!\Validate::isLoadedObject($thread)) {
            return false;
        }
        $thread->status = ThreadStatus::CLOSED->value;

        return (bool) $thread->update();
    }

    /**
     * @param array<string, mixed> $thread
     */
    private function threadLink(array $thread): string
    {
        return \Tools::url(
            \Context::getContext()->link->getPageLink('contact', null, null, null, false, (int) $thread['id_shop']),
            'id_customer_thread=' . (int) $thread['id_customer_thread'] . '&token=' . (string) $thread['token']
        );
    }
}
