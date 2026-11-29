<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\ConsentText;
use App\Models\Event;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicPagesCopyTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();

        $agent = Agent::factory()->create();
        ConsentText::factory()->create(['version' => 'v-test']);
        $this->event = Event::factory()->create(['agent_id' => $agent->id, 'slug' => 'pinehurst']);
    }

    public function test_favicon_ico_and_social_card_are_real_images(): void
    {
        $this->assertGreaterThan(0, filesize(public_path('favicon.ico')));
        $this->assertSame('image/vnd.microsoft.icon', getimagesize(public_path('favicon.ico'))['mime']);

        [$w, $h] = getimagesize(public_path('og-image.png'));
        $this->assertSame([1200, 630], [$w, $h]);
        $this->assertLessThan(300 * 1024, filesize(public_path('og-image.png')));
    }

    public function test_home_page_points_at_the_social_card(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('property="og:image"', false)
            ->assertSee('og-image.png', false)
            ->assertSee('summary_large_image', false);
    }

    public function test_home_cta_requests_pilot_access_by_email_when_contact_email_is_set(): void
    {
        config(['scanin.contact_email' => 'hello@scanin.test', 'scanin.registration_open' => true]);

        $this->get('/')->assertOk()
            ->assertSee('Request pilot access')
            ->assertDontSee('Get started')
            ->assertSee('href="mailto:hello@scanin.test?subject=ScanIn%20pilot%20access"', false)
            ->assertDontSee(route('register'), false);
    }

    public function test_home_cta_falls_back_to_login_without_contact_email(): void
    {
        config(['scanin.contact_email' => null]);

        $this->get('/')->assertOk()
            ->assertSee('Request pilot access')
            ->assertDontSee('mailto:', false)
            ->assertSee('class="btn btn-light" href="'.route('login').'"', false);
    }

    public function test_home_copy_has_no_sonya_rating_or_follow_up_promise(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('Everyone who signed in is already in your list.')
            ->assertDontSee('Sonya')
            ->assertDontSee('Avg. rating')
            ->assertDontSee('sample comment')
            ->assertDontSee('what guests said');
    }

    public function test_login_page_says_how_to_request_access(): void
    {
        config(['scanin.contact_email' => 'hello@scanin.test']);
        $this->get('/login')->assertOk()->assertSee('To request access, email')->assertSee('hello@scanin.test');

        config(['scanin.contact_email' => null]);
        $this->get('/login')->assertOk()->assertDontSee('To request access');
    }

    public function test_favicon_exists_and_all_layouts_link_it(): void
    {
        $this->assertFileExists(public_path('favicon.svg'));

        foreach (['/', '/privacy', '/e/pinehurst', '/login'] as $url) {
            $this->get($url)->assertOk()->assertSee('rel="icon"', false)->assertSee('favicon.svg', false);
        }

        $this->assertStringContainsString('favicon.svg', file_get_contents(resource_path('views/layouts/app.blade.php')));
    }

    public function test_checkin_page_is_small_and_has_no_build_assets(): void
    {
        $html = $this->get('/e/pinehurst')->assertOk()->getContent();

        $this->assertLessThan(100 * 1024, strlen($html));
        $this->assertDoesNotMatchRegularExpression('/<script\b[^>]*\bsrc=/i', $html);
        $this->assertStringNotContainsString('/build/', $html);

        $layout = file_get_contents(resource_path('views/checkin/layout.blade.php'));
        $this->assertStringNotContainsString('@vite', $layout);
        $this->assertDoesNotMatchRegularExpression('/<script\b/i', $layout);
    }

    public function test_checkin_phone_placeholder_and_footer_contrast(): void
    {
        $this->get('/e/pinehurst')->assertOk()
            ->assertSee('placeholder="905 555 0123"', false)
            ->assertDontSee('9ca3af', false);
    }

    public function test_errors_set_aria_and_open_the_optional_details(): void
    {
        $response = $this->from('/e/pinehurst')->post('/e/pinehurst/checkin', [
            'full_name' => 'Pat Visitor',
            'phone' => '(905) 555-0123',
            'consent' => '1',
            'consent_text_id' => ConsentText::current()->id,
            'email' => 'not-an-email',
        ]);
        $response->assertRedirect('/e/pinehurst');

        $this->followingRedirects()->from('/e/pinehurst')->post('/e/pinehurst/checkin', [
            'full_name' => 'Pat Visitor',
            'phone' => '(905) 555-0123',
            'consent' => '1',
            'consent_text_id' => ConsentText::current()->id,
            'email' => 'not-an-email',
        ])->assertSee('<details open>', false)
            ->assertSee('aria-invalid="true" aria-describedby="email-error"', false)
            ->assertSee('id="email-error"', false);
    }

    public function test_clean_checkin_page_has_closed_details_and_no_aria_invalid(): void
    {
        $this->get('/e/pinehurst')->assertOk()
            ->assertSee('<details>', false)
            ->assertDontSee('aria-invalid="true"', false);
    }

    public function test_thanks_page_links_to_privacy_deletion_section(): void
    {
        $this->get('/e/pinehurst/thanks')->assertOk()
            ->assertSee('how to delete your data')
            ->assertSee(route('privacy', ['e' => 'pinehurst']), false);
    }
}
