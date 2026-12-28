<?php
/**
 * The network screen's routes: network administrators only, checked saves.
 *
 * @package Windrose\Towlines
 */

use Windrose\Towlines\Groups;
use Windrose\Towlines\Rest;
use Windrose\Towlines\Settings;

/**
 * @covers \Windrose\Towlines\Rest
 */
class RestTest extends Towlines_TestCase {

	/**
	 * A REST request.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route after the namespace.
	 * @param array<string, mixed> $body   JSON body.
	 * @return WP_REST_Response
	 */
	private function call( string $method, string $route, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . Rest::REST_NAMESPACE . $route );
		if ( array() !== $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_do_request( $request );
	}

	public function test_only_network_administrators(): void {
		wp_set_current_user( $this->user( 'administrator' ) );
		foreach ( array( array( 'GET', '/groups' ), array( 'GET', '/sites' ), array( 'POST', '/index/rebuild' ) ) as $call ) {
			$this->assertSame( 403, $this->call( $call[0], $call[1] )->get_status(), $call[1] );
		}
		$this->assertSame( 403, $this->call( 'POST', '/groups', array( 'groups' => array() ) )->get_status() );
		$this->assertSame( 403, $this->call( 'POST', '/settings', array( 'delete_data' => true ) )->get_status() );
		$this->assertFalse( Settings::delete_data() );
	}

	public function test_saves_groups_and_reports_the_index(): void {
		wp_set_current_user( $this->user( 'administrator', true ) );
		$site = $this->site( 'fr' );
		$this->post( $site );
		$response = $this->call(
			'POST',
			'/groups',
			array( 'groups' => array( $this->group( 'Languages', array( 'sites' => array( 1 ) ), array( 'sites' => array( $site ) ) ) ) )
		);
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'Languages', $data['groups'][0]['label'] );
		$this->assertSame( array_sum( array_column( \Windrose\Towlines\Index::compare(), 'live' ) ), $data['index']['rows'] );
		$this->assertGreaterThanOrEqual( 1, $data['index']['rows'] );
		$this->assertSame( 0, $data['index']['queued'] );
		$this->assertArrayHasKey( $site, (array) $data['sites'] );
		$this->assertContains( 'post', array_column( $data['postTypes'], 'name' ) );

		$bad = $this->call( 'POST', '/groups', array( 'groups' => array( $this->group( '', array(), array() ) ) ) );
		$this->assertSame( 400, $bad->get_status() );
		$this->assertCount( 1, Groups::all(), 'A refused save changes nothing.' );
	}

	public function test_site_search_and_settings(): void {
		wp_set_current_user( $this->user( 'administrator', true ) );
		$site  = $this->site( 'musician-rock' );
		$found = $this->call( 'GET', '/sites', array() );
		$this->assertSame( 200, $found->get_status() );
		$request = new WP_REST_Request( 'GET', '/' . Rest::REST_NAMESPACE . '/sites' );
		$request->set_param( 'search', 'rock' );
		$rows = rest_do_request( $request )->get_data();
		$this->assertSame( array( $site ), array_column( $rows, 'id' ) );
		$this->assertNotSame( '', $rows[0]['name'] );

		$this->assertTrue( $this->call( 'POST', '/settings', array( 'delete_data' => true ) )->get_data()['deleteData'] );
		$this->assertTrue( Settings::delete_data() );
	}
}
