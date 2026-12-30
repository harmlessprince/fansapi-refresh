<?php

namespace Tests\Unit;

use App\Upstream\Exceptions\InvalidResponse;
use App\Upstream\ResponseParser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ResponseParserTest extends TestCase
{
    private function parse(mixed $body)
    {
        return (new ResponseParser)->parse($body);
    }

    public function test_likes_at_the_top_level_is_valid(): void
    {
        $result = $this->parse($this->fixture('old_format'));

        $this->assertSame(120000, $result->likes);
        $this->assertSame(10, $result->revision);
    }

    public function test_likes_inside_profile_is_valid(): void
    {
        $result = $this->parse($this->fixture('new_format'));

        $this->assertSame(121000, $result->likes);
        $this->assertSame(11, $result->revision);
    }

    public function test_an_explicit_zero_is_valid(): void
    {
        $result = $this->parse($this->fixture('zero_likes'));

        $this->assertSame(0, $result->likes);
        $this->assertSame(12, $result->revision);
    }

    public function test_the_same_likes_in_both_places_is_valid(): void
    {
        $result = $this->parse(['likes' => 500, 'profile' => ['likes' => 500], 'revision' => 3]);

        $this->assertSame(500, $result->likes);
    }

    public static function invalidBodies(): array
    {
        return [
            'likes missing in profile' => [['profile' => [], 'revision' => 12], 'likes missing'],
            'likes missing everywhere' => [['revision' => 12], 'likes missing'],
            'likes null' => [['likes' => null, 'revision' => 12], 'likes missing'],
            'profile is not an object' => [['profile' => 'x', 'revision' => 12], 'likes missing'],
            'likes negative' => [['likes' => -5, 'revision' => 12], 'likes not a non-negative integer'],
            'likes decimal' => [['likes' => 12.5, 'revision' => 12], 'likes not a non-negative integer'],
            'likes text' => [['likes' => 'lots', 'revision' => 12], 'likes not a non-negative integer'],
            'likes numeric text' => [['likes' => '120000', 'revision' => 12], 'likes not a non-negative integer'],
            'likes true' => [['likes' => true, 'revision' => 12], 'likes not a non-negative integer'],
            'revision missing' => [['likes' => 125000], 'revision missing'],
            'revision text' => [['likes' => 125000, 'revision' => '11'], 'revision missing'],
            'revision decimal' => [['likes' => 125000, 'revision' => 11.5], 'revision missing'],
            'body empty' => [null, 'body not JSON'],
            'body is a plain number' => [5, 'body not JSON'],
            'body is a plain string' => [' oops ', 'body not JSON'],
            'conflicting likes' => [['likes' => 1, 'profile' => ['likes' => 2], 'revision' => 3], 'conflicting likes'],
        ];
    }

    #[DataProvider('invalidBodies')]
    public function test_invalid_bodies_are_refused_with_the_reason(mixed $body, string $reason): void
    {
        $this->expectException(InvalidResponse::class);
        $this->expectExceptionMessage($reason);

        $this->parse($body);
    }

    public function test_the_invalid_fixture_files_are_refused(): void
    {
        $reasons = [
            'missing_likes' => 'likes missing',
            'negative_likes' => 'likes not a non-negative integer',
            'text_likes' => 'likes not a non-negative integer',
            'missing_revision' => 'revision missing',
        ];

        foreach ($reasons as $file => $reason) {
            try {
                $this->parse($this->fixture($file));
                $this->fail("{$file} should have been refused");
            } catch (InvalidResponse $e) {
                $this->assertSame($reason, $e->getMessage(), $file);
            }
        }
    }
}
