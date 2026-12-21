<section class="permit-admin__card permit-admin__stack" aria-labelledby="walkthrough-heading">
    <div class="permit-admin__card-head">
        <h2 id="walkthrough-heading">New Business Permit walkthrough</h2>
        <span class="permit-admin__pill">Simulated QR Ph</span>
    </div>
    @if (config('permit-walkthrough.preview'))
        @if ($canLaunchWalkthrough)
            @error('walkthrough')
                <p role="alert" class="permit-admin__notice permit-admin__notice--error">{{ $message }}</p>
            @enderror
            <a class="permit-admin__back" href="{{ route('admin.permit-commissioning.walkthrough-scripts.index') }}">Walkthrough Scripts</a>
            <p>Choose a rehearsal from blank commissioning to permit delivery. The separate rehearsal store opens in a new tab with editable sample forms and simulated QR Ph.</p>
            <ul id="walkthrough-script-descriptions" class="list-disc pl-5">
                @foreach (config('permit-workflow.walkthrough_scripts') as $filename => $label)
                    <li><strong>{{ $label }}</strong> · {{ config('permit-workflow.walkthrough_descriptions')[$filename] }}</li>
                @endforeach
            </ul>
            <div class="flex flex-wrap items-center gap-3">
                <form method="POST" target="_blank" rel="noopener noreferrer" action="{{ route('admin.permit-commissioning.guide.walkthrough') }}">
                    @csrf
                    <label for="walkthrough-script">Walkthrough script</label>
                    <select id="walkthrough-script" name="script" class="control" aria-describedby="walkthrough-script-descriptions">
                        @foreach (config('permit-workflow.walkthrough_scripts') as $filename => $label)
                            <option value="{{ $filename }}" @selected(old('script', config('permit-workflow.walkthrough_script')) === $filename)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <label class="flex items-center gap-2">
                        <input type="checkbox" name="replace" value="1">
                        Replace a running rehearsal if it uses a different script
                    </label>
                    <button type="submit" class="primary-button">Launch Walkthrough Companion</button>
                </form>
                @if (is_file(public_path('workflow-editor/manifest.json')) && ! \Illuminate\Support\Facades\Vite::isRunningHot())
                    @unless (request()->boolean('permit_tour'))
                        <a class="secondary-button" href="{{ route('admin.permit-commissioning.guide', ['permit_tour' => 1]) }}">Quick preview (4 steps)</a>
                    @endunless
                @endif
            </div>
        @else
            <p>This preview shows the walkthrough alongside the existing store settings. Run <code>bin/lgu-permit-walkthrough</code> to start with a blank store and simulated payments.</p>
        @endif
    @else
    <p>Start with Setup order below. The launcher prints the location of the upload ZIP. Use the published revisions for the Micro Industry application.</p>
    <p><strong>Current stage</strong> {{ match (config('permit-walkthrough.step')) {
        'review', 'amend' => 'Application review',
        'draft_assessment' => 'Assessment preparation',
        'verify' => 'Assessment verification',
        'approve' => 'Assessment approval',
        'payment' => 'Simulated payment',
        'collection', 'receipt' => 'Treasury collection and receipt',
        'authorization', 'issue', 'release' => 'Permit issuance and release',
        'done' => 'Permit released',
        default => $published && ! $readiness && $questionRevision && $feeRevision
            ? 'Ready for applicant submission' : 'Guided Commissioning',
    } }}</p>
    @endif
    <ol class="permit-admin__commissioning-steps">
        <li>
            <strong>Applicant</strong>
            <p>Choose Micro Industry, complete the application, sign and submit.</p>
            @if ($showAction('storefront'))
                <a class="permit-admin__master" href="{{ route('business-permits.start') }}">Open New Business Permit</a>
            @endif
        </li>
        <li>
            <strong>BPLO and assessment staff</strong>
            <p>Review the submission. Preparation, verification and approval require separate accounts.</p>
            @if ($showAction('review') && bouncer()->hasPermission('business-permits'))
                <a class="permit-admin__master" href="{{ route('admin.business-permits.index') }}">Open application review queue</a>
            @endif
            @if ($showAction('assessment') && bouncer()->hasPermission('permit-assessments'))
                <a class="permit-admin__master" href="{{ route('admin.permit-assessments.index') }}">Open assessment queue</a>
            @endif
        </li>
        <li>
            <strong>Applicant and Treasury</strong>
            <p>Open the assessment from the applicant inbox and check the simulated QR Ph payment. Verify the Bagisto invoice, then record collection and the test receipt.</p>
            @if ($showAction('inbox'))
                <a class="permit-admin__master" href="{{ route('business-permits.inbox') }}">Open applicant inbox</a>
            @endif
            @if ($showAction('treasury') && bouncer()->hasPermission('permit-treasury'))
                <a class="permit-admin__master" href="{{ route('admin.permit-treasury.index') }}">Open Treasury queue</a>
            @endif
        </li>
        <li>
            <strong>Permitting office and applicant</strong>
            <p>Authorize, issue and release the permit. Download it from the applicant inbox and scan its verification QR.</p>
            @if ($showAction('release') && bouncer()->hasPermission('permit-release'))
                <a class="permit-admin__master" href="{{ route('admin.permit-release.index') }}">Open permit release queue</a>
            @endif
        </li>
    </ol>
</section>
