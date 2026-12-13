<x-admin::layouts>
    <x-slot:title>
        @lang('admin::app.dashboard.index.title')
    </x-slot>

    <section class="municipal-preview" aria-labelledby="municipal-preview-title">
        <div class="municipal-preview__heading">
            <div><span class="municipal-eyebrow">MUNICIPAL WORKSPACE <span> / </span> OVERVIEW</span><h1 id="municipal-preview-title">Good day, {{ auth()->guard('admin')->user()->name }} <span>✦</span></h1><p>Here’s a preview of your business permitting workspace.</p></div>
            <span class="municipal-demo">DESIGN PREVIEW · SAMPLE DATA</span>
        </div>
        <div class="municipal-hero">
            <div><span class="municipal-hero__tag">BUSINESS PERMITS & LICENSING</span><h2>A clearer path<br>for every business.</h2><p>Bring applications, assessments, and releases together in one thoughtful workspace.</p><span class="municipal-hero__note">A preview of the first module</span></div>
            <div class="municipal-illustration" aria-hidden="true"><div class="municipal-illustration__card"><span>▦</span><strong>Business permit</strong><small>From application to release</small><i></i><i></i><i></i><b>✓</b></div><div class="municipal-spark">✦</div></div>
        </div>
        <div class="municipal-section-title"><div><span class="municipal-eyebrow">AT A GLANCE</span><h2>Permitting overview</h2></div><span>Illustrative figures only</span></div>
        <div class="municipal-stats">
            <article><span class="municipal-icon municipal-icon--purple">▤</span><span class="municipal-stat-label">Applications</span><strong>128</strong><small>Received this month</small></article>
            <article><span class="municipal-icon municipal-icon--orange">◷</span><span class="municipal-stat-label">For review</span><strong>24</strong><small>Awaiting evaluation</small></article>
            <article><span class="municipal-icon municipal-icon--blue">▧</span><span class="municipal-stat-label">For assessment</span><strong>18</strong><small>Ready for assessment</small></article>
            <article><span class="municipal-icon municipal-icon--green">✓</span><span class="municipal-stat-label">Permits released</span><strong>86</strong><small>This month</small></article>
        </div>
        <div class="municipal-grid">
            <article class="municipal-panel"><div class="municipal-panel__title"><div><h2>Application activity</h2><p>A glimpse of the work ahead</p></div><span class="municipal-badge">SAMPLE</span></div><div class="municipal-row"><span class="municipal-avatar">BM</span><div><strong>Business permit renewal</strong><small>Mercado Trading · Renewal</small></div><span class="municipal-status municipal-status--orange">For review</span></div><div class="municipal-row"><span class="municipal-avatar municipal-avatar--blue">NC</span><div><strong>New business application</strong><small>Northside Café · New</small></div><span class="municipal-status municipal-status--blue">Assessment</span></div><div class="municipal-row"><span class="municipal-avatar municipal-avatar--green">RS</span><div><strong>Business permit renewal</strong><small>Riverside Services · Renewal</small></div><span class="municipal-status municipal-status--green">Released</span></div></article>
            <article class="municipal-panel municipal-next"><span class="municipal-eyebrow">BUILT AROUND YOUR WORK</span><h2>One step at a time.</h2><p>From submission to the final release, make every handoff visible and easy to follow.</p><div class="municipal-steps"><span><b>01</b> Application</span><span><b>02</b> Assessment</span><span><b>03</b> Payment</span><span><b>04</b> Release</span></div><small>Preview only · No actions or live records</small></article>
        </div>
        <div class="municipal-section-title municipal-commerce"><div><span class="municipal-eyebrow">BAGISTO</span><h2>Commerce overview</h2></div><span>Live store statistics</span></div>
    </section>

    <!-- User Details Section -->
    <div class="flex items-center justify-between gap-4 mb-5 max-sm:flex-wrap">
        <div class="grid gap-1.5">
            <p class="text-xl font-bold leading-normal! text-gray-800 dark:text-white" v-pre>
                @lang('admin::app.dashboard.index.user-name', ['user_name' => auth()->guard('admin')->user()->name])
            </p>

            <p class="leading-normal! text-gray-600 dark:text-gray-300">
                @lang('admin::app.dashboard.index.user-info')
            </p>
        </div>

        <!-- Actions -->
        <v-dashboard-filters>
            <!-- Shimmer -->
            <div class="flex gap-1.5">
                <div class="shimmer h-9.75 w-33 rounded-md"></div>
                <div class="shimmer h-9.75 w-60 rounded-md"></div>
            </div>
        </v-dashboard-filters>
    </div>

    <!-- Body Component -->
    <div class="mt-3.5 flex gap-2.5 max-xl:flex-wrap">
        <!-- Left Section -->
        <div class="flex flex-col flex-1 gap-8 max-xl:flex-auto">
            {!! view_render_event('bagisto.admin.dashboard.overall_details.before') !!}

            <!-- Overall Details -->
            <div class="flex flex-col gap-2">
                <p class="text-base font-semibold text-gray-600 dark:text-gray-300">
                    @lang('admin::app.dashboard.index.overall-details')
                </p>

                <!-- Over All Details Section -->
                @include('admin::dashboard.over-all-details')
            </div>

            {!! view_render_event('bagisto.admin.dashboard.overall_details.after') !!}

            {!! view_render_event('bagisto.admin.dashboard.todays_details.before') !!}

            <!-- Todays Details -->
            <div class="flex flex-col gap-2">
                <p class="text-base font-semibold text-gray-600 dark:text-gray-300">
                    @lang('admin::app.dashboard.index.today-details')
                </p>

                <!-- Todays Details Section -->
                @include('admin::dashboard.todays-details')
            </div>

            {!! view_render_event('bagisto.admin.dashboard.todays_details.after') !!}

            {!! view_render_event('bagisto.admin.dashboard.stock_threshold.before') !!}

            <!-- Stock Threshold -->
            <div class="flex flex-col gap-2">
                <p class="text-base font-semibold text-gray-600 dark:text-gray-300">
                    @lang('admin::app.dashboard.index.stock-threshold')
                </p>

                <!-- Products List -->  
                @include('admin::dashboard.stock-threshold-products')
            </div>
            
            {!! view_render_event('bagisto.admin.dashboard.stock_threshold.after') !!}
        </div>

        <!-- Right Section -->
        <div class="flex w-90 max-w-full flex-col gap-2 max-sm:w-full">
            <!-- First Component -->
            <p class="text-base font-semibold text-gray-600 dark:text-gray-300">
                @lang('admin::app.dashboard.index.store-stats')
            </p>

            {!! view_render_event('bagisto.admin.dashboard.store_stats.before') !!}

            <!-- Store Stats -->
            <div class="bg-white rounded-sm box-shadow dark:bg-gray-900">
                <!-- Total Sales Details -->
                @include('admin::dashboard.total-sales')

                <!-- Top Selling Products -->
                @include('admin::dashboard.top-selling-products')

                <!-- Top Customers -->
                @include('admin::dashboard.top-customers')
            </div>

            {!! view_render_event('bagisto.admin.dashboard.store_stats.after') !!}
        </div>
    </div>
    
    @pushOnce('scripts')
        <script
            type="module"
            src="{{ bagisto_asset('js/chart.js') }}"
        >
        </script>

        <script
            type="text/x-template"
            id="v-dashboard-filters-template"
        >
            <div class="flex gap-1.5">
                <template v-if="channels.length > 2">
                    <x-admin::dropdown position="bottom-right">
                        <x-slot:toggle>
                            <button
                                type="button"
                                class="inline-flex w-full cursor-pointer appearance-none items-center justify-between gap-x-2 rounded-md border bg-white px-2.5 py-1.5 text-center text-sm leading-6 text-gray-600 transition-all marker:shadow-sm hover:border-gray-400 focus:border-gray-400 dark:border-gray-800 dark:bg-gray-900 dark:text-gray-300 dark:hover:border-gray-400 dark:focus:border-gray-400"
                            >
                                @{{ channels.find(channel => channel.code == filters.channel).name }}
                                
                                <span class="text-2xl icon-sort-down"></span>
                            </button>
                        </x-slot>

                        <x-slot:menu class="p-0! shadow-[0_5px_20px_rgba(0,0,0,0.15)] dark:border-gray-800">
                            <x-admin::dropdown.menu.item
                                v-for="channel in channels"
                                ::class="{'bg-gray-100 dark:bg-gray-950': channel.code == filters.channel}"
                                @click="filters.channel = channel.code"
                            >
                                @{{ channel.name }}
                            </x-admin::dropdown.menu.item>
                        </x-slot>
                    </x-admin::dropdown>
                </template>

                <x-admin::date-range-picker
                    :start-label="trans('admin::app.dashboard.index.start-date')"
                    :end-label="trans('admin::app.dashboard.index.end-date')"
                    ::start="filters.start"
                    ::end="filters.end"
                    @change="applyDateRange"
                />
            </div>
        </script>

        <script type="module">
            app.component('v-dashboard-filters', {
                template: '#v-dashboard-filters-template',

                data() {
                    return {
                        channels: [
                            {
                                name: "@lang('admin::app.dashboard.index.all-channels')",
                                code: ''
                            },
                            ...@json(core()->getAllChannels()),
                        ],
                        
                        filters: {
                            channel: '',

                            start: "{{ $startDate->format('Y-m-d') }}",
                            
                            end: "{{ $endDate->format('Y-m-d') }}",
                        }
                    }
                },

                watch: {
                    filters: {
                        handler() {
                            this.$emitter.emit('reporting-filter-updated', this.filters);
                        },

                        deep: true
                    }
                },

                methods: {
                    /**
                     * Take a chosen range in one assignment, so the widgets are asked to reload once
                     * rather than once per end of the range.
                     *
                     * @param {object} range
                     * @param {string} range.start
                     * @param {string} range.end
                     * @returns {void}
                     */
                    applyDateRange({ start, end }) {
                        this.filters = { ...this.filters, start, end };
                    },
                },
            });
        </script>
    @endPushOnce
</x-admin::layouts>
