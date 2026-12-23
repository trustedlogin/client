<?php
/**
 * What a screen reader says about agent access.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * The names and descriptions of the controls on the Grant Support Access page.
 *
 * @group agent
 */
class TrustedLoginAgentScreenReaderTest extends AgentTestCase {

	/**
	 * Parses a part of the page.
	 *
	 * @param string $html HTML.
	 *
	 * @return DOMXPath
	 */
	private function parse( $html ) {
		$document = new DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8"?><html><body>' . $html . '</body></html>', LIBXML_NOERROR );

		return new DOMXPath( $document );
	}

	/**
	 * The text of the elements that an attribute names.
	 *
	 * @param DOMXPath   $page      Page.
	 * @param DOMElement $element   Element.
	 * @param string     $attribute Attribute with IDs.
	 *
	 * @return string
	 */
	private function text_of( DOMXPath $page, DOMElement $element, $attribute ) {
		$text = array();

		foreach ( array_filter( explode( ' ', $element->getAttribute( $attribute ) ) ) as $id ) {
			$found = $page->query( "//*[@id='{$id}']" );

			$this->assertSame( 1, $found->length, "One element has the ID {$id}." );

			$text[] = trim( $found->item( 0 )->textContent );
		}

		return implode( ' ', $text );
	}

	public function test_the_text_of_an_action_is_read_with_its_tick_box() {
		add_action(
			'trustedlogin/acme-support/agent/register_operations',
			static function ( $registrar ) {
				$registrar->add(
					'read-orders',
					array(
						'label'         => 'Read orders',
						'description'   => 'The last ten orders.',
						'sensitive'     => true,
						'warning'       => 'Orders hold customer names.',
						'output_schema' => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'properties'           => array(
								'token_count' => array(
									'type'                   => 'integer',
									'x-tl-not-secret'        => true,
									'x-tl-not-secret-reason' => 'a number',
								),
							),
						),
						'permission'    => '__return_true',
						'execute'       => '__return_empty_array',
					)
				);
			}
		);

		$this->collect_deliveries();
		$this->agent    = TrustedLogin\Tests\Helpers\AgentSite::start()->agent();
		$link           = $this->request_link( array( 'operations' => array( 'tl-environment', 'read-orders' ) ) );
		$_GET['tl_req'] = $link['req'];
		$_GET['tl_sig'] = $link['sig'];

		// Both can be on the page together.
		$page  = $this->parse( $this->agent->screen()->request_panel_html() . $this->agent->screen()->grant_option_html() );
		$boxes = $page->query( "//input[@value='read-orders']" );

		$this->assertSame( 2, $boxes->length );

		foreach ( $boxes as $box ) {
			$this->assertSame( 'Orders hold customer names.', $this->text_of( $page, $box, 'aria-describedby' ), 'What the vendor warns of.' );

			$details = $page->query( 'ancestor::li/details', $box )->item( 0 );

			$this->assertSame( 'Details: Read orders', $page->evaluate( 'string(summary/@aria-label)', $details ), 'Every action has one, so its name says which.' );
			$this->assertSame( 'DetailsThe last ten orders.Returns token_count: a number', $details->textContent );

			$groups = $page->query( 'ancestor::fieldset', $box );

			$this->assertSame( 2, $groups->length );
			$this->assertSame( 'The agent can only do what you tick here', $page->evaluate( 'string(legend)', $groups->item( 0 ) ) );
			$this->assertSame( 'Can include personal data', $page->evaluate( 'string(legend)', $groups->item( 1 ) ) );
			$this->assertStringContainsString( 'only if Acme asks', $this->text_of( $page, $groups->item( 1 ), 'aria-describedby' ) );
		}
	}

	public function test_the_tick_box_names_the_part_it_opens() {
		$page  = $this->parse( $this->agent->screen()->grant_option_html() );
		$box   = $page->query( "//input[@name='tl_agent[enabled]']" )->item( 0 );
		$opens = $page->query( "//*[@id='{$box->getAttribute( 'aria-controls' )}']" );

		$this->assertSame( 1, $opens->length );
		$this->assertStringContainsString( 'Example AI', $opens->item( 0 )->textContent );
	}

	public function test_each_button_names_the_access_it_changes() {
		$this->mint( array( 'tl-environment' ), array( 'reference' => 'TICKET-1' ) );
		$paused = $this->mint( array( 'tl-environment' ), array( 'reference' => '' ) );
		$this->agent->grants()->pause( $paused['id'], 'customer' );

		$page  = $this->parse( $this->agent->screen()->top_html( array(), '' ) );
		$names = array();

		foreach ( $page->query( '//button' ) as $button ) {
			$names[] = trim( preg_replace( '/\s+/', ' ', $button->textContent ) );
		}

		$date = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $paused['created_at'] );

		sort( $names );
		$this->assertSame(
			array(
				'End AI agent access TICKET-1',
				"End AI agent access from {$date}",
				'End all agent access',
				'Pause AI agent access TICKET-1',
				"Resume AI agent access from {$date}",
			),
			$names
		);
	}
}
