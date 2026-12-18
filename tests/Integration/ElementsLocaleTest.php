<?php

declare(strict_types=1);

namespace Tests\Integration;

use Krokedil\KustomCheckout\Elements\Utility;
use Tests\Support\IntegrationTestCase;

/**
 * The language-COUNTRY locale Kustom Elements are rendered with. Elements rejects anything
 * not matching ^[A-Za-z]{2}-[A-Za-z]{2}$ with a 400, so the element never shows.
 *
 * @covers \Krokedil\KustomCheckout\Elements\Utility::get_locale
 * @covers \Krokedil\KustomCheckout\Elements\Utility::normalize_locale
 */
class ElementsLocaleTest extends IntegrationTestCase {

	/** @var string */
	private $wpLocale = 'en_US';

	protected function setUp(): void {
		parent::setUp();

		add_filter( 'locale', [ $this, 'filterLocale' ] );
	}

	protected function tearDown(): void {
		remove_filter( 'locale', [ $this, 'filterLocale' ] );

		parent::tearDown();
	}

	/** The `locale` callback. Public so WordPress can call it. */
	public function filterLocale(): string {
		return $this->wpLocale;
	}

	/**
	 * @dataProvider provide_locales
	 */
	public function test_the_wordpress_locale_becomes_language_country( string $wp_locale, string $billing_country, string $expected ): void {
		$this->configureStore( [ 'country' => 'FI', 'currency' => 'EUR' ] );
		$this->haveCustomerAddress( [ 'country' => $billing_country ] );
		$this->wpLocale = $wp_locale;

		$this->assertSame( $expected, Utility::get_locale() );
		$this->assertStringContainsString( 'locale="' . $expected . '"', Utility::render_payment_element() );
	}

	public function provide_locales(): array {
		return [
			'language and region'                   => [ 'sv_SE', 'FI', 'sv-SE' ],
			'formal variant'                        => [ 'de_DE_formal', 'FI', 'de-DE' ],
			'no region, store country'              => [ 'fi', '', 'fi-FI' ],
			'no region, customer country wins'      => [ 'fi', 'SE', 'fi-SE' ],
			'three-letter language, falls back'     => [ 'fil', '', 'en-US' ],
		];
	}
}
