<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Order;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Support\ObjectValidator;

/**
 * Saves order statuses and return statuses through their ObjectModel, as the PrestaShop 9
 * Add/Edit/Delete OrderState and OrderReturnState handlers do (hooks actionObject* included):
 * an order status is soft-deleted (kept for the history of orders), a return status is deleted.
 */
class OrderStateStore
{
    public const ORDER_STATE_FLAGS = ['logable', 'invoice', 'hidden', 'send_email', 'pdf_invoice', 'pdf_delivery', 'shipped', 'paid', 'delivery'];

    /**
     * @param array<string, mixed> $values name, template (by id_lang), color and the flags; only those given are changed
     */
    public function saveOrderState(?int $idOrderState, array $values): int
    {
        $state = new \OrderState($idOrderState);
        if (null !== $idOrderState && (int) $state->id !== $idOrderState) {
            throw new ToolException(sprintf('Order status #%d could not be loaded.', $idOrderState), 'Check it with order_state_get.');
        }
        foreach (['name', 'template'] as $field) {
            if (isset($values[$field])) {
                $state->{$field} = $values[$field] + (is_array($state->{$field}) ? $state->{$field} : []);
            }
        }
        if (array_key_exists('color', $values)) {
            $state->color = (string) $values['color'];
        }
        foreach (self::ORDER_STATE_FLAGS as $flag) {
            if (array_key_exists($flag, $values)) {
                $state->{$flag} = (bool) $values[$flag];
            }
        }

        $this->assertTemplates($state);
        ObjectValidator::assertValid($state, ['logable' => 'counts_as_valid', 'delivery' => 'delivered']);
        $saved = null === $idOrderState ? $state->add() : $state->update();
        if (!$saved) {
            throw new ToolException('PrestaShop could not save the order status (database error).', 'Nothing should be assumed saved: check the list with order_states_list.');
        }

        return (int) $state->id;
    }

    public function deleteOrderState(int $idOrderState): void
    {
        $state = new \OrderState($idOrderState);
        $state->deleted = true;
        if (!$state->update()) {
            throw new ToolException('PrestaShop could not delete the order status (database error).', 'Retry in a moment.');
        }
    }

    /**
     * @param array<string, mixed> $values name (by id_lang), color, is_cancelling_return
     */
    public function saveReturnState(?int $idOrderReturnState, array $values): int
    {
        $state = new \OrderReturnState($idOrderReturnState);
        if (null !== $idOrderReturnState && (int) $state->id !== $idOrderReturnState) {
            throw new ToolException(sprintf('Return status #%d could not be loaded.', $idOrderReturnState), 'Check it with order_return_states_list.');
        }
        if (isset($values['name'])) {
            $state->name = $values['name'] + (is_array($state->name) ? $state->name : []);
        }
        if (array_key_exists('color', $values)) {
            $state->color = (string) $values['color'];
        }
        // Added in PrestaShop 9.1: ignored on versions without it.
        if (array_key_exists('is_cancelling_return', $values) && $this->supportsCancellingReturn()) {
            // Through the core hydrate(), which only sets existing properties: the field does not exist
            // in PrestaShop 9.0, which the static analysis of the CI targets. The object was built without a
            // language (id_lang null), and hydrate() keeps it that way with null.
            $state->hydrate(['is_cancelling_return' => (bool) $values['is_cancelling_return']], null);
        }

        ObjectValidator::assertValid($state);
        $saved = null === $idOrderReturnState ? $state->add() : $state->update();
        if (!$saved) {
            throw new ToolException('PrestaShop could not save the return status (database error).', 'Nothing should be assumed saved: check the list with order_return_states_list.');
        }

        return (int) $state->id;
    }

    public function deleteReturnState(int $idOrderReturnState): void
    {
        if (!(new \OrderReturnState($idOrderReturnState))->delete()) {
            throw new ToolException('PrestaShop could not delete the return status (database error).', 'Retry in a moment.');
        }
    }

    public function supportsCancellingReturn(): bool
    {
        return property_exists(\OrderReturnState::class, 'is_cancelling_return');
    }

    /**
     * As AbstractOrderStateHandler: a status that sends an email needs a template in every active language,
     * and each template must exist in the mails folder of that language.
     */
    private function assertTemplates(\OrderState $state): void
    {
        if (!$state->send_email) {
            return;
        }

        $templates = is_array($state->template) ? $state->template : [];
        $missing = [];
        foreach (\Language::getIDs(true) as $idLang) {
            $template = (string) ($templates[$idLang] ?? '');
            $iso = (string) \Language::getIsoById((int) $idLang);
            if ('' === $template || !\Validate::isTplName($template) || !self::templateExists($iso, $template)) {
                $missing[] = $iso . ('' === $template ? '' : ' (' . $template . ')');
            }
        }

        if ([] !== $missing) {
            throw new InvalidArgumentsException(
                'A status that sends an email needs an existing email template in every language. Missing or unknown: ' . implode(', ', $missing) . '.',
                'Pass template with the name of a file of the mails folder, e.g. "payment" or "shipped" (one name for every language, or one per language ISO code).',
                ['template' => 'missing or unknown']
            );
        }
    }

    private static function templateExists(string $iso, string $template): bool
    {
        $folders = [_PS_MAIL_DIR_ . $iso . '/'];
        if (defined('_PS_THEME_DIR_')) {
            $folders[] = _PS_THEME_DIR_ . 'mails/' . $iso . '/';
        }
        foreach ($folders as $folder) {
            if (is_file($folder . $template . '.html') || is_file($folder . $template . '.txt')) {
                return true;
            }
        }

        return false;
    }
}
