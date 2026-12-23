@extends('layouts.app')
@section('title', __('suppliers.transactions.title').' — '.$supplier->name)
@section('content')

    <div class="mb-6 flex justify-between items-center">
        <h1 class="text-2xl font-bold text-gray-800">{{ $supplier->name }} — {{ __('suppliers.transactions.title') }}</h1>
        <a href="{{ route('suppliers.show', $supplier) }}" class="bg-gray-600 hover:bg-gray-700 text-white px-4 py-2 rounded-lg">
            {{ __('suppliers.transactions.back') }}
        </a>
    </div>

    <div class="bg-white rounded-lg shadow p-6">
        @include('suppliers.partials.transactions-table')
    </div>

    <div class="mt-4">
        {{ $transactions->links() }}
    </div>

@endsection
