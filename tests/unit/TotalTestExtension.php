<?php

namespace SilverShop\Invoicing\Tests;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * A module that gives something off.
 */
class TotalTestExtension extends Extension implements TestOnly
{
    protected function updateDocumentFromOrder(): void
    {
        $this->getOwner()->Total -= 5;
    }
}
