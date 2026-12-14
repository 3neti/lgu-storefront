<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PermitSystemActor
{
    public const ID = 0;

    public const NAME = 'Municipal permit system';

    public const KEY = 'municipal-permit-system';

    public function authorize(int $applicationId, array $policy): void
    {
        $definition = DB::table('permit_workflow_definitions')->find($policy['definition_id']);
        $run = DB::table('permit_workflow_runs')->where('application_id', $applicationId)->first();
        $this->require($definition && $run && $definition->workflow === 'instant_permit'
            && (int) $definition->version >= 2 && $definition->published_at
            && (int) $run->definition_id === (int) $definition->id);
        app(ConfigurableWorkflowDefinition::class)->validatePinned($definition->definition, $run->definition_hash);

        DB::table('permit_system_authorizations')->insert([
            'application_id' => $applicationId, 'definition_id' => $definition->id, 'actor' => self::KEY,
            'authority_reference' => $policy['authority'], 'policy_hash' => hash('sha256', json_encode($policy, JSON_THROW_ON_ERROR)),
            'amount' => $policy['amount'], 'created_at' => now(),
        ]);
    }

    public function requireAuthorization(int $applicationId, ?string $policyHash = null): object
    {
        $grant = DB::table('permit_system_authorizations')->where('application_id', $applicationId)->first();
        $run = DB::table('permit_workflow_runs')->where('application_id', $applicationId)->first();
        $this->require($grant && $run && $grant->actor === self::KEY && filled($grant->authority_reference)
            && (int) $grant->definition_id === (int) $run->definition_id
            && ($policyHash === null || hash_equals($grant->policy_hash, $policyHash)));
        $definition = DB::table('permit_workflow_definitions')->find($run->definition_id);
        $this->require($definition && $definition->published_at && $definition->workflow === 'instant_permit' && (int) $definition->version >= 2);
        app(ConfigurableWorkflowDefinition::class)->validatePinned($definition->definition, $run->definition_hash);

        return $grant;
    }

    public function requireFixedAssessment(object $assessment): void
    {
        $grant = $this->requireAuthorization((int) $assessment->application_id);
        $lines = DB::table('business_permit_assessment_lines')->where('assessment_id', $assessment->id)->whereNull('voided_at')->get();
        $line = $lines->first();
        $this->require($lines->count() === 1 && $assessment->currency === 'PHP'
            && (int) $assessment->prepared_by === self::ID && (int) $assessment->submitted_by === self::ID
            && (int) $line->added_by === self::ID && $line->source_reference === $grant->authority_reference
            && (string) $line->amount === (string) $grant->amount && (string) $assessment->submitted_total === (string) $grant->amount);
    }

    private function require(bool $condition): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['system_actor' => 'This action requires the pinned municipal system authorization and its approved fixed fee.']);
        }
    }
}
