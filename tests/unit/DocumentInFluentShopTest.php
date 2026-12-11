<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Invoicing\InvoiceService;
use SilverStripe\Assets\Dev\TestAssetStore;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\i18n\i18n;
use SilverStripe\ORM\DB;
use SilverStripe\SiteConfig\SiteConfig;
use TractorCow\Fluent\Extension\FluentExtension;
use TractorCow\Fluent\Model\Locale;
use TractorCow\Fluent\State\FluentState;

/**
 * With tractorcow/silverstripe-fluent the settings of the shop have a text for each language. Skipped without that module.
 */
class DocumentInFluentShopTest extends SapphireTest
{
    use DocumentTestHelpers;

    protected $usesDatabase = true;

    public static function getRequiredExtensions()
    {
        return class_exists(FluentExtension::class) ? [SiteConfig::class => [FluentExtension::class]] : [];
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(FluentExtension::class)) {
            $this->markTestSkipped('tractorcow/silverstripe-fluent is not installed');
        }
        TestAssetStore::activate('DocumentInFluentShopTest');
        foreach (['en_US' => true, 'nl_NL' => false] as $code => $isDefault) {
            Locale::create(['Locale' => $code, 'Title' => $code, 'URLSegment' => $code, 'IsGlobalDefault' => $isDefault])->write();
        }
        Locale::clearCached();
        FluentState::singleton()->setLocale('en_US');
        $this->setUpShop();
        $this->shop(['InvoiceUseCustomerLocale' => true, 'InvoicePaymentText' => 'Our account']);
        FluentState::singleton()->withState(function (FluentState $state): void {
            $state->setLocale('nl_NL');
            $this->shop(['InvoicePaymentText' => 'Onze rekening']);
        });
    }

    protected function tearDown(): void
    {
        TestAssetStore::reset();
        parent::tearDown();
    }

    /**
     * A message of the payment provider arrives in the default language.
     */
    public function testSettingsAreInTheLanguageOfTheDocument(): void
    {
        $order = $this->order();
        DB::prepared_query('UPDATE "SilverShop_Order" SET "Locale" = ? WHERE "ID" = ?', ['nl_NL', $order->ID]);
        $this->assertSame('Our account', SiteConfig::current_site_config()->InvoicePaymentText);
        $invoice = InvoiceService::invoiceForOrder($this->reload($order));

        $html = $invoice->forTemplate();
        $this->assertStringContainsString('Nog niet betaald', $html);
        $this->assertStringContainsString('Onze rekening', $html);
        $this->assertStringNotContainsString('Our account', $html);

        $this->assertSame('en_US', FluentState::singleton()->getLocale());
        $this->assertSame('en_US', i18n::get_locale());
        $this->assertSame('Our account', SiteConfig::current_site_config()->InvoicePaymentText);
    }
}
