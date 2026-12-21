<?php

declare(strict_types=1);

namespace Tests\Integration;

use Krokedil\KustomCheckout\Utility\UrlUtility;
use Tests\Support\IntegrationTestCase;

/**
 * How the product and image URLs are made valid before they are sent to Kustom.
 *
 * @covers \Krokedil\KustomCheckout\Utility\UrlUtility
 */
class UrlUtilityTest extends IntegrationTestCase {

	/**
	 * @dataProvider provide_urls
	 *
	 * @param mixed $url      The URL as WordPress returned it.
	 * @param mixed $expected What has to reach Kustom.
	 */
	public function test_a_url_only_carries_characters_rfc_3986_allows( $url, $expected ): void {
		$this->assertSame( $expected, UrlUtility::encode( $url ) );
	}

	/** @return array<string, array{0: mixed, 1: mixed}> */
	public function provide_urls(): array {
		return [
			'an ascii url is unchanged'          => [ 'https://example.test/a-b_c.jpg?w=1&h=2#top', 'https://example.test/a-b_c.jpg?w=1&h=2#top' ],
			'a trademark sign is encoded'        => [ 'https://example.test/2026/11/Sojourn™-Pack.jpg', 'https://example.test/2026/11/Sojourn%E2%84%A2-Pack.jpg' ],
			'a space is encoded'                 => [ 'https://example.test/a b.jpg', 'https://example.test/a%20b.jpg' ],
			'non-ascii in the query is encoded'  => [ 'https://example.test/p?q=å', 'https://example.test/p?q=%C3%A5' ],
			'printable but invalid is encoded'   => [ 'https://example.test/a<b>{c}|d^e`f\\g"h.jpg', 'https://example.test/a%3Cb%3E%7Bc%7D%7Cd%5Ee%60f%5Cg%22h.jpg' ],
			'square brackets in a path'          => [ 'https://example.test/a[1].jpg', 'https://example.test/a%5B1%5D.jpg' ],
			'an existing escape is kept'         => [ 'https://example.test/a%E2%84%A2.jpg', 'https://example.test/a%E2%84%A2.jpg' ],
			'a lone percent sign is encoded'     => [ 'https://example.test/100%-cotton.jpg', 'https://example.test/100%25-cotton.jpg' ],
			'a non-ascii host is left alone'     => [ 'https://exämple.test:8080/ö.jpg', 'https://exämple.test:8080/%C3%B6.jpg' ],
			'false from a missing image is kept' => [ false, false ],
			'an empty string is kept'            => [ '', '' ],
		];
	}
}
