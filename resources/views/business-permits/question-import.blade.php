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
                <button class="primary-button" type="submit">Preview questions</button>
            </form>
            <details class="mt-4">
                <summary>Workbook format</summary>
                <p>Include these two sheets and use plain values. Import the referenced permit SKUs into the active Bagisto catalogue first.</p>
                <p><strong>Questions</strong><br><code>key, label, help, type, units, minimum, maximum, precision, choices</code></p>
                <p><strong>Question assignments</strong><br><code>question, target, target_key, scope, required, commissioning_category</code></p>
                <p>Use <code>integer</code>, <code>decimal</code>, <code>boolean</code> or <code>choice</code> for type. Separate choices with a vertical bar. Use <code>application</code> or <code>lob</code> for scope and <code>yes</code> or <code>no</code> for required. Use <code>lgu</code>, <code>category</code> or <code>sku</code> for target. Leave the target key blank for the LGU default and enter a commissioning category on each SKU row.</p>
            </details>
        </section>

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
