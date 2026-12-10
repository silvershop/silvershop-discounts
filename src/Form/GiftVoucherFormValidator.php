<?php

namespace SilverShop\Discounts\Form;

use SilverShop\ORM\FieldType\ShopCurrency;
use SilverStripe\Forms\Validation\RequiredFieldsValidator;

class GiftVoucherFormValidator extends RequiredFieldsValidator
{
    /** @param array<string, mixed> $data */
    public function php($data): bool
    {
        $valid =  parent::php($data);

        if ($valid) {
            $controller = $this->form->getController();

            if ($controller->VariableAmount) {
                $giftvalue = $data['UnitPrice'];
                $field = $this->form->Fields()->dataFieldByName('UnitPrice');

                if ($field instanceof GiftVoucherAmountField && $field->getAmount() === null) {
                    $this->validationError(
                        'UnitPrice',
                        _t(
                            'GiftVoucherProduct.UnclearAmountError',
                            'Please write the amount like this: {example}',
                            ['example' => number_format(1250.5, 2, ShopCurrency::config()->get('decimal_delimiter'), '')]
                        )
                    );
                    return false;
                }

                if ($controller->MinimumAmount > 0 && $giftvalue < $controller->MinimumAmount) {
                    $this->validationError(
                        'UnitPrice',
                        _t(
                            'GiftVoucherProduct.MinimumAmountError',
                            'Gift value must be at least {MinimumAmount}',
                            ['MinimumAmount' => $controller->MinimumAmount]
                        )
                    );
                    return false;
                }

                if ($giftvalue <= 0) {
                    $this->validationError(
                        'UnitPrice',
                        'Gift value must be greater than 0'
                    );
                    return false;
                }
            }
        }

        return $valid;
    }
}
