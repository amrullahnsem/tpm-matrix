<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#14181d">
  <meta name="csrf-token" content="{{ csrf_token() }}">
  <title>@yield('title', 'Hume Cement · TPM Competency Matrix')</title>
  <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Cdefs%3E%3ClinearGradient id='g' x1='0' y1='0' x2='1' y2='1'%3E%3Cstop offset='0' stop-color='%23ff8a2a'/%3E%3Cstop offset='1' stop-color='%23d9480f'/%3E%3C/linearGradient%3E%3C/defs%3E%3Crect width='32' height='32' rx='7' fill='url(%23g)'/%3E%3Cpath d='M8 24V11h4v13M14 24V8h4v16M20 24v-9h4v9' fill='%23fff'/%3E%3C/svg%3E">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Barlow:wght@400;500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="{{ asset('css/tpm.css') }}?v={{ filemtime(public_path('css/tpm.css')) }}">
  @stack('head')
</head>
@php
  $user = tpm_user();
  $role = tpm_role();
  $path = '/'.ltrim(\Illuminate\Support\Str::after('/'.request()->path(), '/'.\App\Providers\AppServiceProvider::basePath()), '/');
  $at = fn (string ...$prefixes) => collect($prefixes)->contains(fn ($p) => $path === $p || str_starts_with($path, $p.'/'));
  $inSystem = $at('/admin/system', '/admin/ldap', '/deployment') || (($section ?? '') === 'system');
  $pending = $pending ?? 0;
@endphp
<body class="{{ $role ? '' : 'bare' }}">
@if ($role)
<aside class="side" id="side" aria-label="Main menu">
  @include('layouts.brand')

  <div class="group">My work</div>
  <a class="nav {{ $at('/tasks', '/training') ? 'active' : '' }}" href="{{ url('/tasks') }}">{{ icon('check') }} My Tasks @if ($pending)<span class="badge" title="{{ $pending }} waiting for you">{{ $pending }}</span>@endif</a>
  @if ($role === 'viewer' || ! empty($user['employee_id']))
  <a class="nav {{ $at('/my-skills') ? 'active' : '' }}" href="{{ url('/my-skills') }}">{{ icon('target') }} My Skills</a>
  <a class="nav {{ $role === 'viewer' && $at('/employee') ? 'active' : '' }}" href="{{ url('/me') }}">{{ icon('user') }} My Profile</a>
  @endif
  <a class="nav {{ $at('/opl') ? 'active' : '' }}" href="{{ url('/opl') }}">{{ icon('book') }} OPL Library</a>

  @if ($role !== 'viewer')
  <div class="group">My team</div>
  <a class="nav {{ $path === '/' || $at('/employee', '/assess') ? 'active' : '' }}" href="{{ url('/') }}">{{ icon('users') }} Personnel</a>
  <a class="nav {{ $at('/skills') ? 'active' : '' }}" href="{{ url('/skills') }}">{{ icon('clipboard') }} Assign Skills</a>
  <a class="nav {{ $at('/exercises') ? 'active' : '' }}" href="{{ url('/exercises') }}">{{ icon('graduation') }} Training</a>
  <a class="nav {{ $at('/reports') ? 'active' : '' }}" href="{{ url('/reports') }}">{{ icon('report') }} Reports</a>
  @endif

  @if ($role === 'admin')
  <div class="group">Admin</div>
  <a class="nav {{ $at('/admin') && ! $inSystem ? 'active' : '' }}" href="{{ url('/admin') }}">{{ icon('factory') }} Plant Setup</a>
  <a class="nav {{ $inSystem ? 'active' : '' }}" href="{{ url('/admin/system') }}">{{ icon('settings') }} IT / System</a>
  @endif

  @php $name = ($user['display_name'] ?? '') ?: ($user['username'] ?? '?'); @endphp
  <div class="me">
    <span class="avatar">{{ mb_substr($name, 0, 1) }}</span>
    <span class="who"><b title="{{ $name }}">{{ $name }}</b><small>{{ ucfirst($role) }}</small></span>
    <a href="{{ url('/logout') }}" title="Sign out" aria-label="Sign out">{{ icon('logout', 17) }}</a>
  </div>
</aside>
<div class="scrim" onclick="document.body.classList.remove('menu-open')"></div>
@endif

<div class="page">
  <header class="topbar">
    @if ($role)
    <button class="navtoggle" type="button" aria-label="Open menu" onclick="document.body.classList.toggle('menu-open')">
      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
    </button>
    @endif
    @include('layouts.brand')
  </header>

  <main>
    @yield('hero')
    @yield('content')
  </main>

  <footer class="sitefoot">
    <div class="inner">
      <span><b>Hume Cement Sdn Bhd</b> &middot; A member of the Hong Leong Group</span>
      <span>EFLOW &middot; TPM Competency Matrix</span>
    </div>
  </footer>
</div>
@stack('scripts')
</body>
</html>
