<?php

namespace SilverShop\Discounts\Form;

use SilverShop\ORM\FieldType\ShopCurrency;
use SilverStripe\Forms\TextField;

/**
 * The amount a customer chooses for a gift voucher.
 *
 * Shows the amount the way the shop writes its prices. Reads "1.250,50" as well as "1,250.50", and refuses what
 * can be read in more than one way instead of guessing.
 */
class GiftVoucherAmountField extends TextField
{
    protected ?float $amount = null;

    /**
     * The amount, or null when what the customer typed can't be read as one.
     */
    public function getAmount(): ?float
    {
        return $this->amount;
    }

    /**
     * @param mixed $value an amount, or the text that a customer typed
     * @param mixed $data
     */
    public function setValue($value, $data = null): static
    {
        $this->amount = is_string($value) && $value !== '' ? $this->parse($value) : (float) $value;
        $this->value = $this->amount === null ? $value : $this->format($this->amount);

        return $this;
    }

    /**
     * Keeps the text when it can't be read, so that the customer gets it back to correct it.
     */
    public function dataValue(): mixed
    {
        return $this->amount ?? $this->value;
    }

    public function Type(): string
    {
        return 'currency text';
    }

    protected function format(float $amount): string
    {
        $config = ShopCurrency::config();
        $symbol = $config->get('currency_symbol');
        $decimal = $config->get('decimal_delimiter');
        $thousand = $config->get('thousand_delimiter');
        $number = number_format($amount, 2, $decimal, $thousand === $decimal ? '' : $thousand);

        return $config->get('append_symbol') ? $number . ' ' . $symbol : $symbol . $number;
    }

    protected function parse(string $text): ?float
    {
        $config = ShopCurrency::config();
        $symbol = '\s*(?:' . preg_quote((string) $config->get('currency_symbol'), '/') . ')?\s*';
        $thousands = "[1-9][0-9]{0,2}(?<thousand>[.,'’\s])[0-9]{3}(?:\k<thousand>[0-9]{3})*";
        $pattern = "(?<whole>{$thousands}|[0-9]+)(?:(?<decimal>[.,])(?<cents>[0-9]{1,2}))?";

        if (!preg_match("/^{$symbol}{$pattern}{$symbol}$/u", $text, $match, PREG_UNMATCHED_AS_NULL)) {
            return null;
        }

        ['whole' => $whole, 'thousand' => $thousand, 'decimal' => $decimal, 'cents' => $cents] = $match;

        // One sign can't be both: "1,250,50"
        if ($decimal !== null && $decimal === $thousand) {
            return null;
        }

        // "1.250" is 1250 to one customer and 1.25 to another, so only read it as 1250 in a shop that writes it that way
        if ($decimal === null
            && in_array($thousand, ['.', ','], true)
            && substr_count($whole, $thousand) === 1
            && ($thousand !== $config->get('thousand_delimiter') || $thousand === $config->get('decimal_delimiter'))
        ) {
            return null;
        }

        return (float) (preg_replace('/[^0-9]/', '', $whole) . '.' . $cents);
    }
}
