<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustHosts;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Tests\TestCase;

class DeploySafetyConfigTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Request::setTrustedHosts([]);

        parent::tearDown();
    }

    /** TrustHosts with the "skip in tests" guard lifted, so the real production behaviour can be exercised. */
    private function enforcingMiddleware(): TrustHosts
    {
        // Resolving the HTTP kernel runs the withMiddleware() callback in bootstrap/app.php, which registers
        // the trusted-host list (the test teardown flushes it between tests).
        $this->app->make(\Illuminate\Contracts\Http\Kernel::class);

        return new class($this->app) extends TrustHosts
        {
            protected function shouldSpecifyTrustedHosts()
            {
                return true;
            }
        };
    }

    public function test_production_trusts_only_the_apex_host(): void
    {
        $this->app['env'] = 'production';

        $this->enforcingMiddleware()->handle(Request::create('https://scanin.ca/'), fn () => response('ok'));

        $this->assertSame('scanin.ca', Request::create('https://scanin.ca/forgot-password')->getHost());

        foreach (['https://evil.example/forgot-password', 'https://www.scanin.ca/', 'https://scanin.ca.evil.example/'] as $url) {
            try {
                Request::create($url)->getHost();
                $this->fail("Host of {$url} should be refused in production");
            } catch (SuspiciousOperationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_non_production_environments_trust_any_host(): void
    {
        $this->app['env'] = 'testing';

        $this->enforcingMiddleware()->handle(Request::create('https://scanin.test/'), fn () => response('ok'));

        $this->assertSame('evil.example', Request::create('https://evil.example/')->getHost());
    }

    public function test_normal_requests_still_work_in_the_test_suite(): void
    {
        $this->get('/')->assertOk();
        $this->assertSame([], Request::getTrustedHosts());
    }

    public function test_error_pages_render_without_vite_or_scripts(): void
    {
        foreach ([500 => 'Something went wrong', 503 => "We'll be right back"] as $code => $heading) {
            $html = view("errors.{$code}")->render();

            $this->assertStringContainsString($heading, $html);
            $this->assertStringContainsString('href="/"', $html);
            $this->assertStringContainsString('Please try again', $html);
            $this->assertStringNotContainsString('<script', $html);
            $this->assertStringNotContainsString('vite', strtolower($html));
        }
    }

    public function test_post_deploy_script_is_safe(): void
    {
        $script = file_get_contents(base_path('scripts/post-deploy.sh'));

        $this->assertStringContainsString('artisan route:clear', $script);
        $this->assertStringNotContainsString('artisan optimize', $script);
        $this->assertStringNotContainsString('route:cache', $script);
        $this->assertStringContainsString('artisan config:cache', $script);
        $this->assertStringContainsString('artisan view:cache', $script);
        $this->assertStringContainsString('artisan down --retry=60', $script);
        $this->assertLessThan(strpos($script, 'artisan down --retry=60'), strpos($script, "trap '"));
        $this->assertLessThan(strpos($script, 'artisan migrate --force'), strpos($script, 'artisan down --retry=60'));
        $this->assertStringContainsString('open house', $script);
    }

    public function test_env_example_lists_the_runtime_keys(): void
    {
        $env = file_get_contents(base_path('.env.example'));

        foreach (['SCANIN_REGISTRATION_OPEN', 'SCANIN_OPERATOR_NAME', 'SCANIN_CONTACT_EMAIL', 'SCANIN_MAILING_ADDRESS', 'POSTMARK_TOKEN', 'DB_QUEUE_RETRY_AFTER'] as $key) {
            $this->assertMatchesRegularExpression('/^'.$key.'=/m', $env, "{$key} missing from .env.example");
        }

        $this->assertStringContainsString('# APP_ENV=production', $env);
        $this->assertStringContainsString('# APP_DEBUG=false', $env);
        $this->assertStringContainsString('# LOG_LEVEL=warning', $env);
        $this->assertStringContainsString('# LOG_STACK=daily', $env);
        $this->assertMatchesRegularExpression('/^APP_ENV=local$/m', $env);
    }
}
