<?php

namespace SilverShop\Invoicing\Tests;

use RuntimeException;
use SilverStripe\Control\Email\Email;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Notes what the hooks of version 1.6 were called for, and can fail in them.
 */
class HookTestExtension extends Extension implements TestOnly
{
    /** @var list<string> numbers of the documents */
    public static array $issued = [];

    /** @var list<string> */
    public static array $emailed = [];

    public static bool $failAfterIssue = false;

    public static bool $failEmail = false;

    public static function reset(): void
    {
        self::$issued = [];
        self::$emailed = [];
        self::$failAfterIssue = false;
        self::$failEmail = false;
    }

    protected function onAfterIssue(): void
    {
        if (self::$failAfterIssue) {
            throw new RuntimeException('Failed on purpose');
        }
        self::$issued[] = (string) $this->getOwner()->Number;
    }

    protected function updateDocumentEmail(Email $email): void
    {
        if (self::$failEmail) {
            throw new RuntimeException('Failed on purpose');
        }
        $email->addAttachmentFromData('<x/>', 'test.xml', 'application/xml');
        self::$emailed[] = (string) $this->getOwner()->Number;
    }
}
