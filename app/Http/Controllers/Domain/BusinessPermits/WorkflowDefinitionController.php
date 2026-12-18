<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\ConfigurableWorkflowDefinition;
use App\Domain\BusinessPermits\StaffWorkflowEvidenceValidator;
use App\Domain\BusinessPermits\WorkflowDefinitionRepository;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;

class WorkflowDefinitionController
{
    private const TEMPLATES = [
        'staff' => ['Staff review', 'staff-permit.v1.yaml'],
        'ipil-rehearsal' => ['Staff review · Ipil rehearsal', 'staff-permit.v2.yaml'],
        'office' => ['Office coordination', 'office-permit.v1.yaml'],
        'office-guarded' => ['Office coordination · corrections and holds', 'office-permit.v2.yaml'],
        'instant' => ['Self-service with municipal system actor', 'instant-permit.v2.yaml'],
    ];

    public function index(): View
    {
        $definitions = DB::table('permit_workflow_definitions')
            ->orderBy('municipality_key')->orderBy('workflow')->orderByDesc('version')->paginate(25);

        return view('business-permits.workflow-definitions', compact('definitions'));
    }

    public function create(Request $request, ConfigurableWorkflowDefinition $schema): View
    {
        $data = $request->validate([
            'template' => ['nullable', Rule::in(array_keys(self::TEMPLATES))],
            'from' => 'nullable|integer|min:1',
        ]);
        $template = $data['template'] ?? null;
        $municipalities = DB::table('permit_offices')->distinct()->orderBy('municipality_key')->pluck('municipality_key');
        $municipality = $municipalities->count() === 1 ? $municipalities->first() : '';
        $yaml = $template ? file_get_contents(app_path('Domain/BusinessPermits/Definitions/'.self::TEMPLATES[$template][1])) : '';
        $source = null;
        if (isset($data['from'])) {
            $source = $this->definition((int) $data['from']);
            $municipality = $source->municipality_key;
            $latest = DB::table('permit_workflow_definitions')->where('municipality_key', $municipality)
                ->where('workflow', $source->workflow)->max('version');
            $yaml = preg_replace('/^version:\h+\d+\b/m', 'version: '.($latest + 1), $source->definition, 1);
        }

        return view('business-permits.workflow-definition-create', [
            'template' => $template, 'templates' => array_map(fn ($item) => $item[0], self::TEMPLATES),
            'editorSchema' => $schema->editorSchema(),
            'yaml' => $yaml, 'municipality' => $municipality, 'municipalities' => $municipalities, 'source' => $source,
        ]);
    }

    public function preview(Request $request, ConfigurableWorkflowDefinition $schema, StaffWorkflowEvidenceValidator $evidence): JsonResponse
    {
        $data = $request->validate(['yaml' => 'required|string|max:65536']);
        try {
            $workflow = $schema->validate($data['yaml']);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        $error = null;
        try {
            $this->validateDefinition($data['yaml'], $evidence);
        } catch (RuntimeException $exception) {
            $error = $exception->getMessage();
        }

        return response()->json(['workflow' => $workflow, 'error' => $error]);
    }

    public function store(Request $request, WorkflowDefinitionRepository $repository, StaffWorkflowEvidenceValidator $evidence): RedirectResponse
    {
        $data = $request->validate([
            'municipality' => ['required', 'regex:/\A[a-z][a-z0-9_-]{0,63}\z/'],
            'yaml' => 'required|string|max:65536',
        ]);
        try {
            $this->validateDefinition($data['yaml'], $evidence);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['yaml' => $exception->getMessage()]);
        }

        try {
            $id = $repository->storeDraft($data['municipality'], $data['yaml'], auth()->guard('admin')->id());
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['yaml' => 'This municipality already has that workflow version. Increase the version in the YAML.']);
        }

        return redirect()->route('admin.permit-commissioning.definitions.show', $id)->with('status', 'Draft saved. Review the workflow before publishing.');
    }

    public function show(Request $request, int $definition, ConfigurableWorkflowDefinition $schema, StaffWorkflowEvidenceValidator $evidence): View
    {
        $record = $this->definition($definition);
        $workflow = null;
        $validationError = null;
        $token = null;
        try {
            $schema->validatePinned($record->definition, $record->definition_hash);
            $workflow = $this->validateDefinition($record->definition, $evidence);
            if (! $record->published_at) {
                $token = bin2hex(random_bytes(32));
                $request->session()->put('permit-definition-review', [
                    'id' => $definition, 'hash' => $record->definition_hash, 'token' => $token,
                    'actor' => auth()->guard('admin')->id(), 'expires' => now()->addMinutes(15)->timestamp,
                ]);
            }
        } catch (RuntimeException $exception) {
            $validationError = $exception->getMessage();
        }

        return view('business-permits.workflow-definition-show', compact('record', 'workflow', 'validationError', 'token'));
    }

    public function publish(Request $request, int $definition, WorkflowDefinitionRepository $repository): RedirectResponse
    {
        $data = $request->validate(['token' => 'required|string|size:64']);
        $record = $this->definition($definition);
        $review = $request->session()->pull('permit-definition-review');
        $actor = auth()->guard('admin')->id();
        if (! $review || $review['id'] !== $definition || $review['actor'] !== $actor || $review['expires'] < now()->timestamp
            || ! hash_equals($review['hash'], $record->definition_hash) || ! hash_equals($review['token'], $data['token'])) {
            throw ValidationException::withMessages(['publish' => 'Open and review this workflow version before publishing.']);
        }

        $repository->publish($definition, $actor);

        return redirect()->route('admin.permit-commissioning.definitions.show', $definition)
            ->with('status', 'Workflow published. You can now select this version in Permit Workflow.');
    }

    private function definition(int $id): object
    {
        return DB::table('permit_workflow_definitions')->find($id) ?? abort(404);
    }

    private function validateDefinition(string $yaml, StaffWorkflowEvidenceValidator $evidence): array
    {
        $workflow = $evidence->validate($yaml);
        if ($workflow['version'] > ConfigurableWorkflowDefinition::MAX_VERSION) {
            throw new RuntimeException('The version number exceeds the supported range.');
        }
        if (! in_array($workflow['workflow'], ConfigurableWorkflowDefinition::WORKFLOWS, true)) {
            throw new RuntimeException('Use a supported workflow name: staff_permit, office_permit, or instant_permit.');
        }
        $actions = array_column($workflow['steps'], 'action');
        $usesOffices = in_array('route_offices', $actions, true);
        if ($usesOffices !== ($workflow['workflow'] === 'office_permit')) {
            throw new RuntimeException('Use office_permit for a workflow that routes work to offices.');
        }

        return $workflow;
    }
}
