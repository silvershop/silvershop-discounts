<?php

namespace SilverShop\Discounts\Page;

use SilverShop\Discounts\Form\GiftVoucherAmountField;
use SilverShop\Discounts\Form\GiftVoucherFormValidator;
use SilverShop\Forms\AddProductForm;
use SilverShop\Page\ProductController;
use SilverStripe\Forms\Form;

class GiftVoucherProductController extends ProductController
{
    private static array $allowed_actions = [
        'Form'
    ];

    public function Form(): Form
    {
        $form = parent::Form();

        if ($this->VariableAmount) {
            $form->setSaveableFields(['UnitPrice']);
            $form->Fields()->push(
                $giftamount = GiftVoucherAmountField::create('UnitPrice', _t('GiftVoucherProduct.Amount', 'Amount'), $this->BasePrice)
            );
            $giftamount->setForm($form);
        }

        $form->setValidator(
            $giftVoucherFormValidator = GiftVoucherFormValidator::create(
                [
                    'Quantity',
                    'UnitPrice'
                ]
            )
        );
        return $form;
    }

    /**
     * Puts the amount in the cart as the number that was checked, not as the text that was typed.
     *
     * @param array<string, mixed> $data
     * @param AddProductForm $form
     */
    public function addtocart(array $data, Form $form): mixed
    {
        $amount = $form->Fields()->dataFieldByName('UnitPrice');

        if ($amount instanceof GiftVoucherAmountField) {
            $data['UnitPrice'] = $amount->getAmount();
        }

        return $form->addtocart($data, $form);
    }
}
