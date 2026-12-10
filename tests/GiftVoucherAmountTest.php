<?php

namespace SilverShop\Discounts\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use SilverShop\Cart\ShoppingCart;
use SilverShop\Discounts\Page\GiftVoucherProduct;
use SilverShop\Discounts\Page\GiftVoucherProductController;
use SilverShop\ORM\FieldType\ShopCurrency;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\Forms\Form;
use SilverStripe\ORM\FieldType\DBCurrency;
use SilverStripe\Security\SecurityToken;

/**
 * The amount a customer types for a gift voucher, submitted the way a browser does.
 */
class GiftVoucherAmountTest extends FunctionalTest
{
    protected static $fixture_file = [
        'GiftVouchers.yml'
    ];

    protected $autoFollowRedirection = false;

    protected GiftVoucherProduct $voucher;

    protected function setUp(): void
    {
        parent::setUp();

        ShoppingCart::singleton()->clear();
        SecurityToken::disable();

        $this->voucher = $this->objFromFixture(GiftVoucherProduct::class, 'variable');
        $this->voucher->copyVersionToStage('Stage', 'Live');
    }

    protected function tearDown(): void
    {
        SecurityToken::enable();
        parent::tearDown();
    }

    /**
     * @return array<string, array{string, float|null, float|null}> typed, amount with decimal comma, with decimal point
     */
    public static function amounts(): array
    {
        return [
            'whole' => ['25', 25.0, 25.0],
            'comma, two decimals' => ['25,50', 25.5, 25.5],
            'point, two decimals' => ['25.50', 25.5, 25.5],
            'comma, one decimal' => ['25,5', 25.5, 25.5],
            'thousands and decimals, continental' => ['1.250,50', 1250.5, 1250.5],
            'thousands and decimals, English' => ['1,250.50', 1250.5, 1250.5],
            'more thousands' => ['1.250.000', 1250000.0, 1250000.0],
            'space between thousands' => ['1 250,50', 1250.5, 1250.5],
            'no thousands sign' => ['1250,50', 1250.5, 1250.5],
            'with the sign of the currency' => ['€ 25,50', 25.5, 25.5],
            'sign of the currency at the end' => ['25,50 €', 25.5, 25.5],
            // Three digits after the only point or comma: thousands when the shop writes them that way
            'three digits after a point' => ['1.250', 1250.0, null],
            'three digits after a comma' => ['1,250', null, 1250.0],
            'three digits after a point, two before' => ['25.500', 25500.0, null],
            'starts with zero, point' => ['0.500', null, null],
            'starts with zero, comma' => ['0,500', null, null],
            'four digits after the comma' => ['25,5000', null, null],
            'space instead of a comma' => ['25 50', null, null],
            'comma twice' => ['25,50,50', null, null],
            'mixed up thousands' => ['1,250.500', null, null],
            'two amounts' => ['25-50', null, null],
            'negative' => ['-25', null, null],
            'exponent' => ['1e3', null, null],
            'other currency' => ['$25', null, null],
            'text' => ['twenty', null, null],
            'nothing' => ['', null, null],
        ];
    }

    #[DataProvider('amounts')]
    public function testAmountInAShopWithADecimalComma(string $typed, ?float $comma): void
    {
        $this->useNotation(',', '.');
        $this->assertVoucherInCart($comma, $typed);
    }

    #[DataProvider('amounts')]
    public function testAmountInAShopWithADecimalPoint(string $typed, ?float $comma, ?float $point): void
    {
        $this->useNotation('.', ',');
        $this->assertVoucherInCart($point, $typed);
    }

    public function testMinimumIsCheckedAgainstTheAmountThatWasMeant(): void
    {
        $this->useNotation(',', '.');

        // The minimum is 10: read as 950 this would pass
        $this->assertVoucherInCart(null, '9,50');
        $this->assertVoucherInCart(10.0, '10,00');
    }

    /**
     * @return array<string, array{string, string, bool, string}>
     */
    public static function notations(): array
    {
        return [
            'continental' => [',', '.', false, '€1.250,00'],
            'English' => ['.', ',', false, '€1,250.00'],
            'French' => [',', ' ', true, '1 250,00 €'],
            'Swiss' => ['.', "'", false, "€1'250.00"],
            'only the decimal sign is set' => [',', ',', false, '€1250,00'],
        ];
    }

    #[DataProvider('notations')]
    public function testSuggestedAmountCanBeSubmittedAsItIs(
        string $decimal,
        string $thousand,
        bool $appendSymbol,
        string $shown
    ): void {
        $this->useNotation($decimal, $thousand);
        Config::modify()->set(ShopCurrency::class, 'append_symbol', $appendSymbol);
        $this->voucher->BasePrice = 1250;
        $this->voucher->write();
        $this->voucher->copyVersionToStage('Stage', 'Live');

        $this->assertSame($shown, $this->voucherForm()->Fields()->dataFieldByName('UnitPrice')->getFormattedValue());
        $this->assertVoucherInCart(1250.0, $shown);
    }

    public function testRefusedAmountComesBackWithAnExplanation(): void
    {
        $this->useNotation('.', ',');
        $this->assertVoucherInCart(null, '1.250');

        $field = $this->voucherForm()->restoreFormState()->Fields()->dataFieldByName('UnitPrice');

        $this->assertSame('1.250', $field->getFormattedValue());
        $this->assertSame('Please write the amount like this: 1250.50', $field->getMessage());
    }

    public function testSameAmountInAnotherNotationIsTheSameLine(): void
    {
        $this->assertVoucherInCart(25.5, '25,50');
        $this->assertVoucherInCart(25.5, '25.50');
        $this->assertEquals(2, ShoppingCart::curr()->Items()->first()->Quantity);
    }

    public function testFixedVoucherIsStillAdded(): void
    {
        $this->voucher = $this->objFromFixture(GiftVoucherProduct::class, '25fixed');
        $this->voucher->copyVersionToStage('Stage', 'Live');

        $this->post($this->voucher->Link('Form'), ['Quantity' => 1, 'action_addtocart' => 1]);

        $this->assertEquals(25, ShoppingCart::curr()->Items()->first()->UnitPrice());
    }

    protected function voucherForm(): Form
    {
        return GiftVoucherProductController::create($this->voucher)->Form();
    }

    protected function useNotation(string $decimal, string $thousand): void
    {
        Config::modify()
            ->set(DBCurrency::class, 'currency_symbol', '€')
            ->set(ShopCurrency::class, 'decimal_delimiter', $decimal)
            ->set(ShopCurrency::class, 'thousand_delimiter', $thousand);
    }

    protected function assertVoucherInCart(?float $amount, string $typed): void
    {
        $this->post($this->voucher->Link('Form'), [
            'UnitPrice' => $typed,
            'Quantity' => 1,
            'action_addtocart' => 1,
        ]);

        $order = ShoppingCart::curr();
        $amounts = $order ? array_map(floatval(...), $order->Items()->column('UnitPrice')) : [];

        $this->assertSame($amount === null ? [] : [$amount], $amounts, sprintf('Typed: "%s"', $typed));
    }
}
