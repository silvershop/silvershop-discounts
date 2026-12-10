<?php

namespace SilverShop\Discounts\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use SilverShop\Discounts\Page\GiftVoucherProduct;
use SilverShop\Discounts\Page\GiftVoucherProductController;
use SilverShop\Discounts\Model\GiftVoucherOrderItem;
use SilverShop\Discounts\Model\OrderCoupon;
use SilverShop\Model\Order;
use SilverStripe\Control\Email\Email;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Model\ArrayData;

class GiftVoucherTest extends SapphireTest
{
    protected static $fixture_file = [
        'GiftVouchers.yml'
    ];

    protected GiftVoucherProduct $fixed10GiftVoucherProduct;

    protected GiftVoucherProduct $variableGiftVoucherProduct;

    protected function setUp(): void
    {
        parent::setUp();

        $this->variableGiftVoucherProduct = $this->objFromFixture(GiftVoucherProduct::class, 'variable');
        $this->variableGiftVoucherProduct->copyVersionToStage('Stage', 'Live');

        $this->fixed10GiftVoucherProduct = $this->objFromFixture(GiftVoucherProduct::class, '10fixed');
        $this->fixed10GiftVoucherProduct->copyVersionToStage('Stage', 'Live');
    }

    public function testCusomisableVoucher(): void
    {
        $giftVoucherProductController =  GiftVoucherProductController::create($this->variableGiftVoucherProduct);
        $form = $giftVoucherProductController->Form();

        $form->loadDataFrom(
            [
                'UnitPrice' => 32.35,
                'Quantity' => 1
            ]
        );
        $this->assertTrue($form->validate()->isValid(), 'Voucher form is valid');

        $form->loadDataFrom(
            [
                'UnitPrice' => 3,
                'Quantity' => 5
            ]
        );
        $this->assertFalse($form->validate()->isValid(), 'Tested unit price is below minimum amount');

        $form->loadDataFrom(
            [
                'UnitPrice' => 0,
                'Quantity' => 5
            ]
        );
        $this->assertFalse($form->validate()->isValid(), 'Tested unit price is zero');
    }

    public function testFixedVoucher(): void
    {
        $giftVoucherProductController =  GiftVoucherProductController::create($this->fixed10GiftVoucherProduct);
        $form = $giftVoucherProductController->Form();
        $form->loadDataFrom(
            ['Quantity' => 2]
        );

        $this->assertTrue($form->validate()->isValid(), 'Valid voucher');
    }

    public function testCreateCoupon(): void
    {
        $orderItem = $this->variableGiftVoucherProduct->createItem(
            1,
            ['UnitPrice' => 15.00]
        );

        $this->assertInstanceOf(GiftVoucherOrderItem::class, $orderItem);
        $coupon = $orderItem->createCoupon();
        $this->assertInstanceOf(OrderCoupon::class, $coupon);

        $this->assertEqualsWithDelta(15.00, $coupon->Amount, PHP_FLOAT_EPSILON);
        $this->assertSame('Amount', $coupon->Type, "Coupon type is 'Amount'");
    }

    public function testVoucherEmailUsesTheSharedShopEmailShell(): void
    {
        $coupon = OrderCoupon::create(['Code' => 'GIFT-2026', 'Type' => 'Amount', 'Amount' => 25]);

        $html = (string) ArrayData::create(['Coupon' => $coupon])
            ->renderWith('SilverShop\\Discounts\\Email\\GiftVoucherEmail');

        $this->assertStringContainsString('class="silvershop-email silvershop-email--gift-voucher"', $html);
        $this->assertStringContainsString('silvershop-email__footer', $html);
        $this->assertStringContainsString('GIFT-2026', $html);
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function adminEmails(): array
    {
        return [
            'with a name' => [['shop@example.com' => 'The Shop'], 'shop@example.com'],
            'without a name' => ['shop@example.com', 'shop@example.com'],
            'in a list' => [['shop@example.com'], 'shop@example.com'],
            'not set' => [null, 'no-reply@'],
        ];
    }

    #[DataProvider('adminEmails')]
    public function testPaidOrderSendsTheVoucher(mixed $adminEmail, string $from): void
    {
        Email::config()->set('admin_email', $adminEmail);
        $order = $this->payForVoucher('customer@example.com');

        $this->assertSame('Paid', Order::get()->byID($order->ID)->Status);
        $this->assertSame(1, OrderCoupon::get()->count());
        $email = $this->findEmail('customer@example.com', null, 'Gift voucher');
        $this->assertNotNull($email);
        $this->assertStringContainsString($from, implode(',', (array) $email['From']));
        $this->assertStringContainsString(OrderCoupon::get()->first()->Code, $email['Content']);
    }

    public function testVoucherThatCannotBeSentDoesNotStopThePayment(): void
    {
        $order = $this->payForVoucher('not an address');

        $this->assertSame('Paid', Order::get()->byID($order->ID)->Status);
        $this->assertSame(1, OrderCoupon::get()->count(), 'The shop can still send the code');
    }

    private function payForVoucher(string $customer): Order
    {
        // The receipt of core is another email
        Order::config()->set('send_receipt', false);
        $order = Order::create(['Status' => 'Unpaid', 'Email' => $customer]);
        $order->write();
        $item = $this->variableGiftVoucherProduct->createItem(1, ['UnitPrice' => 15.00]);
        $item->OrderID = $order->ID;
        $item->write();

        $order = Order::get()->byID($order->ID);
        $order->Status = 'Paid';
        $order->write();

        return $order;
    }
}
