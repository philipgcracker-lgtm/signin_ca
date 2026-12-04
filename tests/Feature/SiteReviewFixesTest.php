<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\Consent;
use App\Models\ConsentText;
use App\Models\Event;
use App\Models\Message;
use App\Models\SmsSuppression;
use App\Models\Visitor;
use App\Services\MessageSender;
use App\Services\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Changes from the 2026-11-29 site review: sender identity from the agent profile,
 * two optional consent boxes, a grace window around the event, Canadian numbers only,
 * and a DELETE that survives as a do-not-text entry.
 */
class SiteReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private Agent $agent;

    private Event $event;

    private ConsentText $consent;

    private ConsentText $marketing;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = Agent::factory()->create([
            'full_name' => 'Dee Agent',
            'brokerage_name' => 'Niagara Realty',
            'brokerage_address' => '12 Main St, Welland, ON L3C 1A1',
            'phone' => '(905) 555-0142',
        ]);
        $this->consent = ConsentText::factory()->create([
            'version' => 'v-test',
            'body' => 'Text me. From {agent_name}, {brokerage}, {agent_address}, {agent_phone}.',
        ]);
        $this->marketing = ConsentText::factory()->create([
            'version' => 'marketing-test',
            'body' => 'Keep me posted, says {agent_name}, {brokerage}.',
        ]);
        $this->event = Event::factory()->create([
            'agent_id' => $this->agent->id,
            'slug' => 'main-st',
            'event_start' => now()->subHour(),
            'event_end' => now()->addHour(),
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'full_name' => 'Pat Visitor',
            'phone' => '(613) 555-0123',
            'consent' => '1',
            'consent_text_id' => $this->consent->id,
        ], $overrides);
    }

    // ---- 1. The agent is the sender -------------------------------------------------

    public function test_the_consent_wording_names_the_agent_with_address_and_phone(): void
    {
        $this->get('/e/main-st')->assertOk()
            ->assertSee('From Dee Agent, Niagara Realty, 12 Main St, Welland, ON L3C 1A1, (905) 555-0142.');
    }

    public function test_missing_sender_details_drop_out_of_the_wording_without_stray_commas(): void
    {
        $this->agent->update(['brokerage_address' => null, 'phone' => null]);

        $this->get('/e/main-st')->assertOk()->assertSee('From Dee Agent, Niagara Realty.');
    }

    public function test_the_text_is_signed_with_name_brokerage_and_phone(): void
    {
        $this->post('/e/main-st/checkin', $this->payload());

        $this->assertStringEndsWith('-Dee Agent, Niagara Realty, (905) 555-0142', Message::sole()->body);
    }

    public function test_an_agent_without_sender_details_cannot_create_an_open_house(): void
    {
        $bare = Agent::factory()->create(['brokerage_name' => null, 'brokerage_address' => null, 'phone' => null]);
        $this->assertFalse($bare->hasSenderProfile());

        $this->actingAs($bare)->get('/events/create')->assertRedirect(route('profile.edit'));
        $this->actingAs($bare)->post('/events', [
            'address_street' => '12 Maple Street', 'city' => 'Welland', 'postal_code' => 'l3c3j1',
            'event_date' => now('America/Toronto')->addDays(3)->format('Y-m-d'), 'start_time' => '14:00', 'end_time' => '16:00',
            'listing_url' => 'https://derekbreton.ca/listing/1',
        ])->assertRedirect(route('profile.edit'));
        $this->assertSame(0, Event::query()->where('agent_id', $bare->id)->count());
        $this->actingAs($bare)->get('/profile')->assertOk();

        $this->actingAs($this->agent)->get('/events/create')->assertOk();
    }

    public function test_the_profile_saves_the_sender_details_and_requires_them(): void
    {
        $this->actingAs($this->agent)
            ->patch('/profile', ['full_name' => 'Dee Agent', 'email' => $this->agent->email, 'brokerage_name' => '', 'brokerage_address' => '', 'phone' => ''])
            ->assertSessionHasErrors(['brokerage_name', 'brokerage_address', 'phone']);

        $this->actingAs($this->agent)
            ->patch('/profile', ['full_name' => 'Dee Agent', 'email' => $this->agent->email, 'brokerage_name' => 'New Realty', 'brokerage_address' => '9 Elm St, Niagara Falls, ON', 'phone' => '905 555 0199'])
            ->assertSessionHasNoErrors();

        $this->assertSame('9 Elm St, Niagara Falls, ON', $this->agent->fresh()->brokerage_address);
    }

    // ---- 2. Two optional boxes ------------------------------------------------------

    public function test_the_form_has_two_unticked_boxes_and_no_longer_says_only(): void
    {
        $this->get('/e/main-st')->assertOk()
            ->assertSee('name="consent"', false)
            ->assertSee('name="marketing"', false)
            ->assertSee('Keep me posted, says Dee Agent, Niagara Realty.')
            ->assertDontSee('only to send you this listing')
            ->assertDontSee('value="1" checked', false)
            ->assertDontSee('name="consent" value="1" required', false);
    }

    public function test_without_published_marketing_wording_the_second_box_is_omitted(): void
    {
        $this->marketing->update(['effective_from' => now()->addDay()]);

        $this->get('/e/main-st')->assertOk()->assertDontSee('name="marketing"', false);
    }

    public function test_the_second_box_records_marketing_consent_per_channel(): void
    {
        $this->post('/e/main-st/checkin', $this->payload([
            'marketing' => '1',
            'marketing_consent_text_id' => $this->marketing->id,
            'email' => 'pat@example.com',
        ]))->assertRedirect();

        $marketing = Consent::query()->where('purpose', 'marketing')->get();
        $this->assertEqualsCanonicalizing(['sms', 'email'], $marketing->pluck('channel')->all());
        $this->assertTrue($marketing->every(fn (Consent $c) => $c->granted && $c->consent_text_id === $this->marketing->id));
        $this->assertTrue(Consent::query()->where('purpose', 'checkin')->sole()->granted);
    }

    public function test_the_second_box_unticked_records_no_marketing_consent(): void
    {
        $this->post('/e/main-st/checkin', $this->payload(['marketing_consent_text_id' => $this->marketing->id]));

        $this->assertSame(0, Consent::query()->where('purpose', 'marketing')->count());
    }

    public function test_a_marketing_text_cannot_be_posted_as_the_listing_wording(): void
    {
        $this->post('/e/main-st/checkin', $this->payload(['consent_text_id' => $this->marketing->id]))
            ->assertSessionHasErrors('consent_text_id');

        $this->assertSame(0, Visitor::count());
        $this->assertSame($this->consent->id, ConsentText::current()->id);
    }

    // ---- 4. Stragglers --------------------------------------------------------------

    public function test_check_in_stays_open_for_30_minutes_after_the_end(): void
    {
        $this->event->update(['event_start' => now()->subHours(3), 'event_end' => now()->subMinutes(20)]);

        $this->get('/e/main-st')->assertOk()->assertSee('name="full_name"', false);
        $this->post('/e/main-st/checkin', $this->payload())->assertRedirect(route('checkin.thanks', $this->event));
        $this->assertSame(1, Visitor::count());
    }

    public function test_check_in_closes_30_minutes_after_the_end(): void
    {
        $this->event->update(['event_start' => now()->subHours(3), 'event_end' => now()->subMinutes(31)]);

        $this->get('/e/main-st')->assertOk()->assertSee('You are leaving ScanIn');
        $this->post('/e/main-st/checkin', $this->payload())->assertOk()->assertSee('You are leaving ScanIn');
        $this->assertSame(0, Visitor::count());
    }

    public function test_an_early_scan_gets_a_friendly_page_not_a_text(): void
    {
        $this->event->update(['event_start' => now()->addHours(5), 'event_end' => now()->addHours(7)]);

        $this->get('/e/main-st')->assertOk()->assertSee('Check-in opens at')->assertDontSee('name="full_name"', false);
        $this->post('/e/main-st/checkin', $this->payload())->assertOk()->assertSee('Check-in opens at');
        $this->assertSame(0, Visitor::count());
        $this->assertSame(0, Message::count());
    }

    public function test_check_in_opens_30_minutes_before_the_start(): void
    {
        $this->event->update(['event_start' => now()->addMinutes(20), 'event_end' => now()->addHours(2)]);

        $this->post('/e/main-st/checkin', $this->payload())->assertRedirect(route('checkin.thanks', $this->event));
        $this->assertSame(1, Visitor::count());
    }

    // ---- 5. Canadian numbers only ---------------------------------------------------

    public function test_only_canadian_area_codes_are_accepted(): void
    {
        foreach (['(613) 555-0123', '416-555-0150', '905 555 0100', '942 555 0100', '+1 289 555 0100'] as $ok) {
            $this->assertTrue(PhoneNumber::isCanadianMobileCandidate(PhoneNumber::toE164($ok)), $ok);
        }

        // Caribbean (876, 242), US (212), premium (900, 976), service exchange (411).
        foreach (['876 555 0123', '242-555-0188', '212 555 0123', '900 555 0123', '976 555 0123', '613 411 2222'] as $bad) {
            $this->assertFalse(PhoneNumber::isCanadianMobileCandidate(PhoneNumber::toE164($bad)), $bad);
        }
    }

    public function test_the_form_turns_away_non_canadian_numbers_with_a_clear_message(): void
    {
        $this->post('/e/main-st/checkin', $this->payload(['phone' => '876 555 0123']))
            ->assertSessionHasErrors(['phone' => 'Enter a Canadian mobile number, for example 613 555 0123.']);

        $this->assertSame(0, Visitor::count());
        $this->assertSame(0, Message::count());
    }

    public function test_manual_entry_will_not_text_a_non_canadian_number_but_can_still_record_it(): void
    {
        ConsentText::factory()->create(['version' => 'paper-test']);

        foreach (['876 555 0123', '212 555 0123', '900 555 0123', '613 411 2222'] as $bad) {
            $this->actingAs($this->agent)->post("/events/{$this->event->id}/visitors", ['full_name' => 'Pat Paper', 'phone' => $bad, 'sms_ok' => '1'])
                ->assertSessionHasErrors('phone');
        }

        $this->assertSame(0, Visitor::count());
        $this->assertSame(0, Message::count());

        // Not ticking "OK to text" records the lead and sends nothing.
        $this->actingAs($this->agent)->post("/events/{$this->event->id}/visitors", ['full_name' => 'Pat Paper', 'phone' => '212 555 0123'])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Visitor::count());
        $this->assertSame(0, Message::count());
    }

    // ---- 6. A revoked agent is stopped like a suspended one --------------------------

    public function test_revoking_an_agent_switches_off_the_qr_the_links_and_the_privacy_details(): void
    {
        $this->post('/e/main-st/checkin', $this->payload());
        $link = \App\Models\ShortLink::query()->firstOrFail();

        $this->agent->forceFill(['approved_at' => null])->save();

        $this->get('/e/main-st')->assertNotFound();
        $this->post('/e/main-st/checkin', $this->payload(['phone' => '(613) 555-0188']))->assertNotFound();
        $this->get('/s/'.$link->code)->assertNotFound();
        $this->get('/privacy?e=main-st')->assertOk()->assertDontSee('Dee Agent');
        $this->assertSame(1, Visitor::count());
    }

    public function test_a_text_queued_before_the_revoke_is_refused_at_send_time(): void
    {
        $this->post('/e/main-st/checkin', $this->payload(['consent' => null]));
        $visitor = Visitor::sole();
        $message = Message::create([
            'visitor_id' => $visitor->id, 'event_id' => $this->event->id, 'direction' => 'out', 'channel' => 'sms',
            'kind' => 'checkin', 'to_addr' => '+16135550123', 'from_addr' => '+12894028756', 'body' => 'hi',
            'provider' => 'log', 'status' => 'queued',
        ]);

        $this->agent->forceFill(['approved_at' => null])->save();
        app(MessageSender::class)->send($message->id);

        $this->assertSame('failed', $message->fresh()->status);
        $this->assertSame('Suppressed: account not active.', $message->fresh()->error);
    }

    public function test_a_revoked_agent_cannot_add_guests_by_hand(): void
    {
        ConsentText::factory()->create(['version' => 'paper-test']);
        $this->agent->forceFill(['approved_at' => null])->save();

        $this->actingAs($this->agent)->get("/events/{$this->event->id}/visitors/create")->assertRedirect(route('dashboard'));
        $this->actingAs($this->agent)->post("/events/{$this->event->id}/visitors", ['full_name' => 'Pat Paper', 'phone' => '613 555 0199', 'sms_ok' => '1'])
            ->assertRedirect(route('dashboard'));

        $this->assertSame(0, Visitor::count());
        $this->assertSame(0, Message::count());
    }

    // ---- Manual entry shares the text rules ------------------------------------------

    public function test_manual_entry_stops_texting_a_number_after_three_in_a_day(): void
    {
        ConsentText::factory()->create(['version' => 'paper-test']);

        foreach (range(1, 5) as $i) {
            $event = Event::factory()->create(['agent_id' => $this->agent->id, 'slug' => 'manual-'.$i]);
            $this->actingAs($this->agent)->post("/events/{$event->id}/visitors", ['full_name' => 'Pat Paper', 'phone' => '613 555 0177', 'sms_ok' => '1'])
                ->assertRedirect();
        }

        $this->assertSame(5, Visitor::count());
        $this->assertSame(3, Message::query()->where('status', '!=', 'failed')->count());
        $limited = Message::query()->where('status', 'failed')->get();
        $this->assertCount(2, $limited);
        $this->assertTrue($limited->every(fn (Message $m) => str_starts_with((string) $m->error, 'rate_limited')));
    }

    public function test_manual_entry_waits_for_the_per_number_lock_instead_of_racing_the_limit(): void
    {
        ConsentText::factory()->create(['version' => 'paper-test']);

        // Another entry for this number (public or manual) is mid-save and holds the lock.
        $held = \Illuminate\Support\Facades\Cache::lock('checkin-phone:+16135550177', 30);
        $this->assertTrue($held->get());

        $this->actingAs($this->agent)->post("/events/{$this->event->id}/visitors", ['full_name' => 'Pat Paper', 'phone' => '613 555 0177', 'sms_ok' => '1'])
            ->assertSessionHasErrors('phone');

        $this->assertSame(0, Visitor::count());
        $this->assertSame(0, Message::count());

        $held->release();
    }

    public function test_manual_entry_honours_a_delete_reply_from_an_erased_guest(): void
    {
        ConsentText::factory()->create(['version' => 'paper-test']);
        SmsSuppression::add('+16135550177');

        $this->actingAs($this->agent)->post("/events/{$this->event->id}/visitors", ['full_name' => 'Pat Paper', 'phone' => '613 555 0177', 'sms_ok' => '1'])
            ->assertRedirect()
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'no text could be sent'));

        $this->assertSame(1, Visitor::count());
        $this->assertSame(0, Message::count());
    }

    // ---- 7. DELETE survives as a do-not-text entry -----------------------------------

    public function test_delete_erases_the_guest_and_keeps_only_a_hashed_do_not_text_entry(): void
    {
        $this->post('/e/main-st/checkin', $this->payload());
        $visitor = Visitor::sole();

        $visitor->anonymize(suppress: true);

        $this->assertNull($visitor->fresh()->email);
        $this->assertStringStartsWith('deleted-', $visitor->fresh()->phone_e164);

        $entry = SmsSuppression::sole();
        $this->assertSame(SmsSuppression::hashFor('+16135550123'), $entry->phone_hash);
        $this->assertStringNotContainsString('6135550123', $entry->phone_hash);
        $this->assertTrue(SmsSuppression::blocks('+16135550123'));
    }

    public function test_a_deleted_number_is_not_texted_at_the_next_open_house(): void
    {
        $this->post('/e/main-st/checkin', $this->payload());
        Visitor::sole()->anonymize(suppress: true);
        Message::query()->delete();

        $other = Event::factory()->create(['agent_id' => Agent::factory()->create()->id, 'slug' => 'next-house', 'event_start' => now()->subHour(), 'event_end' => now()->addHour()]);
        $this->post('/e/next-house/checkin', $this->payload())
            ->assertRedirect(route('checkin.thanks', $other))
            ->assertSessionMissing('texting');

        $message = Message::sole();
        $this->assertSame('failed', $message->status);
        $this->assertStringContainsString('opted out', $message->error);
    }

    public function test_the_sender_also_refuses_a_suppressed_number_queued_by_hand(): void
    {
        SmsSuppression::add('+16135550123');
        $visitor = Visitor::create(['event_id' => $this->event->id, 'full_name' => 'Pat', 'phone_e164' => '+16135550123']);
        $message = Message::create([
            'visitor_id' => $visitor->id, 'event_id' => $this->event->id, 'direction' => 'out', 'channel' => 'sms',
            'kind' => 'checkin', 'to_addr' => '+16135550123', 'from_addr' => '+12894028756', 'body' => 'hi',
            'provider' => 'log', 'status' => 'queued',
        ]);

        app(MessageSender::class)->send($message->id);

        $this->assertSame('failed', $message->fresh()->status);
    }

    public function test_a_stop_reply_survives_the_retention_sweep_erasing_the_row(): void
    {
        $this->post('/e/main-st/checkin', $this->payload());
        $visitor = Visitor::sole();
        $visitor->forceFill(['sms_opt_out' => true])->save();

        $visitor->anonymize();

        $this->assertTrue(SmsSuppression::blocks('+16135550123'));
        $this->assertSame('stop', SmsSuppression::sole()->reason);
    }

    public function test_the_retention_sweep_does_not_blacklist_a_number_that_only_aged_out(): void
    {
        $this->post('/e/main-st/checkin', $this->payload());

        Visitor::sole()->anonymize();

        $this->assertSame(0, SmsSuppression::count());
    }
}
