<?php

namespace SilverShop\Invoicing;

use SilverStripe\ORM\DataObject;
use Throwable;

/**
 * An image on recorded pages (the logo), once for all the pages that have it. See {@link FrozenDocument}.
 *
 * @property string $Checksum
 * @property string $Data
 */
class FrozenDocumentImage extends DataObject
{
    private static string $table_name = 'SilverShop_FrozenDocumentImage';

    private static array $db = [
        'Checksum' => 'Varchar(64)', // SHA-256 of Data
        'Data' => 'Text', // data:image/png;base64,…
    ];

    private static array $indexes = [
        'Checksum' => ['type' => 'unique', 'columns' => ['Checksum']],
    ];

    private const IN_PAGE = 'silvershop-image:';

    /**
     * Saves the images of a page and puts a reference to them in it.
     */
    public static function takeFrom(string $html): string
    {
        return preg_replace_callback(
            '~data:image/[a-z0-9.+-]+;base64,[A-Za-z0-9+/=]+~',
            static function (array $match): string {
                $checksum = hash('sha256', $match[0]);
                try {
                    if (!self::isSaved($checksum)) {
                        self::create(['Checksum' => $checksum, 'Data' => $match[0]])->write();
                    }
                } catch (Throwable $e) {
                    // Another document with the same image at the same moment?
                    if (!self::isSaved($checksum)) {
                        return $match[0];
                    }
                }

                return self::IN_PAGE . $checksum;
            },
            $html
        ) ?? $html;
    }

    /**
     * @phpstan-impure
     */
    private static function isSaved(string $checksum): bool
    {
        return self::get()->filter('Checksum', $checksum)->exists();
    }

    public static function putBack(string $html): string
    {
        return preg_replace_callback(
            '~' . self::IN_PAGE . '([0-9a-f]{64})~',
            static fn (array $match): string => (string) self::get()->filter('Checksum', $match[1])->first()?->Data,
            $html
        ) ?? $html;
    }

    public function canView($member = null): bool
    {
        return false;
    }

    public function canEdit($member = null): bool
    {
        return false;
    }

    public function canDelete($member = null): bool
    {
        return false;
    }

    public function canCreate($member = null, $context = []): bool
    {
        return false;
    }
}
