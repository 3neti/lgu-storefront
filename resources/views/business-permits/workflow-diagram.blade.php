<section class="permit-admin__card permit-admin__stack permit-workflow-diagram"
    data-workflow-diagram @isset($workflow) data-saved-workflow="{{ json_encode($workflow, JSON_THROW_ON_ERROR) }}" @endisset
    data-preview-url="{{ route('admin.permit-commissioning.definitions.preview') }}">
    <div>
        <h2>Workflow flowchart</h2>
        <p class="permit-admin__muted" data-workflow-status role="status">Enter YAML to preview the workflow.</p>
    </div>
    <div class="permit-workflow-canvas" data-workflow-canvas tabindex="0" aria-label="Workflow steps and outcomes"></div>
</section>

@pushOnce('scripts')
    <script defer src="{{ asset('themes/admin/municipal/workflow-diagram.js') }}"></script>
@endPushOnce
