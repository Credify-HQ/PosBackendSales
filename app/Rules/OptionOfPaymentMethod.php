<?php

namespace App\Rules;

use App\Models\PaymentMethodOption;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * For a `..._method_option_id` field: the option must belong to the method sent next to it
 * in `..._method_id`.
 */
class OptionOfPaymentMethod implements DataAwareRule, ValidationRule
{
    /** @var array<string, mixed> */
    private array $data = [];

    /** @param  array<string, mixed>  $data */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $methodId = data_get($this->data, preg_replace('/_option_id$/', '_id', $attribute));

        if (! is_scalar($value) || ! is_scalar($methodId) || ! PaymentMethodOption::belongsToMethod($value, $methodId)) {
            $fail('The chosen option does not belong to this payment method.');
        }
    }
}
