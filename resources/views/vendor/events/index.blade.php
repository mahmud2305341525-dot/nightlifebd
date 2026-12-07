@component('layouts.vendor')
    @slot('header')
        <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ __('Event Pop-Up Booths') }}</h1>
        <p class="text-xs text-slate-500 dark:text-slate-400">{{ __('Apply for Dhaka night-market & festival booths, settle approved fees, and print your QR Vendor Stall Pass.') }}</p>
    @endslot

    <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-6">
        <section class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl shadow-sm p-5 space-y-4">
            <h2 class="font-bold text-sm text-slate-900 dark:text-slate-100">{{ __('Events Accepting Vendor Booths') }}</h2>
            <div class="divide-y divide-slate-100 dark:divide-slate-800">
                @forelse ($events as $event)
                    @php
                        $existing = $myBooths->get($event->id);
                        $slotsLeft = max(0, (int) $event->vendor_booth_slots - (int) $event->taken_booths_count);
                    @endphp
                    <div class="py-4 flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <div class="font-bold text-slate-900 dark:text-slate-100">{{ $event->title }}</div>
                            <div class="text-xs text-slate-500 dark:text-slate-400">
                                📍 {{ $event->area }} · {{ $event->starts_at->format('d M Y, h:i A') }} · {{ __('Fee') }}: ৳{{ number_format($event->vendor_booth_fee_bdt) }} · {{ $slotsLeft }} / {{ $event->vendor_booth_slots }} {{ __('slots left') }}
                            </div>
                        </div>

                        <div class="text-xs">
                            @if ($existing)
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="px-2.5 py-1 rounded-full font-bold bg-slate-100 dark:bg-slate-800 text-slate-800 dark:text-slate-200">
                                        {{ __(ucfirst($existing->status)) }} · {{ $existing->pass_code }}
                                    </span>
                                    @if ($existing->status === 'approved')
                                        @php
                                            $boothPaymentEnabled = (int) $existing->fee_bdt <= 0
                                                || (! app()->isProduction() && config('nightlife.demo_enabled') && config('nightlife.payments_driver', 'none') === 'mock');
                                        @endphp
                                        @if ((int) $existing->fee_bdt <= 0)
                                            <form method="POST" action="{{ route('vendor.booths.pay', $existing) }}">
                                                @csrf
                                                <button type="submit" class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-500 text-white font-bold">
                                                    {{ __('Confirm Free Booth') }}
                                                </button>
                                            </form>
                                        @elseif ($existing->payment_status === 'pending')
                                            <span class="px-3 py-1.5 rounded-lg bg-amber-100 dark:bg-amber-950/60 text-amber-800 dark:text-amber-300 font-semibold">
                                                {{ __('Awaiting Gateway Confirmation (:ref)', ['ref' => $existing->payment_reference]) }}
                                            </span>
                                        @elseif ($boothPaymentEnabled)
                                            <form method="POST" action="{{ route('vendor.booths.pay', $existing) }}">
                                                @csrf
                                                <button type="submit" class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-500 text-white font-bold">
                                                    {{ __('Pay Booth Fee (৳:fee)', ['fee' => number_format($existing->fee_bdt)]) }}
                                                </button>
                                            </form>
                                        @else
                                            <span class="px-3 py-1.5 rounded-lg bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300 font-semibold" title="{{ __('Paid vendor booth settlement is disabled until a live payment provider is configured.') }}">
                                                {{ __('Paid Checkout Disabled (৳:fee)', ['fee' => number_format($existing->fee_bdt)]) }}
                                            </span>
                                        @endif
                                    @endif
                                    @if (in_array($existing->status, ['approved', 'paid'], true))
                                        <a href="{{ route('vendor.booths.pass', $existing) }}" class="px-3 py-1.5 rounded-lg border border-indigo-300 dark:border-indigo-700 text-indigo-700 dark:text-indigo-300 font-semibold">
                                            {{ __('QR Stall Pass') }}
                                        </a>
                                    @endif
                                </div>
                            @elseif ($slotsLeft > 0)
                                <form method="POST" action="{{ route('vendor.events.apply', $event) }}" class="flex items-center gap-2">
                                    @csrf
                                    <input type="text" name="booth_label" value="{{ $profile->stall_name }}" placeholder="{{ __('Booth sign') }}" class="rounded-lg border-slate-300 dark:border-slate-700 dark:bg-slate-800 text-xs w-40">
                                    <button type="submit" class="px-3.5 py-1.5 rounded-lg bg-amber-600 hover:bg-amber-500 text-white font-bold">
                                        {{ __('Apply for Booth') }}
                                    </button>
                                </form>
                            @else
                                <span class="text-slate-400 font-semibold">{{ __('Slots Full') }}</span>
                            @endif
                        </div>
                    </div>
                @empty
                    <p class="py-4 text-xs text-slate-500 dark:text-slate-400">{{ __('No upcoming events currently have open vendor booth slots.') }}</p>
                @endforelse
            </div>
        </section>
    </div>
@endcomponent
