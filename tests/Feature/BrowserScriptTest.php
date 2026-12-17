<?php

namespace Tests\Feature;

use Illuminate\Support\Env;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Vite;
use Orchestra\Testbench\Attributes\WithEnv;
use Tests\TestCase;

use function config;

class BrowserScriptTest extends TestCase
{
    protected function setUp(): void
    {
        // Other tests can leave a forced request behind; these say which execution they want.
        Env::getRepository()->clear('WATCHTOWER_FORCE_REQUEST');

        parent::setUp();
    }

    public function test_it_prints_nothing_without_a_key(): void
    {
        config(['watchtower.browser.key' => null]);

        $this->assertSame('<head></head>', Blade::render('<head>@watchtower</head>'));
    }

    public function test_it_prints_the_script_with_the_key_and_release(): void
    {
        config([
            'watchtower.browser.key' => 'wtb_abc123',
            'watchtower.browser.url' => 'https://ingest.example.com/',
            'watchtower.deployment' => 'v1.4.0',
        ]);

        $this->assertSame(
            '<script defer crossorigin="anonymous" src="https://ingest.example.com/s.js" data-key="wtb_abc123" data-release="v1.4.0"></script>',
            Blade::render('@watchtower'),
        );
    }

    public function test_it_defaults_to_watchtower_ingest_and_prefers_its_own_release(): void
    {
        config([
            'watchtower.browser.key' => 'wtb_abc123',
            'watchtower.browser.url' => null,
            'watchtower.browser.release' => 'web-7',
            'watchtower.deployment' => 'v1.4.0',
        ]);

        $html = Blade::render('@watchtower');

        $this->assertStringContainsString('src="https://gather.watchtowers.cloud/s.js"', $html);
        $this->assertStringContainsString('data-release="web-7"', $html);
    }

    public function test_it_escapes_what_it_prints(): void
    {
        config(['watchtower.browser.key' => 'wtb_"><script>alert(1)</script>']);

        $html = Blade::render('@watchtower');

        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringContainsString('data-key="wtb_&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;"', $html);
    }

    #[WithEnv('WATCHTOWER_FORCE_REQUEST', '1')]
    public function test_a_recorded_request_links_the_page_to_its_trace(): void
    {
        config(['watchtower.browser.key' => 'wtb_abc123']);
        $this->core->configureRequestSampling();

        $this->assertStringContainsString(
            'data-trace="'.$this->core->executionState->trace.'"',
            Blade::render('@watchtower'),
        );
    }

    #[WithEnv('WATCHTOWER_FORCE_REQUEST', '1')]
    public function test_a_request_left_out_by_sampling_has_no_trace(): void
    {
        config(['watchtower.browser.key' => 'wtb_abc123']);
        $this->core->dontSample();

        $this->assertStringNotContainsString('data-trace', Blade::render('@watchtower'));
    }

    #[WithEnv('WATCHTOWER_FORCE_COMMAND', '1')]
    public function test_a_command_has_no_trace(): void
    {
        config(['watchtower.browser.key' => 'wtb_abc123']);

        $this->assertStringNotContainsString('data-trace', Blade::render('@watchtower'));
    }

    public function test_it_carries_the_csp_nonce(): void
    {
        config(['watchtower.browser.key' => 'wtb_abc123']);
        Vite::useCspNonce('n0nce');

        $this->assertStringContainsString('nonce="n0nce"', Blade::render('@watchtower'));
    }
}
