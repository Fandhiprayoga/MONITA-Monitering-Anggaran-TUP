@extends('layouts.app')

@section('title', $title)

@section('content')
    <div class="card">
        <div class="card-header">
            <h5 class="mb-0">{{ $title }}</h5>
        </div>
        <div class="card-body">
            <div class="alert alert-{{ $type === 'warning' ? 'warning' : 'danger' }} mb-0" role="alert">
                {{ $message }}
            </div>
        </div>
    </div>
@endsection
