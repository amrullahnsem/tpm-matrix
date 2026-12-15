@extends('layouts.app')
@section('title', 'No access · Hume Cement TPM Competency')

@section('content')
<div class="card" style="max-width:520px; margin:40px auto; text-align:center;">
  <h2 style="margin-top:0;">{{ icon('lock', 20) }} You do not have access to this page</h2>
  <p class="hint">Your sign-in works, but this page is for another role. Ask the administrator if you need it.</p>
  <a class="btn" href="{{ url('/tasks') }}">Back to My Tasks</a>
</div>
@endsection
