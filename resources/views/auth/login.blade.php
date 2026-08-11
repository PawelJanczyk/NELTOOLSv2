@extends('layouts.app')
@section('title', 'Logowanie')
@section('content')
<div class="login-wrap">
    <div class="brand" style="font-size:26px;text-align:center;margin-bottom:8px">NEL<span style="color:var(--accent)">TOOLS</span></div>
    <p class="sub" style="text-align:center">Panel synchronizacji Songmics → Shopify</p>
    <div class="panel">
        <form method="POST" action="{{ route('login.attempt') }}">
            @csrf
            <div class="field">
                <label>E-mail</label>
                <input type="email" name="email" value="{{ old('email') }}" autofocus required>
            </div>
            <div class="field">
                <label>Hasło</label>
                <input type="password" name="password" required>
            </div>
            <button type="submit" class="btn" style="width:100%;justify-content:center">Zaloguj</button>
        </form>
    </div>
</div>
@endsection
