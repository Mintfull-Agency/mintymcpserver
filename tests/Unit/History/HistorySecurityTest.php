<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\ChangeOperation;
use Mintfull\MintyMcpServer\History\ChangeRecord;
use Mintfull\MintyMcpServer\History\ChangeRecording;
use Mintfull\MintyMcpServer\History\ChangeReverter;
use Mintfull\MintyMcpServer\History\ChangeSetPresenter;
use Mintfull\MintyMcpServer\History\ChangeStore;
use Mintfull\MintyMcpServer\History\ConfigurationValue;
use Mintfull\MintyMcpServer\History\HistoryAccess;
use Mintfull\MintyMcpServer\History\ObjectDiff;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\RightInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Regression tests of the security audit run-6 of the change history.
 */
final class HistorySecurityTest extends TestCase
{
    private FakeShopObjects $shop;
    private InMemoryChangeStore $store;
    private ChangeReverter $reverter;

    protected function setUp(): void
    {
        $this->shop = new FakeShopObjects();
        $this->store = new InMemoryChangeStore();
        $this->reverter = new ChangeReverter($this->store, $this->shop, $this->createStub(ModuleLogger::class));
    }

    /**
     * @return iterable<string, array{string, bool, string}>
     */
    public static function provideLabels(): iterable
    {
        yield 'customer without personal data' => ['Customer', false, ChangeSetPresenter::HIDDEN];
        yield 'customer with personal data' => ['Customer', true, 'Verifname'];
        yield 'address without personal data' => ['Address', false, ChangeSetPresenter::HIDDEN];
        yield 'product' => ['Product', false, 'Verifname'];
    }

    #[DataProvider('provideLabels')]
    public function testSummary_PersonalObjectLabel_IsMaskedWithoutPersonalData(string $type, bool $showPersonal, string $expected): void
    {
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::UPDATE, $type, 3, 'Verifname', ['fields' => ['note' => ['before' => 'a', 'after' => 'b']], 'lang' => []])]);

        self::assertSame($expected, ChangeSetPresenter::summary($set, $showPersonal)['objects'][0]['label']);
        self::assertSame($expected, ChangeSetPresenter::preview(['change_id' => 1, 'can_revert' => true, 'blocker' => null, 'later_change_ids' => [], 'objects' => [['type' => $type, 'id' => 3, 'label' => 'Verifname']]], true, $showPersonal)['objects'][0]['label']);
    }

    /**
     * @return iterable<string, array{string, list<RightInterface>, bool, string|null}>
     */
    public static function provideCreations(): iterable
    {
        yield 'product created, no delete right' => ['Product', [Capability::PRODUCTS_CREATE], false, HistoryAccess::DENIED_MISSING_RIGHT];
        yield 'product created, delete right' => ['Product', [Capability::PRODUCTS_CREATE, Capability::PRODUCTS_DELETE], false, null];
        yield 'feature value created by a product tool' => ['FeatureValue', [Capability::PRODUCTS_CREATE], false, HistoryAccess::DENIED_MISSING_RIGHT];
        yield 'tax rules group: no delete right exists' => ['TaxRulesGroup', [Capability::PRODUCTS_CREATE], false, HistoryAccess::DENIED_UNCOVERED_OBJECT];
        yield 'tax rules group, super administrator in the back office' => ['TaxRulesGroup', [Capability::PRODUCTS_CREATE], true, null];
    }

    /**
     * @param list<RightInterface> $granted
     */
    #[DataProvider('provideCreations')]
    public function testDenial_UndoOfACreation_NeedsTheDeleteRight(string $class, array $granted, bool $backOfficeSuperAdmin, ?string $expected): void
    {
        $registry = new ToolRegistry();
        $registry->add(new ToolDefinition('product_create', 'T', 'D', [], [], Capability::PRODUCTS_CREATE, static fn (): array => [], readOnly: false));
        $access = new HistoryAccess($this->store, $registry);
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::CREATE, $class, 9, 'X', ['fingerprint' => 'f'])], 'product_create');
        $employee = new \Employee();
        $employee->id = 1;
        $employee->superAdmin = $backOfficeSuperAdmin;
        $ids = array_map(static fn (RightInterface $right): string => $right->id(), $granted);

        $denial = $access->denial($set, $employee, static fn (RightInterface $right): bool => in_array($right->id(), $ids, true), $backOfficeSuperAdmin);

        self::assertSame($expected, $denial['reason'] ?? null);
    }

    public function testPreview_CreatedValueGivenToOtherProductsSince_IsAConflict(): void
    {
        $created = FakeShopObjects::product(12, 'Laine', '0');
        $this->shop->put($created);
        $this->shop->usedBy['HistoryTestProduct:12'] = [31, 32];
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::CREATE, 'HistoryTestProduct', 12, 'Laine', [
            'fingerprint' => ObjectDiff::fingerprint(ObjectDiff::read($created, FakeShopObjects::FIELDS)),
        ])]);

        $conflicts = $this->reverter->preview($set, 1)['objects'][0]['conflicts'];

        self::assertSame('used_by_products_since', $conflicts[0]['reason']);
        self::assertSame([31, 32], $conflicts[0]['ids']);
    }

    public function testPreview_ProductLinksOfAProductOnShopsNotManaged_AreRefused(): void
    {
        $this->shop->links[7] = ['categories' => ['ids' => [2, 9]]];
        $this->shop->managesShops = false;
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::PRODUCT_LINKS, 'Product', 7, 'Pull', [
            'kind' => 'categories',
            'id_lang' => 1,
            'before' => ['ids' => [2]],
            'after' => ['ids' => [2, 9]],
        ])]);

        self::assertSame(ChangeReverter::BLOCKER_SHOPS, $this->reverter->preview($set, 1)['blocker']);
    }

    public function testConfigurationWillChange_SecretKey_MarksTheCallNotUndoable(): void
    {
        $recording = new ChangeRecording('module_configure', 1, 1, $this->shop);

        $recording->configurationWillChange('MYMODULE_API_KEY', false, 1, 1);

        self::assertSame(\Mintfull\MintyMcpServer\History\ChangeSet::NOTE_INCOMPLETE, $recording->note());
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function provideSecretWritersThatBlockTheUndo(): iterable
    {
        yield 'writer unknown (module writers, undo)' => [null];
        yield 'this module' => ['mintymcpserver'];
        yield 'this module, other case' => ['MintyMcpServer'];
    }

    #[DataProvider('provideSecretWritersThatBlockTheUndo')]
    public function testConfigurationWillChange_SecretKeyWrittenByTheTool_MarksTheCallNotUndoable(?string $writer): void
    {
        $recording = new ChangeRecording('stock_set_quantity', 1, 1, $this->shop);

        $recording->configurationWillChange('PS_ACCOUNTS_ACCESS_TOKEN', false, 1, 1, $writer);

        self::assertSame(\Mintfull\MintyMcpServer\History\ChangeSet::NOTE_INCOMPLETE, $recording->note());
    }

    public function testConfigurationWillChange_TokenRefreshedByAnotherModule_IsNeitherKeptNorABlocker(): void
    {
        $recording = new ChangeRecording('stock_set_quantity', 1, 1, $this->shop);
        $this->shop->configuration['PS_ACCOUNTS_ACCESS_TOKEN:1:1'] = new ConfigurationValue(true, 'old-token');

        $recording->configurationWillChange('PS_ACCOUNTS_ACCESS_TOKEN', false, 1, 1, 'ps_accounts');
        $this->shop->configuration['PS_ACCOUNTS_ACCESS_TOKEN:1:1'] = new ConfigurationValue(true, 'new-token');

        self::assertNull($recording->note());
        self::assertSame([], $recording->records());
    }

    public function testConfigurationWillChange_CredentialOfAnotherOwnerWrittenFromAHook_MarksTheCallNotUndoable(): void
    {
        $recording = new ChangeRecording('stock_set_quantity', 1, 1, $this->shop);

        // A hook of ps_accounts writing a key that is not named after it.
        $recording->configurationWillChange('MYMODULE_API_KEY', false, 1, 1, 'ps_accounts');

        self::assertSame(\Mintfull\MintyMcpServer\History\ChangeSet::NOTE_INCOMPLETE, $recording->note());
    }

    public function testIsSecretKey_KeyNames_MatchOnlyCredentials(): void
    {
        self::assertTrue(ChangeRecording::isSecretKey('PS_ACCOUNTS_ACCESS_TOKEN'));
        self::assertTrue(ChangeRecording::isSecretKey('MYMODULE_API_KEY'));
        self::assertFalse(ChangeRecording::isSecretKey('MYCARRIER_FEE_SK'));
        self::assertFalse(ChangeRecording::isSecretKey('PS_SHOP_NAME'));
    }

    public function testConfigurationWillChange_OrdinaryKeyOfAnotherModule_IsStillRecorded(): void
    {
        $recording = new ChangeRecording('stock_set_quantity', 1, 1, $this->shop);

        $recording->configurationWillChange('MYCARRIER_FEE_SK', false, 1, 1, 'mycarrier');
        $this->shop->configuration['MYCARRIER_FEE_SK:1:1'] = new ConfigurationValue(true, '4.90');

        self::assertCount(1, $recording->records());
        self::assertNull($recording->note());
    }

    public function testPreview_CartRuleUsedByShopsTheEmployeeCannotManage_IsRefused(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '24.90'));
        // No *_shop table: the scope comes from authorityShops(), [] meaning every shop.
        $this->shop->managesShops = false;
        $set = $this->store->add(1, [self::priceChange()]);

        self::assertSame(ChangeReverter::BLOCKER_SHOPS, $this->reverter->preview($set, 1)['blocker']);
    }

    public function testPreview_CodeTakenSinceByAnotherCartRule_IsAConflict(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '24.90'));
        $this->shop->taken = ['HistoryTestProduct.price=19.90'];
        $set = $this->store->add(1, [self::priceChange()]);

        $reasons = array_column($this->reverter->preview($set, 1)['objects'][0]['conflicts'], 'reason');

        self::assertContains('value_taken_since', $reasons);
    }

    public function testPreview_PersonalObjectValues_AreHiddenWithoutPersonalData(): void
    {
        $preview = ['change_id' => 1, 'can_revert' => true, 'blocker' => null, 'later_change_ids' => [], 'objects' => [
            ['type' => 'Address', 'id' => 3, 'label' => 'Home', 'fields' => [['field' => 'phone', 'now' => null, 'restored' => '0601020304']]],
        ]];

        self::assertSame(ChangeSetPresenter::HIDDEN, ChangeSetPresenter::preview($preview, true, false)['objects'][0]['fields'][0]['restored']);
        self::assertSame('0601020304', ChangeSetPresenter::preview($preview, true, true)['objects'][0]['fields'][0]['restored']);
    }

    public function testRevert_SetAlreadyBeingUndone_WritesNothing(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '24.90'));
        $set = $this->store->add(1, [self::priceChange()]);
        $this->store->claim(1);

        try {
            $this->reverter->revert($set, 1, 5, 1);
            self::fail('The second undo should be refused.');
        } catch (\Mintfull\MintyMcpServer\History\RevertFailed $e) {
            self::assertSame(\Mintfull\MintyMcpServer\History\ChangeSet::NOTE_IN_PROGRESS, $e->preview['blocker']);
        }
        self::assertSame([], $this->shop->saved);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideOtherModulesSecretKeys(): iterable
    {
        yield 'production key' => ['MYPAY_KEY_PROD'];
        yield 'private key' => ['MYPAY_PRIVKEY_LIVE'];
        yield 'ftp password' => ['MYSYNC_FTP_PASS'];
        yield 'smtp password' => ['MYMAIL_SMTP_PWD'];
        yield 'hmac' => ['MYPAY_HMAC'];
        yield 'passphrase' => ['MYSYNC_PASSPHRASE'];
        yield 'access key' => ['MYSYNC_ACCESSKEY'];
        yield 'auth key' => ['MYSYNC_AUTHKEY'];
        yield 'client secret key' => ['MYPAY_CLIENT_SK'];
        yield 'live secret key' => ['MYPAY_LIVE_SK'];
        yield 'bearer' => ['MYSYNC_BEARER'];
        yield 'jwt' => ['MYSYNC_JWT'];
        yield 'webhook url' => ['MYSYNC_WEBHOOK_URL'];
        yield 'licence' => ['MYMODULE_LICENSE'];
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideConfigurationKeys(): iterable
    {
        yield 'credential of another module, spelled outside the denylist' => ['MYSYNC_SESSIONCODE', false];
        yield 'setting of PrestaShop' => ['PS_SHOP_NAME', false];
        yield 'main menu written by menu_update' => ['MOD_BLOCKTOPMENU_ITEMS', true];
        yield 'translation guideline written by translation_set_guidelines' => ['MINTYMCPSERVER_TRANSLATION_STYLE', true];
        yield 'free shipping written by shipping_preferences_update' => ['PS_SHIPPING_FREE_PRICE', true];
        yield 'default carrier written by shipping_preferences_update' => ['PS_CARRIER_DEFAULT', true];
        yield 'shipping setting no tool writes' => ['PS_SHIPPING_METHOD', false];
    }

    #[DataProvider('provideConfigurationKeys')]
    public function testPreview_ConfigurationValues_AreShownOnlyForTheModulesOwnSettings(string $key, bool $shown): void
    {
        $preview = ['change_id' => 1, 'can_revert' => true, 'blocker' => null, 'later_change_ids' => [], 'objects' => [
            ['type' => 'Configuration', 'id' => 0, 'label' => $key, 'fields' => [['field' => $key, 'id_lang' => null, 'now' => 'value-now', 'restored' => 'value-before']],
                'conflicts' => [['reason' => 'value_changed_since', 'field' => $key, 'current' => 'value-now']]],
        ]];

        $object = ChangeSetPresenter::preview($preview, true, true)['objects'][0];

        self::assertSame($shown ? 'value-now' : ChangeSetPresenter::HIDDEN, $object['fields'][0]['now']);
        self::assertSame($shown ? 'value-before' : ChangeSetPresenter::HIDDEN, $object['fields'][0]['restored']);
        self::assertSame($shown ? 'value-now' : ChangeSetPresenter::HIDDEN, $object['conflicts'][0]['current']);
        self::assertSame($key, $object['label'], 'The key itself stays visible: the undo still puts it back.');
    }

    #[DataProvider('provideOtherModulesSecretKeys')]
    public function testConfigurationWillChange_OtherModulesCredentialNames_AreNeverRecorded(string $key): void
    {
        $recording = new ChangeRecording('product_update', 1, 1, $this->shop);
        $recording->configurationWillChange($key, false, 1, 1);
        $this->shop->configuration[$key . ':1:1'] = new ConfigurationValue(true, 'secret');

        self::assertSame([], $recording->records());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideOtherModulesOrdinaryKeys(): iterable
    {
        yield 'per-country fee, Slovakia' => ['MYCARRIER_FEE_SK'];
        yield 'Slovak label' => ['MYMODULE_SK_LABEL'];
    }

    #[DataProvider('provideOtherModulesOrdinaryKeys')]
    public function testConfigurationWillChange_OtherModulesOrdinaryNames_AreRecorded(string $key): void
    {
        $recording = new ChangeRecording('product_update', 1, 1, $this->shop);
        $recording->configurationWillChange($key, false, 1, 1);
        $this->shop->configuration[$key . ':1:1'] = new ConfigurationValue(true, '4.90');

        self::assertCount(1, $recording->records());
        self::assertNotSame(\Mintfull\MintyMcpServer\History\ChangeSet::NOTE_INCOMPLETE, $recording->note());
    }

    public function testRead_CredentialFieldNamesOfModules_AreNeverKept(): void
    {
        $object = new class () {
            public int $id = 1;
            public string $access_token = 'a';
            public string $client_secret = 'b';
            public string $name = 'App';
        };

        self::assertSame(['name' => 'App'], ObjectDiff::read($object, ['access_token' => [], 'client_secret' => [], 'name' => []])['fields']);
    }

    public function testDenial_UndoOfADeletion_NeedsTheCreateRight(): void
    {
        $registry = new ToolRegistry();
        $registry->add(new ToolDefinition('manufacturer_delete', 'T', 'D', [], [], Capability::BRANDS_DELETE, static fn (): array => [], readOnly: false));
        $access = new HistoryAccess($this->store, $registry);
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::DELETE_UNDOABLE, 'Manufacturer', 5, 'Acme', ['shops' => [1]])], 'manufacturer_delete');
        $employee = new \Employee();
        $employee->id = 1;

        $deleteOnly = static fn (RightInterface $right): bool => 'brands.delete' === $right->id();
        $both = static fn (RightInterface $right): bool => in_array($right->id(), ['brands.delete', 'brands.create'], true);

        self::assertSame(['reason' => HistoryAccess::DENIED_MISSING_RIGHT, 'right' => 'brands.create'], $access->denial($set, $employee, $deleteOnly));
        self::assertNull($access->denial($set, $employee, $both));
    }

    public function testPreview_CreatedCustomer_IsNeverRemovedByAnUndo(): void
    {
        $customer = new \Customer();
        $customer->id = 12;
        $this->shop->put($customer);
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::CREATE, 'Customer', 12, '', ['fingerprint' => 'f'])]);

        self::assertSame(ChangeReverter::BLOCKER_ACCOUNT, $this->reverter->preview($set, 1)['blocker']);
    }

    public function testPreview_ObjectMovedOffTheShopOfTheChange_IsAConflict(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '24.90'));
        $this->shop->shops['HistoryTestProduct:7'] = [2];
        $set = $this->store->add(1, [self::priceChange()]);

        self::assertSame('not_on_this_shop', $this->reverter->preview($set, 1)['objects'][0]['conflicts'][0]['reason']);
    }

    public function testRevert_ObjectSharedWithAShopTheEmployeeCannotManage_ChangesNothing(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '24.90'));
        $this->shop->shops['HistoryTestProduct:7'] = [1, 2];
        $this->shop->managesShops = false;
        $set = $this->store->add(1, [self::priceChange()]);

        self::assertSame(ChangeReverter::BLOCKER_SHOPS, $this->reverter->preview($set, 1)['blocker']);
        try {
            $this->reverter->revert($set, 1, 5, 1);
            self::fail('The undo should be refused.');
        } catch (\RuntimeException) {
            self::assertSame([], $this->shop->saved);
        }
    }

    public function testPreview_ConfigurationOfAnotherShop_IsRefused(): void
    {
        $this->shop->configuration['PS_X:1:2'] = new ConfigurationValue(true, 'new');
        $set = $this->store->add(1, [new ChangeRecord(ChangeOperation::CONFIGURATION, 'Configuration', 0, 'PS_X', [
            'id_shop_group' => 1,
            'id_shop' => 2,
            'multilingual' => false,
            'before' => ['exists' => true, 'value' => 'old'],
            'after' => ['exists' => true, 'value' => 'new'],
        ], 'PS_X')]);

        self::assertSame(ChangeReverter::BLOCKER_OTHER_SHOP, $this->reverter->preview($set, 1)['blocker']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideSecretKeys(): iterable
    {
        yield 'API key of a module' => ['MYMODULE_API_KEY'];
        yield 'token' => ['MYMODULE_ACCESS_TOKEN'];
        yield 'password' => ['MYMODULE_SMTP_PASSWORD'];
        yield 'secret' => ['STRIPE_SECRET'];
        yield 'internal setting written in lower case' => ['mintymcpserver_capabilities'];
    }

    #[DataProvider('provideSecretKeys')]
    public function testConfigurationWillChange_SecretOrInternalKey_IsNeverRecorded(string $key): void
    {
        $recording = new ChangeRecording('cms_update_page', 1, 1, $this->shop);
        $recording->configurationWillChange($key, false, 1, 1);
        $this->shop->configuration[$key . ':1:1'] = new ConfigurationValue(true, 'sk_live_123');

        self::assertSame([], $recording->records());
    }

    public function testRead_CredentialFields_AreNeverKept(): void
    {
        $object = new class () {
            public int $id = 1;
            public string $token = 'abc';
            public string $key = 'WSKEY';
            public string $name = 'Thread';
        };

        $state = ObjectDiff::read($object, ['token' => [], 'key' => [], 'name' => []]);

        self::assertSame(['name' => 'Thread'], $state['fields']);
    }

    public function testEncode_PayloadOverTheLimit_IsNotKept(): void
    {
        self::assertSame('', ChangeStore::encode(['text' => str_repeat('a', 1_000_001)]));
    }

    private static function priceChange(): ChangeRecord
    {
        return new ChangeRecord(ChangeOperation::UPDATE, 'HistoryTestProduct', 7, 'Pull', [
            'fields' => ['price' => ['before' => '19.90', 'after' => '24.90']],
            'lang' => [],
        ]);
    }
}
