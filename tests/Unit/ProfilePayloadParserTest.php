<?php

namespace Tests\Unit;

use App\Exceptions\InvalidProfilePayload;
use App\Services\Profiles\ProfilePayloadParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ProfilePayloadParserTest extends TestCase
{
    private ProfilePayloadParser $parser;

    protected function setUp(): void
    {
        $this->parser = new ProfilePayloadParser;
    }

    public function test_reads_old_format(): void
    {
        $p = $this->parser->parse(['likes' => 120000, 'revision' => 10]);

        $this->assertSame(120000, $p->likes);
        $this->assertSame(10, $p->revision);
    }

    public function test_reads_new_format_nested_under_profile(): void
    {
        $p = $this->parser->parse(['profile' => ['likes' => 121000], 'revision' => 11]);

        $this->assertSame(121000, $p->likes);
        $this->assertSame(11, $p->revision);
    }

    public function test_reads_live_fansapi_payload_without_revision(): void
    {
        $p = $this->parser->parse(['data' => ['id' => 5140520, 'name' => 'Madison Ivy', 'favoritedCount' => 606931]]);

        $this->assertSame(606931, $p->likes);
        $this->assertNull($p->revision);
        $this->assertSame('Madison Ivy', $p->name);
        $this->assertSame(5140520, $p->onlyfansId);
    }

    public function test_explicit_zero_is_valid(): void
    {
        $this->assertSame(0, $this->parser->parse(['likes' => 0, 'revision' => 11])->likes);
    }

    public function test_canonical_numeric_string_is_accepted(): void
    {
        $this->assertSame(121000, $this->parser->parse(['likes' => '121000', 'revision' => '11'])->likes);
    }

    public static function invalidBodies(): array
    {
        return [
            'null body (500 empty)' => [null],
            'empty string' => [''],
            'empty object' => [[]],
            'json list' => [[1, 2, 3]],
            'missing likes' => [['revision' => 11]],
            'likes null' => [['likes' => null, 'revision' => 11]],
            'likes negative' => [['likes' => -5, 'revision' => 11]],
            'likes float' => [['likes' => 121000.5, 'revision' => 11]],
            'likes bool' => [['likes' => true, 'revision' => 11]],
            'likes words' => [['likes' => 'many', 'revision' => 11]],
            'likes padded string' => [['likes' => ' 121000', 'revision' => 11]],
            'likes leading zero' => [['likes' => '0121000', 'revision' => 11]],
            'likes exponent' => [['likes' => '1e5', 'revision' => 11]],
            'both formats disagree' => [['likes' => 120000, 'profile' => ['likes' => 121000], 'revision' => 11]],
            'revision negative' => [['likes' => 1, 'revision' => -1]],
            'revision string words' => [['likes' => 1, 'revision' => 'eleven']],
        ];
    }

    #[DataProvider('invalidBodies')]
    public function test_rejects_unusable_bodies(mixed $body): void
    {
        $this->expectException(InvalidProfilePayload::class);

        $this->parser->parse($body);
    }

    public function test_both_formats_agreeing_is_fine(): void
    {
        $p = $this->parser->parse(['likes' => 121000, 'profile' => ['likes' => 121000], 'revision' => 11]);

        $this->assertSame(121000, $p->likes);
    }
}
