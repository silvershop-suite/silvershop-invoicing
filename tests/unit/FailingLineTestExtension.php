<?php

namespace SilverShop\Invoicing\Tests;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * A module with a mistake in it.
 */
class FailingLineTestExtension extends Extension implements TestOnly
{
    public static string $error = '';

    protected function updateSnapshotLine(): void
    {
        throw new self::$error('A module went wrong');
    }
}
