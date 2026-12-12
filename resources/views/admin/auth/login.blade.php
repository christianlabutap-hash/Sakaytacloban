{{--
    TOMECO sign-in form (GET /admin/login).

    Posts to admin.login; AdminAuthController checks the email/password against
    the database with Laravel's web guard and rate limits failures per IP. Only
    this admin page is public; everything else is behind admin.auth.
--}}
@extends('layouts.app')

@section('title', 'TOMECO sign in · SakayTacloban')
@section('body_class', 'admin-body admin-login')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/admin.css') }}">
@endpush

@section('content')
    <main class="login-shell">
        <div class="login-card">
            <a class="brand" href="{{ route('landing') }}">
                <span class="brand-mark" aria-hidden="true">S</span>
                <span class="brand-text">
                    <strong>SakayTacloban</strong>
                    <small>TOMECO dashboard</small>
                </span>
            </a>

            <h1>Authorized personnel sign in</h1>
            <p>
                Route, schedule, restriction and reroute maintenance is restricted to TOMECO
                personnel and system administrators. Commuters do not need an account.
            </p>

            @if (session('status'))
                <div class="alert alert-success" role="status">{{ session('status') }}</div>
            @endif

            @if ($errors->any())
                <div class="alert alert-error" role="alert">
                    <ul>
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <form method="POST" action="{{ route('admin.login.attempt') }}">
                @csrf
                <div class="field">
                    <label for="email">Work email</label>
                    <input type="email" id="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username">
                </div>

                <div class="field">
                    <label for="password">Password</label>
                    <input type="password" id="password" name="password" required autocomplete="current-password">
                </div>

                <button type="submit" class="btn btn-primary btn-block">Sign in</button>
            </form>

            <p class="login-hint">
                Administrative accounts and roles live in the database. Run
                <code>php artisan db:seed --class=AdminUserSeeder</code> to create the starter
                accounts, then change their passwords before real use.
            </p>

            <a class="login-back" href="{{ route('landing') }}">
                <svg class="icon icon--small" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true">
                    <path d="M19 12H5m0 0 6-6m-6 6 6 6" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
                Back to the commuter site
            </a>
        </div>
    </main>
@endsection
