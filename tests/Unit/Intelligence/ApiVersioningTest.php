<?php

namespace Tests\Unit\Intelligence;

use App\Domain\Intelligence\Gateway\ApiVersioning;
use PHPUnit\Framework\TestCase;

class ApiVersioningTest extends TestCase
{
    /** 2027-07-01 00:00:00 UTC */
    private const NOW = 1_814_054_400;

    private const DEPRECATED = '2027-06-01';

    private const SUNSET = '2027-12-01';

    private function entry(array $override = []): array
    {
        return $override + ['deprecated_at' => self::DEPRECATED, 'sunset' => self::SUNSET, 'link' => 'https://docs.example.test/notice', 'successor' => 'https://api.example.test/v2'];
    }

    public function test_every_response_names_the_version_and_nothing_else_when_there_is_no_policy(): void
    {
        $this->assertSame(['X-Intelligence-Api-Version' => 'v1'], ApiVersioning::headers('signals', [], self::NOW));
        $this->assertSame(['X-Intelligence-Api-Version' => 'v1'], ApiVersioning::headers('signals', ['deprecations' => ['models' => $this->entry()]], self::NOW), 'another endpoint is deprecated, not this one');
    }

    public function test_a_deprecated_endpoint_carries_deprecation_sunset_and_links(): void
    {
        $headers = ApiVersioning::headers('signals', ['deprecations' => ['signals' => $this->entry()]], self::NOW);

        $this->assertSame('@' . strtotime('2027-06-01 00:00:00 UTC'), $headers['Deprecation']);
        $this->assertSame('Wed, 01 Dec 2027 00:00:00 GMT', $headers['Sunset']);
        $this->assertSame('<https://docs.example.test/notice>; rel="deprecation", <https://api.example.test/v2>; rel="successor-version"', $headers['Link']);
    }

    public function test_a_sunset_can_be_announced_before_the_endpoint_is_deprecated(): void
    {
        $headers = ApiVersioning::headers('signals', ['deprecations' => ['signals' => $this->entry(['deprecated_at' => '2027-09-01'])]], self::NOW);

        $this->assertArrayNotHasKey('Deprecation', $headers, 'not deprecated yet');
        $this->assertSame('Wed, 01 Dec 2027 00:00:00 GMT', $headers['Sunset']);
    }

    public function test_the_deprecation_starts_exactly_on_its_day(): void
    {
        $day = strtotime('2027-06-01 00:00:00 UTC');
        $config = ['deprecations' => ['signals' => $this->entry()]];

        $this->assertArrayNotHasKey('Deprecation', ApiVersioning::headers('signals', $config, $day - 1));
        $this->assertArrayHasKey('Deprecation', ApiVersioning::headers('signals', $config, $day));
    }

    public function test_an_endpoint_entry_wins_over_the_whole_version_entry(): void
    {
        $config = ['deprecations' => ['*' => $this->entry(['sunset' => '2028-01-01']), 'signals' => $this->entry()]];

        $this->assertSame('Wed, 01 Dec 2027 00:00:00 GMT', ApiVersioning::headers('signals', $config, self::NOW)['Sunset']);
        $this->assertSame('Sat, 01 Jan 2028 00:00:00 GMT', ApiVersioning::headers('models', $config, self::NOW)['Sunset'], 'every other endpoint takes the version entry');
    }

    public function test_the_sunset_alone_or_the_deprecation_alone_is_enough(): void
    {
        $sunsetOnly = ApiVersioning::headers('signals', ['deprecations' => ['signals' => ['sunset' => self::SUNSET]]], self::NOW);
        $this->assertSame(['X-Intelligence-Api-Version', 'Sunset'], array_keys($sunsetOnly));

        $deprecationOnly = ApiVersioning::headers('signals', ['deprecations' => ['signals' => ['deprecated_at' => self::DEPRECATED]]], self::NOW);
        $this->assertSame(['X-Intelligence-Api-Version', 'Deprecation'], array_keys($deprecationOnly));
    }

    public function test_a_bad_entry_is_ignored_rather_than_guessed_at_and_never_throws(): void
    {
        $bad = [
            'unreadable deprecation date' => ['deprecated_at' => 'June 1st', 'sunset' => self::SUNSET],
            'impossible date' => ['deprecated_at' => '2027-02-31', 'sunset' => self::SUNSET],
            'unreadable sunset' => ['deprecated_at' => self::DEPRECATED, 'sunset' => 'soon'],
            'sunset before deprecation' => ['deprecated_at' => '2027-06-01', 'sunset' => '2027-05-01'],
            'sunset on the deprecation day' => ['deprecated_at' => '2027-06-01', 'sunset' => '2027-06-01'],
            'no dates at all' => ['link' => 'https://docs.example.test/notice'],
            'not a list of settings' => 'yes',
            'a number as a date' => ['sunset' => 20271201],
        ];

        foreach ($bad as $label => $entry) {
            $this->assertSame(['X-Intelligence-Api-Version' => 'v1'], ApiVersioning::headers('signals', ['deprecations' => ['signals' => $entry]], self::NOW), $label);
        }
    }

    public function test_a_link_that_could_break_out_of_the_header_is_dropped(): void
    {
        foreach (['javascript:alert(1)', 'https://x.test/a>; rel="evil', 'https://x.test/a b', "https://x.test/a\r\nSet-Cookie: s=1", 'https://x.test/a,https://y.test', '/relative'] as $link) {
            $headers = ApiVersioning::headers('signals', ['deprecations' => ['signals' => $this->entry(['link' => $link, 'successor' => $link])]], self::NOW);

            $this->assertArrayNotHasKey('Link', $headers, $link);
            $this->assertArrayHasKey('Sunset', $headers, 'the dates still stand without a usable link');
        }
    }

    public function test_the_version_comes_from_config_and_a_malformed_one_falls_back(): void
    {
        $this->assertSame('v2', ApiVersioning::headers('signals', ['version' => 'v2'], self::NOW)['X-Intelligence-Api-Version']);
        foreach (['2', 'version 2', "v1\r\nX-Evil: 1", '', null, 2] as $version) {
            $this->assertSame('v1', ApiVersioning::headers('signals', ['version' => $version], self::NOW)['X-Intelligence-Api-Version']);
        }
    }
}
