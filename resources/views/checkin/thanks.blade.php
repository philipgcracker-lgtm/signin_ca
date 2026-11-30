@extends('checkin.layout')

@section('title', "You're checked in")

@section('content')
<div class="card">
  <h1>You're checked in</h1>
  <p class="sub">{{ $event->shortAddress() }}</p>
  @if (session('texting'))
    <p>Thanks for stopping by. A text with the listing link is on its way. You can also use the button below.</p>
  @else
    <p>Thanks for stopping by. Use the button below for the listing details.</p>
  @endif
  <p class="sub" style="margin-top:14px;font-size:.9rem">Want your details removed? See <a href="{{ route('privacy', ['e' => $event->slug]) }}" target="_blank" rel="noopener" style="color:inherit">how to delete your data</a> (section &ldquo;Your choices and rights&rdquo;).</p>
  <a class="btn-link" href="{{ $event->listing_url }}">View the listing</a>
</div>
@endsection
