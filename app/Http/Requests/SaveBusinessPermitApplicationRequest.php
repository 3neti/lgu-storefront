<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SaveBusinessPermitApplicationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth()->guard('customer')->check();
    }

    public function rules(): array
    {
        $renewal = $this->route('businessPermit')?->renews_issuance_id;

        $activities = $renewal ? array_keys($this->route('businessPermit')->classification_selection ?? []) : [];
        $paired = count($activities) > 1;
        $amount = ['nullable', 'string', 'regex:/\A[0-9]{1,10}(?:\.[0-9]{1,2})?\z/'];

        return [
            'fee' => $this->isMethod('POST') ? ['required', 'string', 'max:255'] : ['prohibited'],
            'business_name' => ['nullable', 'string', 'max:255'],
            'owner_name' => ['nullable', 'string', 'max:255'],
            'business_address' => ['nullable', 'string', 'max:255'],
            'nature_of_business' => ['nullable', 'string', 'max:255'],
            'contact_number' => ['nullable', 'string', 'max:255'],
            'renewal_receipts_year' => $renewal ? ['nullable', 'integer', 'digits:4', 'max:'.now()->year] : ['prohibited'],
            'renewal_receipts' => $renewal && ! $paired ? $amount : ['prohibited'],
            'renewal_activity_receipts' => $paired ? ['sometimes', 'array:'.implode(',', $activities)] : ['prohibited'],
            'renewal_activity_receipts.*' => $amount,
        ];
    }
}
