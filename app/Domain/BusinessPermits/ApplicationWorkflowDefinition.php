<?php

namespace App\Domain\BusinessPermits;

use RuntimeException;
use Symfony\Component\Yaml\Yaml;

class ApplicationWorkflowDefinition
{
    public const CURRENT_VERSION = 1;

    private const VERSION_HASHES = [1 => 'c129e4385c854ae76062a1b879f84d92a0a6d6d352f3523c47eeb36b099517f9'];

    private const TARGETS = [
        'submit' => 'submitted',
        'start_review' => 'under_review',
        'request_changes' => 'changes_requested',
        'complete_review' => 'reviewed',
    ];

    public function __construct(private ?string $directory = null) {}

    /** @return array{workflow: string, version: int, initial_state: string, states: array, transitions: array} */
    public function load(int $version, ?string $expectedHash = null): array
    {
        if (! isset(self::VERSION_HASHES[$version])) {
            throw new RuntimeException('Invalid application workflow version.');
        }
        $path = ($this->directory ?? __DIR__.'/Definitions').'/application.v'.$version.'.yaml';
        if (! is_file($path) || ($contents = file_get_contents($path)) === false) {
            throw new RuntimeException('Application workflow definition is unavailable.');
        }
        $actualHash = hash('sha256', $contents);
        if (! hash_equals(self::VERSION_HASHES[$version], $actualHash) || ($expectedHash !== null && ! hash_equals($expectedHash, $actualHash))) {
            throw new RuntimeException('Application workflow definition does not match the pinned version.');
        }

        return $this->validate($contents, $version);
    }

    public function hash(int $version): string
    {
        $this->load($version);

        return self::VERSION_HASHES[$version];
    }

    /** @return array{workflow: string, version: int, initial_state: string, states: array, transitions: array} */
    public function validate(string $yaml, int $version): array
    {
        $definition = Yaml::parse($yaml);
        if (! is_array($definition) || array_diff(array_keys($definition), ['workflow', 'version', 'initial_state', 'states', 'transitions']) || ($definition['workflow'] ?? null) !== 'business_permit_application' || ($definition['version'] ?? null) !== $version || ($definition['initial_state'] ?? null) !== 'draft') {
            throw new RuntimeException('Invalid application workflow metadata.');
        }
        $states = $definition['states'] ?? null;
        $transitions = $definition['transitions'] ?? null;
        $knownStates = array_map(fn (ApplicationStatus $state) => $state->value, ApplicationStatus::cases());
        if (! is_array($states) || array_diff(array_keys($states), $knownStates) || array_diff($knownStates, array_keys($states)) || ! is_array($transitions) || array_diff(array_keys($transitions), array_keys(self::TARGETS)) || array_diff(array_keys(self::TARGETS), array_keys($transitions))) {
            throw new RuntimeException('Unknown or missing application workflow state or action.');
        }
        foreach ($states as $state) {
            if (! is_array($state) || array_keys($state) !== ['editable'] || ! is_bool($state['editable'])) {
                throw new RuntimeException('Invalid application workflow state.');
            }
        }
        foreach (self::TARGETS as $action => $target) {
            $transition = $transitions[$action];
            if (! is_array($transition) || array_diff(array_keys($transition), ['from', 'to']) || ($transition['to'] ?? null) !== $target || ! isset($transition['from']) || ! is_array($transition['from']) || ! array_is_list($transition['from']) || ! $transition['from'] || count(array_unique($transition['from'], SORT_REGULAR)) !== count($transition['from'])) {
                throw new RuntimeException('Invalid application workflow transition.');
            }
            foreach ($transition['from'] as $from) {
                if (! is_string($from) || ! in_array($from, $knownStates, true)) {
                    throw new RuntimeException('Unknown application workflow source state.');
                }
            }
        }
        $reachable = ['draft'];
        do {
            $before = count($reachable);
            foreach ($transitions as $transition) {
                if (array_intersect($transition['from'], $reachable) && ! in_array($transition['to'], $reachable, true)) {
                    $reachable[] = $transition['to'];
                }
            }
        } while ($before !== count($reachable));
        if (array_diff($knownStates, $reachable)) {
            throw new RuntimeException('Application workflow contains unreachable states.');
        }

        return $definition;
    }
}
