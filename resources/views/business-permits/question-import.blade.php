<x-admin::layouts>
    <x-slot:title>Application questions</x-slot:title>

    <div class="permit-admin">
        @include('business-permits.admin-nav')
        <div class="permit-admin__heading">
            <div>
                <a class="permit-admin__back" href="{{ route('admin.permit-commissioning.show') }}">← Permit Workflow</a>
                <h1>Application questions</h1>
                <p>Check which questions each permit SKU would ask before commissioning the application form.</p>
            </div>
        </div>

        @if (session('status'))
            <p class="permit-admin__notice permit-admin__notice--success" role="status">{{ session('status') }}</p>
        @endif

        @if ($errors->any())
            <div role="alert" class="permit-admin__notice permit-admin__notice--error">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif

        <section class="permit-admin__card">
            <h2>Preview question workbook</h2>
            <form method="post" action="{{ route('admin.permit-commissioning.questions.preview') }}" enctype="multipart/form-data">
                @csrf
                <label for="question-workbook">Excel workbook</label>
                <input id="question-workbook" name="workbook" type="file" accept=".xlsx" required>
                <label for="question-revision-name">Revision name</label>
                <input id="question-revision-name" name="name" value="{{ old('name') }}" maxlength="120">
                <button class="secondary-button" type="submit" name="intent" value="preview">Preview questions</button>
                <button class="primary-button" type="submit" name="intent" value="draft">Import as draft</button>
            </form>
            <details class="mt-4">
                <summary>Workbook format</summary>
                <p>Include these two sheets and use plain values. Import the referenced permit SKUs into the active Bagisto catalogue first.</p>
                <p><strong>Questions</strong><br><code>key, label, help, type, units, minimum, maximum, precision, choices</code></p>
                <p><strong>Question assignments</strong><br><code>question, target, target_key, scope, required, commissioning_category</code></p>
                <p>Use <code>integer</code>, <code>decimal</code>, <code>boolean</code> or <code>choice</code> for type. Separate choices with a vertical bar. Use <code>application</code> or <code>lob</code> for scope and <code>yes</code> or <code>no</code> for required. Use <code>lgu</code>, <code>category</code> or <code>sku</code> for target. Leave the target key blank for the LGU default and enter a commissioning category on each SKU row.</p>
            </details>
        </section>

        <section class="permit-admin__card">
            <h2>Question revisions</h2>
            <p>{{ $active ? 'Revision #'.$active.' is selected for the storefront.' : 'Choose a published revision to display questions on the storefront.' }}</p>
            <ul>
                @forelse ($revisions as $item)
                    <li class="mt-2">
                        <a class="underline" href="{{ route('admin.permit-commissioning.questions.review', $item->id) }}">{{ $item->name }} #{{ $item->id }}</a>
                        <span>{{ (int) $active === (int) $item->id ? 'Selected' : ($item->published_at ? 'Published' : 'Draft') }}</span>
                    </li>
                @empty
                    <li>Import a workbook to save the first revision.</li>
                @endforelse
            </ul>
            {{ $revisions->links() }}
        </section>

        @isset($record)
            <section class="permit-admin__card">
                <h2>{{ $record->name }} #{{ $record->id }}</h2>
                @if (! $record->published_at)
                    <form method="post" action="{{ route('admin.permit-commissioning.questions.publish', $record->id) }}">
                        @csrf
                        <label><input type="checkbox" name="reviewed" value="1" required> I reviewed the effective questions below</label>
                        <button class="primary-button" type="submit">Publish question revision</button>
                    </form>
                @elseif ((int) $active !== (int) $record->id)
                    <form method="post" action="{{ route('admin.permit-commissioning.questions.select', $record->id) }}">
                        @csrf
                        <button class="primary-button" type="submit">Use on storefront</button>
                    </form>
                @else
                    <p>Selected for the storefront.</p>
                @endif
            </section>
        @endisset

        @foreach ($results ?? [] as $sku => $result)
            <section class="permit-admin__card">
                <h2>{{ $result['name'] }}</h2>
                <p>{{ $sku }} · {{ $result['category'] }}</p>
                <div class="permit-admin__table">
                    <table>
                        <thead><tr><th scope="col">Question</th><th scope="col">Input</th><th scope="col">Scope</th><th scope="col">Requirement</th><th scope="col">Source</th></tr></thead>
                        <tbody>
                            @foreach ($result['questions'] as $question)
                                <tr>
                                    <td>{{ $question['label'] }}<br><code>{{ $question['key'] }}</code>@if ($question['help'])<br>{{ $question['help'] }}@endif</td>
                                    <td>
                                        {{ ['integer' => 'Whole number', 'decimal' => 'Decimal', 'boolean' => 'Yes / No', 'choice' => 'Choice'][$question['type']] }}
                                        @if ($question['units']) ({{ $question['units'] }}) @endif
                                        @if ($question['precision'] !== null)<br>{{ $question['precision'] }} decimal places @endif
                                        @if ($question['minimum'] !== null)<br>Minimum {{ $question['minimum'] }} @endif
                                        @if ($question['maximum'] !== null)<br>Maximum {{ $question['maximum'] }} @endif
                                        @if ($question['choices'])<br>{{ implode(', ', $question['choices']) }} @endif
                                    </td>
                                    <td>{{ $question['scope'] === 'application' ? 'Once per application' : 'Per line of business' }}</td>
                                    <td>{{ $question['required'] ? 'Required' : 'Optional' }}</td>
                                    <td>{{ ['lgu' => 'LGU default', 'category' => 'Category', 'sku' => 'SKU override'][$question['source']] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endforeach
    </div>
</x-admin::layouts>
