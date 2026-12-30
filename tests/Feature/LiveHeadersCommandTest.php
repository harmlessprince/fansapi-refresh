<?php

namespace Tests\Feature;

use Dotenv\Dotenv;
use Tests\TestCase;

class LiveHeadersCommandTest extends TestCase
{
    private string $curlFile;

    private string $envFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->curlFile = storage_path('framework/testing/curl-test.txt');
        $this->envFile = storage_path('framework/testing/env-test');
        @unlink($this->curlFile);
        file_put_contents($this->envFile, "APP_NAME=Test\nUPSTREAM_LIVE_HEADERS=\nOTHER=kept\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->curlFile);
        @unlink($this->envFile);

        parent::tearDown();
    }

    private function curl(string $url = 'https://onlyfans.com/api2/v2/users/someone', string $extra = "-H 'sign: 1:FAKE-SIGN:abc:2' -H 'time: 1700000000000'"): void
    {
        file_put_contents($this->curlFile, "curl '{$url}' -H 'app-token: FAKE-APP-TOKEN' {$extra} -b 'sess=FAKE-SESSION; fp=FAKE-FP'");
    }

    private function run_(): \Illuminate\Testing\PendingCommand
    {
        return $this->artisan('live:headers', ['--file' => $this->curlFile, '--env' => $this->envFile]);
    }

    public function test_it_writes_the_headers_into_the_env_file_so_the_app_can_read_them_back(): void
    {
        $this->curl();

        $this->run_()->assertSuccessful();

        $value = Dotenv::parse(file_get_contents($this->envFile))['UPSTREAM_LIVE_HEADERS'];
        $headers = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('FAKE-APP-TOKEN', $headers['app-token']);
        $this->assertSame('1:FAKE-SIGN:abc:2', $headers['sign']);
        $this->assertSame('sess=FAKE-SESSION; fp=FAKE-FP', $headers['cookie']);
    }

    public function test_it_replaces_the_old_setting_and_leaves_the_other_lines_alone(): void
    {
        $this->curl();

        $this->run_();
        $this->run_();   // a second run replaces, it does not add a second line

        $env = file_get_contents($this->envFile);
        $this->assertSame(1, substr_count($env, 'UPSTREAM_LIVE_HEADERS='));
        $this->assertStringContainsString("APP_NAME=Test\n", $env);
        $this->assertStringContainsString("OTHER=kept\n", $env);
    }

    public function test_it_adds_the_setting_when_the_file_has_none(): void
    {
        file_put_contents($this->envFile, "APP_NAME=Test\n");
        $this->curl();

        $this->run_()->assertSuccessful();

        $this->assertStringContainsString('UPSTREAM_LIVE_HEADERS=', file_get_contents($this->envFile));
    }

    public function test_it_shows_header_names_and_never_their_values(): void
    {
        $this->curl();

        $this->run_()
            ->expectsOutputToContain('app-token')
            ->expectsOutputToContain('sign')
            ->doesntExpectOutputToContain('FAKE-APP-TOKEN')
            ->doesntExpectOutputToContain('FAKE-SIGN')
            ->doesntExpectOutputToContain('FAKE-SESSION');
    }

    public function test_it_says_the_headers_expire(): void
    {
        $this->curl();

        $this->run_()->expectsOutputToContain('expire within minutes');
    }

    public function test_it_warns_when_the_request_has_no_sign_header(): void
    {
        $this->curl(extra: "-H 'time: 1'");

        $this->run_()->expectsOutputToContain("No 'sign' header")->assertSuccessful();
    }

    public function test_a_request_for_another_site_is_refused_and_nothing_is_written(): void
    {
        $this->curl('https://example.com/api2/v2/users/someone');
        $before = file_get_contents($this->envFile);

        $this->run_()->expectsOutputToContain('not for onlyfans.com/api2')->assertFailed();

        $this->assertSame($before, file_get_contents($this->envFile));
    }

    public function test_a_value_with_a_single_quote_is_refused_instead_of_breaking_the_env_file(): void
    {
        $this->curl(extra: "-H \$'x-note: it\\'s'");
        $before = file_get_contents($this->envFile);

        $this->run_()->expectsOutputToContain('single quote')->assertFailed();

        $this->assertSame($before, file_get_contents($this->envFile));
    }

    public function test_an_empty_paste_explains_what_to_copy(): void
    {
        file_put_contents($this->curlFile, '');

        $this->run_()->expectsOutputToContain('Copy as cURL')->assertFailed();
    }
}
