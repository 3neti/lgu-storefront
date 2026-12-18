<?php

namespace App\Domain\BusinessPermits;

use Database\Factories\BusinessPermitApplicationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BusinessPermitApplication extends Model
{
    /** @use HasFactory<BusinessPermitApplicationFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::creating(function (self $application): void {
            $application->workflow_version = ApplicationWorkflowDefinition::CURRENT_VERSION;
            $application->workflow_definition_hash = app(ApplicationWorkflowDefinition::class)->hash($application->workflow_version);
        });
    }

    public function isRenewal(): bool
    {
        return $this->renews_issuance_id !== null || $this->renews_prior_import_id !== null;
    }

    public function isEditable(): bool
    {
        $definition = app(ApplicationWorkflowDefinition::class)->load($this->workflow_version, $this->workflow_definition_hash);

        return $definition['states'][$this->status->value]['editable'];
    }

    public function renewalActivities(): array
    {
        $selection = $this->classification_selection ?? [];

        return [$this->fee_sku => $selection[$this->fee_sku] ?? $this->fee_name] + $selection;
    }

    protected static function newFactory(): BusinessPermitApplicationFactory
    {
        return BusinessPermitApplicationFactory::new();
    }

    protected function casts(): array
    {
        return [
            'status' => ApplicationStatus::class, 'question_answers' => 'array', 'classification_selection' => 'array',
            'renewal_receipts_year' => 'integer', 'renewal_receipts_minor' => 'integer', 'renewal_activity_receipts' => 'array',
        ];
    }

    protected $fillable = [
        'business_name', 'owner_name', 'business_address', 'nature_of_business', 'contact_number',
    ];
}
