<?php

namespace Tests\Unit;

use App\Upstream\CurlHeaders;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class CurlHeadersTest extends TestCase
{
    // the shape of "Copy as cURL (bash)" from Chrome, with made-up values
    private function chromeCurl(): string
    {
        return <<<'CURL'
curl 'https://onlyfans.com/api2/v2/users/someone' \
  -H 'accept: application/json, text/plain, */*' \
  -H 'accept-encoding: gzip, deflate, br, zstd' \
  -H 'app-token: FAKE-APP-TOKEN' \
  -H 'referer: https://onlyfans.com/someone' \
  -H 'sign: 1:FAKE-SIGN:abc:2' \
  -H 'time: 1700000000000' \
  -H 'user-agent: Mozilla/5.0 (Test) AppleWebKit/1.0' \
  -b 'sess=FAKE-SESSION; fp=FAKE-FP; csrf=FAKE-CSRF'
CURL;
    }

    public function test_it_finds_the_url_and_the_headers(): void
    {
        $parsed = CurlHeaders::parse($this->chromeCurl());

        $this->assertSame('https://onlyfans.com/api2/v2/users/someone', $parsed['url']);
        $this->assertSame('FAKE-APP-TOKEN', $parsed['headers']['app-token']);
        $this->assertSame('1:FAKE-SIGN:abc:2', $parsed['headers']['sign']);
        $this->assertSame('1700000000000', $parsed['headers']['time']);
        $this->assertSame('https://onlyfans.com/someone', $parsed['headers']['referer']);   // a colon inside the value is kept
    }

    public function test_the_cookie_option_becomes_a_cookie_header(): void
    {
        $headers = CurlHeaders::parse($this->chromeCurl())['headers'];

        $this->assertSame('sess=FAKE-SESSION; fp=FAKE-FP; csrf=FAKE-CSRF', $headers['cookie']);
    }

    public function test_accept_encoding_is_left_out(): void
    {
        $headers = CurlHeaders::parse($this->chromeCurl())['headers'];

        $this->assertArrayNotHasKey('accept-encoding', $headers);
    }

    public function test_a_cookie_given_as_a_header_works_too(): void
    {
        $headers = CurlHeaders::parse("curl 'https://onlyfans.com/api2/v2/users/x' -H 'Cookie: a=1; b=2'")['headers'];

        $this->assertSame('a=1; b=2', $headers['cookie']);
    }

    public function test_ansi_quoted_values_are_unpacked(): void
    {
        // Chrome writes $'...' when a value has a quote or a special character in it
        $headers = CurlHeaders::parse("curl 'https://onlyfans.com/api2/v2/users/x' -H \$'x-note: it\\'s fine'")['headers'];

        $this->assertSame("it's fine", $headers['x-note']);
    }

    public function test_it_works_on_one_line_without_continuations(): void
    {
        $parsed = CurlHeaders::parse("curl 'https://onlyfans.com/api2/v2/users/x' -H 'sign: s' -H 'time: 1'");

        $this->assertSame(['sign' => 's', 'time' => '1'], $parsed['headers']);
    }

    public function test_a_command_without_a_url_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        CurlHeaders::parse("-H 'sign: s'");
    }
}
