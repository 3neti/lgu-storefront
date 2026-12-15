<x-admin::layouts>
    <x-slot:title>Permit templates</x-slot:title>

    <div class="permit-admin">
        @include('business-permits.admin-nav')
        <div class="permit-admin__heading">
            <div>
                <a class="permit-admin__back" href="{{ route('admin.permit-commissioning.show') }}">← Permit Workflow</a>
                <h1>Permit templates</h1>
                <p>Review how the LGU’s artwork merges with permit details, then choose the version to use for new issuances.</p>
            </div>
        </div>

        @if (session('status'))
            <p role="status">{{ session('status') }}</p>
        @endif
        @if ($errors->any())
            <ul role="alert">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif

        <section class="permit-admin__card">
            <h2>Manual mail merge</h2>
            <p>Choose the artwork or signature thumbnail to replace its image, then merge the sample JSON into a specimen.</p>
            <div class="mt-4 flex flex-wrap items-start gap-6">
                <figure class="m-0 shrink-0">
                    <a id="ipil-artwork-preview" href="{{ route('admin.permit-commissioning.templates.ipil-artwork') }}" target="_blank" rel="noopener"
                        class="inline-flex flex-col items-start gap-2">
                        <img src="{{ asset('themes/admin/municipal/ipil-template-thumbnail.png') }}"
                            alt="Blank Ipil permit showing the municipal header, security pattern, and footer"
                            width="340" height="480" class="h-auto max-w-full rounded border border-gray-200 dark:border-gray-700"
                            style="width: 10rem">
                        <span>Open blank template PDF or replace image</span>
                    </a>
                    <button id="ipil-signature-preview" type="button" class="mt-4 flex flex-col items-start gap-2">
                        <img src="data:image/svg+xml;base64,{{ base64_encode(\App\Domain\BusinessPermits\IpilPermitMailMerge::SAMPLE_SIGNATURE) }}"
                        alt="Fictional signature strokes" width="160" height="40"
                        class="mt-4 rounded border border-gray-200 bg-white p-1">
                    <span>Preview or replace signature</span>
                    </button>
                </figure>
                <form id="ipil-merge-form" action="{{ route('admin.permit-commissioning.templates.ipil-merge') }}" method="post" enctype="multipart/form-data" class="grid min-w-0 flex-1 content-start gap-4" style="flex-basis: min(100%, 24rem);">
                    @csrf
                    <div>
                        <label for="ipil-merge-data">Permit data (JSON)</label>
                        <textarea id="ipil-merge-data" name="merge_data" rows="15" maxlength="12000" required spellcheck="false" class="control w-full font-mono">{{ old('merge_data', $sampleJson) }}</textarea>
                    </div>
                    <p id="ipil-merge-error" role="alert" class="text-red-700" hidden></p>
                    <button class="primary-button justify-self-start">Merge and preview PDF</button>
                </form>
            </div>
            <p class="mt-3">The PDF is marked as a specimen. Saving a layout draft keeps replacement artwork. Signature uploads are used only for the manual preview.</p>

            <details class="mt-4">
                <summary class="cursor-pointer font-semibold">View field map</summary>
                <p class="mt-2">Edit positions from the upper-left corner of the A4 page. The top value marks the first baseline for text and the upper edge for images. Merge and preview to check the edited layout.</p>
                <div class="permit-admin__table mt-3 overflow-x-auto">
                    <table>
                        <thead>
                            <tr>
                                <th scope="col">Field</th><th scope="col">Left (mm)</th><th scope="col">Top (mm)</th>
                                <th scope="col">Width (mm)</th><th scope="col">Lines or height</th><th scope="col">Font (pt)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($ipilFieldMap['fields'] as $field => $slot)
                                <tr>
                                    <th scope="row"><code>{{ $field }}</code></th>
                                    @foreach (array_slice($slot, 1) as $index => $value)
                                        <td><input form="ipil-merge-form" name="placement[{{ $field }}][{{ $index }}]"
                                            type="number" step="{{ $index === 3 ? 1 : 'any' }}" required
                                            value="{{ old('placement.'.$field.'.'.$index, $value) }}" class="control"
                                            aria-label="{{ $field }} {{ ['left', 'top', 'width', 'maximum lines', 'font size'][$index] }}"
                                            style="width: 5rem"></td>
                                    @endforeach
                                </tr>
                            @endforeach
                            @foreach (['signature' => 'Sample signature', 'qr' => 'Verification QR'] as $field => $label)
                                <tr>
                                    <th scope="row">{{ $label }}</th>
                                    @foreach ($ipilFieldMap[$field] as $index => $value)
                                        <td><input form="ipil-merge-form" name="placement[{{ $field }}][{{ $index }}]"
                                            type="number" step="any" required
                                            value="{{ old('placement.'.$field.'.'.$index, $value) }}" class="control"
                                            aria-label="{{ $label }} {{ ['left (mm)', 'top (mm)', 'width (mm)', 'height (mm)'][$index] }}"
                                            style="width: 5rem"></td>
                                    @endforeach
                                    @if ($field === 'qr')
                                        <td>Square</td>
                                    @endif
                                    <td></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="mt-4 flex flex-wrap items-end gap-3">
                    <label for="ipil-layout-name">Draft version name
                        <input id="ipil-layout-name" form="ipil-merge-form" name="draft_name" maxlength="120"
                            value="{{ old('draft_name', 'Ipil reference layout') }}" class="control block">
                    </label>
                    <button type="submit" form="ipil-merge-form" formaction="{{ route('admin.permit-commissioning.templates.ipil-draft') }}"
                        class="secondary-button">Save layout as draft</button>
                </div>
                <p class="mt-2">Saved drafts appear under Template versions for review and publication.</p>
            </details>
        </section>

        <dialog id="ipil-merge-preview" aria-labelledby="ipil-merge-preview-title"
            class="m-auto rounded-lg bg-white p-4 dark:bg-gray-900"
            style="width: min(64rem, 94vw); max-width: 94vw;">
            <div class="flex flex-wrap items-center justify-between gap-3 pb-3">
                <h2 id="ipil-merge-preview-title">Merged permit preview</h2>
                <div class="flex items-center gap-3">
                    <a class="secondary-button" download="ipil-mail-merge-specimen.pdf">Download PDF</a>
                    <form method="dialog">
                        <button class="secondary-button" autofocus>Close preview</button>
                    </form>
                </div>
            </div>
            <img src="{{ asset('themes/admin/municipal/ipil-template-thumbnail.png') }}"
                alt="Blank Ipil business permit template"
                class="mx-auto w-auto max-w-full rounded border border-gray-200 dark:border-gray-700"
                style="display: none; max-height: min(75dvh, 58rem);">
            <div id="ipil-image-options" class="mt-4" hidden>
                <label for="ipil-template-image" data-image-control="template" hidden>Replace template image
                    <input id="ipil-template-image" form="ipil-merge-form" name="template_image" type="file"
                        accept="image/png,image/jpeg" class="control block">
                </label>
                <label for="ipil-signature-image" data-image-control="signature" hidden>Replace signature image
                    <input id="ipil-signature-image" form="ipil-merge-form" name="signature_image" type="file"
                        accept="image/png,image/jpeg" class="control block">
                </label>
                <p class="mt-2 text-sm">PNG or JPEG. Template artwork is fitted to A4 portrait.</p>
                <button id="ipil-reset-image" class="secondary-button mt-2" type="button">Restore default image</button>
            </div>
            <iframe title="Merged permit PDF" class="block w-full bg-gray-100"
                style="height: min(75dvh, 58rem);"></iframe>
        </dialog>

        <section class="permit-admin__card">
            <h2>Upload a draft</h2>
            <p>Upload single-page A4 portrait artwork, up to 5 MB. Leave the main body clear for the permit details and the lower-right corner clear for the verification QR. This release uses a fixed field layout.</p>
            <form action="{{ route('admin.permit-commissioning.templates.store') }}" method="post" enctype="multipart/form-data" class="grid gap-4 mt-4 max-w-xl">
                @csrf
                <div>
                    <label for="permit-template-name">Version name</label>
                    <input id="permit-template-name" name="name" value="{{ old('name') }}" required maxlength="120" class="control">
                </div>
                <div>
                    <label for="permit-template-background">Blank permit PDF</label>
                    <input id="permit-template-background" name="background" type="file" accept="application/pdf" required class="control">
                </div>
                <button class="primary-button justify-self-start">Save draft</button>
            </form>
        </section>

        <section class="permit-admin__card">
            <h2>Template versions</h2>
            <p>{{ $active ? 'Version #'.$active.' is selected for issuance.' : 'Issuance uses the built-in permit layout.' }}</p>
            <div class="permit-admin__table">
                <table>
                    <thead><tr><th scope="col">Version</th><th scope="col">Status</th><th scope="col">Merged preview</th><th scope="col">Action</th></tr></thead>
                    <tbody>
                        @forelse ($versions as $version)
                            <tr>
                                <td>{{ $version->name }} · #{{ $version->id }}</td>
                                <td>{{ $active == $version->id ? 'Selected' : ($version->published_at ? 'Published' : 'Draft') }}</td>
                                <td><a href="{{ route('admin.permit-commissioning.templates.preview', $version->id) }}" target="_blank" rel="noopener">Open specimen PDF <span aria-hidden="true">↗</span></a></td>
                                <td>
                                    @if (! $version->published_at)
                                        <form method="post" action="{{ route('admin.permit-commissioning.templates.publish', $version->id) }}">
                                            @csrf
                                            <label><input type="checkbox" name="reviewed" value="1" required> I reviewed the merged specimen</label>
                                            <button class="secondary-button mt-2">Publish</button>
                                        </form>
                                    @elseif ($active != $version->id)
                                        <form method="post" action="{{ route('admin.permit-commissioning.templates.select', $version->id) }}">
                                            @csrf
                                            <button class="secondary-button">Use for issuance</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="permit-admin__empty">Upload a blank permit PDF to prepare the first version.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $versions->links() }}
        </section>
    </div>
    @push('scripts')
        <script>
            const replacementImages = {};
            let imageMode = null;

            const openPermitPreview = (dialog, url, title, filename, trigger, { image = null, release = () => {} } = {}) => {
                const frame = dialog.querySelector('iframe');
                const download = dialog.querySelector('a');
                const artwork = dialog.querySelector('img');
                const controls = dialog.querySelector('#ipil-image-options');
                imageMode = image;
                controls.hidden = image === null;
                controls.querySelectorAll('[data-image-control]').forEach(label => {
                    label.hidden = label.dataset.imageControl !== image;
                });
                dialog.querySelector('h2').textContent = title;
                frame.title = title;
                artwork.style.display = image ? 'block' : 'none';
                frame.style.display = image ? 'none' : 'block';
                download.style.display = image === 'signature' ? 'none' : '';
                if (image) {
                    artwork.src = trigger.querySelector('img').src;
                    artwork.alt = title;
                    artwork.style.maxHeight = image === 'signature' ? '14rem' : 'min(65dvh, 50rem)';
                } else {
                    frame.src = url;
                }
                download.href = url;
                download.download = filename;
                download.textContent = image === 'template' && replacementImages.template ? 'Download image' : 'Download PDF';
                dialog.addEventListener('close', () => {
                    frame.removeAttribute('src');
                    download.removeAttribute('href');
                    imageMode = null;
                    release();
                    trigger.focus();
                }, { once: true });
                dialog.showModal();
            };

            const imageTrigger = (kind) => document.getElementById(kind === 'template' ? 'ipil-artwork-preview' : 'ipil-signature-preview');

            const updateImage = (kind, file) => {
                const trigger = imageTrigger(kind);
                const thumbnail = trigger.querySelector('img');
                thumbnail.dataset.original ??= thumbnail.src;
                if (replacementImages[kind]) URL.revokeObjectURL(replacementImages[kind].url);
                if (file) {
                    replacementImages[kind] = { url: URL.createObjectURL(file), name: file.name };
                } else {
                    delete replacementImages[kind];
                }
                thumbnail.src = replacementImages[kind]?.url ?? thumbnail.dataset.original;

                const dialog = document.getElementById('ipil-merge-preview');
                dialog.querySelector('img').src = thumbnail.src;
                if (kind === 'template') {
                    const download = dialog.querySelector('a');
                    download.href = replacementImages.template?.url ?? trigger.href;
                    download.download = replacementImages.template?.name ?? 'ipil-reference-artwork.pdf';
                    download.textContent = file ? 'Download image' : 'Download PDF';
                }
            };

            document.addEventListener('change', (event) => {
                const input = event.target;
                if (!input.matches('#ipil-template-image, #ipil-signature-image') || !input.files.length) return;
                updateImage(input.id === 'ipil-template-image' ? 'template' : 'signature', input.files[0]);
            });

            document.addEventListener('click', (event) => {
                if (event.target.closest('#ipil-reset-image') && imageMode) {
                    document.getElementById(`ipil-${imageMode}-image`).value = '';
                    updateImage(imageMode, null);
                    return;
                }

                const trigger = event.target.closest('#ipil-artwork-preview, #ipil-signature-preview');
                if (!trigger || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;

                const dialog = document.getElementById('ipil-merge-preview');
                if (typeof dialog.showModal !== 'function') return;

                event.preventDefault();
                const image = trigger.id === 'ipil-artwork-preview' ? 'template' : 'signature';
                const title = image === 'template' ? 'Permit template image' : 'Signature image';
                openPermitPreview(dialog, replacementImages[image]?.url ?? trigger.href ?? '#', title,
                    replacementImages[image]?.name ?? 'ipil-reference-artwork.pdf', trigger, { image });
            });

            document.addEventListener('submit', async (event) => {
                const form = event.target;
                if (form.id !== 'ipil-merge-form' || event.submitter?.hasAttribute('formaction')) return;

                const dialog = document.getElementById('ipil-merge-preview');
                if (typeof dialog.showModal !== 'function') return;
                event.preventDefault();

                const button = form.querySelector('button');
                if (button.disabled) return;

                const error = document.getElementById('ipil-merge-error');
                const label = button.textContent;
                error.hidden = true;
                button.disabled = true;
                button.textContent = 'Merging PDF…';

                try {
                    const response = await fetch(form.action, {
                        method: 'POST',
                        body: new FormData(form),
                        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    });
                    const format = response.headers.get('Content-Type') ?? '';
                    if (!response.ok || !format.startsWith('application/pdf')) {
                        const details = format.startsWith('application/json') ? await response.json() : {};
                        throw new Error(Object.values(details.errors ?? {}).flat().join(' ') ||
                            'The PDF could not be opened. Check your Admin session and try again.');
                    }

                    const url = URL.createObjectURL(await response.blob());
                    openPermitPreview(dialog, url, 'Merged permit preview', 'ipil-mail-merge-specimen.pdf',
                        button, { release: () => URL.revokeObjectURL(url) });
                } catch (failure) {
                    error.textContent = failure.message;
                    error.hidden = false;
                } finally {
                    button.disabled = false;
                    button.textContent = label;
                }
            });
        </script>
    @endpush
</x-admin::layouts>
