<?php

namespace SilverShop\Discounts\Tests;

use SilverShop\Discounts\Calculator;
use SilverShop\Discounts\Model\Discount;
use SilverShop\Discounts\Model\Modifiers\OrderDiscountModifier;
use SilverShop\Discounts\Model\OrderDiscount;
use SilverShop\Model\Order;
use SilverShop\Page\Product;
use SilverShop\Tests\ShopTestBootstrap;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\Queries\SQLSelect;

/**
 * The calculator writes the links between an order and its discounts only when they change. Removing
 * and adding them on every calculation made two carts deadlock on MySQL.
 */
class LinkedDiscountsTest extends SapphireTest
{
    private const ITEM_LINKS = 'SilverShop_OrderItem_Discounts';

    private const MODIFIER_LINKS = 'SilverShop_OrderDiscountModifier_Discounts';

    protected static $fixture_file = [
        'shop.yml'
    ];

    protected Order $cart;

    protected function setUp(): void
    {
        parent::setUp();
        ShopTestBootstrap::setConfiguration();

        Order::config()->modifiers = [
            OrderDiscountModifier::class
        ];

        foreach (['socks', 'tshirt', 'mp3player'] as $product) {
            $this->objFromFixture(Product::class, $product)->publishRecursive();
        }

        // 20 x $8 socks, 10 x $25 tshirts, 2 x $200 mp3 players
        $this->cart = $this->objFromFixture(Order::class, 'megacart');
    }

    public function testFirstCalculationOnlyAddsLinks(): void
    {
        $this->discount(['ForItems' => true]);
        $this->discount(['ForItems' => false, 'ForCart' => true]);

        $writes = $this->writesDuringCalculation();

        // three items and the modifier
        $this->assertCount(4, $writes);

        foreach ($writes as $write) {
            $this->assertStringStartsWith('INSERT', $write);
        }
    }

    public function testNothingIsWrittenWithoutDiscounts(): void
    {
        $this->assertSame([], $this->writesDuringCalculation());
    }

    public function testRecalculatingAnUnchangedOrderWritesNothing(): void
    {
        $this->discount(['ForItems' => true]);
        $this->discount(['ForItems' => false, 'ForCart' => true]);

        $total = Calculator::create($this->cart)->calculate();
        $items = $this->links(self::ITEM_LINKS);
        $modifier = $this->links(self::MODIFIER_LINKS);

        $this->assertSame([], $this->writesDuringCalculation());
        $this->assertEqualsWithDelta($total, Calculator::create($this->cart)->calculate(), 0.001);
        $this->assertSame($items, $this->links(self::ITEM_LINKS));
        $this->assertSame($modifier, $this->links(self::MODIFIER_LINKS));
    }

    public function testChangedAmountsAreUpdatedInPlace(): void
    {
        $forItems = $this->discount(['ForItems' => true]);
        $forCart = $this->discount(['ForItems' => false, 'ForCart' => true]);
        Calculator::create($this->cart)->calculate();
        $items = $this->links(self::ITEM_LINKS);
        $modifier = $this->links(self::MODIFIER_LINKS);

        foreach ([$forItems, $forCart] as $discount) {
            $discount->Percent = 0.2;
            $discount->write();
        }

        // items: 20% of 810 = 162, cart: 20% of 810 = 162
        $this->assertEqualsWithDelta(324, Calculator::create($this->cart)->calculate(), 0.001);

        $this->assertSame(array_keys($items), array_keys($this->links(self::ITEM_LINKS)));
        $this->assertSame(array_keys($modifier), array_keys($this->links(self::MODIFIER_LINKS)));
        $this->assertEqualsWithDelta(162, array_sum($this->links(self::ITEM_LINKS)), 0.001);
        $this->assertEqualsWithDelta(162, array_sum($this->links(self::MODIFIER_LINKS)), 0.001);
    }

    public function testDiscountsThatNoLongerApplyAreRemoved(): void
    {
        $old = $this->discount(['Title' => 'Old', 'ForItems' => true, 'ForCart' => true]);
        Calculator::create($this->cart)->calculate();
        $this->assertListEquals([['Title' => 'Old']], $this->cart->Discounts());

        $old->Active = false;
        $old->write();
        $this->discount(['Title' => 'New', 'ForItems' => true]);

        $this->assertEqualsWithDelta(81, Calculator::create($this->cart)->calculate(), 0.001);
        $this->assertListEquals([['Title' => 'New']], $this->cart->Discounts());
        $this->assertCount(3, $this->links(self::ITEM_LINKS));
        $this->assertSame([], $this->links(self::MODIFIER_LINKS));
    }

    public function testLinksOfOtherOrdersAreLeftAlone(): void
    {
        $discount = $this->discount(['ForItems' => true, 'ForCart' => true]);
        $other = $this->objFromFixture(Order::class, 'othercart');
        Calculator::create($other)->calculate();
        $items = $this->links(self::ITEM_LINKS);
        $modifier = $this->links(self::MODIFIER_LINKS);

        Calculator::create($this->cart)->calculate();
        $discount->Active = false;
        $discount->write();
        Calculator::create($this->cart)->calculate();

        $this->assertSame($items, $this->links(self::ITEM_LINKS));
        $this->assertSame($modifier, $this->links(self::MODIFIER_LINKS));
    }

    public function testADoubleLinkIsCleanedUp(): void
    {
        $discount = $this->discount(['ForItems' => true]);
        Calculator::create($this->cart)->calculate();
        $links = $this->links(self::ITEM_LINKS);

        // the same discount linked twice, as two simultaneous requests for one cart could leave it
        $item = $this->cart->Items()->first();
        DB::prepared_query(
            sprintf(
                'INSERT INTO "%s" ("SilverShop_OrderItemID", "SilverShop_DiscountID", "DiscountAmount") VALUES (?, ?, ?)',
                self::ITEM_LINKS
            ),
            [$item->ID, $discount->ID, 5]
        );
        $this->assertCount(4, $this->links(self::ITEM_LINKS));

        Calculator::create($this->cart)->calculate();

        $this->assertSame($links, $this->links(self::ITEM_LINKS));
        $this->assertEqualsWithDelta(81, $discount->getSavingsForOrder($this->cart), 0.001);
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function discount(array $data): Discount
    {
        $discount = OrderDiscount::create($data + [
            'Title' => '10% off',
            'Type' => 'Percent',
            'Percent' => 0.1
        ]);
        $discount->write();

        return $discount;
    }

    /**
     * The discount amounts in a link table, by the ID of the link.
     *
     * @return array<int, float>
     */
    protected function links(string $table): array
    {
        $amounts = [];

        foreach (SQLSelect::create('*', sprintf('"%s"', $table))->setOrderBy('"ID"')->execute() as $row) {
            $amounts[(int) $row['ID']] = (float) $row['DiscountAmount'];
        }

        return $amounts;
    }

    /**
     * Calculate the cart, and return the queries that wrote to the link tables.
     *
     * @return array<int, string>
     */
    protected function writesDuringCalculation(): array
    {
        $calculator = Calculator::create($this->cart);
        $_REQUEST['showqueries'] = 'inline';
        ob_start();

        try {
            $calculator->calculate();
        } finally {
            $output = (string) ob_get_clean();
            unset($_REQUEST['showqueries']);
        }

        $this->assertStringContainsString('SELECT', $output, 'the queries are shown');
        preg_match_all(
            '/(?:INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+"SilverShop_(?:OrderItem|OrderDiscountModifier)_Discounts"/',
            $output,
            $matches
        );

        return $matches[0];
    }
}
