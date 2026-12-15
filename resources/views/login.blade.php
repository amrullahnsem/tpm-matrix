@extends('layouts.app')
@section('title', 'Sign In · Hume Cement TPM Competency')

@section('content')
<div style="max-width:420px; margin:40px auto 60px;">
  <div class="card" style="box-shadow:var(--shadow-lg); padding:0; overflow:hidden;">
    <div class="hero" style="border-radius:0; margin:0; box-shadow:none; padding:22px 26px 24px;">
      <h1 style="font-size:28px; margin:0 0 2px;">Sign In</h1>
      <p style="font-size:13px;">Hume Cement &middot; TPM Competency Matrix</p>
    </div>
    <div style="padding:24px 26px 26px;">
    @if ($error)
    <div class="alert error"><span>{{ $error }}</span></div>
    @endif

    <form method="post" action="{{ url('/login') }}" id="login-form" style="display:grid; gap:16px;">
      @csrf
      <input type="hidden" name="next" value="{{ $next ?: '/' }}">

      <label for="username" style="display:grid; gap:6px;">Username
        <input type="text" id="username" name="username" required autofocus autocomplete="username"
               placeholder="Your Hume Windows login" value="{{ old('username') }}"
               style="width:100%; padding:11px 12px; font-size:15px;">
      </label>

      <label for="password" style="display:grid; gap:6px;">Password
        <input type="password" id="password" name="password" required autocomplete="current-password"
               style="width:100%; padding:11px 12px; font-size:15px;">
      </label>

      <button type="submit" class="btn" style="width:100%; padding:12px; font-size:15px; margin-top:4px;">
        {{ icon('login', 16) }} Sign In
      </button>
    </form>
    </div>
  </div>
</div>
@endsection
