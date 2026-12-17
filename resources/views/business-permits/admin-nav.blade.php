@pushOnce('styles')
    <link rel="stylesheet" href="{{ asset('themes/admin/municipal/permits.css') }}">
@endPushOnce

@php
    $permitSections = [
        ['Applications', 'admin.business-permits.index', 'admin.business-permits.*', 'business-permits'],
        ['Office inbox', 'admin.business-permits.office-inbox', 'admin.business-permits.office-inbox', 'business-permits'],
        ['Assessments', 'admin.permit-assessments.index', 'admin.permit-assessments.*', 'permit-assessments'],
        ['Treasury', 'admin.permit-treasury.index', 'admin.permit-treasury.*', 'permit-treasury'],
        ['Issuance & release', 'admin.permit-release.index', 'admin.permit-release.*', 'permit-release'],
        ['Workflow definitions', 'admin.permit-commissioning.definitions.index', 'admin.permit-commissioning.definitions.*', 'permit-commissioning'],
        ['Commissioning guide', 'admin.permit-commissioning.guide', 'admin.permit-commissioning.guide', 'permit-commissioning'],
        ['Permit Workflow', 'admin.permit-commissioning.show', 'admin.permit-commissioning.show', 'permit-commissioning'],
        ['Offices & staff', 'admin.permit-maintenance.offices', 'admin.permit-maintenance.*', 'permit-maintenance'],
    ];
@endphp

<nav class="permit-admin__nav" aria-label="Permit workspace">
    @foreach ($permitSections as [$label, $route, $pattern, $permission])
        @if (bouncer()->hasPermission($permission))
            @php($active = request()->routeIs($pattern) && ($route !== 'admin.business-permits.index' || ! request()->routeIs('admin.business-permits.office-inbox')))
            <a href="{{ route($route) }}" @if ($active) aria-current="page" @endif>{{ $label }}</a>
        @endif
    @endforeach
</nav>
