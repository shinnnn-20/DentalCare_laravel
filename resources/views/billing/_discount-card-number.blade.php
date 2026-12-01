@php($discountType = old('discount_type'))
@php($discountCardNumber = old('discount_card_number'))
@php($requiresDiscountCardNumber = is_string($discountType) && in_array($discountType, ['senior', 'pwd'], true))
@php($discountCardPlaceholder = $discountType === 'pwd' ? 'RR-PPMM-BBB-NNNNNNN' : 'SS-PPMM-BBB-NNNNNN')
@php($discountCardPattern = $discountType === 'pwd' ? '\d{2}-\d{4,5}-\d{3}-\d{7}' : '\d{2}-\d{4,5}-\d{3}-\d{6,7}')
@php($discountCardTitle = $discountType === 'pwd'
    ? 'Enter 2 digits, 4 or 5 digits, 3 digits, then 7 digits separated by hyphens.'
    : 'Enter 2 digits, 4 or 5 digits, 3 digits, then 6 or 7 digits separated by hyphens.')
<div @class(['hidden' => ! $requiresDiscountCardNumber]) data-discount-card-field>
    <label class="form-label">Senior/PWD Card ID
        <input
            class="form-input max-w-xs"
            type="text"
            name="discount_card_number"
            value="{{ is_string($discountCardNumber) ? $discountCardNumber : '' }}"
            placeholder="{{ $discountCardPlaceholder }}"
            maxlength="20"
            pattern="{{ $discountCardPattern }}"
            title="{{ $discountCardTitle }}"
            inputmode="numeric"
            autocomplete="off"
            spellcheck="false"
            data-discount-card-number
            @required($requiresDiscountCardNumber)
            @disabled(! $requiresDiscountCardNumber)
        >
    </label>
    <p class="mt-1 text-xs text-slate-500">Required before the 20% discount applies. PWD example: RR-PPMM-BBB-NNNNNNN. Senior example: SS-PPMM-BBB-NNNNNN; LGU formats may vary. Enter the ID with digits and hyphens. It is encrypted and saved with this bill.</p>
</div>
