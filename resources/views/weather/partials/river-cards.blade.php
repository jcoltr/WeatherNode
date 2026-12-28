@php use Carbon\Carbon; @endphp
@if(empty($riverData))
    <p class="text-ui-muted">{{ __('No river data yet. Configure gauges and run the river poller.') }}</p>
@else
        {{-- Station cards --}}
        <div class="grid grid-cols-1 gap-4">
            @foreach($riverData as $code => $station)
                @php
                    $riverTrend      = $station['trend'] ?? 'steady';
                    $riverTrendIcon  = match($riverTrend) { 'rising' => '↑', 'falling' => '↓', default => '→' };
                    $riverTrendClass = match($riverTrend) {
                        'rising'  => 'text-data-orange-400',
                        'falling' => 'text-data-blue-400',
                        default   => 'text-ui-muted',
                    };
                    $riverLevel     = $station['level_cm'] ?? null;
                    $isNoaaRiver = ($station['provider'] ?? '') === 'noaa';
                    $riverStale = $isNoaaRiver && !empty($station['updated_at']) && Carbon::parse($station['updated_at'])->lt(now()->subHours(2));
                    $riverUpdatedAt = ($station['updated_at'] ?? null)
                        ? Carbon::parse($station['updated_at'])->diffForHumans()
                        : null;
                    $riverStatus      = $station['status'] ?? 'normal';
                    $riverStatusBadge = match($riverStatus) {
                        'warning' => 'bg-orange-500/20 text-data-orange-400 border border-orange-500/30',
                        'watch'   => 'bg-yellow-500/20 text-data-yellow-400 border border-yellow-500/30',
                        default   => 'bg-emerald-500/20 text-data-emerald-400 border border-emerald-500/30',
                    };
                    $riverStatusDot = match($riverStatus) {
                        'warning' => 'bg-orange-400',
                        'watch'   => 'bg-yellow-400',
                        default   => 'bg-emerald-400',
                    };
                    $riverStatusLabel = match($riverStatus) {
                        'warning' => __('Warning'),
                        'watch'   => __('Watch'),
                        default   => __('Normal'),
                    };
                    if ($isNoaaRiver) {
                        $riverStatusLabel = $riverStale ? __('Stale observation') : match($station['flood_category'] ?? 'unknown') {
                            'major' => __('Major flooding'),
                            'moderate' => __('Moderate flooding'),
                            'minor' => __('Minor flooding'),
                            'action' => ($station['level_kind'] ?? 'stage') === 'pool' ? __('Action level') : __('Action stage'),
                            'no_flooding' => __('Below flood stage'),
                            'below_action' => __('Below action level'),
                            default => __('Flood category unavailable'),
                        };
                        $riverCategory = $station['flood_category'] ?? 'unknown';
                        $riverStatusBadge = match(true) {
                            $riverStale, $riverCategory === 'unknown' => 'bg-ui-overlay/10 text-ui-muted',
                            in_array($riverCategory, ['minor', 'moderate', 'major']) => 'bg-orange-500/20 text-data-orange-400 border border-orange-500/30',
                            $riverCategory === 'action' => 'bg-yellow-500/20 text-data-yellow-400 border border-yellow-500/30',
                            default => 'bg-emerald-500/20 text-data-emerald-400 border border-emerald-500/30',
                        };
                        $riverStatusDot = $riverStale || $riverCategory === 'unknown' ? 'bg-gray-400' : (in_array($riverCategory, ['minor', 'moderate', 'major']) ? 'bg-orange-400' : ($riverCategory === 'action' ? 'bg-yellow-400' : 'bg-emerald-400'));
                    }
                    $riverChart = app(\App\Services\River\RiverChartData::class)->make($station, $isImperial, $nowMs);
                    $flowTrend = app(\App\Services\River\RiverChartData::class)->flowTrend($station, $nowMs);
                    $flowTrendIcon = match($flowTrend) { 'rising' => '↑', 'falling' => '↓', 'steady' => '→', default => '' };
                    $flowTrendClass = match($flowTrend) { 'rising' => 'text-data-orange-400', 'falling' => 'text-data-blue-400', default => 'text-ui-muted' };
                @endphp
                <div class="bg-emerald-900/20 rounded-2xl p-5 border border-emerald-800/30">
                    <div class="flex items-center justify-between mb-3">
                        <div>
                            <div class="text-xs text-data-emerald-400 uppercase tracking-wider font-medium">
                                {{ $station['river'] }}
                            </div>
                            <div class="font-semibold text-ui-fg mt-0.5">{{ $station['name'] }}</div>
                        </div>
                        <span class="text-2xl">🏞</span>
                    </div>
                    <div class="grid grid-cols-2 gap-4 items-start">
                        <div data-river-level-metric>
                            <div class="text-xs text-ui-muted mb-1">{{ match($station['level_kind'] ?? 'stage') { 'pool' => __('Pool elevation'), 'stage' => __('River stage'), default => __('Water level') } }}</div>
                            <div class="flex flex-wrap items-baseline gap-1">
                                <span class="text-3xl font-bold text-ui-fg">{{ $riverLevel !== null ? number_format($toUnit($riverLevel), $levelDecimals) : '--' }}</span>
                                <span class="text-ui-muted text-sm">{{ $unitLabel }}</span>
                            </div>
                            <div class="mt-2 text-sm {{ $riverTrendClass }} font-medium">
                                {{ $riverTrendIcon }}
                                {{ match($riverTrend) { 'rising' => __('Rising'), 'falling' => __('Falling'), 'unknown' => __('Trend unavailable'), default => __('Steady') } }}
                            </div>
                        </div>
                        @if($isNoaaRiver || ($station['flow_cms'] ?? null) !== null)
                            <div data-river-flow-metric class="text-right">
                                <div class="text-xs text-ui-muted mb-1">{{ __('Flow') }}</div>
                                <div class="flex flex-wrap justify-end items-baseline gap-1">
                                    <span class="text-3xl font-bold text-ui-fg">{{ ($station['flow_cms'] ?? null) !== null ? number_format($isImperial ? $station['flow_cms'] / 0.028316846592 : $station['flow_cms'], $isImperial ? 0 : 2) : '--' }}</span>
                                    <span class="text-ui-muted text-sm">{{ $isImperial ? 'cfs' : 'm³/s' }}</span>
                                </div>
                                <div data-river-flow-trend class="mt-2 text-sm {{ $flowTrendClass }} font-medium">{{ $flowTrendIcon }} {{ match($flowTrend) { 'rising' => __('Rising'), 'falling' => __('Falling'), 'steady' => __('Steady'), default => '-' } }}</div>
                            </div>
                        @endif
                    </div>
                    <div class="mt-2 flex items-center justify-between gap-2">
                        <span class="text-xs text-ui-subtle">{{ __('Level reference') }}: {{ __($station['datum'] ?? 'NAP') }}</span>
                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium {{ $riverStatusBadge }}">
                            <span class="w-1.5 h-1.5 rounded-full {{ $riverStatusDot }}"></span>
                            {{ $riverStatusLabel }}
                        </span>
                    </div>
                    @if(($station['water_temp_c'] ?? null) !== null)
                        <div class="mt-2 text-sm text-ui-secondary">
                            {{ __('Water temperature') }}: {{ number_format($toSstUnit($station['water_temp_c']), $sstDecimals) }} {{ $sstUnit }}
                        </div>
                    @endif
                    @if(!empty($riverChart['series']))
                        <section data-river-chart data-gauge-key="{{ $code }}" class="mt-4 pt-4 border-t border-ui-line/10 min-w-0" aria-label="{{ __('Level and flow chart') }} — {{ $station['name'] }}">
                            <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
                                <span class="text-sm font-medium text-ui-secondary">{{ __('Levels and flow') }}</span>
                                <label class="text-xs text-ui-muted flex items-center gap-2">
                                    {{ __('History') }}
                                    <select data-river-history-hours class="bg-ui-deep text-ui-fg border-ui-line/20 rounded-lg text-xs py-1 pl-2 pr-7">
                                        <option value="6">{{ __('6 hours') }}</option>
                                        <option value="12" selected>{{ __('12 hours') }}</option>
                                        <option value="24">{{ __('24 hours') }}</option>
                                        <option value="48">{{ __('48 hours') }}</option>
                                        <option value="168">{{ __('7 days') }}</option>
                                        <option value="720">{{ __('30 days') }}</option>
                                    </select>
                                </label>
                                @if($riverChart['hasForecast'])
                                    <label class="text-xs text-ui-muted flex items-center gap-2">
                                        {{ __('Forecast') }}
                                        <select data-river-forecast-hours class="bg-ui-deep text-ui-fg border-ui-line/20 rounded-lg text-xs py-1 pl-2 pr-7">
                                            <option value="0">{{ __('Off') }}</option>
                                            <option value="6">{{ __('6 hours') }}</option>
                                            <option value="12" selected>{{ __('12 hours') }}</option>
                                            <option value="24">{{ __('24 hours') }}</option>
                                            <option value="48">{{ __('48 hours') }}</option>
                                            <option value="all">{{ __('All available') }}</option>
                                        </select>
                                    </label>
                                @endif
                            </div>
                            <div data-river-chart-canvas class="min-w-0" style="min-height:280px" role="img" aria-label="{{ __('Level and flow chart') }} — {{ $station['name'] }}"></div>
                            <p data-river-chart-status role="status" class="text-xs text-ui-muted"></p>
                            <p class="text-xs text-ui-subtle">{{ __('Times shown in') }} {{ $stationTimezone ?? \App\Models\Setting::timezone() }} · {{ __('Level reference') }}: {{ __($riverChart['datum']) }}</p>
                            @if($riverChart['hasForecast'])
                                <p class="mt-1 text-xs text-ui-subtle">{{ __('Dashed lines show official forecasts.') }}
                                    @if($riverChart['forecastIssuedAt'])
                                        {{ __('Issued') }} {{ Carbon::parse($riverChart['forecastIssuedAt'])->timezone($stationTimezone ?? \App\Models\Setting::timezone())->format('M j, H:i T') }}.
                                    @endif
                                </p>
                            @elseif($isNoaaRiver)
                                <p class="mt-1 text-xs text-ui-subtle">{{ __('No current official forecast available.') }}</p>
                            @endif
                            <noscript><p class="text-xs text-ui-muted">{{ __('Enable JavaScript to view the chart.') }}</p></noscript>
                            <script type="application/json" class="river-chart-data">@json($riverChart)</script>
                        </section>
                    @else
                        <p class="mt-4 text-xs text-ui-muted">{{ __('No chart data available.') }}</p>
                    @endif
                    <div data-river-footer class="mt-3 space-y-2">
                        @if($isNoaaRiver && !empty($station['fetch_failed']))
                            <p class="text-xs text-data-orange-400">{{ __('Refresh failed; showing the last available observation, if any.') }}</p>
                        @endif
                        @if($isNoaaRiver)
                            <a href="{{ $station['source_url'] }}" target="_blank" rel="noopener" class="inline-block text-sm text-data-blue-400 underline">{{ __('View observations and official forecasts at NOAA') }} · {{ $station['station_code'] }}</a>
                        @endif
                        @if($riverUpdatedAt)
                            <div class="text-xs text-ui-subtle">{{ __('Updated') }} {{ $riverUpdatedAt }}</div>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>

@endif
