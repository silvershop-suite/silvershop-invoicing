<?php

namespace SilverShop\Invoicing\Tests;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * The key of an order, as silvershop-suite/order-confirmation has it.
 */
class TestGuestTokenExtension extends Extension implements TestOnly
{
    private static array $db = [
        'GuestToken' => 'Varchar(32)',
    ];
}
