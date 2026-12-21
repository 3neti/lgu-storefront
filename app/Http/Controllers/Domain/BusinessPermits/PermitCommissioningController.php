<?php

namespace App\Http\Controllers\Domain\BusinessPermits;

use App\Domain\BusinessPermits\BuildingPermits;
use App\Domain\BusinessPermits\CommissioningFeeForm;
use App\Domain\BusinessPermits\CommissioningRulePreview;
use App\Domain\BusinessPermits\CommissioningRulePublication;
use App\Domain\BusinessPermits\FixedBusinessFees;
use App\Domain\BusinessPermits\PermitClassifications;
use App\Domain\BusinessPermits\PermitCommissioning;
use App\Domain\BusinessPermits\PermitFeePreviewDraft;
use App\Domain\BusinessPermits\PermitPdfTemplates;
use App\Domain\BusinessPermits\PermitPricingCalculator;
use App\Domain\BusinessPermits\PermitQuestionRevisions;
use App\Domain\BusinessPermits\PermitRenewals;
use App\Domain\BusinessPermits\PermitWalkthroughAccess;
use App\Domain\BusinessPermits\PermitWalkthroughActions;
use App\Domain\BusinessPermits\PilotActivation;
use App\Domain\BusinessPermits\WalkthroughScriptDrafts;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

class PermitCommissioningController
{
    public function guide(
        Request $request,
        PermitCommissioning $commissioning,
        PermitClassifications $classifications,
        PilotActivation $pilot,
        BuildingPermits $building,
    ): View {
        $settings = $commissioning->settings();
        $draft = $settings?->draft ? json_decode($settings->draft, true, flags: JSON_THROW_ON_ERROR) : null;
        $published = $settings?->published ? json_decode($settings->published, true, flags: JSON_THROW_ON_ERROR) : null;
        $definitions = DB::table('permit_workflow_definitions')->whereNotNull('published_at')
            ->get(['id', 'workflow', 'version'])->keyBy('id');
        $activeClassifications = $classifications->names(activeOnly: true);
        $productCount = DB::table('products')->count();
        $officeCount = DB::table('permit_offices')->where('active', true)->count();
        $roleCount = DB::table('permit_starter_roles')->join('roles', 'roles.id', '=', 'permit_starter_roles.role_id')->count();
        $staffReady = $commissioning->hasIndependentAssessmentActors();
        $readiness = $draft || $published ? $commissioning->readiness($draft ?? $published) : [];
        $activePilot = $pilot->current();
        $canLaunchWalkthrough = PermitWalkthroughAccess::allows($request, (bool) $activePilot);
        if ($canLaunchWalkthrough) {
            config([
                'permit-walkthrough.actions' => PermitWalkthroughActions::load(config('permit-workflow.walkthrough_actions_file')),
                'permit-walkthrough.preview' => true,
            ]);
        }

        $renewal = app()->environment('local', 'testing')
            ? $this->renewalReadiness($request, $activeClassifications)
            : null;

        $projectServices = array_filter(BuildingPermits::services(), fn (BuildingPermits $service) => $service->commissioningAvailable());
        $projectSettings = $projectServices ? [
            'templates' => DB::table('permit_pdf_templates')->latest('id')->get(['id', 'name', 'published_at']),
            'workflows' => $building->workflows()->orderBy('municipality_key')->orderByDesc('version')->get(['id', 'municipality_key', 'version']),
        ] : null;

        return view('business-permits.commissioning-guide', compact(
            'draft', 'published', 'definitions', 'activeClassifications', 'productCount', 'officeCount',
            'roleCount', 'staffReady', 'readiness', 'activePilot', 'renewal', 'projectServices', 'projectSettings'
        ) + [
            'canLaunchWalkthrough' => $canLaunchWalkthrough,
        ] + $this->selectedCommissioningInputs());
    }

    public function walkthroughScripts(Request $request, PilotActivation $pilot, WalkthroughScriptDrafts $drafts): View
    {
        abort_unless(PermitWalkthroughAccess::allows($request, (bool) $pilot->current()), 403);
        $profiles = config('permit-workflow.walkthrough_scripts');
        $script = $request->validate(['script' => ['sometimes', Rule::in(array_keys($profiles))]])['script']
            ?? array_key_first($profiles);
        $previous = $request->old('script');
        if (is_string($previous) && array_key_exists($previous, $profiles)) {
            $script = $previous;
        }
        $saved = $drafts->saved($request, $script);
        $yaml = $request->boolean('bundled') ? $drafts->bundled($script) : ($saved ?? $drafts->bundled($script));

        return view('business-permits.walkthrough-scripts', [
            'profiles' => $profiles, 'script' => $script, 'yaml' => $yaml,
            'saved' => $saved === $yaml && ! $request->session()->hasOldInput('walkthrough_yaml'), 'steps' => [],
        ]);
    }

    public function previewWalkthroughScript(Request $request, PilotActivation $pilot, WalkthroughScriptDrafts $drafts): View
    {
        abort_unless(PermitWalkthroughAccess::allows($request, (bool) $pilot->current()), 403);
        $profiles = config('permit-workflow.walkthrough_scripts');
        $input = $request->validate([
            'script' => ['required', Rule::in(array_keys($profiles))],
            'walkthrough_yaml' => ['required', 'string', 'max:65536'],
        ]);
        $yaml = str_replace("\r\n", "\n", $input['walkthrough_yaml']);
        $steps = $drafts->validate($input['script'], $yaml);
        $drafts->save($request, $input['script'], $yaml);

        return view('business-permits.walkthrough-scripts', [
            'profiles' => $profiles, 'script' => $input['script'], 'yaml' => $yaml,
            'saved' => true, 'steps' => $steps,
        ]);
    }

    public function launchWalkthrough(Request $request, PilotActivation $pilot, WalkthroughScriptDrafts $drafts): RedirectResponse
    {
        abort_unless(PermitWalkthroughAccess::allows($request, (bool) $pilot->current()), 403);

        $profiles = config('permit-workflow.walkthrough_scripts');
        $input = $request->validate([
            'script' => ['required', Rule::in(array_keys($profiles))],
            'replace' => 'sometimes|accepted',
            'draft_hash' => ['sometimes', 'string', 'regex:/\A[a-f0-9]{64}\z/D'],
        ]);
        $script = $input['script'];
        $hash = '';
        if ($request->routeIs('admin.permit-commissioning.walkthrough-scripts.launch')) {
            $yaml = $drafts->saved($request, $script);
            if ($yaml === null || ! hash_equals(hash('sha256', $yaml), $input['draft_hash'] ?? '')) {
                return $this->walkthroughLaunchError($request, 'Validate and save the current draft before launching.');
            }
            $drafts->validate($script, $yaml);
            $hash = $drafts->snapshot($yaml);
        }
        $identity = $hash ? $script.'@'.$hash : $script;

        if ($running = $this->viewerScript()) {
            if ($running === $identity) {
                return redirect()->route('admin.permit-commissioning.guide.walkthrough.view');
            }
            if (empty($input['replace'])) {
                return $this->walkthroughLaunchError($request, 'Another rehearsal is running. Confirm replacement to launch the selected script.');
            }
            if (! $this->stopWalkthrough()) {
                return $this->walkthroughLaunchError($request, 'The previous rehearsal is still stopping. Try again in a moment.');
            }
        }

        // Herd's web process may not share the CLI tool paths configured for the user.
        [$shell, $flags] = PHP_OS_FAMILY === 'Darwin' ? ['/bin/zsh', '-lic'] : ['/bin/bash', '-lc'];
        $result = Process::path(base_path())->timeout(10)->run([
            $shell, $flags, 'umask 077; PERMIT_COMPANION_SCRIPT="$2" PERMIT_COMPANION_DRAFT="$3" nohup php artisan permits:walkthrough </dev/null >"$1" 2>&1 &',
            'permit-walkthrough', storage_path('app/private/walkthrough-launch.log'), $script, $hash,
        ]);

        if ($result->successful()) {
            // The viewer listens before the disposable store starts bootstrapping.
            $deadline = microtime(true) + 8;
            do {
                if ($running = $this->viewerScript()) {
                    return $running === $identity
                        ? redirect()->route('admin.permit-commissioning.guide.walkthrough.view')
                        : $this->walkthroughLaunchError($request, 'Another rehearsal started. Confirm replacement to launch the selected script.');
                }
                usleep(150_000);
            } while (microtime(true) < $deadline);
        }

        return $this->walkthroughLaunchError($request, 'The selected rehearsal did not start. Try again in a moment.');
    }

    private function walkthroughLaunchError(Request $request, string $message): RedirectResponse
    {
        $editor = $request->routeIs('admin.permit-commissioning.walkthrough-scripts.launch');

        return redirect()->route(
            $editor ? 'admin.permit-commissioning.walkthrough-scripts.index' : 'admin.permit-commissioning.guide',
            $editor ? $request->only('script') : [],
        )->withErrors(['walkthrough' => $message])->withInput($request->only('script'));
    }

    public function showWalkthrough(Request $request, PilotActivation $pilot): Response
    {
        abort_unless(PermitWalkthroughAccess::allows($request, (bool) $pilot->current()), 403);

        $template = file_get_contents(base_path('tests/e2e-pw/browser-companion-view.html'));
        $script = $this->viewerScript();
        [$name, $draft] = array_pad(explode('@', $script ?? '', 2), 2, null);
        $label = config('permit-workflow.walkthrough_scripts')[$name] ?? '';
        if ($label && $draft) {
            $label .= ' · Validated draft';
        }
        $html = strtr($template, [
            '<!-- walkthrough-csrf -->' => '<meta name="csrf-token" content="'.e(csrf_token()).'">',
            '<!-- walkthrough-script -->' => e($label),
            '<!-- walkthrough-description -->' => e(config('permit-workflow.walkthrough_descriptions')[$name] ?? ''),
        ]);

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'",
        ]);
    }

    public function walkthroughFrame(Request $request, PilotActivation $pilot): Response
    {
        return $this->relayWalkthrough($request, $pilot, 'frame');
    }

    public function walkthroughInput(Request $request, PilotActivation $pilot): Response
    {
        return $this->relayWalkthrough($request, $pilot, 'input');
    }

    private function relayWalkthrough(Request $request, PilotActivation $pilot, string $endpoint): Response
    {
        abort_unless(PermitWalkthroughAccess::allows($request, (bool) $pilot->current()), 403);

        if (! $url = $this->viewerUrl()) {
            return response('', 410, ['Cache-Control' => 'private, no-store']);
        }

        abort_if(strlen($request->getContent()) > 70_000, 413);

        try {
            $client = Http::withoutRedirecting()->connectTimeout(1)->timeout(5);
            $upstream = $endpoint === 'input'
                ? $client->withHeaders(['Origin' => 'http://127.0.0.1:'.parse_url($url, PHP_URL_PORT)])
                    ->withBody($request->getContent(), 'application/json')->post($url.'input')
                : $client->get($url.'frame');
        } catch (ConnectionException) {
            return response('', 503, ['Cache-Control' => 'private, no-store']);
        }

        if ($endpoint === 'frame' && $upstream->ok() && $upstream->header('Content-Type') === 'image/jpeg') {
            return response($upstream->body(), 200, [
                'Content-Type' => 'image/jpeg',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
                'X-Walkthrough-Step' => $upstream->header('X-Walkthrough-Step'),
                'X-Walkthrough-Reset' => $upstream->header('X-Walkthrough-Reset'),
                'X-Walkthrough-Transition' => $upstream->header('X-Walkthrough-Transition'),
                'X-Walkthrough-Title' => $upstream->header('X-Walkthrough-Title'),
                'X-Walkthrough-Actor' => $upstream->header('X-Walkthrough-Actor'),
                'X-Walkthrough-Controls' => $upstream->header('X-Walkthrough-Controls'),
                'X-Walkthrough-Tutorial' => $upstream->header('X-Walkthrough-Tutorial'),
            ]);
        }

        return response('', $endpoint === 'input' && $upstream->status() === 204 ? 204 : 503, ['Cache-Control' => 'private, no-store']);
    }

    private function viewerUrl(): ?string
    {
        $discovery = storage_path('app/private/walkthrough-viewer-url');
        if (! is_file($discovery) || is_link($discovery)) {
            return null;
        }

        $url = @file_get_contents($discovery, length: 100);
        if (! is_string($url) || ! preg_match('#\Ahttp://127\.0\.0\.1:[1-9][0-9]{0,4}/[a-f0-9]{48}/\z#D', $url)
            || parse_url($url, PHP_URL_PORT) > 65535) {
            return null;
        }

        return $url;
    }

    private function viewerScript(): ?string
    {
        if (! $url = $this->viewerUrl()) {
            return null;
        }

        try {
            $response = Http::withoutRedirecting()->connectTimeout(0.3)->timeout(0.5)->get($url);

            return $response->ok() && $response->header('X-LGU-Walkthrough-Viewer') === '1'
                ? ($response->header('X-LGU-Walkthrough-Script') ?: 'existing')
                : null;
        } catch (ConnectionException) {
            return null;
        }
    }

    private function stopWalkthrough(): bool
    {
        if (! $url = $this->viewerUrl()) {
            return false;
        }

        try {
            $response = Http::withoutRedirecting()->connectTimeout(1)->timeout(3)
                ->withHeaders(['Origin' => 'http://127.0.0.1:'.parse_url($url, PHP_URL_PORT)])
                ->post($url.'stop');
        } catch (ConnectionException) {
            return false;
        }

        if ($response->status() !== 204) {
            return false;
        }

        $lock = fopen(storage_path('app/walkthrough-companion.lock'), 'c');
        if ($lock === false) {
            return false;
        }
        try {
            $deadline = microtime(true) + 5;
            do {
                if (! $this->viewerUrl() && flock($lock, LOCK_EX | LOCK_NB)) {
                    return true;
                }
                usleep(150_000);
            } while (microtime(true) < $deadline);
        } finally {
            fclose($lock);
        }

        return false;
    }

    private function renewalReadiness(Request $request, array $classifications): array
    {
        $renewals = app(PermitRenewals::class);
        $configurationError = null;
        $revision = $definition = null;
        $rules = [];
        try {
            [$revision, $definition, $rules] = $renewals->publishedConfiguration($renewals->selectedRevisionId());
        } catch (ValidationException $exception) {
            $configurationError = $exception->validator->errors()->first();
        }

        $schedules = array_keys($rules['skus'] ?? []);
        $groups = array_keys($rules['activity_groups'] ?? []);
        $options = $classifications + array_combine($schedules, $schedules);
        $input = $request->validate([
            'renewal_activities' => 'sometimes|array|max:100',
            'renewal_activities.*' => ['required', 'string', 'distinct', Rule::in(array_keys($options))],
        ]);
        $activities = $input['renewal_activities'] ?? [];
        sort($activities);
        $coverage = $this->renewalCoverage($activities, $rules);
        $register = $revision ? $this->renewalRegisterCoverage($rules) : [];

        return compact('revision', 'definition', 'configurationError', 'options', 'activities', 'schedules', 'groups', 'register') + $coverage;
    }

    private function renewalCoverage(array $activities, array $rules): array
    {
        $missing = array_diff_key(array_flip($activities), $rules['skus'] ?? []);
        $missingGroup = count($activities) > 1 && ! $missing
            && ! isset($rules['activity_groups'][implode('+', $activities)]);

        return ['missing' => array_keys($missing), 'missingGroup' => $missingGroup];
    }

    private function renewalRegisterCoverage(array $rules): array
    {
        $groups = [];
        foreach (DB::table('permit_prior_imports')->select('id', 'activities', 'customer_id')->lazyById() as $permit) {
            $labels = array_column(json_decode($permit->activities, true, flags: JSON_THROW_ON_ERROR), 'name', 'code');
            ksort($labels);
            $key = implode('+', array_keys($labels));
            $groups[$key] ??= ['labels' => $labels, 'permits' => 0, 'pending' => 0]
                + $this->renewalCoverage(array_keys($labels), $rules);
            $groups[$key]['permits']++;
            $groups[$key]['pending'] += (int) ($permit->customer_id === null);
        }
        ksort($groups);

        return $groups;
    }

    private function selectedCommissioningInputs(): array
    {
        $fees = app(FixedBusinessFees::class);
        $feeRevision = $fees->selectedId();
        $feeError = null;
        try {
            $feeClassifications = $fees->eligibleClassifications();
        } catch (ValidationException $exception) {
            $feeClassifications = [];
            $feeError = $exception->validator->errors()->first();
        }

        $questions = app(PermitQuestionRevisions::class);
        $questionRevision = $questions->selected();
        $questionError = null;
        try {
            $questionClassifications = $questionRevision ? array_keys($questions->read($questionRevision)) : [];
        } catch (ValidationException $exception) {
            $questionClassifications = [];
            $questionError = $exception->validator->errors()->first();
        }

        return compact('feeRevision', 'feeClassifications', 'feeError', 'questionRevision', 'questionClassifications', 'questionError')
            + ['permitTemplate' => app(PermitPdfTemplates::class)->active()];
    }

    public function show(Request $request, PermitCommissioning $commissioning, PilotActivation $pilot): View
    {
        $row = $commissioning->settings();
        $published = $row?->published ? json_decode($row->published, true, flags: JSON_THROW_ON_ERROR) : null;
        $draft = $row?->draft ? json_decode($row->draft, true, flags: JSON_THROW_ON_ERROR) : null;
        $readiness = $draft ? $commissioning->readiness($draft) : [];
        $skus = $commissioning->skus();
        $definitions = DB::table('permit_workflow_definitions')->whereNotNull('published_at')
            ->orderBy('municipality_key')->orderBy('workflow')->orderByDesc('version')->get(['id', 'municipality_key', 'workflow', 'version']);
        $modes = PermitCommissioning::MODES;

        $kind = db_grammar()->jsonExtractText('rules', '$.kind');
        $revisions = DB::table('permit_rule_revisions')
            ->where(fn ($query) => $query->whereRaw($kind.' is null')->orWhereRaw($kind.' != ?', ['renewal_development']))
            ->latest('id')->get(['id', 'municipality_key', 'published_at']);
        $activePilot = $pilot->current();
        $pilotSelection = $request->validate([
            'pilot_revision' => 'nullable|integer|min:1',
            'pilot_definition' => 'nullable|integer|min:1',
        ]);
        $pilotRevision = (int) ($pilotSelection['pilot_revision'] ?? 0);
        $pilotDefinition = filled($pilotSelection['pilot_definition'] ?? null) ? (int) $pilotSelection['pilot_definition'] : null;
        $pilotReview = null;
        if ($pilotRevision) {
            try {
                $pilotReview = $pilot->review($pilotRevision, $pilotDefinition);
            } catch (ValidationException $exception) {
                $pilotReview = ['errors' => $exception->validator->errors()->all()];
            }
        }

        return view('business-permits.commissioning', compact(
            'row', 'published', 'draft', 'readiness', 'skus', 'definitions', 'modes',
            'revisions', 'activePilot', 'pilotRevision', 'pilotDefinition', 'pilotReview'
        ) + ($draft ? $this->selectedCommissioningInputs() : []));
    }

    public function activatePilot(Request $request, PilotActivation $pilot): RedirectResponse
    {
        $data = $request->validate([
            'pilot_revision' => 'required|integer|min:1',
            'pilot_definition' => 'nullable|integer|min:1',
            'pilot_authority' => 'required|string|max:120',
            'pilot_confirmed' => 'accepted',
        ]);
        $definition = filled($data['pilot_definition'] ?? null) ? (int) $data['pilot_definition'] : null;
        $id = $pilot->activate((int) $data['pilot_revision'], $definition, $data['pilot_authority'], auth()->guard('admin')->id());

        return redirect()->route('admin.permit-commissioning.show')->with('status', "Pilot activation #{$id} is active for new submissions.");
    }

    public function deactivatePilot(int $activation, PilotActivation $pilot): RedirectResponse
    {
        abort_unless((int) $pilot->current()?->id === $activation, 404);
        $pilot->deactivate($activation, auth()->guard('admin')->id());

        return redirect()->route('admin.permit-commissioning.show')->with('status', 'Pilot deactivated for new submissions.');
    }

    public function editFees(Request $request, PermitCommissioning $commissioning, PermitPricingCalculator $calculator): View
    {
        $municipalities = DB::table('permit_offices')->where('active', true)->distinct()->orderBy('municipality_key')->pluck('municipality_key');
        $skus = $commissioning->skus();
        $saved = $request->boolean('resume') ? $request->session()->get('permit-fee-form', []) : [];
        $defaults = $saved['input'] ?? [];

        $classificationNames = $commissioning->classificationNames();
        $classificationGroups = [];
        foreach ($classificationNames as $sku => $name) {
            [$group, $option] = str_contains($name, ':') ? explode(':', $name, 2) : ['Other classifications', $name];
            $classificationGroups[trim($group)][$sku] = trim($option);
        }
        ksort($classificationGroups, SORT_NATURAL | SORT_FLAG_CASE);
        foreach ($classificationGroups as &$options) {
            asort($options, SORT_NATURAL | SORT_FLAG_CASE);
        }
        unset($options);

        $fixedFees = app(FixedBusinessFees::class);
        $nativeTourSample = $request->boolean('permit_tour') && $request->query('tour_step') === 'estimate'
            && PermitWalkthroughAccess::allows($request, (bool) app(PilotActivation::class)->current());
        $calculatorDefaults = $this->calculatorDefaults($skus);
        if ($nativeTourSample && $request->isMethod('GET')) {
            $calculatorDefaults = array_replace($calculatorDefaults, ['employees' => 4, 'floor_area' => '80.00']);
        }

        return view('business-permits.fee-rules', compact('municipalities', 'skus', 'defaults', 'classificationNames', 'classificationGroups', 'calculatorDefaults', 'nativeTourSample') + [
            'bplsSample' => $this->bplsSample($calculator),
            'multiLobSample' => Yaml::parseFile(config_path('permit-multi-lob-sample.yaml')),
            'fixedFeeRevisions' => $fixedFees->published()->whereIn('municipality_key', $municipalities)->latest('id')->get(['id', 'municipality_key', 'published_at']),
            'selectedFixedFeeRevision' => $fixedFees->selectedId(),
            'savedFeeDrafts' => PermitFeePreviewDraft::whereIn('municipality_key', $municipalities)->latest('id')->get(['id', 'name', 'municipality_key']),
        ]);
    }

    private function bplsSample(PermitPricingCalculator $calculator): array
    {
        $sku = 'BPLS-SEVEN-LINE-SAMPLE';
        $lines = array_map(
            fn (array $line) => $line + ['office' => 'unassigned', 'outcome' => 'fixed'],
            config('permit-bpls-sample.lines'),
        );

        return $calculator->calculate([
            'default' => ['authority' => 'BPLS test fixture', 'components' => $lines],
            'categories' => ['specimen' => []],
            'skus' => [$sku => ['category' => 'specimen']],
        ], $sku);
    }

    private function calculatorDefaults(array $skus, ?string $savedRules = null): array
    {
        $draft = config('permit-rule-preview');
        $draft['default']['authority'] = 'Synthetic calculator example';
        $draft['categories']['manufacturing']['components'] = [
            'occupation' => ['label' => 'Occupation fee', 'office' => 'treasury', 'outcome' => 'per_employee', 'unit_minor' => 2500, 'receipt_group' => 'Sample Treasury group', 'revenue_account' => 'Sample occupation fee account'],
            'floor-area' => ['label' => 'Floor-area fee', 'office' => 'engineering', 'outcome' => 'area_band', 'bands' => [
                ['min' => '0.00', 'max' => '100.00', 'minor' => 15000],
                ['min' => '100.01', 'max' => null, 'minor' => 25000],
            ]],
        ];

        if ($savedRules !== null) {
            $draft = json_decode($savedRules, true, flags: JSON_THROW_ON_ERROR);
        }

        return [
            'sku' => array_values(array_intersect(array_keys($draft['skus']), $skus))[0] ?? $skus[0] ?? '',
            'employees' => 1,
            'floor_area' => '25.00',
            'altered' => 'no',
            'calculator_rules' => json_encode($draft, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
        ];
    }

    public function calculateFees(Request $request, PermitCommissioning $commissioning, PermitPricingCalculator $calculator): View
    {
        if ($request->input('sample') === 'saved-fees') {
            return $this->savedFeePreview($request, $commissioning, $calculator);
        }
        if ($request->input('sample') === 'multi-lob') {
            return $this->previewMultiLob($request, $commissioning, $calculator);
        }

        $skus = $commissioning->skus();
        abort_if($skus === [], 422, 'Add a permit classification before calculating an estimate.');
        $input = $request->validate([
            'sku' => ['nullable', Rule::in($skus)],
            'calculator_rules' => 'nullable|string|json|max:64000',
            'employees' => 'nullable|integer|min:0|max:1000000',
            'floor_area' => 'nullable|string|numeric|gt:0|regex:/\A[0-9]{1,9}(?:\.[0-9]{1,2})?\z/',
            'altered' => 'nullable|in:yes,no',
        ], [
            'floor_area.gt' => 'Business floor area must be greater than zero.',
            'floor_area.regex' => 'Enter a floor area with up to two decimal places.',
        ], [
            'sku' => 'permit classification', 'employees' => 'employee count',
            'floor_area' => 'business floor area', 'altered' => 'premises alteration answer',
            'calculator_rules' => 'draft fee rules',
        ]);
        $savedRules = $request->boolean('resume') ? $request->session()->get('permit-fee-form.rules') : null;
        $input = array_filter($input, fn ($value) => filled($value)) + $this->calculatorDefaults($skus, $savedRules);
        $draft = json_decode($input['calculator_rules'], true);
        $this->validatePricingDraft($draft);

        return $this->renderFeeCalculation($request, $commissioning, $calculator, $draft, $input, $skus);
    }

    private function validatePricingDraft(mixed $draft): void
    {
        $rules = [
            'draft' => 'required|array:default,categories,skus',
            'draft.default' => 'present|array:authority,fees,exceptions,components',
            'draft.categories' => 'present|array|max:100',
            'draft.skus' => 'present|array|max:1000',
            'draft.skus.*.category' => 'required|string|max:64',
        ];
        foreach (['draft.default', 'draft.categories.*', 'draft.skus.*'] as $layer) {
            $rules += [
                $layer => $layer === 'draft.skus.*'
                    ? 'array:category,authority,fees,exceptions,components'
                    : 'array:authority,fees,exceptions,components',
                "$layer.authority" => 'sometimes|required|string|max:120',
                "$layer.fees" => 'sometimes|array|max:25',
                "$layer.fees.*" => 'required|array:outcome,minor',
                "$layer.fees.*.outcome" => 'required|in:fixed,no_charge,manual',
                "$layer.exceptions" => 'sometimes|array|max:25',
                "$layer.exceptions.*" => 'required|array:when,office,action',
                "$layer.exceptions.*.office" => 'required|string|max:64',
                "$layer.exceptions.*.when" => 'required|in:premises_altered',
                "$layer.exceptions.*.action" => 'required|in:Site visit,Request documents,Manual determination',
                "$layer.components" => 'sometimes|array|max:25',
                "$layer.components.*" => 'required|array:label,office,outcome,minor,unit_minor,bands,charge_type,revenue_account,receipt_group,revision,decision,scope,product_sku',
                "$layer.components.*.label" => 'sometimes|required|string|max:120',
                "$layer.components.*.product_sku" => 'sometimes|required|string|max:80',
                "$layer.components.*.scope" => 'sometimes|required|in:per_lob,per_premises,per_application',
                "$layer.components.*.office" => 'required|string|max:64',
                "$layer.components.*.charge_type" => ['sometimes', 'required', Rule::in(PermitPricingCalculator::CHARGE_TYPES)],
                "$layer.components.*.revenue_account" => 'sometimes|required|string|max:120',
                "$layer.components.*.receipt_group" => 'sometimes|required|string|max:120',
                "$layer.components.*.revision" => 'sometimes|required|string|max:120',
                "$layer.components.*.decision" => 'sometimes|required|string|max:255',
                "$layer.components.*.outcome" => 'required|in:fixed,no_charge,manual,per_employee,area_band',
                "$layer.components.*.bands" => 'sometimes|array|max:50',
                "$layer.components.*.bands.*" => 'required|array:min,max,minor',
            ];
        }
        validator(['draft' => $draft], $rules)->validate();
    }

    private function savedFeePreview(Request $request, PermitCommissioning $commissioning, PermitPricingCalculator $calculator): View
    {
        $view = $this->editFees($request, $commissioning, $calculator);
        $data = $view->getData();
        if ($request->input('intent') === 'import') {
            $input = $request->validate([
                'municipality' => ['required', Rule::in($data['municipalities']->all())],
                'draft_name' => 'required|string|max:120',
                'draft_yaml' => 'required|string|max:64000',
            ]);
            try {
                $draft = Yaml::parse($input['draft_yaml']);
            } catch (ParseException $exception) {
                throw ValidationException::withMessages(['draft_yaml' => $exception->getMessage()]);
            }
            $this->validatePricingDraft($draft);
            if ($draft['skus'] === [] || array_diff(array_keys($draft['skus']), $data['skus'])) {
                throw ValidationException::withMessages(['draft_yaml' => 'Use at least one active Bagisto permit SKU and check that every referenced SKU exists.']);
            }
            foreach ($draft['skus'] as $selection) {
                if (! isset($draft['categories'][$selection['category']])) {
                    throw ValidationException::withMessages(['draft_yaml' => 'Each SKU must refer to a fee group declared in the draft.']);
                }
            }
            $json = json_encode($draft, JSON_THROW_ON_ERROR);
            $saved = PermitFeePreviewDraft::firstOrCreate([
                'municipality_key' => $input['municipality'], 'fingerprint' => hash('sha256', $json),
            ], ['name' => $input['draft_name'], 'rules' => $json, 'created_by' => auth()->guard('admin')->id()]);

            return $this->editFees($request, $commissioning, $calculator)->with(['savedFeeDraft' => $saved, 'savedFeeNotice' => 'Saved for preview.']);
        }

        $input = $request->validate([
            'fee_draft' => ['required', Rule::in($data['savedFeeDrafts']->pluck('id')->all())],
            'businesses' => 'required|array|min:1|max:2',
            'businesses.*' => ['nullable', 'distinct', Rule::in($data['skus'])],
            'employees' => 'nullable|integer|min:0|max:1000000',
            'floor_area' => 'nullable|string|numeric|gt:0|regex:/\A[0-9]{1,9}(?:\.[0-9]{1,2})?\z/',
        ]);
        $input['businesses'] = array_values(array_filter($input['businesses']));
        if ($input['businesses'] === []) {
            throw ValidationException::withMessages(['businesses' => 'Choose at least one permit classification.']);
        }
        $saved = PermitFeePreviewDraft::findOrFail($input['fee_draft']);
        $input['employees'] ??= 1;
        $input['floor_area'] ??= '25.00';

        return $view->with([
            'savedFeeDraft' => $saved, 'savedFeeInput' => $input,
            'savedFeeResult' => $calculator->calculateForBusinesses(
                $saved->document(), $input['businesses'], (int) $input['employees'], $input['floor_area'], false,
            ),
        ]);
    }

    private function previewMultiLob(Request $request, PermitCommissioning $commissioning, PermitPricingCalculator $calculator): View
    {
        $view = $this->editFees($request, $commissioning, $calculator);
        $sample = $view->getData()['multiLobSample'];
        $input = $request->validate([
            'businesses' => 'required|array|min:1|max:2',
            'businesses.*' => ['required', 'distinct', Rule::in(array_keys($sample['businesses']))],
            'employees' => 'nullable|integer|min:0|max:1000000',
            'floor_area' => 'nullable|string|numeric|gt:0|regex:/\A[0-9]{1,9}(?:\.[0-9]{1,2})?\z/',
            'health_scenario' => ['required', Rule::in(array_keys($sample['health_scenarios']))],
        ]);
        $draft = $sample['rules'];
        $health = $sample['health_scenarios'][$input['health_scenario']]['rule'];
        $draft['default']['components']['health'] = $health + $draft['default']['components']['health'];
        $input['employees'] ??= 1;
        $input['floor_area'] ??= '25.00';

        return $view->with([
            'multiLobInput' => $input,
            'multiLobResult' => $calculator->calculateForBusinesses($draft, $input['businesses'], (int) $input['employees'], $input['floor_area'], false),
        ]);
    }

    private function renderFeeCalculation(Request $request, PermitCommissioning $commissioning, PermitPricingCalculator $calculator, array $draft, array $input, array $skus): View
    {
        $employees = (int) $input['employees'];
        $area = $input['floor_area'];
        $altered = $input['altered'] === 'yes';
        $coverage = [];
        foreach ($skus as $sku) {
            $coverage[$sku] = $calculator->calculate($draft, $sku, $employees, $area, $altered);
        }
        $result = $coverage[$input['sku']];

        return $this->editFees($request, $commissioning, $calculator)->with([
            'calculatorInput' => $input,
            'calculatorResult' => $result,
            'calculatorCoverage' => $coverage,
            'configuredSkus' => array_keys($draft['skus']),
            'guidedFeePreview' => $request->boolean('resume') && $request->session()->has('permit-fee-form'),
            'calculatorDefaults' => $this->calculatorDefaults($skus, $request->boolean('resume') ? $request->session()->get('permit-fee-form.rules') : null),
        ]);
    }

    public function reviewFees(Request $request, CommissioningFeeForm $form, CommissioningRulePublication $publication, PermitCommissioning $commissioning, PermitPricingCalculator $calculator): View
    {
        $input = $request->only(['municipality', 'authority', 'category', 'treasury_outcome', 'treasury_fee', 'engineering_outcome', 'engineering_fee', 'classifications']);
        $data = $form->rules($input);
        if ($request->input('intent') === 'preview') {
            $draft = json_decode($data['rules'], true, flags: JSON_THROW_ON_ERROR);
            $skus = $commissioning->skus();
            $sample = [
                'sku' => array_key_first($draft['skus']),
                'calculator_rules' => json_encode($draft, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
            ] + $this->calculatorDefaults($skus);
            $request->session()->put('permit-fee-form', ['input' => $input, 'rules' => $data['rules']]);

            return $this->renderFeeCalculation($request, $commissioning, $calculator, $draft, $sample, $skus)
                ->with([
                    'defaults' => $input, 'guidedFeePreview' => true,
                    'calculatorDefaults' => $this->calculatorDefaults($skus, $data['rules']),
                ]);
        }

        $review = $this->ruleReview($request, $publication, $data, true);
        $request->session()->put('permit-fee-form', ['input' => $input, 'rules' => $data['rules']]);

        return $review;
    }

    public function previewRules(Request $request, CommissioningRulePreview $preview): View
    {
        $draft = config('permit-rule-preview');
        $data = $request->validate(['sku' => ['nullable', Rule::in(array_keys($draft['skus']))], 'altered' => ['nullable', Rule::in(['yes', 'no'])]]);
        $answer = $data['altered'] ?? null;
        $result = filled($data['sku'] ?? null) ? $preview->resolve($draft, $data['sku'], filled($answer) ? $answer === 'yes' : null) : null;

        return view('business-permits.rule-preview', ['skus' => array_keys($draft['skus']), 'result' => $result, 'answer' => $answer]);
    }

    public function reviewRules(Request $request, CommissioningRulePublication $publication): View
    {
        $data = $request->validate([
            'municipality' => ['required', 'regex:/\A[a-z][a-z0-9_-]{0,63}\z/'],
            'rules' => 'required|string|max:32000',
        ]);

        return $this->ruleReview($request, $publication, $data);
    }

    private function ruleReview(Request $request, CommissioningRulePublication $publication, array $data, bool $feeForm = false): View
    {
        $results = $publication->review($data['municipality'], $data['rules']);
        $token = bin2hex(random_bytes(32));
        $request->session()->put('permit-rule-review', $data + [
            'token' => $token, 'actor' => auth()->guard('admin')->id(), 'expires' => now()->addMinutes(15)->timestamp, 'fee_form' => $feeForm,
        ]);

        return view('business-permits.rule-review', compact('results', 'token', 'data', 'feeForm') + [
            'classificationNames' => app(PermitCommissioning::class)->classificationNames(),
        ]);
    }

    public function publishRules(Request $request, CommissioningRulePublication $publication): RedirectResponse
    {
        $data = $request->validate(['token' => 'required|string|size:64']);
        $review = $request->session()->pull('permit-rule-review');
        if (! $review || $review['actor'] !== auth()->guard('admin')->id() || $review['expires'] < now()->timestamp || ! hash_equals($review['token'], $data['token'])) {
            return redirect()->route('admin.permit-commissioning.rule-preview')->withErrors(['rules' => 'Review the current rule document first.']);
        }
        $id = $publication->publish($review['municipality'], $review['rules'], $review['actor']);

        $destination = ($review['fee_form'] ?? false)
            ? redirect()->route('admin.permit-commissioning.fees.edit', ['resume' => 1])
            : redirect()->route('admin.permit-commissioning.rule-preview');

        return $destination->with('status', "Published rule revision #{$id} for commissioning review.");
    }

    public function review(Request $request, PermitCommissioning $commissioning): RedirectResponse
    {
        $rules = [
            'default' => ['required', 'array:mode,definition_id'],
            'default.mode' => ['required', Rule::in(array_keys(PermitCommissioning::MODES))],
            'default.definition_id' => ['nullable', 'integer', 'min:1'],
            'overrides' => ['nullable', 'array', 'max:250'],
            'overrides.*' => ['array:mode,definition_id'],
            'overrides.*.mode' => ['nullable', Rule::in(array_keys(PermitCommissioning::MODES))],
            'overrides.*.definition_id' => ['nullable', 'integer', 'min:1'],
        ];
        $data = $request->validate($rules);
        $normalize = fn ($selection) => ['mode' => $selection['mode'], 'definition_id' => (int) ($selection['definition_id'] ?? 0)];
        $draft = ['default' => $normalize($data['default']), 'overrides' => []];

        foreach ($data['overrides'] ?? [] as $sku => $selection) {
            if (filled($selection['mode'] ?? null)) {
                $draft['overrides'][$sku] = $normalize($selection);
            }
        }

        $commissioning->review($draft, auth()->guard('admin')->id());

        return redirect()->route('admin.permit-commissioning.show');
    }

    public function publish(Request $request, PermitCommissioning $commissioning): RedirectResponse
    {
        $data = $request->validate(['review_token' => ['required', 'string', 'size:64']]);
        $commissioning->publish($data['review_token'], auth()->guard('admin')->id());

        return redirect()->route('admin.permit-commissioning.show')->with('status', 'Permit workflow settings published for new applications.');
    }
}
