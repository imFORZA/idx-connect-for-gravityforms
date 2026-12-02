<?php
/**
 * Public form submissions must not receive the IDX Broker HTTP status or body.
 *
 * These tests fail while gravityforms_to_idxbroker_leads() echoes that
 * response, and pass once the response is no longer written to the submitter.
 *
 * Run from the repository root:
 *   php tests/lead_import_response_disclosure_test.php
 */

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "Run this file with the php CLI.\n" );
	exit( 2 );
}

$repo_root = dirname( __DIR__ );
$case      = getenv( 'GFIDX_CASE' );

if ( $case === false || $case === '' ) {
	exit( run_all_cases( $repo_root ) );
}

exit( run_case( $case, $repo_root ) );

function run_all_cases( $repo_root ) {
	$cases  = array( 'debug-on', 'debug-off' );
	$failed = 0;
	foreach ( $cases as $case ) {
		$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ );
		$spec = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);
		$proc = proc_open(
			$cmd,
			$spec,
			$pipes,
			$repo_root,
			array( 'GFIDX_CASE' => $case ) + $_ENV
		);
		if ( ! is_resource( $proc ) ) {
			fwrite( STDERR, "Could not start case {$case}\n" );
			return 2;
		}
		fclose( $pipes[0] );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$code = proc_close( $proc );
		echo $stdout;
		if ( $stderr !== '' ) {
			fwrite( STDERR, $stderr );
		}
		if ( $code !== 0 ) {
			$failed++;
		}
	}
	if ( $failed > 0 ) {
		fwrite( STDOUT, "\n{$failed} case(s) failed.\n" );
		return 1;
	}
	fwrite( STDOUT, "\nAll cases passed.\n" );
	return 0;
}

function run_case( $case, $repo_root ) {
	if ( $case === 'debug-on' ) {
		define( 'WP_DEBUG', true );
	} elseif ( $case === 'debug-off' ) {
		define( 'WP_DEBUG', false );
	} else {
		fwrite( STDERR, "Unknown case {$case}\n" );
		return 2;
	}

	bootstrap_wordpress_and_plugin( $repo_root );

	$failures = array();
	if ( $case === 'debug-on' ) {
		$failures = array_merge( $failures, assert_import_does_not_disclose_api_result() );
		$failures = array_merge( $failures, assert_disabled_import_makes_no_request() );
		$failures = array_merge( $failures, assert_missing_api_key_makes_no_request() );
	} else {
		$failures = array_merge( $failures, assert_import_does_not_disclose_api_result() );
	}

	$label = $case . ' (WP_DEBUG ' . ( WP_DEBUG ? 'true' : 'false' ) . ')';
	if ( $failures ) {
		fwrite( STDOUT, "FAIL {$label}\n" );
		foreach ( $failures as $failure ) {
			fwrite( STDOUT, "  - {$failure}\n" );
		}
		return 1;
	}
	fwrite( STDOUT, "PASS {$label}\n" );
	return 0;
}

function bootstrap_wordpress_and_plugin( $repo_root ) {
	define( 'ABSPATH', __DIR__ . '/support/' );
	if ( ! defined( 'WPINC' ) ) {
		define( 'WPINC', 'wp-includes' );
	}

	// Hooks. Gravity Forms 1.9 calls do_action( 'gform_after_submission', $lead, $form )
	// from form_display.php during the same request that answers the submitter.
	$GLOBALS['gfidx_actions'] = array();
	$GLOBALS['gfidx_filters'] = array();

	if ( ! function_exists( 'add_action' ) ) {
		function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
			$GLOBALS['gfidx_actions'][ $hook ][] = $callback;
		}
	}
	if ( ! function_exists( 'do_action' ) ) {
		function do_action( $hook, $arg1 = null, $arg2 = null ) {
			if ( empty( $GLOBALS['gfidx_actions'][ $hook ] ) ) {
				return;
			}
			foreach ( $GLOBALS['gfidx_actions'][ $hook ] as $callback ) {
				call_user_func( $callback, $arg1, $arg2 );
			}
		}
	}
	if ( ! function_exists( 'add_filter' ) ) {
		function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
			$GLOBALS['gfidx_filters'][ $hook ][] = $callback;
		}
	}
	if ( ! function_exists( 'apply_filters' ) ) {
		function apply_filters( $hook, $value ) {
			if ( empty( $GLOBALS['gfidx_filters'][ $hook ] ) ) {
				return $value;
			}
			foreach ( $GLOBALS['gfidx_filters'][ $hook ] as $callback ) {
				$value = call_user_func( $callback, $value );
			}
			return $value;
		}
	}

	$GLOBALS['gfidx_options'] = array(
		// Obvious placeholder. The test never uses a real access key.
		'idx_broker_apikey' => 'placeholder-not-a-real-key',
	);
	$GLOBALS['gfidx_http']   = array();
	$GLOBALS['gfidx_mail']   = array();
	$GLOBALS['gfidx_scripted_responses'] = array();

	if ( ! function_exists( 'get_option' ) ) {
		function get_option( $name, $default = false ) {
			return array_key_exists( $name, $GLOBALS['gfidx_options'] ) ? $GLOBALS['gfidx_options'][ $name ] : $default;
		}
	}
	if ( ! function_exists( 'wp_generate_password' ) ) {
		function wp_generate_password( $length = 12, $special_chars = true, $extra_special_chars = false ) {
			return 'generated-password-placeholder';
		}
	}
	if ( ! function_exists( 'wp_mail' ) ) {
		function wp_mail( $to, $subject, $message, $headers = '', $attachments = array() ) {
			$GLOBALS['gfidx_mail'][] = array( $to, $subject );
			return true;
		}
	}

	// WordPress 4.3.1 wp_remote_post() returns WP_Http::request()'s array:
	// headers, body, response[code|message], cookies, filename.
	// See wp-includes/class-http.php request() return and http.php wp_remote_post().
	if ( ! function_exists( 'wp_remote_post' ) ) {
		function wp_remote_post( $url, $args = array() ) {
			$GLOBALS['gfidx_http'][] = array(
				'url'    => $url,
				'method' => isset( $args['method'] ) ? $args['method'] : 'POST',
				'headers' => isset( $args['headers'] ) ? $args['headers'] : array(),
				'body'   => isset( $args['body'] ) ? $args['body'] : null,
			);
			$scripted = array_shift( $GLOBALS['gfidx_scripted_responses'] );
			if ( ! is_array( $scripted ) ) {
				$scripted = array( 'code' => 200, 'message' => 'OK', 'body' => '' );
			}
			return array(
				'headers'  => array(),
				'body'     => $scripted['body'],
				'response' => array(
					'code'    => (int) $scripted['code'],
					'message' => $scripted['message'],
				),
				'cookies'  => array(),
				'filename' => null,
			);
		}
	}

	if ( ! class_exists( 'GFForms' ) ) {
		class GFForms {
			public static function include_addon_framework() {
			}
		}
	}
	if ( ! class_exists( 'GFAddOn' ) ) {
		class GFAddOn {
		}
	}

	chdir( $repo_root );
	require $repo_root . '/gravityforms-idxbroker.php';
}

/**
 * One anonymous submission of a single-page form with lead import enabled.
 *
 * Mirrors Gravity Forms 1.9, which this plugin declares as its minimum:
 * the form footer posts gform_submit, is_submit_{id}, and page numbers
 * (form_display.php get_form footer); maybe_process_form() accepts any
 * active form id from that POST with no login check (gravityforms.php
 * maybe_process_form()); process_form() reaches gform_after_submission only
 * when validation passes and the target page is 0 (form_display.php
 * process_form()); the entry email is the posted input_{id} value
 * (forms_model.php save_input() via rgpost(), then build_lead_array()).
 * The bytes echoed during that hook are part of the HTTP body: the wp
 * action runs inside wp(), and the template is included afterwards with
 * no output buffer (wp-blog-header.php, class-wp.php main(), template-loader.php).
 */
function submit_public_form( $email, $api_response ) {
	$form_id = 5;
	$_POST   = array(
		'gform_submit'                         => (string) $form_id,
		'is_submit_' . $form_id                => '1',
		'gform_source_page_number_' . $form_id => '1',
		'gform_target_page_number_' . $form_id => '0',
		'input_1_3'                            => 'Ada',
		'input_1_6'                            => 'Lovelace',
		'input_2'                              => $email,
		'input_3'                              => '5550100',
	);
	$_SERVER['REQUEST_METHOD'] = 'POST';

	$GLOBALS['gfidx_scripted_responses'] = array( $api_response );

	$form = array(
		'id'          => $form_id,
		'is_active'   => true,
		'gfidxbroker' => array(
			// Checkbox value stored by GFAddOn::checkbox_item() when Import Leads is checked.
			'import_leads'        => '1',
			'email_from'          => 'Site',
			'email_from_address'  => 'forms@example.test',
			'email_subject'       => 'Your login',
			'email_body'          => 'Hello',
		),
		'fields'      => array(
			array( 'id' => 1, 'type' => 'name', 'isRequired' => false, 'pageNumber' => 1 ),
			array( 'id' => 2, 'type' => 'email', 'isRequired' => true, 'pageNumber' => 1 ),
			array( 'id' => 3, 'type' => 'phone', 'isRequired' => false, 'pageNumber' => 1 ),
		),
		'confirmations' => array(
			'default' => array(
				'id'        => 'default',
				'isDefault' => true,
				'type'      => 'message',
				'message'   => 'Thanks for contacting us! We will get in touch with you shortly.',
			),
		),
	);

	if ( ! form_submission_reaches_after_submission_hook( $form ) ) {
		return array(
			'reached'  => false,
			'response' => '',
			'request'  => null,
		);
	}

	$entry = entry_from_post( $form );
	$http_before = count( $GLOBALS['gfidx_http'] );

	// Same request output the submitter receives: hook side effects, then the
	// default message confirmation (form_detail.php saves type "message").
	ob_start();
	do_action( 'gform_after_submission', $entry, $form );
	echo $form['confirmations']['default']['message'];
	$body = ob_get_clean();

	$request = null;
	if ( count( $GLOBALS['gfidx_http'] ) > $http_before ) {
		$request = $GLOBALS['gfidx_http'][ count( $GLOBALS['gfidx_http'] ) - 1 ];
	}

	return array(
		'reached'  => true,
		'response' => $body,
		'request'  => $request,
		'entry'    => $entry,
	);
}

function form_submission_reaches_after_submission_hook( $form ) {
	$form_id = $form['id'];
	if ( empty( $_POST['gform_submit'] ) || (int) $_POST['gform_submit'] !== (int) $form_id ) {
		return false;
	}
	if ( empty( $form['is_active'] ) ) {
		return false;
	}
	// requireLogin is enforced when rendering a form, not inside process_form()
	// for a postback. A posted active form is processed for a logged-out visitor.
	if ( empty( $_POST[ 'is_submit_' . $form_id ] ) ) {
		return false;
	}

	$source = isset( $_POST[ 'gform_source_page_number_' . $form_id ] ) ? $_POST[ 'gform_source_page_number_' . $form_id ] : '';
	$target = isset( $_POST[ 'gform_target_page_number_' . $form_id ] ) ? $_POST[ 'gform_target_page_number_' . $form_id ] : '';
	$source = is_numeric( $source ) ? (int) $source : 1;
	$target = is_numeric( $target ) ? (int) $target : 1;
	if ( $target < $source && $target !== 0 ) {
		return false;
	}

	foreach ( $form['fields'] as $field ) {
		if ( ! empty( $field['isRequired'] ) && $field['type'] === 'email' ) {
			$value = rgpost_value( 'input_' . $field['id'] );
			if ( $value === '' || filter_var( $value, FILTER_VALIDATE_EMAIL ) === false ) {
				return false;
			}
		}
	}

	return $target === 0;
}

/**
 * rgpost() then the lead detail row's field_number, for the inputs this
 * plugin reads. Email has a single input named input_{id}. Name inputs are
 * posted as input_{id}.3 / input_{id}.6; PHP exposes those as input_{id}_3
 * and input_{id}_6, which is what save_input() reads.
 */
function entry_from_post( $form ) {
	$entry = array( 'id' => 1, 'form_id' => $form['id'] );
	foreach ( $form['fields'] as $field ) {
		if ( $field['type'] === 'name' ) {
			$id = (string) $field['id'];
			$entry[ $id . '.3' ] = rgpost_value( 'input_' . $field['id'] . '_3' );
			$entry[ $id . '.6' ] = rgpost_value( 'input_' . $field['id'] . '_6' );
		} else {
			$entry[ (string) $field['id'] ] = rgpost_value( 'input_' . $field['id'] );
		}
	}
	return $entry;
}

function rgpost_value( $name ) {
	if ( ! isset( $_POST[ $name ] ) ) {
		return '';
	}
	return stripslashes( $_POST[ $name ] );
}

function assert_import_does_not_disclose_api_result() {
	$created_id  = 'NEWLEADID-88421';
	$existing_id = 'EXISTINGLEADID-77310';
	$new_email   = 'person.one@example.test';
	$old_email   = 'person.two@example.test';

	$created = submit_public_form(
		$new_email,
		array(
			'code'    => 200,
			'message' => 'OK',
			// PUT /leads/lead returns the new lead id on success.
			'body'    => json_encode( $created_id ),
		)
	);
	$duplicate = submit_public_form(
		$old_email,
		array(
			'code'    => 409,
			'message' => 'Conflict',
			// Same endpoint: duplicate email is HTTP 409 and the body names the existing lead id.
			'body'    => json_encode( $existing_id ),
		)
	);

	$failures = array();
	foreach ( array( array( $new_email, $created ), array( $old_email, $duplicate ) ) as $pair ) {
		list( $email, $result ) = $pair;
		if ( ! $result['reached'] ) {
			$failures[] = "submission for {$email} never reached gform_after_submission";
			continue;
		}
		if ( ! is_array( $result['request'] ) ) {
			$failures[] = "submission for {$email} reached the hook but did not call the leads endpoint";
			continue;
		}
		if ( $result['request']['url'] !== 'https://api.idxbroker.com/leads/lead' ) {
			$failures[] = "leads endpoint was {$result['request']['url']}";
		}
		if ( $result['request']['method'] !== 'PUT' ) {
			$failures[] = "leads method was {$result['request']['method']}";
		}
		$headers = $result['request']['headers'];
		if ( ! isset( $headers['apiversion'] ) || $headers['apiversion'] !== '1.2.1' ) {
			$failures[] = 'request did not set apiversion 1.2.1';
		}
		if ( ! isset( $result['request']['body']['email'] ) || $result['request']['body']['email'] !== $email ) {
			$sent = isset( $result['request']['body']['email'] ) ? $result['request']['body']['email'] : '(missing)';
			$failures[] = "posted email {$email} was sent as {$sent}";
		}
		if ( strpos( $result['response'], 'Thanks for contacting us!' ) === false ) {
			$failures[] = 'submission response did not include the form confirmation';
		}
	}

	if ( $failures ) {
		return $failures;
	}

	// The two public responses must not carry the API status or either lead id.
	// A create and a duplicate therefore look the same to the submitter.
	$markers = array(
		'IDX Broker API Response',
		$created_id,
		$existing_id,
		'NEWLEADID-',
		'EXISTINGLEADID-',
	);
	foreach ( $markers as $marker ) {
		if ( strpos( $created['response'], $marker ) !== false ) {
			$failures[] = "create response disclosed {$marker}";
		}
		if ( strpos( $duplicate['response'], $marker ) !== false ) {
			$failures[] = "duplicate response disclosed {$marker}";
		}
	}
	if ( $created['response'] !== $duplicate['response'] ) {
		$failures[] = "create and duplicate submissions returned different pages, so the API result is visible\n    create: " . flatten( $created['response'] ) . "\n    duplicate: " . flatten( $duplicate['response'] );
	}
	return $failures;
}

function assert_disabled_import_makes_no_request() {
	$before = count( $GLOBALS['gfidx_http'] );
	$form_id = 5;
	$_POST   = array(
		'gform_submit'                         => (string) $form_id,
		'is_submit_' . $form_id                => '1',
		'gform_target_page_number_' . $form_id => '0',
		'gform_source_page_number_' . $form_id => '1',
		'input_2'                              => 'person.one@example.test',
	);
	$form = array(
		'id'          => $form_id,
		'is_active'   => true,
		'gfidxbroker' => array( 'import_leads' => '0' ),
		'fields'      => array(
			array( 'id' => 2, 'type' => 'email', 'isRequired' => true, 'pageNumber' => 1 ),
		),
	);
	ob_start();
	do_action( 'gform_after_submission', entry_from_post( $form ), $form );
	$output = ob_get_clean();
	$failures = array();
	if ( count( $GLOBALS['gfidx_http'] ) !== $before ) {
		$failures[] = 'import_leads 0 still called the leads endpoint';
	}
	if ( strpos( $output, 'IDX Broker API Response' ) !== false ) {
		$failures[] = 'import_leads 0 still printed an API response';
	}
	return $failures;
}

function assert_missing_api_key_makes_no_request() {
	$saved = $GLOBALS['gfidx_options']['idx_broker_apikey'];
	$GLOBALS['gfidx_options']['idx_broker_apikey'] = '';
	$before = count( $GLOBALS['gfidx_http'] );
	$result = submit_public_form(
		'person.one@example.test',
		array( 'code' => 200, 'message' => 'OK', 'body' => json_encode( 'NEWLEADID-88421' ) )
	);
	$GLOBALS['gfidx_options']['idx_broker_apikey'] = $saved;
	$failures = array();
	if ( ! $result['reached'] ) {
		$failures[] = 'missing-key submission did not reach the hook';
	}
	if ( count( $GLOBALS['gfidx_http'] ) !== $before ) {
		$failures[] = 'empty idx_broker_apikey option still called the leads endpoint';
	}
	if ( strpos( $result['response'], 'IDX Broker API Response' ) !== false || strpos( $result['response'], 'NEWLEADID-88421' ) !== false ) {
		$failures[] = 'empty idx_broker_apikey option still printed an API response';
	}
	return $failures;
}

function flatten( $text ) {
	$text = preg_replace( '/\s+/', ' ', $text );
	if ( strlen( $text ) > 500 ) {
		return substr( $text, 0, 500 ) . '...';
	}
	return $text;
}
