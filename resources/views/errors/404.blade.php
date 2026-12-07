{{--
    Public 404 page.

    Shown when a route code or URL does not exist. It reuses the public shell,
    header and footer so a wrong link still lands on something recognisable and
    offers the two things a lost commuter needs: the route list and the planner.
--}}
@extends('layouts.app')

@section('title', 'Page not found – SakayTacloban')
@section('description', 'That page or route code does not exist. Browse the published Tacloban routes or plan a journey instead.')

@section('body_class', 'landing error-page')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/landing.css') }}">
@endpush

@section('content')
    <header class="site-header" id="top">
        <div class="site-header__inner">
            <a class="brand" href="{{ route('landing') }}">
                <span class="brand-mark" aria-hidden="true">S</span>
                <span class="brand-text">
                    <strong>SakayTacloban</strong>
                    <small>Commute with Clarity.</small>
                </span>
            </a>

            <nav class="site-nav" aria-label="Main navigation">
                <a href="{{ route('landing') }}">Home</a>
                <a href="{{ route('routes.index') }}">Routes</a>
                <a href="{{ route('planner') }}">Journey planner</a>
                <a class="btn btn-accent btn-small" href="{{ route('planner') }}">Find My Route</a>
            </nav>
        </div>
    </header>

    <main>
        <section class="error-hero">
            <div class="container error-hero__content">
                <div class="error-hero__copy">
                    <p class="eyebrow">404 · Not found</p>
                    <h1>This stop isn't on any route.</h1>
                    <p class="error-hero__lead">
                        The page you followed, or the route code in the address, doesn't exist in this build.
                        Check the code, or start again from the route directory or the journey planner.
                    </p>
                    <div class="error-hero__actions">
                        <a class="btn btn-accent" href="{{ route('planner') }}">Plan a journey</a>
                        <a class="btn btn-outline" href="{{ route('routes.index') }}">Browse routes</a>
                    </div>
                </div>
                <p class="error-hero__code" aria-hidden="true">404</p>
            </div>
        </section>
    </main>

    <footer class="site-footer">
        <div class="container">
            <div class="site-footer__inner">
                <div>
                    <strong>SakayTacloban</strong>
                    <p>Commute with Clarity.</p>
                </div>
                <nav aria-label="Footer navigation">
                    <a href="{{ route('landing') }}">Home</a>
                    <a href="{{ route('routes.index') }}">Routes</a>
                    <a href="{{ route('planner') }}">Journey planner</a>
                </nav>
            </div>
            <p class="site-footer__note">
                Transportation information must be verified with TOMECO, LTFRB Regional Office VIII,
                the Tacloban City government and authorized operators. This build uses sample data.
            </p>
        </div>
    </footer>
@endsection
