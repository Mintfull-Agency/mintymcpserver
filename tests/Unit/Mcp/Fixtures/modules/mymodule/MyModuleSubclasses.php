<?php

declare(strict_types=1);

// A subclass of a core ObjectModel, defined in mymodule: still a real product.
class MyModuleShopProduct extends Product
{
}

// A subclass of the customer account, defined in mymodule: still a customer account.
class MyModuleCustomer extends Customer
{
}

// A subclass of another ObjectModel of mymodule: the module's own all the way to ObjectModel.
class MyModuleArchivedReport extends MyModuleReport
{
}
