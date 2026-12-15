<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

final class PermitFeePreviewDraft extends Model
{
    protected $fillable = ['municipality_key', 'name', 'rules', 'fingerprint', 'created_by'];

    public function document(): array
    {
        if (! hash_equals($this->fingerprint, hash('sha256', $this->rules))) {
            throw ValidationException::withMessages(['fee_draft' => 'This saved fee draft has changed since it was imported.']);
        }

        return json_decode($this->rules, true, flags: JSON_THROW_ON_ERROR);
    }
}
