<?php

namespace App\Domain\BusinessPermits;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use RuntimeException;

/** Stores immutable workflow versions and records their publication. */
class WorkflowDefinitionRepository
{
    public function __construct(private ConnectionInterface $database, private ConfigurableWorkflowDefinition $validator) {}

    public function publish(int $id, int $actorId): void
    {
        $this->database->transaction(function () use ($id, $actorId) {
            $record = $this->database->table('permit_workflow_definitions')->lockForUpdate()->find($id);
            if (! $record || ! $this->database->table('admins')->where('status', true)->where('id', $actorId)->exists()) {
                throw new RuntimeException('Publication requires an existing definition and active administrator.');
            }
            $this->validator->validatePinned($record->definition, $record->definition_hash);
            (new StaffWorkflowEvidenceValidator($this->validator))->validate($record->definition);
            if (! $record->published_at) {
                $this->database->table('permit_workflow_definitions')->where('id', $id)->update([
                    'published_at' => Carbon::now(), 'published_by' => $actorId,
                ]);
            }
        });
    }

    public function storeDraft(string $municipalityKey, string $yaml, int $actorId): int
    {
        if (! preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/', $municipalityKey) || $actorId < 1) {
            throw new RuntimeException('Invalid municipality or actor.');
        }

        $definition = $this->validator->validate($yaml);

        return $this->database->table('permit_workflow_definitions')->insertGetId([
            'municipality_key' => $municipalityKey,
            'workflow' => $definition['workflow'],
            'version' => $definition['version'],
            'definition' => $yaml,
            'definition_hash' => hash('sha256', $yaml),
            'created_by' => $actorId,
            'created_at' => Carbon::now(),
        ]);
    }

    /** @return array<string, mixed> */
    public function loadDraft(string $municipalityKey, string $workflow, int $version): array
    {
        $record = $this->database->table('permit_workflow_definitions')
            ->where('municipality_key', $municipalityKey)->where('workflow', $workflow)->where('version', $version)->first();
        if (! $record) {
            throw new RuntimeException('Workflow draft was not found.');
        }
        $definition = $this->validator->validatePinned($record->definition, $record->definition_hash);
        if ($definition['workflow'] !== $record->workflow || $definition['version'] !== (int) $record->version) {
            throw new RuntimeException('Workflow draft identity does not match its definition.');
        }

        return $definition;
    }
}
