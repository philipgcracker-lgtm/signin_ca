<?php

namespace App\Http\Controllers;

use App\Http\Requests\CheckinRequest;
use App\Jobs\SendQueuedMessage;
use App\Models\Agent;
use App\Models\Consent;
use App\Models\ConsentText;
use App\Models\Event;
use App\Models\Message;
use App\Models\ShortLink;
use App\Models\SmsSuppression;
use App\Models\Visitor;
use App\Services\CheckinMessage;
use App\Services\PhoneNumber;
use App\Sms\SmsProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Public visitor check-in. No authentication; protected by rate limits, a
 * honeypot field and the one-SMS-per-phone-per-event rule.
 */
class CheckinController extends Controller
{
    /** Recorded check-ins per event per hour (per-IP limit is the 'checkin' throttle). */
    private const EVENT_LIMIT_PER_HOUR = 150;

    /** Check-in texts one phone number may receive across all events in 24 hours. */
    private const PHONE_SMS_LIMIT_PER_DAY = 3;

    /** Prefix of Message.error for a text skipped by the per-phone limit. */
    public const RATE_LIMITED = 'rate_limited';

    /** After the event: tell the visitor where they are going before they leave ScanIn. */
    private function leaving(Event $event): Response
    {
        return response()->view('checkin.leaving', [
            'event' => $event,
            'host' => parse_url($event->listing_url, PHP_URL_HOST),
        ]);
    }

    /** Scanned before the check-in window opens: say when, instead of texting "thanks for visiting" a day early. */
    private function early(Event $event): Response
    {
        return response()->view('checkin.early', [
            'event' => $event,
            'opensAt' => $event->checkinOpensAt()->setTimezone(Event::DISPLAY_TIMEZONE),
        ]);
    }

    /** A deleted agent leaves their event behind; the QR on a yard sign must 404, not 500. */
    private function unavailable(Event $event): bool
    {
        return $event->isCancelled() || $event->isSuspended() || $event->agent === null;
    }

    public function show(Event $event): View|Response
    {
        abort_if($this->unavailable($event), 404);

        if ($event->checkinClosed()) {
            return $this->leaving($event);
        }

        if ($event->checkinNotOpenYet()) {
            return $this->early($event);
        }

        $consent = ConsentText::current();

        // Never show a form without versioned consent wording to record against.
        abort_if($consent === null, 503, 'Check-in is not available right now.');

        $event->loadMissing('agent');

        $marketing = ConsentText::marketing();

        return view('checkin.show', [
            'event' => $event,
            'agent' => $event->agent,
            'consent' => $consent,
            'consentBody' => $consent->renderFor($event->agent),
            'marketing' => $marketing,
            'marketingBody' => $marketing?->renderFor($event->agent),
        ]);
    }

    public function store(CheckinRequest $request, Event $event, SmsProvider $provider): RedirectResponse|Response
    {
        abort_if($this->unavailable($event), 404);

        if ($event->checkinClosed()) {
            return $this->leaving($event);
        }

        if ($event->checkinNotOpenYet()) {
            return $this->early($event);
        }

        // Per-event cap, keyed on the resolved event id (not the URL slug, which has
        // case/whitespace variants that all reach the same event). Only checked here;
        // it is counted below once a visitor is actually recorded, so honeypot hits,
        // invalid input and duplicate phones do not use it up.
        $eventKey = 'checkin-event:'.$event->id;
        abort_if(RateLimiter::tooManyAttempts($eventKey, self::EVENT_LIMIT_PER_HOUR), 429);

        $thanks = redirect()->route('checkin.thanks', $event);

        // Honeypot: real visitors never see or fill this field. Look successful, store nothing.
        if (filled($request->input('website'))) {
            return $thanks;
        }

        $data = $request->validated();
        $phone = PhoneNumber::toE164($data['phone']);

        $consentText = ConsentText::query()->findOrFail($data['consent_text_id']);
        $marketingText = filled($data['marketing_consent_text_id'] ?? null)
            ? ConsentText::query()->find($data['marketing_consent_text_id'])
            : null;
        $agent = $event->agent;
        $ip = $request->ip() ? @inet_pton($request->ip()) : false;
        $userAgent = Str::limit((string) $request->userAgent(), 255, '');

        // The schema has no unique (event_id, phone) index, so serialize the
        // "already checked in?" check and the insert per event+phone. Without
        // this, two simultaneous requests can both pass the check and send two texts.
        try {
            $message = Cache::lock("checkin:{$event->id}:{$phone}", 10)->block(2, function () use ($data, $phone, $event, $agent, $consentText, $marketingText, $ip, $userAgent, $provider) {
                // Same phone, same event: no second visitor and no second text.
                $already = Visitor::query()
                    ->where('event_id', $event->id)
                    ->where('phone_e164', $phone)
                    ->exists();

                return $already ? null : $this->record($data, $phone, $event, $agent, $consentText, $marketingText, $ip, $userAgent, $provider);
            });
        } catch (LockTimeoutException) {
            // Another request for this same number is saving right now; it will record the visitor.
            return $thanks;
        }

        if ($message === null) {
            return $thanks;
        }

        RateLimiter::hit($eventKey, 3600);

        // Only a text that is really going out lets the thanks page say one is coming.
        // A guest who left the box unticked, a number that opted out and a number over
        // the daily limit are all recorded as visitors but get no text.
        if ($message instanceof Message && $message->status === 'queued') {
            // Runs in this request, after the response is sent: the visitor does not wait for Twilio.
            SendQueuedMessage::dispatchAfterResponse($message->id);

            return $thanks->with('texting', true);
        }

        return $thanks;
    }

    /**
     * Writes visitor, consent, short link and the queued message atomically.
     */
    private function record(array $data, string $phone, Event $event, Agent $agent, ConsentText $consentText, ?ConsentText $marketingText, string|false $ip, string $userAgent, SmsProvider $provider): Message|true
    {
        // Serialize the per-phone text count and insert across ALL events for this number
        // (the caller's lock is per event+phone). The transaction commits before the lock
        // is released, so the next request sees this message. A timeout surfaces as
        // LockTimeoutException, handled by the caller.
        return Cache::lock('checkin-phone:'.$phone, 10)->block(2, fn () => DB::transaction(function () use ($data, $phone, $event, $agent, $consentText, $marketingText, $ip, $userAgent, $provider) {
            $visitor = Visitor::create([
                'event_id' => $event->id,
                'full_name' => trim($data['full_name']),
                'phone_e164' => $phone,
                'email' => $data['email'] ?? null,
                'working_with_agent' => isset($data['working_with_agent']) ? (bool) $data['working_with_agent'] : null,
                'buying_timeline' => $data['buying_timeline'] ?? null,
                'pre_approved' => isset($data['pre_approved']) ? (bool) $data['pre_approved'] : null,
                'ip_address' => $ip === false ? null : $ip,
                'user_agent' => $userAgent,
            ]);

            // The decision is recorded either way: a "no" is also a record.
            $consented = (bool) ($data['consent'] ?? false);

            Consent::create([
                'visitor_id' => $visitor->id,
                'agent_id' => $agent->id,
                'consent_text_id' => $consentText->id,
                'channel' => 'sms',
                'purpose' => 'checkin',
                'granted' => $consented,
                'ip_address' => $ip === false ? null : $ip,
                'user_agent' => $userAgent,
            ]);

            // The separate, optional "keep me posted" box: one record per channel it covers.
            if ($marketingText !== null && ($data['marketing'] ?? false)) {
                foreach (array_filter(['sms', filled($data['email'] ?? null) ? 'email' : null]) as $channel) {
                    Consent::create([
                        'visitor_id' => $visitor->id,
                        'agent_id' => $agent->id,
                        'consent_text_id' => $marketingText->id,
                        'channel' => $channel,
                        'purpose' => 'marketing',
                        'granted' => true,
                        'ip_address' => $ip === false ? null : $ip,
                        'user_agent' => $userAgent,
                    ]);
                }
            }

            // No tick, no text, and no link to track.
            if (! $consented) {
                return true;
            }

            $link = ShortLink::createFor($event->listing_url, $event->id, $visitor->id);

            // Per-phone cap across all events. The visitor and consent are still recorded;
            // only the text is skipped and logged as failed (rate_limited).
            $recentTexts = Message::query()
                ->where('direction', 'out')
                ->where('kind', 'checkin')
                ->where('to_addr', $phone)
                ->where('created_at', '>=', now()->subDay())
                ->where(fn ($q) => $q->whereNull('error')->orWhere('error', 'not like', self::RATE_LIMITED.'%'))
                ->count();
            $limited = $recentTexts >= self::PHONE_SMS_LIMIT_PER_DAY;
            $suppressed = SmsSuppression::blocks($phone);

            return Message::create([
                'visitor_id' => $visitor->id,
                'event_id' => $event->id,
                'direction' => 'out',
                'channel' => 'sms',
                'kind' => 'checkin',
                'to_addr' => $phone,
                'from_addr' => $provider->from(),
                'body' => CheckinMessage::build($event, $agent, $link->url()),
                'provider' => $provider->name(),
                'status' => $limited || $suppressed ? 'failed' : 'queued',
                'error' => $suppressed
                    ? 'Suppressed: visitor opted out.'
                    : ($limited ? self::RATE_LIMITED.': more than '.self::PHONE_SMS_LIMIT_PER_DAY.' check-in texts to this number in 24 hours.' : null),
            ]);
        }));
    }

    public function thanks(Event $event): View
    {
        abort_if($this->unavailable($event), 404);

        return view('checkin.thanks', ['event' => $event]);
    }
}
