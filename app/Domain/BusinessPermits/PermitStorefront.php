<?php

namespace App\Domain\BusinessPermits;

final class PermitStorefront
{
    public function __construct(private PermitClassifications $classifications, private PermitQuestionRevisions $revisions) {}

    public function businessIntake(): array
    {
        $revision = $this->revisions->selected();
        $definitions = $revision ? $this->revisions->read($revision) : [];
        $names = $this->classifications->names(activeOnly: true);

        return [
            'revision' => $revision,
            'definitions' => $definitions,
            'names' => $names,
            'available' => array_intersect_key($names, $definitions),
        ];
    }

    /** @return list<array{label: string, url: string}> */
    public function services(): array
    {
        $services = [];
        if ($this->businessIntake()['available']) {
            $services[] = ['label' => 'New Business Permit', 'url' => route('business-permits.start')];
        }

        foreach (BuildingPermits::storefrontEntries() as $key => $label) {
            $services[] = ['label' => $label, 'url' => route('project-permits.start', $key)];
        }

        return $services;
    }
}
