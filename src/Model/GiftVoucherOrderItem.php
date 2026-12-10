<?php

namespace SilverShop\Discounts\Model;

use SilverStripe\ORM\HasManyList;
use Psr\Log\LoggerInterface;
use SilverStripe\Core\Validation\ValidationException;
use SilverShop\Model\Product\OrderItem;
use SilverStripe\Control\Email\Email;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Exception\RfcComplianceException;

/**
 * @property ?string $GiftedTo
 * @method   HasManyList<OrderCoupon> Coupons()
 */
class GiftVoucherOrderItem extends OrderItem
{
    private static array $db = [
        'GiftedTo' => 'Varchar'
    ];

    private static array $has_many = [
        'Coupons' => OrderCoupon::class
    ];

    private static array $cascade_deletes = [
        'Coupons',
    ];

    private static array $cascade_duplicates = [
        'Coupons',
    ];

    private static array $required_fields = [
        'UnitPrice'
    ];

    private static string $table_name = 'SilverShop_GiftVoucherOrderItem';

    private static array $dependencies = [
        'Logger' => '%$' . LoggerInterface::class,
    ];

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * Don't get unit price from product
     */
    public function UnitPrice(): int|float
    {
        if ($this->Product()->VariableAmount) {
            return $this->UnitPrice;
        }

        return parent::UnitPrice();
    }

    /**
     * Create vouchers on order payment success event
     */
    public function onPayment(): void
    {
        parent::onPayment();

        if ($this->Coupons()->Count() < $this->Quantity) {
            $remaining = $this->Quantity - $this->Coupons()->Count();

            for ($i = 0; $i < $remaining; $i++) {
                if (($coupon = $this->createCoupon()) instanceof OrderCoupon) {
                    $this->sendVoucher($coupon);
                }
            }
        }
    }

    /**
     * Create a new coupon
     *
     * @throws ValidationException
     */
    public function createCoupon(): OrderCoupon|bool
    {
        if (!$this->Product()->exists()) {
            return false;
        }

        $orderCoupon = OrderCoupon::create(
            [
                'Title' => $this->Product()->Title,
                'Type' => 'Amount',
                'Amount' => $this->UnitPrice,
                'UseLimit' => 1,
                'MinOrderValue' => $this->UnitPrice //safeguard that means coupons must be used entirely
            ]
        );

        $this->extend('updateCreateCoupon', $orderCoupon);

        $orderCoupon->write();

        $this->Coupons()->add($orderCoupon);

        return $orderCoupon;
    }

    /*
     * Send the voucher to the appropriate email, from admin_email (the default of Email).
     *
     * Runs while the order becomes paid, so an address that isn't valid or a mail server that doesn't answer is logged
     * and doesn't stop the payment.
     */
    public function sendVoucher(OrderCoupon $orderCoupon): bool
    {
        $to = $this->Order()->exists() ? (string) $this->Order()->getLatestEmail() : '';

        try {
            $email = Email::create();
            $email->setTo($to);
            $email->setSubject(_t('Order.GIFTVOUCHERSUBJECT', 'Gift voucher'));
            $email->setHTMLTemplate('SilverShop\\Discounts\\Email\\GiftVoucherEmail');
            $email->setPlainTemplate('SilverShop\\Discounts\\Email\\GiftVoucherEmailPlain');
            $email->setData(
                [
                    'Coupon' => $orderCoupon
                ]
            );

            $this->extend('updateVoucherMail', $email, $orderCoupon);
            if (!$email instanceof Email) {
                return false;
            }

            $email->send();
        } catch (TransportExceptionInterface | RfcComplianceException $exception) {
            $this->logger->error(sprintf(
                'GiftVoucherOrderItem.sendVoucher: error sending email in %s line %s: %s',
                __FILE__,
                __LINE__,
                $exception->getMessage()
            ));

            return false;
        }

        return true;
    }

    public function setLogger(LoggerInterface $logger): static
    {
        $this->logger = $logger;
        return $this;
    }
}
