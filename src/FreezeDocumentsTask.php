<?php

namespace SilverShop\Invoicing;

use SilverStripe\Control\Director;
use SilverStripe\Core\Convert;
use SilverStripe\Dev\BuildTask;
use SilverStripe\Forms\LiteralField;
use SilverStripe\ORM\DataList;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\Security\Permission;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Throwable;

/**
 * Records the page of every issued document that doesn't have one, which are those from before version 1.3. Run it once after
 * the update, before the shop changes its address, logo or templates. Documents that are recorded already are left alone, so
 * it can be run again after a timeout.
 */
class FreezeDocumentsTask extends BuildTask
{
    protected static string $commandName = 'invoicing-freeze-documents';

    protected string $title = 'Record issued invoices and credit memos';

    protected static string $description = 'Records the page of every issued invoice and credit memo from before version 1.3 as it '
        . 'is now, so that it no longer follows the settings of the shop. Numbers, dates, lines and totals stay the same.';

    /**
     * The issued documents of which the page isn't recorded yet.
     *
     * @param class-string<ShopInvoice|ShopCreditMemo> $class
     */
    public static function todo(string $class): DataList
    {
        $table = $class::getSchema()->tableName($class);

        return $class::get()
            ->filter('Status', 'Issued')
            ->leftJoin(
                'SilverShop_FrozenDocument',
                '"Frozen"."DocumentID" = "' . $table . '"."ID" AND "Frozen"."DocumentClass" = "' . $table . '"."ClassName"',
                'Frozen'
            )
            ->where('"Frozen"."ID" IS NULL');
    }

    /**
     * For the list of documents in the CMS, as long as there is something to do.
     *
     * @param class-string<ShopInvoice|ShopCreditMemo> $class
     */
    public static function notice(string $class): ?LiteralField
    {
        $count = self::todo($class)->count();
        if (!$count) {
            return null;
        }

        $text = Convert::raw2xml(_t(
            'SilverShop\\Invoicing\\Document.TODO_NOTICE',
            'Documents from before this version that are not recorded yet: {count}. Do this before the address, logo or VAT '
            . 'number of the shop changes, because they follow it until then.',
            ['count' => $count]
        ));
        if (Permission::check(['ADMIN', 'ALL_DEV_ADMIN', 'BUILDTASK_CAN_RUN'])) {
            $text .= sprintf(
                ' <a href="%s" target="_blank" rel="noopener">%s</a>',
                Director::absoluteURL('dev/tasks/' . self::getName()),
                Convert::raw2xml(_t('SilverShop\\Invoicing\\Document.TODO_LINK', 'Record them now'))
            );
        }

        return LiteralField::create('FreezeDocumentsNotice', '<p class="message warning">' . $text . '</p>');
    }

    public function getOptions(): array
    {
        return [
            new InputOption('pdf', null, InputOption::VALUE_NONE, 'Also make the PDF of every document that doesn\'t have one yet'),
        ];
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $failed = 0;
        foreach ([ShopInvoice::class, ShopCreditMemo::class] as $class) {
            $done = 0;
            // Their numbers first: a document that is done is no longer in the list.
            foreach (self::todo($class)->column('ID') as $id) {
                $failed += $this->attempt($output, static fn () => $class::get()->byID($id)->freeze()) ? 0 : 1;
                $done++;
            }
            $output->writeln(sprintf('%s: %d recorded', $class::singleton()->i18n_plural_name(), $done));
        }

        if ($input->getOption('pdf')) {
            $ids = FrozenDocument::get()->filter('FileHash', null)->column('ID');
            foreach ($ids as $id) {
                $failed += $this->attempt($output, static fn () => FrozenDocument::get()->byID($id)->pdf()) ? 0 : 1;
            }
            $output->writeln(sprintf('%d PDFs made', count($ids)));
        }

        if ($failed) {
            $output->writeln(sprintf('%d failed, run the task again to try those again', $failed));
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }

    private function attempt(PolyOutput $output, callable $job): bool
    {
        try {
            $result = $job();
        } catch (Throwable $e) {
            $output->writeln($e->getMessage());

            return false;
        }

        return !$result instanceof FrozenDocument || $result->isInDB();
    }
}
