{{-- resources/views/orders/index.blade.php
     Lists the orders of the signed-in customer. --}}
@extends('layouts.app')

@props(['orders', 'currency' => 'NOK'])

@php
    $total = $orders->sum(fn ($order) => $order->amount);
    $title = __('orders.title', ['count' => count($orders)]);
@endphp
@section('title', $title)

@push('styles')
    <style>
        @media (min-width: 768px) {
            .orders { grid-template-columns: repeat({{ $columns ?? 2 }}, 1fr); }
        }
        .order--late { color: {{ $theme['danger'] }}; }
    </style>
@endpush

@section('content')
    <x-alert :type="$total > 0 ? 'info' : 'warning'" class="mb-4 {{ $compact ? 'p-2' : 'p-4' }}" dismissible>
        {!! $announcement !!} &mdash; questions? Write to support@example.com.
    </x-alert>

    <form method="POST" action="{{ route('orders.store') }}" @submit.prevent="save" x-data="{ open: false }">
        @csrf @method('PUT')
        <input type="search" name="q" value="{{ old('q', $query) }}" @disabled($orders->isEmpty()) @class(['input', 'input--error' => $errors->has('q')])>
        <button type="button" @click="open = ! open" wire:click="refresh">@lang('orders.filter')</button>
    </form>

    @forelse ($orders as $order)
        <article id="order-{{ $order->id }}" {{ $attributes->merge(['class' => 'order']) }}>
            <h2>{{ $loop->iteration }}. {{ Str::limit($order->title, 40) }}</h2>
            @if ($order->isLate() && ! $order->cancelled)
                <span class="order--late">{{ $order->due_at->diffForHumans() }}</span>
            @elseif ($order->paid)
                <span>@money($order->amount, $currency)</span>
            @else
                @include('orders.partials.pay', ['order' => $order])
            @endif
        </article>
    @empty
        <p>@lang('orders.none') (@@forelse renders this when the list is empty)</p>
    @endforelse

    @verbatim
        <template id="row"><li>{{ item.title }} @if (item.late) late @endif</li></template>
    @endverbatim
    <p>Vue reads @{{ total }} itself; the server printed <?= number_format($total, 2) ?>.</p>
@endsection

@push('scripts')
    <script>
        const orders = @json($orders->pluck('id'));
        const user = {{ Js::from(auth()->user()?->only('id', 'name')) }};
        if (orders.length < {{ $limit }}) { console.log("@lang('orders.few')", `${user.name}`); }
    </script>
@endpush
