<?php

namespace SilverShop\Discounts;

use SilverStripe\Model\List\ArrayList;
use SilverShop\Discounts\Actions\ItemDiscountAction;
use SilverShop\Discounts\Actions\SubtotalDiscountAction;
use SilverShop\Discounts\Checkout\AppliedCouponCodes;
use SilverShop\Discounts\Extensions\Constraints\ItemDiscountConstraint;
use SilverShop\Discounts\Model\Discount;
use SilverShop\Discounts\Model\DiscountCode;
use SilverShop\Discounts\Model\Modifiers\OrderDiscountModifier;
use SilverShop\Discounts\Actions\ItemPercentDiscount;
use SilverShop\Discounts\Actions\ItemFixedDiscount;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverShop\Model\Order;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\ManyManyList;
use SilverStripe\ORM\Queries\SQLDelete;
use SilverStripe\ORM\Queries\SQLSelect;
use SilverStripe\ORM\Queries\SQLUpdate;

class Calculator
{
    use Injectable;

    protected Order $order;

    /** @var ArrayList<Discount> */
    protected ArrayList $discounts;

    protected OrderDiscountModifier $modifier;

    /**
     * Cart and shipping discounts worked out so far, by discount ID. They are linked to the modifier
     * at the end of the calculation.
     *
     * @var array<int, array{DiscountAmount: int|float, DiscountCodeID: int}>
     */
    protected array $modifierLinks = [];

    /**
     * Applied coupon codes (uppercase, normalised), used to attribute a redemption to the specific
     * child {@link DiscountCode} that unlocked a discount.
     *
     * @var array<int, string>
     */
    protected array $codes = [];

    /** @var array<int, array{Level: string, Amount: int|float, Discount: string}> */
    protected array $log = [];

    /** @param array<string, mixed> $context */
    public function __construct(Order $order, array $context = [])
    {
        $this->order = $order;

        if (!empty($context['use_applied_discounts'])) {
            // Reprice using the discounts already applied to this order (e.g. recalculating a
            // completed or refunded order) instead of re-matching currently-active discounts —
            // so a discount that has since expired/been disabled still applies to that order.
            $discounts = $order->Discounts();
        } else {
            // get qualifying discounts for this order
            $discounts = Discount::get_matching($this->order, $context);
        }

        // stacked discounts compound, so the order they are applied in matters
        $this->discounts = $discounts->sort(['Priority' => 'DESC', 'ID' => 'ASC']);

        $codes = $context['CouponCodes'] ?? [];
        $codes = is_array($codes) ? $codes : [$codes];

        if (!empty($context['CouponCode'])) {
            $codes[] = $context['CouponCode'];
        }

        $this->codes = AppliedCouponCodes::normalise($codes);
    }

    /**
     * Work out the discount for a given order.
     *
     * At each level (each item, the cart subtotal, and shipping) either the
     * single best discount is used, or - if it saves more - all discounts that
     * allow stacking, applied in priority order.
     */
    public function calculate(): int|float
    {
        $this->modifier = $this->order->getModifier(
            OrderDiscountModifier::class,
            true
        );

        $total = 0;

        $this->modifierLinks = [];

        // work out all item-level discounts, and load into infoitems
        $infoitems = $this->createPriceInfoList($this->order->Items());

        foreach ($this->getItemDiscounts() as $discount) {
            // item discounts will update info items
            $this->createItemAction($infoitems, $discount)->perform();
        }

        $stackable = $this->getStackableDiscounts($this->getItemDiscounts());

        if ($stackable->count() > 1) {
            foreach ($stackable as $discount) {
                $this->createItemAction($infoitems, $discount)
                    ->setStacking(true)
                    ->perform();
            }
        }

        // select best item-level discounts
        foreach ($infoitems as $infoitem) {
            $adjustments = $this->selectAdjustments(
                $infoitem->getBestAdjustment(),
                $infoitem->getStackedAdjustments(),
                $infoitem->getOriginalTotal()
            );

            $links = [];

            foreach ($adjustments as $adjustment) {
                $discount = $adjustment->getAdjuster();
                $amount = $adjustment->getValue();
                $total += $amount;

                $links[(int) $discount->ID] = [
                    'DiscountAmount' => $amount,
                    'DiscountCodeID' => $this->discountCodeID($discount)
                ];

                $this->logDiscountAmount('Item', $amount, $discount);
            }

            $this->saveLinkedDiscounts($infoitem->getItem()->Discounts(), $links);
        }

        $cartremainder = $this->order->SubTotal() - $total;
        // keep remainder sane, i.e above 0
        $cartremainder = $cartremainder < 0 ? 0 : $cartremainder;

        // work out all cart-level discounts, and load into cartpriceinfo
        $cartpriceinfo = new PriceInfo($this->order->SubTotal());

        foreach ($this->getCartDiscounts() as $discount) {
            $action = new SubtotalDiscountAction(
                $this->getDiscountableAmount($discount),
                $discount
            );

            $action->reduceRemaining($this->discountSubtotal($discount));

            $adjust = new Adjustment($action->perform(), $discount);
            $cartpriceinfo->adjustPrice($adjust);
        }

        $stackable = $this->getStackableDiscounts($this->getCartDiscounts());

        if ($stackable->count() > 1) {
            foreach ($stackable as $discount) {
                // each stacked discount applies to what is left after the ones before it
                $base = min(
                    $this->getDiscountableAmount($discount),
                    $cartremainder - $cartpriceinfo->getStackedDiscount()
                );

                $this->addStackedSubtotalAdjustment($cartpriceinfo, (float) $base, $discount);
            }
        }

        // select best cart-level discount(s)
        $adjustments = $this->selectAdjustments(
            $cartpriceinfo->getBestAdjustment(),
            $cartpriceinfo->getStackedAdjustments(),
            $cartremainder
        );

        foreach ($adjustments as $adjustment) {
            $discount = $adjustment->getAdjuster();
            $amount = $adjustment->getValue();
            $total += $amount;

            $this->modifierLinks[(int) $discount->ID] = [
                'DiscountAmount' => $amount,
                'DiscountCodeID' => $this->discountCodeID($discount)
            ];

            $this->logDiscountAmount('Cart', $amount, $discount);
        }

        if (class_exists('SilverShop\Shipping\ShippingFrameworkModifier') && $shipping = $this->order->getModifier('SilverShop\Shipping\ShippingFrameworkModifier')) {
            // Amount is nullable on the modifier until it has been calculated
            $shippingamount = (float) $shipping->Amount;

            // work out all shipping-level discounts, and load into shippingpriceinfo
            $shippingpriceinfo = new PriceInfo($shippingamount);

            foreach ($this->getShippingDiscounts() as $discount) {
                $action = new SubtotalDiscountAction($shippingamount, $discount);
                $action->reduceRemaining($this->discountSubtotal($discount));
                $shippingpriceinfo->adjustPrice(
                    new Adjustment($action->perform(), $discount)
                );
            }

            $stackable = $this->getStackableDiscounts($this->getShippingDiscounts());

            if ($stackable->count() > 1) {
                foreach ($stackable as $discount) {
                    $this->addStackedSubtotalAdjustment(
                        $shippingpriceinfo,
                        (float) $shippingpriceinfo->getStackedPrice(),
                        $discount
                    );
                }
            }

            // select best shipping-level discount(s)
            $adjustments = $this->selectAdjustments(
                $shippingpriceinfo->getBestAdjustment(),
                $shippingpriceinfo->getStackedAdjustments(),
                $shippingamount
            );

            foreach ($adjustments as $adjustment) {
                $discount = $adjustment->getAdjuster();
                $amount = $adjustment->getValue();
                $total += $amount;

                $this->modifierLinks[(int) $discount->ID] = [
                    'DiscountAmount' => $amount,
                    'DiscountCodeID' => $this->modifierLinks[(int) $discount->ID]['DiscountCodeID'] ?? 0
                ];

                $this->logDiscountAmount('Shipping', $amount, $discount);
            }
        }

        $this->saveLinkedDiscounts($this->modifier->Discounts(), $this->modifierLinks);

        return $total;
    }

    /**
     * Make the discounts linked to an order item or modifier match the given ones, writing only what
     * is different.
     *
     * Removing all links and adding them again makes two carts that are calculated at the same moment
     * deadlock: on MySQL, deleting links that don't exist locks the place in the index where the other
     * cart has to insert its own. Existing links are changed and removed by their own ID for the same
     * reason: that locks the one row, and nothing around it.
     *
     * @param ManyManyList<covariant Discount> $list
     * @param array<int, array{DiscountAmount: int|float, DiscountCodeID: int}> $links by discount ID
     */
    protected function saveLinkedDiscounts(ManyManyList $list, array $links): void
    {
        $table = sprintf('"%s"', $list->getJoinTable());
        $existing = SQLSelect::create('*', $table)
            ->addWhere([sprintf('%s."%s"', $table, $list->getForeignKey()) => $list->getForeignID()])
            ->setOrderBy(sprintf('%s."ID"', $table))
            ->execute();
        $written = false;

        // read all rows before writing to the same table
        foreach (iterator_to_array($existing, false) as $row) {
            $discountID = (int) $row[$list->getLocalKey()];
            $where = [sprintf('%s."ID"', $table) => (int) $row['ID']];

            if (!isset($links[$discountID])) {
                SQLDelete::create($table, $where)->execute();
                $written = true;
                continue;
            }

            $link = $links[$discountID];
            // a second link to the same discount is one too many
            unset($links[$discountID]);

            // amounts are stored in whole cents
            if (round((float) $row['DiscountAmount'], 2) === round((float) $link['DiscountAmount'], 2)
                && (int) $row['DiscountCodeID'] === $link['DiscountCodeID']
            ) {
                continue;
            }

            SQLUpdate::create($table, [
                '"DiscountAmount"' => $link['DiscountAmount'],
                '"DiscountCodeID"' => $link['DiscountCodeID']
            ], $where)->execute();
            $written = true;
        }

        if ($written) {
            Discount::singleton()->flushCache();
        }

        // what is left is not linked yet
        foreach ($links as $discountID => $link) {
            $list->add($discountID, $link);
        }
    }

    /**
     * Choose between the single best adjustment, and the stacked
     * adjustments - whichever saves more. The chosen adjustments are capped
     * so that together they never exceed $max.
     *
     * @param array<int, Adjustment> $stacked
     * @return array<int, Adjustment>
     */
    protected function selectAdjustments(?Adjustment $best, array $stacked, int|float $max): array
    {
        $stackedtotal = array_sum(array_map(
            fn (Adjustment $adjustment): int|float => $adjustment->getValue(),
            $stacked
        ));
        $besttotal = $best instanceof Adjustment ? $best->getValue() : 0;

        if (count($stacked) > 1 && $stackedtotal > $besttotal) {
            $adjustments = $stacked;
        } elseif ($best instanceof Adjustment) {
            $adjustments = [$best];
        } else {
            return [];
        }

        $output = [];
        $remaining = $max;

        foreach ($adjustments as $adjustment) {
            if ($remaining <= 0) {
                break;
            }

            $amount = min($adjustment->getValue(), $remaining);
            $remaining -= $amount;

            $output[] = $amount === $adjustment->getValue() ?
                $adjustment :
                new Adjustment($amount, $adjustment->getAdjuster());
        }

        return $output;
    }

    /**
     * Calculate a stacked subtotal-level (cart or shipping) discount on the
     * given remaining amount, and record it against the price info.
     */
    protected function addStackedSubtotalAdjustment(PriceInfo $priceInfo, float $base, Discount $discount): void
    {
        if ($base <= 0) {
            return;
        }

        $action = new SubtotalDiscountAction($base, $discount);
        $action->reduceRemaining($this->discountSubtotal($discount));

        $amount = $action->perform();

        if ($amount > 0) {
            $priceInfo->addStackedAdjustment(new Adjustment($amount, $discount));
        }
    }

    /**
     * @param array<int, ItemPriceInfo> $infoitems
     */
    protected function createItemAction(array $infoitems, Discount $discount): ItemDiscountAction
    {
        return $discount->Type === 'Percent' ?
            Injector::inst()->createWithArgs(ItemPercentDiscount::class, [$infoitems, $discount]) :
            Injector::inst()->createWithArgs(ItemFixedDiscount::class, [$infoitems, $discount]);
    }

    /**
     * @param ArrayList<Discount> $discounts
     * @return ArrayList<Discount>
     */
    protected function getStackableDiscounts(ArrayList $discounts): ArrayList
    {
        return $discounts->filter('AllowStacking', true);
    }

    /**
     * The id of the child {@link DiscountCode} (issue #31) that unlocked $discount given the codes
     * applied to this order, or 0 when it was not matched by a child code. Recorded on the discount
     * link so redemptions can be counted per code.
     */
    protected function discountCodeID(Discount $discount): int
    {
        if ($this->codes === []) {
            return 0;
        }

        $code = DiscountCode::get()
            ->filter(['DiscountID' => (int) $discount->ID, 'Active' => true])
            ->filter('Code', $this->codes)
            ->first();

        return $code instanceof DiscountCode ? (int) $code->ID : 0;
    }

    /**
     * Work out the total discountable amount for a given discount
     */
    protected function getDiscountableAmount(Discount $discount): int|float
    {
        $amount = 0;

        foreach ($this->order->Items() as $hasManyList) {
            if (ItemDiscountConstraint::match($hasManyList, $discount)) {
                $amount += $hasManyList->hasMethod('DiscountableAmount') ?
                            $hasManyList->DiscountableAmount() * $hasManyList->Quantity : $hasManyList->Total();
            }
        }

        return $amount;
    }

    /**
     * Work out how much the given discount has already
     * been used
     */
    protected function discountSubtotal(Discount $discount): float
    {
        return round((float) ($this->modifierLinks[(int) $discount->ID]['DiscountAmount'] ?? 0), 2);
    }

    /**
     * @param iterable<\SilverStripe\ORM\DataObject> $dataList
     * @return array<int, ItemPriceInfo>
     */
    protected function createPriceInfoList(iterable $dataList): array
    {
        $output = [];

        foreach ($dataList as $item) {
            $priceInfoClass = $item->hasMethod('getPriceInfoClass') ? $item->getPriceInfoClass() : null;
            if (!is_string($priceInfoClass) || $priceInfoClass === '') {
                $priceInfoClass = ItemPriceInfo::class;
            }

            $output[] = Injector::inst()->createWithArgs($priceInfoClass, [$item]);
        }

        return $output;
    }

    /** @return ArrayList<Discount> */
    protected function getItemDiscounts(): ArrayList
    {
        return $this->discounts->filter('ForItems', true);
    }

    /** @return ArrayList<Discount> */
    protected function getCartDiscounts(): ArrayList
    {
        return $this->discounts->filter('ForCart', true);
    }

    /** @return ArrayList<Discount> */
    protected function getShippingDiscounts(): ArrayList
    {
        return $this->discounts->filter('ForShipping', true);
    }

    /**
     * Store details about discounts for loggging / debubgging
     */
    public function logDiscountAmount(string $level, int|float $amount, Discount $discount): void
    {
        $this->log[] = [
            'Level' => $level,
            'Amount' => $amount,
            'Discount' => $discount->Title
        ];
    }

    /** @return array<int, array{Level: string, Amount: int|float, Discount: string}> */
    public function getLog(): array
    {
        return $this->log;
    }
}
