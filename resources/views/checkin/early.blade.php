@extends('checkin.layout')

@section('title', 'Check-in opens soon')

@section('content')
<div class="card">
  <h1>Check-in opens at {{ $opensAt->format('g:i A') }}</h1>
  <p class="sub">{{ $event->shortAddress() }}</p>
  <p>This open house runs {{ $event->displayStart()->format('D, M j') }}, {{ $event->displayStart()->format('g:i') }}&ndash;{{ $event->displayEnd()->format('g:i A') }}. Scan the code again when you arrive.</p>
  <a class="btn-link" href="{{ $event->listing_url }}">View the listing</a>
</div>
@endsection
